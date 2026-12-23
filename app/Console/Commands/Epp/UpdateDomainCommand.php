<?php

namespace App\Console\Commands\Epp;

use App\EppCommand;
use Metaregistrar\EPP\atEppContactHandle;
use Metaregistrar\EPP\atEppDomain;
use Metaregistrar\EPP\atEppUndeleteRequest;
use Metaregistrar\EPP\atEppUpdateDomainRequest;
use Metaregistrar\EPP\eppHost;
use Metaregistrar\EPP\eppInfoDomainRequest;
use Metaregistrar\EPP\eppInfoDomainResponse;
use Metaregistrar\EPP\eppSecdns;
use Metaregistrar\EPP\eppStatus;
use Symfony\Component\Console\Input\InputOption;

class UpdateDomainCommand extends EppCommand
{
    /** @var list<string> Options describing a change (all but --domain, --cltrid, --logdir). */
    private const CHANGE_OPTIONS = [
        'registrant', 'parkplatz', 'addns', 'delns', 'addtechc', 'deltechc', 'addstatus', 'delstatus',
        'authinfo', 'addsecdns', 'delsecdns', 'delsecdns-all', 'restore',
    ];

    protected function configure(): void
    {
        $this
            ->setName('domain:update')
            ->setDescription('Update a domain')
            ->setHelp('Interactive mode lets you edit the domain\'s current registrant, nameservers, tech contacts, client statuses, authinfo and DNSSEC data; change options given on the command line are pre-applied. Non-interactive mode (-n) applies the given change options only.')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Domain name to update')
            ->addOption('addns', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Add nameserver (format: ns/ip/ip)')
            ->addOption('delns', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remove nameserver')
            ->addParkplatzOption()
            ->addOption('addstatus', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Add status (format: statusname or statusname/message)')
            ->addOption('delstatus', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remove status')
            ->addOption('registrant', null, InputOption::VALUE_REQUIRED, 'Change registrant')
            ->addOption('addtechc', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Add tech contact')
            ->addOption('deltechc', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remove tech contact')
            ->addOption('addsecdns', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Add DNSSEC data')
            ->addOption('delsecdns', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remove DNSSEC data')
            ->addOption('delsecdns-all', null, InputOption::VALUE_NONE, 'Remove all DNSSEC data')
            ->addOption('restore', null, InputOption::VALUE_NONE, 'Restore a deleted domain')
            ->addOption('authinfo', null, InputOption::VALUE_REQUIRED, 'Set new authorization info')
            ->addOption('cltrid', null, InputOption::VALUE_REQUIRED, 'Client transaction ID (4-64 chars)')
            ->addOption('logdir', null, InputOption::VALUE_REQUIRED, 'Directory for EPP log files');
    }

    protected function handle(): int
    {
        $domain = $this->resolveDomain();

        if ($this->option('delsecdns-all') && ! empty($this->option('delsecdns'))) {
            $this->error('Either --delsecdns-all or --delsecdns allowed, not both');

            return self::FAILURE;
        }

        foreach ($this->isInteractive() ? [] : ['addns' => 'nameserverError', 'delns' => 'nameserverError', 'addsecdns' => 'secdnsError', 'delsecdns' => 'secdnsError'] as $option => $validator) {
            foreach ($this->option($option) as $value) {
                if ($error = $this->{$validator}($value)) {
                    $this->addInputError("--{$option}: {$error}");
                }
            }
        }

        if (! $this->isInteractive() && $this->option('parkplatz') && ($this->option('addns') || $this->option('delns'))) {
            $this->error('Either --parkplatz or --addns/--delns allowed, not both');

            return self::FAILURE;
        }

        if (! $this->isInteractive() && ! $this->hasChanges($this->optionValues())) {
            $this->error('Nothing to update: give at least one of '.implode(', ', array_map(fn ($o) => "--{$o}", self::CHANGE_OPTIONS)));

            return self::FAILURE;
        }

        if (! $this->validateInput()) {
            return self::FAILURE;
        }

        return $this->executeEppOperation(function ($connection) use ($domain) {
            $values = $this->isInteractive()
                ? $this->resolveInteractively($connection, $domain)
                : $this->optionValues();

            foreach ($values as $option => $value) {
                $this->setResolvedOption($option, $value);
            }

            if ($values['parkplatz']) {
                if (! $this->isInteractive()) {
                    [$values['addns'], $values['delns']] = $this->diffByKey($this->currentNameservers($connection, $domain), self::PARKPLATZ_NAMESERVERS);
                }
                $this->setResolvedOption('addns', []);
                $this->setResolvedOption('delns', []);
                $values['parkplatz'] = false;

                if (! $values['addns'] && ! $values['delns']) {
                    if ($this->isInteractive()) {
                        $this->setResolvedOption('parkplatz', false);
                    } else {
                        $this->line('Nameservers are already set to Parkplatz.');
                    }
                }
            }

            if (! $this->hasChanges($values)) {
                $this->line('No changes to apply.');

                return self::SUCCESS;
            }

            $this->printCliEquivalent();

            if ($values['restore']) {
                $this->restore($connection, $domain);
            }

            if ($this->hasChanges(['restore' => false] + $values)) {
                $this->update($connection, $domain, $values);
            }
        });
    }

    /**
     * Change options as given on the command line.
     *
     * @return array<string, mixed>
     */
    private function optionValues(): array
    {
        $values = [];
        foreach (self::CHANGE_OPTIONS as $option) {
            $values[$option] = $this->option($option);
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function hasChanges(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && $value !== '' && $value !== [] && $value !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Let the user edit the domain's current state (with command-line changes pre-applied)
     * and derive the change options from the differences.
     *
     * @return array<string, mixed>
     */
    private function resolveInteractively($connection, string $domain): array
    {
        $values = array_fill_keys(self::CHANGE_OPTIONS, null);

        $values['restore'] = $this->resolveFlag('restore', 'Restore (undelete) the domain?');

        /** @var eppInfoDomainResponse $info */
        $info = $connection->request(new eppInfoDomainRequest(new atEppDomain($domain)));

        // Registrant
        $currentRegistrant = $info->getDomainRegistrant();
        $registrant = $this->resolveText('registrant', 'Registrant:', required: true, default: $currentRegistrant);
        $values['registrant'] = $registrant !== $currentRegistrant ? $registrant : null;

        // Nameservers (compared by host name; glue may be given as ns/ip/ip)
        $currentNs = $this->hostnames($info);
        $onParkplatz = $currentNs && ! array_filter($this->diffByKey($currentNs, self::PARKPLATZ_NAMESERVERS));
        $values['parkplatz'] = $this->resolveParkplatz(default: $onParkplatz);
        $nameservers = $values['parkplatz']
            ? self::PARKPLATZ_NAMESERVERS
            : $this->promptList(
                'Nameserver',
                $this->applyListChanges($currentNs, $this->option('addns'), $this->option('delns')),
                hint: 'Format: ns.example.com or ns.example.com/1.2.3.4/2001:db8::1',
                validate: fn (string $value) => $this->nameserverError($value),
            );
        [$values['addns'], $values['delns']] = $this->diffByKey($currentNs, $nameservers);

        // Tech contacts
        $currentTech = [];
        foreach ($info->getDomainContacts() ?? [] as $contact) {
            if ($contact->getContactType() === 'tech') {
                $currentTech[] = $contact->getContactHandle();
            }
        }
        $techContacts = $this->promptList(
            'Tech contact',
            $this->applyListChanges($currentTech, $this->option('addtechc'), $this->option('deltechc')),
            min: 1,
        );
        [$values['addtechc'], $values['deltechc']] = $this->diffByKey($currentTech, $techContacts);

        // Client statuses (server statuses cannot be changed by the registrar)
        $currentStatuses = [];
        foreach ($info->getDomainStatuses() ?? [] as $status) {
            if (str_starts_with($status->getStatusname(), 'client')) {
                $currentStatuses[] = $status->getStatusname();
            }
        }
        $statuses = $this->promptList(
            'Client status',
            $this->applyListChanges($currentStatuses, $this->option('addstatus'), $this->option('delstatus')),
            hint: 'Format: statusname or statusname/message, e.g. clientHold',
        );
        [$values['addstatus'], $values['delstatus']] = $this->diffByKey($currentStatuses, $statuses);

        // Auth info
        $values['authinfo'] = $this->resolveSecret('authinfo', 'New authorization info:', hint: 'Leave empty to keep the current one') ?: null;

        // DNSSEC
        $currentKeys = $info->getKeydata() ?? [];
        if ($currentKeys) {
            $this->line('Current DNSSEC records:');
            foreach ($currentKeys as $key) {
                $this->line('  '.$this->formatSecdns($key));
            }
            $values['delsecdns-all'] = $this->resolveFlag('delsecdns-all', 'Remove all DNSSEC records?');
            if (! $values['delsecdns-all']) {
                $values['delsecdns'] = $this->promptList('DNSSEC record to remove', (array) $this->option('delsecdns'), hint: 'Copy a record from the list above', validate: fn (string $value) => $this->secdnsError($value));
            }
        }
        $values['addsecdns'] = $this->promptList('DNSSEC record to add', (array) $this->option('addsecdns'), hint: "Format: keyTag=>12345, alg=>13, digestType=>2, digest=>'ABC...'", validate: fn (string $value) => $this->secdnsError($value));

        return $values;
    }

    /**
     * Host names of the domain's current nameservers.
     *
     * @return list<string>
     */
    private function hostnames(eppInfoDomainResponse $info): array
    {
        return array_map(fn (eppHost $host) => $host->getHostname(), $info->getDomainNameservers() ?? []);
    }

    /**
     * @return list<string>
     */
    private function currentNameservers($connection, string $domain): array
    {
        return $this->hostnames($connection->request(new eppInfoDomainRequest(new atEppDomain($domain))));
    }

    /**
     * Current items with the command-line removals and additions applied (matched by key).
     *
     * @param  list<string>  $current
     * @param  list<string>  $add
     * @param  list<string>  $remove
     * @return list<string>
     */
    private function applyListChanges(array $current, array $add, array $remove): array
    {
        $removeKeys = array_map([$this, 'itemKey'], $remove);
        $result = array_values(array_filter($current, fn ($item) => ! in_array($this->itemKey($item), $removeKeys, true)));

        foreach ($add as $item) {
            $keys = array_map([$this, 'itemKey'], $result);
            if (! in_array($this->itemKey($item), $keys, true)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * Items to add and keys to remove, comparing by key (the part before "/").
     *
     * @param  list<string>  $current
     * @param  list<string>  $desired
     * @return array{0: list<string>, 1: list<string>}
     */
    private function diffByKey(array $current, array $desired): array
    {
        $currentKeys = array_map([$this, 'itemKey'], $current);
        $desiredKeys = array_map([$this, 'itemKey'], $desired);

        $add = array_values(array_filter($desired, fn ($item) => ! in_array($this->itemKey($item), $currentKeys, true)));
        $remove = array_values(array_filter($current, fn ($item) => ! in_array($this->itemKey($item), $desiredKeys, true)));

        return [$add, $remove];
    }

    /**
     * The part before "/" (host name without glue, status name without message).
     */
    private function baseName(string $item): string
    {
        return trim(explode('/', $item, 2)[0]);
    }

    /**
     * Case-insensitive comparison key of a list item.
     */
    private function itemKey(string $item): string
    {
        $name = $this->baseName($item);

        return $this->domainError($name) === null ? strtolower($this->toAscii($name)) : strtolower($name);
    }

    private function formatSecdns(eppSecdns $key): string
    {
        return sprintf("keyTag=>%s, alg=>%s, digestType=>%s, digest=>'%s'", $key->getKeytag(), $key->getAlgorithm(), $key->getDigestType(), $key->getDigest());
    }

    private function restore($connection, string $domain): void
    {
        $request = new atEppUndeleteRequest(new atEppDomain($domain));
        $this->applyCltrid($request, $this->option('cltrid'));

        $response = $connection->request($request);

        if ($response->Success()) {
            $this->line('SUCCESS: '.$response->getResultCode());
        } else {
            $this->line('FAILED: '.$response->getResultCode());
            $this->line('Domain restore failed: '.$response->getResultMessage());
        }

        $this->printConditions($response->getExtensionResult());

        $this->newLine();
        $this->printTransactionIds($response);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function update($connection, string $domain, array $values): void
    {
        $chg = new atEppDomain($domain);
        $add = new atEppDomain($domain);
        $rem = new atEppDomain($domain);
        $hasAdd = $hasRem = false;

        if ($values['registrant']) {
            $chg->setRegistrant(new atEppContactHandle($values['registrant'], 'reg'));
        }

        if ($values['authinfo']) {
            $chg->setAuthorisationCode($values['authinfo']);
        }

        foreach ($values['delns'] ?? [] as $ns) {
            $rem->addHost(new eppHost($this->parseNameserver($ns)->getHostname()));
            $hasRem = true;
        }

        foreach ($values['addns'] ?? [] as $ns) {
            $add->addHost($this->parseNameserver($ns));
            $hasAdd = true;
        }

        foreach ($values['delstatus'] ?? [] as $status) {
            $rem->addStatus(new eppStatus($this->baseName($status)));
            $hasRem = true;
        }

        foreach ($values['addstatus'] ?? [] as $status) {
            $statusInfo = explode('/', $status, 2);
            $add->addStatus(new eppStatus($statusInfo[0], null, $statusInfo[1] ?? null));
            $hasAdd = true;
        }

        foreach ($values['deltechc'] ?? [] as $handle) {
            $rem->addContact(new atEppContactHandle($handle, 'tech'));
            $hasRem = true;
        }

        foreach ($values['addtechc'] ?? [] as $handle) {
            $add->addContact(new atEppContactHandle($handle, 'tech'));
            $hasAdd = true;
        }

        foreach ($values['addsecdns'] ?? [] as $secdnsStr) {
            $add->addSecdns($this->parseSecdns($secdnsStr));
            $hasAdd = true;
        }

        foreach ($values['delsecdns'] ?? [] as $secdnsStr) {
            $rem->addSecdns($this->parseSecdns($secdnsStr));
            $hasRem = true;
        }

        if ($values['delsecdns-all']) {
            $info = $connection->request(new eppInfoDomainRequest(new atEppDomain($domain)));
            foreach ($info->getKeydata() ?? [] as $secdns) {
                $rem->addSecdns($secdns);
                $hasRem = true;
            }
        }

        $request = new atEppUpdateDomainRequest($domain, $hasAdd ? $add : null, $hasRem ? $rem : null, $chg, true);
        $this->applyCltrid($request, $this->option('cltrid'));

        $response = $connection->request($request);

        if ($response->Success()) {
            $this->line('SUCCESS: '.$response->getResultCode());
        } else {
            $this->line('FAILED: '.$response->getResultCode());
            $this->line('Domain update failed: '.$response->getResultMessage());
        }

        $this->printConditions($response->getExtensionResult());

        $this->newLine();
        $this->printTransactionIds($response);
    }
}
