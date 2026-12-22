<?php

namespace App\Console\Commands\Epp;

use App\EppCommand;
use Symfony\Component\Console\Input\InputOption;

class ChangePasswordCommand extends EppCommand
{
    protected function configure(): void
    {
        $this
            ->setName('password:change')
            ->setDescription('Change the EPP login password')
            ->addOption('newpassword', null, InputOption::VALUE_REQUIRED, 'New EPP password (8-16 chars)')
            ->addOption('cltrid', null, InputOption::VALUE_REQUIRED, 'Client transaction ID (4-64 chars)')
            ->addOption('logdir', null, InputOption::VALUE_REQUIRED, 'Directory for EPP log files');
    }

    protected function handle(): int
    {
        $newPassword = $this->resolveSecret(
            'newpassword',
            'New password (8-16 chars):',
            required: true,
            validate: fn (string $value) => $this->isValidToken($value, 8, 16) ? null : 'must be 8-16 characters, without leading, trailing or double whitespace',
        );

        if (! $this->validateInput()) {
            return self::FAILURE;
        }

        $this->printCliEquivalent();

        return $this->executeEppOperation(function ($connection) {
            $this->line('SUCCESS: The EPP-Password has been changed');
        }, $newPassword);
    }

    private function isValidToken(string $value, int $min, int $max): bool
    {
        if (preg_match('/[\r\n\t]/', $value)) {
            return false;
        }

        if (preg_match('/^\s/', $value) || preg_match('/\s$/', $value) || preg_match('/\s\s/', $value)) {
            return false;
        }

        $length = strlen($value);

        return $length >= $min && $length <= $max;
    }
}
