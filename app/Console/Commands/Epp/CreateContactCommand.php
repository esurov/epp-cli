<?php

namespace App\Console\Commands\Epp;

use App\EppCommand;
use InvalidArgumentException;
use Metaregistrar\EPP\atEppContact;
use Metaregistrar\EPP\atEppCreateContactExtension;
use Metaregistrar\EPP\atEppCreateContactRequest;
use Metaregistrar\EPP\eppContactPostalInfo;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class CreateContactCommand extends EppCommand
{
    protected function configure(): void
    {
        $this
            ->setName('contact:create')
            ->setDescription('Create a new contact')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Contact name')
            ->addOption('street', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Street address (can be specified multiple times)')
            ->addOption('city', null, InputOption::VALUE_REQUIRED, 'City')
            ->addOption('postalcode', null, InputOption::VALUE_REQUIRED, 'Postal code')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Country code (ISO 3166-1 alpha-2)')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Email address')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Contact type (privateperson|organisation|role)')
            ->addOption('org', null, InputOption::VALUE_REQUIRED, 'Organisation name')
            ->addOption('sp', null, InputOption::VALUE_REQUIRED, 'State/Province')
            ->addOption('voice', null, InputOption::VALUE_REQUIRED, 'Phone number')
            ->addVerificationReportOptions()
            ->addOption('cltrid', null, InputOption::VALUE_REQUIRED, 'Client transaction ID (4-64 chars)')
            ->addOption('output-handle-only', null, InputOption::VALUE_NONE, 'Only output the contact handle (for scripting)')
            ->addOption('logdir', null, InputOption::VALUE_REQUIRED, 'Directory for EPP log files');
    }

    protected function handle(): int
    {
        $name = $this->askIfMissing('name', fn () => text('Enter contact name:', required: true));

        $street = $this->option('street');
        $interactiveStreet = empty($street);
        if ($interactiveStreet) {
            $street = [text('Enter street address:', required: true)];
        }
        $this->trackOption('street', $street, $interactiveStreet);

        $city = $this->askIfMissing('city', fn () => text('Enter city:', required: true));
        $postalcode = $this->askIfMissing('postalcode', fn () => text('Enter postal code:', required: true));
        $country = $this->askIfMissing('country', fn () => text('Enter country code (e.g. AT):', required: true));
        $email = $this->askIfMissing('email', fn () => text('Enter email address:', required: true));
        $type = $this->askIfMissing('type', fn () => select(
            'Select contact type:',
            ['privateperson' => 'Private Person', 'organisation' => 'Organisation', 'role' => 'Role'],
        ));

        if (! in_array($type, ['privateperson', 'organisation', 'role'])) {
            $this->error('--type must be one of: privateperson, organisation, role');

            return self::FAILURE;
        }

        $org = $this->askIfMissing('org', fn () => text('Organisation name:'));
        $sp = $this->askIfMissing('sp', fn () => text('State/Province:'));
        $phone = $this->askIfMissing('voice', fn () => text('Phone number:'));

        try {
            $verificationReport = $this->buildVerificationReport();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->printCliEquivalent();

        return $this->executeEppOperation(function ($connection) use ($name, $street, $city, $postalcode, $country, $email, $type, $org, $sp, $phone, $verificationReport) {
            $postalInfo = new eppContactPostalInfo($name, $city, $country, $org, $street, $sp ?: null, $postalcode);
            $contact = new atEppContact($postalInfo, $type, $email, $phone, verificationReport: $verificationReport);

            $ext = new atEppCreateContactExtension($contact);
            $request = new atEppCreateContactRequest($contact, $ext);
            $this->applyCltrid($request, $this->option('cltrid'));

            $response = $connection->request($request);
            $handleOnly = $this->option('output-handle-only');

            if ($handleOnly) {
                if ($response->Success() && $id = $response->getContactId()) {
                    $this->line($id);
                }

                return;
            }

            if ($response->Success()) {
                $this->line('SUCCESS: '.$response->getResultCode());
            } else {
                $this->line('FAILED: '.$response->getResultCode());
                $this->line('Contact create failed: '.$response->getResultMessage());
            }

            $this->printConditions($response->getExtensionResult());

            $this->newLine();
            $this->printTransactionIds($response);

            if ($id = $response->getContactId()) {
                $this->line("ATTR: ID: $id");
            }
        });
    }
}
