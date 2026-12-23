<?php

namespace App\Console\Commands\Epp;

use App\EppCommand;
use InvalidArgumentException;
use Metaregistrar\EPP\atEppContact;
use Metaregistrar\EPP\atEppContactHandle;
use Metaregistrar\EPP\atEppUpdateContactExtension;
use Metaregistrar\EPP\atEppUpdateContactRequest;
use Metaregistrar\EPP\eppContact;
use Metaregistrar\EPP\eppContactPostalInfo;
use Metaregistrar\EPP\eppInfoContactRequest;
use Symfony\Component\Console\Input\InputOption;

class UpdateContactCommand extends EppCommand
{
    private const TYPES_ALLOWED = ['privateperson', 'organisation', 'role'];

    protected const CLEARABLE_OPTIONS = ['org', 'sp', 'voice'];

    protected function configure(): void
    {
        $this
            ->setName('contact:update')
            ->setDescription('Update an existing contact')
            ->setHelp('Only changed fields are sent. Interactive mode pre-fills each prompt with the command-line value, else the current registry value. Pass an empty value to delete an optional field, e.g. --org "" (also --sp, --voice). To submit a NIS2 verification report without changing the contact, pass only --id and the --verification-report-* options with -n.')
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
        $id = $this->resolveText('id', 'Contact ID to update:', required: true);

        $type = $this->option('type');
        if (! $this->isInteractive() && $type && ! in_array($type, self::TYPES_ALLOWED, true)) {
            $this->error('--type must be one of: '.implode(', ', self::TYPES_ALLOWED));

            return self::FAILURE;
        }

        $verificationReport = null;
        if (! $this->isInteractive()) {
            try {
                $verificationReport = $this->buildVerificationReport();
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        if (! $this->isInteractive() && count($this->option('street')) > 3) {
            $this->addInputError('--street: at most 3 values allowed');
        }

        if (! $this->validateInput()) {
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
                'sp' => $existingPostal->getProvince(),
                'city' => $existingPostal->getCity(),
                'postalcode' => $existingPostal->getZipcode(),
                'country' => $existingPostal->getCountrycode(),
                'type' => $infoResponse->getPersonType(),
                'email' => $existingContact->getEmail(),
                'voice' => $existingContact->getVoice(),
            ];

            $interactive = $this->isInteractive();

            $name = $this->resolveText('name', 'Contact name:', required: $interactive, default: $existing['name']) ?? $existing['name'];
            $org = $this->resolveText('org', 'Organisation name:', default: $existing['org']) ?? $existing['org'];
            $street = $this->resolveList('street', 'Street address', required: $interactive, default: $existingStreets, max: 3) ?: $existingStreets;
            $city = $this->resolveText('city', 'City:', required: $interactive, default: $existing['city']) ?? $existing['city'];
            $postalcode = $this->resolveText('postalcode', 'Postal code:', required: $interactive, default: $existing['postalcode']) ?? $existing['postalcode'];
            $sp = $this->resolveText('sp', 'State/Province:', default: $existing['sp']) ?? $existing['sp'];
            $country = $this->resolveText('country', 'Country code (e.g. AT):', required: $interactive, default: $existing['country']) ?? $existing['country'];
            $email = $this->resolveText('email', 'Email address:', required: $interactive, default: $existing['email']) ?? $existing['email'];
            $phone = $this->resolveText('voice', 'Phone number:', default: $existing['voice']) ?? $existing['voice'];
            $type = $this->resolveChoice('type', 'Contact type:', array_combine(self::TYPES_ALLOWED, ['Private Person', 'Organisation', 'Role']), required: false, default: $existing['type']) ?? $existing['type'];

            if ($interactive) {
                $verificationReport = $this->resolveVerificationReport();
            }

            $values = compact('name', 'org', 'sp', 'city', 'postalcode', 'country', 'email', 'type') + ['voice' => $phone];
            foreach ($values as $option => $value) {
                if (! $this->differs($value, $existing[$option])) {
                    $this->setResolvedOption($option, null);
                }
            }
            if (array_map('strval', $street) === array_map('strval', $existingStreets)) {
                $this->setResolvedOption('street', []);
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

            $postalInfo = new eppContactPostalInfo($name, $city, $country, $org ?: null, $street, $sp ?: null, $postalcode, eppContact::TYPE_INT);
            $contact = new atEppContact($postalInfo, $type, $email, $phone ?: null, verificationReport: $verificationReport);

            $ext = ($typeChanged || $verificationReport)
                ? new atEppUpdateContactExtension($contact, null, $typeChanged)
                : null;

            $request = new atEppUpdateContactRequest($handle, null, null, $contactChanged ? $contact : null, $ext);
            if ($contactChanged) {
                $this->sendEmptyElements($request, [
                    'org' => $org === '' && (string) $existing['org'] !== '',
                    'sp' => $sp === '' && (string) $existing['sp'] !== '',
                ]);
            }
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

    /**
     * The library omits empty optional fields, but EPP deletes a field only when it is sent
     * empty (e.g. <contact:org/>). Insert the empty elements for fields being cleared.
     *
     * @param  array{org: bool, sp: bool}  $clear
     */
    private function sendEmptyElements(atEppUpdateContactRequest $request, array $clear): void
    {
        $postalInfo = $request->getElementsByTagName('contact:postalInfo')->item(0);
        $addr = $request->getElementsByTagName('contact:addr')->item(0);

        if (! $postalInfo || ! $addr) {
            return;
        }

        if ($clear['org'] && ! $request->getElementsByTagName('contact:org')->length) {
            $postalInfo->insertBefore($request->createElement('contact:org'), $addr);
        }

        if ($clear['sp'] && ! $request->getElementsByTagName('contact:sp')->length) {
            $addr->insertBefore($request->createElement('contact:sp'), $request->getElementsByTagName('contact:pc')->item(0));
        }
    }

    private function differs(mixed $new, mixed $old): bool
    {
        return (string) $new !== (string) $old;
    }
}
