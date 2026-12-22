<?php

namespace App\Console\Commands\Epp;

use App\EppCommand;
use Metaregistrar\EPP\atEppDeleteRequest;
use Metaregistrar\EPP\atEppDomain;
use Metaregistrar\EPP\atEppDomainDeleteExtension;
use Symfony\Component\Console\Input\InputOption;

class DeleteDomainCommand extends EppCommand
{
    protected function configure(): void
    {
        $this
            ->setName('domain:delete')
            ->setDescription('Delete a domain')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Domain name to delete')
            ->addOption('scheduledate', null, InputOption::VALUE_REQUIRED, 'When to delete (now|expiration)')
            ->addOption('cltrid', null, InputOption::VALUE_REQUIRED, 'Client transaction ID (4-64 chars)')
            ->addOption('logdir', null, InputOption::VALUE_REQUIRED, 'Directory for EPP log files');
    }

    protected function handle(): int
    {
        $domain = $this->resolveText('domain', 'Domain name to delete:', required: true);
        $scheduledate = $this->resolveChoice('scheduledate', 'When should the domain be deleted?', ['now' => 'Now', 'expiration' => 'At expiration'], default: 'now');

        if (! $this->validateInput()) {
            return self::FAILURE;
        }

        $this->printCliEquivalent();

        return $this->executeEppOperation(function ($connection) use ($domain, $scheduledate) {
            $ext = new atEppDomainDeleteExtension(['pure_delete' => 1, 'schedule_date' => $scheduledate]);
            $request = new atEppDeleteRequest(new atEppDomain($domain), $ext);
            $this->applyCltrid($request, $this->option('cltrid'));

            $response = $connection->request($request);

            if ($response->Success()) {
                $this->line('SUCCESS: '.$response->getResultCode());
            } else {
                $this->line('FAILED: '.$response->getResultCode());
                $this->line('Domain delete failed: '.$response->getResultMessage());
            }

            $this->printConditions($response->getExtensionResult());

            $this->newLine();
            $this->printTransactionIds($response);
        });
    }
}
