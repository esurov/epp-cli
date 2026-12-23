<?php

namespace App\Console\Commands\Epp;

use App\EppCommand;
use Metaregistrar\EPP\atEppContactHandle;
use Metaregistrar\EPP\atEppCreateDomainRequest;
use Metaregistrar\EPP\atEppDomain;
use Symfony\Component\Console\Input\InputOption;

class CreateDomainCommand extends EppCommand
{
    protected function configure(): void
    {
        $this
            ->setName('domain:create')
            ->setDescription('Create a new domain')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Domain name to create')
            ->addOption('nameserver', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Nameserver (format: ns/ip/ip)')
            ->addParkplatzOption()
            ->addOption('registrant', null, InputOption::VALUE_REQUIRED, 'Registrant contact handle')
            ->addOption('techc', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tech contact handle(s)')
            ->addOption('authinfo', null, InputOption::VALUE_REQUIRED, 'Authorization info')
            ->addOption('secdns', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'DNSSEC data (format: keyTag=>..., alg=>..., digestType=>..., digest=>...)')
            ->addOption('cltrid', null, InputOption::VALUE_REQUIRED, 'Client transaction ID (4-64 chars)')
            ->addOption('logdir', null, InputOption::VALUE_REQUIRED, 'Directory for EPP log files');
    }

    protected function handle(): int
    {
        $domain = $this->resolveText('domain', 'Domain name:', required: true);

        if (! $this->isInteractive() && $this->option('parkplatz') && $this->option('nameserver')) {
            $this->error('Either --parkplatz or --nameserver allowed, not both');

            return self::FAILURE;
        }

        if ($this->resolveParkplatz()) {
            $nameservers = self::PARKPLATZ_NAMESERVERS;
            $this->setResolvedOption('nameserver', []);
        } else {
            $nameservers = $this->resolveList('nameserver', 'Nameserver', required: true, min: 2, hint: 'Format: ns.example.com or ns.example.com/1.2.3.4/2001:db8::1', validate: fn (string $value) => $this->nameserverError($value));
        }
        $registrant = $this->resolveText('registrant', 'Registrant contact handle:', required: true);
        $techContacts = $this->resolveList('techc', 'Tech contact handle', required: true);
        $authinfo = $this->resolveSecret('authinfo', 'Authorization info:', required: true);
        $secdnsOptions = $this->resolveList('secdns', 'DNSSEC record', hint: "Format: keyTag=>12345, alg=>13, digestType=>2, digest=>'ABC...'", validate: fn (string $value) => $this->secdnsError($value));

        if (! $this->validateInput()) {
            return self::FAILURE;
        }

        $this->printCliEquivalent();

        return $this->executeEppOperation(function ($connection) use ($domain, $nameservers, $registrant, $techContacts, $authinfo, $secdnsOptions) {
            $eppDomain = new atEppDomain($domain);
            $eppDomain->setRegistrant(new atEppContactHandle($registrant, 'reg'));

            foreach ($techContacts as $handle) {
                $eppDomain->addContact(new atEppContactHandle($handle, 'tech'));
            }

            $eppDomain->setAuthorisationCode($authinfo);

            foreach ($nameservers as $ns) {
                $eppDomain->addHost($this->parseNameserver($ns));
            }

            foreach ($secdnsOptions as $secdnsStr) {
                $eppDomain->addSecdns($this->parseSecdns($secdnsStr));
            }

            $request = new atEppCreateDomainRequest($eppDomain);
            $this->applyCltrid($request, $this->option('cltrid'));

            $response = $connection->request($request);

            if ($response->Success()) {
                $this->line('SUCCESS: '.$response->getResultCode());
            } else {
                $this->line('FAILED: '.$response->getResultCode());
                $this->line('Domain create failed: '.$response->getResultMessage());
            }

            $this->printConditions($response->getExtensionResult());

            $this->newLine();
            $this->printTransactionIds($response);

            if ($name = $response->getDomainCreated()) {
                $this->line("ATTR: name: $name");
            }
            if ($date = $this->formatDate($response->getDomainCreateDate())) {
                $this->line("ATTR: crDate: {$date}");
            }
        });
    }
}
