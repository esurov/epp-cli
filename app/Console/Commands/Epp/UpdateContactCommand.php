<?php

namespace App\Console\Commands\Epp;

use App\EppCommand;
use InvalidArgumentException;
use Metaregistrar\EPP\atEppContact;
use Metaregistrar\EPP\atEppContactHandle;
use Metaregistrar\EPP\atEppUpdateContactExtension;
use Metaregistrar\EPP\atEppUpdateContactRequest;
use Metaregistrar\EPP\eppContactPostalInfo;
use Metaregistrar\EPP\eppInfoContactRequest;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class UpdateContactCommand extends EppCommand
{
    /** @var list<string> */
    private const CONTACT_OPTIONS = [
        'name', 'street', 'city', 'postalcode', 'country', 'email', 'type', 'org', 'sp', 'voice',
    ];

    protected function configure(): void
    {
        $this
            ->setName('contact:update')
            ->setDescription('Update an existing contact')
            ->setHelp('Only changed fields are sent. To submit a NIS2 verification report without changing the contact, pass only --id and the --verification-report-* options.')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Contact ID to update')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Contact name')
            ->addOption('street', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Street address')
            ->addOption('city', null, InputOption::VALUE_REQUIRED, 'City')
            ->addOption('postalcode', null, InputOption::VALUE_REQUIRED, 'Postal code')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Country code')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Email address')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Contact type (privateperson|organisation|role)')
            ->addOption('org', null, InputOption::VALUE_REQUIRED, 'Organisation name')
            ->addOption('sp', null, InputOption::VALUE_REQUIRED, 'State/Province')
            ->addOption('voice', null, InputOption::VALUE_REQUIRED, 'Phone number')
            ->addVerificationReportOptions()
            ->addOption('cltrid', null, InputOption::VALUE_REQUIRED, 'Client transaction ID (4-64 chars)')
            ->addOption('logdir', null, InputOption::VALUE_REQUIRED, 'Directory for EPP log files');
    }

    protected function handle(): int
    {
        $id = $this->askIfMissing('id', fn () => text('Enter the contact ID to update:', required: true));

        $type = $this->option('type');
        if ($type && ! in_array($type, ['privateperson', 'organisation', 'role'])) {
            $this->error('--type must be one of: privateperson, organisation, role');

            return self::FAILURE;
        }

        try {
            $verificationReport = $this->buildVerificationReport();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->executeEppOperation(function ($connection) use ($id, $verificationReport) {
            $handle = new atEppContactHandle($id);

            $infoRequest = new eppInfoContactRequest($handle);
            $infoResponse = $connection->request($infoRequest);
            $existingContact = $infoResponse->getContact();
            $existingPostal = $existingContact->getPostalInfo(0);

            $existingStreets = [];
            for ($i = 0; $i < $existingPostal->getStreetCount(); $i++) {
                $existingStreets[] = $existingPostal->getStreet($i);
            }

            $existing = [
                'name' => $existingPostal->getName(),
                'org' => $existingPostal->getOrganisationName(),
                'street' => $existingStreets,
                'sp' => $existingPostal->getProvince(),
                'city' => $existingPostal->getCity(),
                'postalcode' => $existingPostal->getZipcode(),
                'country' => $existingPostal->getCountrycode(),
                'type' => $infoResponse->getPersonType(),
                'email' => $existingContact->getEmail(),
                'voice' => $existingContact->getVoice(),
            ];

            $interactive = ! $this->hasContactOptions() && ! $this->hasVerificationReportOptions();

            $name = $this->option('name')
                ?? ($interactive ? text('Contact name:', default: $existing['name'] ?? '', required: true) : $existing['name']);

            $org = $this->option('org')
                ?? ($interactive ? text('Organisation name:', default: $existing['org'] ?? '') : $existing['org']);

            $street = $this->option('street');
            if (empty($street)) {
                $street = $interactive
                    ? [text('Street address:', default: implode(', ', $existingStreets), required: true)]
                    : $existingStreets;
            }

            $sp = $this->option('sp')
                ?? ($interactive ? text('State/Province:', default: $existing['sp'] ?? '') : $existing['sp']);

            $city = $this->option('city')
                ?? ($interactive ? text('City:', default: $existing['city'] ?? '', required: true) : $existing['city']);

            $postalcode = $this->option('postalcode')
                ?? ($interactive ? text('Postal code:', default: $existing['postalcode'] ?? '', required: true) : $existing['postalcode']);

            $country = $this->option('country')
                ?? ($interactive ? text('Country code (e.g. AT):', default: $existing['country'] ?? '', required: true) : $existing['country']);

            $type = $this->option('type')
                ?? ($interactive ? select(
                    'Contact type:',
                    ['privateperson' => 'Private Person', 'organisation' => 'Organisation', 'role' => 'Role'],
                    $existing['type'],
                ) : $existing['type']);

            $email = $this->option('email')
                ?? ($interactive ? text('Email address:', default: $existing['email'] ?? '', required: true) : $existing['email']);

            $phone = $this->option('voice')
                ?? ($interactive ? text('Phone number:', default: $existing['voice'] ?? '') : $existing['voice']);

            if ($interactive) {
                $this->trackOption('name', $name, true);
                $this->trackOption('org', $org, true);
                $this->trackOption('street', $street, true);
                $this->trackOption('sp', $sp, true);
                $this->trackOption('city', $city, true);
                $this->trackOption('postalcode', $postalcode, true);
                $this->trackOption('country', $country, true);
                $this->trackOption('type', $type, true);
                $this->trackOption('email', $email, true);
                $this->trackOption('voice', $phone, true);
            }

            $contactChanged = $this->differs($name, $existing['name'])
                || $this->differs($org, $existing['org'])
                || array_map('strval', $street) !== array_map('strval', $existingStreets)
                || $this->differs($sp, $existing['sp'])
                || $this->differs($city, $existing['city'])
                || $this->differs($postalcode, $existing['postalcode'])
                || $this->differs($country, $existing['country'])
                || $this->differs($email, $existing['email'])
                || $this->differs($phone, $existing['voice']);

            $typeChanged = $this->differs($type, $existing['type']);

            if (! $contactChanged && ! $typeChanged && ! $verificationReport) {
                $this->line('Nothing to update: no changes and no verification report given.');

                return self::SUCCESS;
            }

            $this->printCliEquivalent();

            $postalInfo = new eppContactPostalInfo($name, $city, $country, $org, $street, $sp ?: null, $postalcode);
            $contact = new atEppContact($postalInfo, $type, $email, $phone, verificationReport: $verificationReport);

            $ext = ($typeChanged || $verificationReport)
                ? new atEppUpdateContactExtension($contact, null, $typeChanged)
                : null;

            $request = new atEppUpdateContactRequest($handle, null, null, $contactChanged ? $contact : null, $ext);
            $this->applyCltrid($request, $this->option('cltrid'));

            $response = $connection->request($request);

            if ($response->Success()) {
                $this->line('SUCCESS: '.$response->getResultCode());
            } else {
                $this->line('FAILED: '.$response->getResultCode());
                $this->line('Contact update failed: '.$response->getResultMessage());
            }

            $this->printConditions($response->getExtensionResult());

            $this->newLine();
            $this->printTransactionIds($response);
        });
    }

    private function hasContactOptions(): bool
    {
        foreach (self::CONTACT_OPTIONS as $option) {
            if ($this->option($option) !== null && $this->option($option) !== []) {
                return true;
            }
        }

        return false;
    }

    private function differs(mixed $new, mixed $old): bool
    {
        return (string) $new !== (string) $old;
    }
}
