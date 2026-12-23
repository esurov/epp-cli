<?php

namespace App;

use App\Services\CommandHistory;
use App\Services\EppConnectionService;
use InvalidArgumentException;
use Metaregistrar\EPP\atEppVerificationReport;
use Metaregistrar\EPP\eppException;
use Metaregistrar\EPP\eppHost;
use Metaregistrar\EPP\eppRequest;
use Metaregistrar\EPP\eppSecdns;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

abstract class EppCommand extends Command
{
    protected InputInterface $input;

    protected SymfonyStyle $io;

    /** Options whose values are masked in the history and the printed CLI equivalent. */
    protected const SECRET_OPTIONS = ['authinfo', 'newpassword'];

    /** @var list<string> Options whose empty value is meaningful (clears the field) and is recorded in the history. */
    protected const CLEARABLE_OPTIONS = [];

    /** Symfony's global options, never part of a CLI equivalent. */
    private const GLOBAL_OPTIONS = ['help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction', 'silent'];

    /** @var array<string, mixed> Final option values, as gathered from prompts or the command line. */
    private array $resolvedOptions = [];

    /** @var list<string> Required options missing in non-interactive mode. */
    private array $missingOptions = [];

    /** @var list<string> Invalid option values in non-interactive mode. */
    private array $inputErrors = [];

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->io = new SymfonyStyle($input, $output);

        if ($this->getDefinition()->hasOption('cltrid') && ($cltrid = $input->getOption('cltrid')) !== null
            && (strlen($cltrid) < 4 || strlen($cltrid) > 64)) {
            $this->error('--cltrid must be between 4 and 64 characters');

            return self::FAILURE;
        }

        return $this->handle();
    }

    abstract protected function handle(): int;

    protected function option(string $name): mixed
    {
        return $this->input->getOption($name);
    }

    protected function line(string $message): void
    {
        $this->io->writeln($message);
    }

    protected function error(string $message): void
    {
        $this->io->error($message);
    }

    protected function newLine(int $count = 1): void
    {
        $this->io->newLine($count);
    }

    /**
     * Execute an EPP operation with automatic connect/disconnect.
     */
    protected function executeEppOperation(callable $operation, ?string $newPassword = null): int
    {
        $service = EppConnectionService::fromConfig();
        $exitCode = self::FAILURE;

        try {
            $connection = $service->connect($newPassword, $this->option('logdir'));
            if (! $service->isSecure() && $this->io->isVerbose()) {
                $this->io->getErrorStyle()->note("Connected to local server via {$service->mode()}.");
            }
            $exitCode = $operation($connection) ?? self::SUCCESS;

            return $exitCode;
        } catch (eppException $e) {
            $this->error($e->getMessage());
            $this->printConditions(json_decode($e->getReason() ?? '', true));

            return $exitCode = self::FAILURE;
        } finally {
            $service->disconnect();
            $this->recordHistory($exitCode);
        }
    }

    /** @var list<string> nic.at parking nameservers ("Parkplatz"). */
    protected const PARKPLATZ_NAMESERVERS = ['parkplatz1.nic.at', 'parkplatz2.nic.at', 'parkplatz3.nic.at'];

    /**
     * Register the --parkplatz option (use the nic.at parking nameservers).
     */
    protected function addParkplatzOption(): static
    {
        return $this->addOption('parkplatz', null, InputOption::VALUE_NONE, 'Use the nic.at parking nameservers ('.implode(', ', self::PARKPLATZ_NAMESERVERS).')');
    }

    /**
     * Resolve the Parkplatz checkbox.
     */
    protected function resolveParkplatz(bool $default = false): bool
    {
        return $this->resolveFlag('parkplatz', '[x] Parkplatz: use nic.at parking nameservers ('.implode(', ', self::PARKPLATZ_NAMESERVERS).')?', $default);
    }

    /**
     * Register the NIS2 verification report options (at-ext-verification).
     */
    protected function addVerificationReportOptions(): static
    {
        return $this
            ->addOption('verification-report-result', null, InputOption::VALUE_REQUIRED, 'NIS2 verification result (success|failure)')
            ->addOption('verification-report-date', null, InputOption::VALUE_REQUIRED, 'Verification date (ISO 8601, e.g. 2024-01-15T10:30:00Z)')
            ->addOption('verification-report-method', null, InputOption::VALUE_REQUIRED, 'Verification method description (required with a report)')
            ->addOption('verification-report-reference', null, InputOption::VALUE_REQUIRED, 'Verification report reference identifier (required with a report)')
            ->addOption('verification-report-agent', null, InputOption::VALUE_REQUIRED, 'Verification agent name (required with a report)')
            ->addOption('verification-report-status', null, InputOption::VALUE_REQUIRED, 'Deprecated alias of --verification-report-result');
    }

    /**
     * Whether any verification report option was given.
     */
    protected function hasVerificationReportOptions(): bool
    {
        foreach (['result', 'status', 'date', 'method', 'reference', 'agent'] as $field) {
            if ($this->option("verification-report-{$field}") !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the verification report from the options, or null if none were given.
     *
     * @throws InvalidArgumentException
     */
    protected function buildVerificationReport(): ?atEppVerificationReport
    {
        if (! $this->hasVerificationReportOptions()) {
            return null;
        }

        $result = $this->option('verification-report-result') ?? $this->option('verification-report-status');

        if (! in_array($result, [atEppVerificationReport::AT_VERIFICATION_RESULT_SUCCESS, atEppVerificationReport::AT_VERIFICATION_RESULT_FAILURE], true)) {
            throw new InvalidArgumentException('--verification-report-result must be one of: success, failure');
        }

        $date = $this->option('verification-report-date');
        if (! $date) {
            throw new InvalidArgumentException('--verification-report-date is required when submitting a verification report');
        }
        if ($error = $this->dateTimeError($date)) {
            throw new InvalidArgumentException("--verification-report-date: {$error}");
        }

        $missing = array_filter(
            ['method', 'reference', 'agent'],
            fn (string $field) => trim((string) $this->option("verification-report-{$field}")) === '',
        );
        if ($missing) {
            throw new InvalidArgumentException(implode(', ', array_map(fn ($field) => "--verification-report-{$field}", $missing)).' required when submitting a verification report (nic.at policy)');
        }

        return new atEppVerificationReport(
            $result,
            $date,
            $this->option('verification-report-method'),
            $this->option('verification-report-reference'),
            $this->option('verification-report-agent'),
        );
    }

    /**
     * Print EPP conditions (messages and details).
     *
     * @param  array<int, array{message?: string, details?: string}>|null  $conditions
     */
    protected function printConditions(?array $conditions): void
    {
        if (! is_array($conditions)) {
            return;
        }

        foreach ($conditions as $condition) {
            if (! empty($condition['message'])) {
                $this->line("Msg: {$condition['message']}");
            }
            if (! empty($condition['details'])) {
                $this->line("Details: {$condition['details']}");
            }
            $this->newLine();
        }
    }

    /**
     * Print client and server transaction IDs.
     */
    protected function printTransactionIds($response): void
    {
        if (method_exists($response, 'getClientTransactionId')) {
            $this->line('ATTR: clTRID: '.$response->getClientTransactionId());
            $this->line('ATTR: svTRID: '.$response->getServerTransactionId());
        } else {
            $this->line('ATTR: clTRID: '.$response->getClTrId());
            $this->line('ATTR: svTRID: '.$response->getSvTrId());
        }
    }

    /**
     * Apply client transaction ID to a request if provided.
     */
    protected function applyCltrid(eppRequest $request, ?string $cltrid): void
    {
        if (! $cltrid) {
            return;
        }

        $request->sessionid = $cltrid;
        $request->addSessionId();
    }

    /**
     * Parse a SECDNS string into an eppSecdns object.
     *
     * Format: "keyTag=>'12346', alg=>3, digestType=>1, digest=>'49FD46E6C4B45C55D4DD'"
     */
    protected function parseSecdns(string $str): eppSecdns
    {
        $parsed = [];
        foreach (explode(',', $str) as $item) {
            $parts = array_map('trim', explode('=>', $item, 2));
            if (count($parts) === 2) {
                $parsed[$parts[0]] = trim($parts[1], "'\"");
            }
        }

        foreach (['keyTag' => '0-65535', 'alg' => '0-255', 'digestType' => '0-255'] as $field => $range) {
            [$min, $max] = explode('-', $range);
            $value = $parsed[$field] ?? '';
            if (! ctype_digit($value) || (int) $value < (int) $min || (int) $value > (int) $max) {
                throw new InvalidArgumentException("invalid DNSSEC record '{$str}': {$field} must be a number {$range}");
            }
        }

        if (! ctype_xdigit($parsed['digest'] ?? '')) {
            throw new InvalidArgumentException("invalid DNSSEC record '{$str}': digest must be hexadecimal (format: keyTag=>12345, alg=>13, digestType=>2, digest=>'ABC...')");
        }

        $secdns = new eppSecdns;
        $secdns->setKeytag($parsed['keyTag']);
        $secdns->setDigestType($parsed['digestType']);
        $secdns->setDigest($parsed['digest']);
        $secdns->setAlgorithm($parsed['alg']);

        return $secdns;
    }

    /**
     * Parse a nameserver string into eppHost object(s) added to a domain.
     *
     * Format: "ns.example.com" or "ns.example.com/1.2.3.4" or "ns.example.com/1.2.3.4/2001:db8::1"
     *
     * @return eppHost[]
     */
    protected function parseNameserver(string $str): eppHost
    {
        $parts = array_map('trim', explode('/', $str));
        $name = array_shift($parts);

        try {
            $hostname = $this->toAscii($name);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException("invalid nameserver '{$str}': '{$name}' is not a host name");
        }

        $addresses = array_values(array_filter($parts, fn ($part) => $part !== ''));
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException("invalid nameserver '{$str}': '{$address}' is not a valid IPv4/IPv6 address");
            }
        }

        return new eppHost($hostname, $addresses ?: null);
    }

    /**
     * Convert a domain or host name to its ASCII (punycode) form, e.g. müller.at → xn--mller-kva.at.
     *
     * @throws InvalidArgumentException when it is not a valid host name
     */
    protected function toAscii(string $name): string
    {
        $ascii = idn_to_ascii(trim($name), IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);

        if ($ascii === false || ! preg_match('/^(?=.{1,253}\.?$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}\.?$/i', $ascii)) {
            throw new InvalidArgumentException("'{$name}' is not a valid domain name");
        }

        return $ascii;
    }

    /**
     * Validator for domain names (Unicode names are accepted and converted to punycode).
     */
    protected function domainError(string $value): ?string
    {
        try {
            $this->toAscii($value);

            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Resolve the --domain option, converted to its ASCII (punycode) form.
     */
    protected function resolveDomain(string $label = 'Domain name:'): ?string
    {
        $domain = $this->resolveText('domain', $label, required: true, validate: fn (string $value) => $this->domainError($value));

        return $domain !== null && $this->domainError($domain) === null ? $this->toAscii($domain) : $domain;
    }

    /**
     * Validator for nameserver entries (ns.example.com or ns.example.com/ip/ip).
     */
    protected function nameserverError(string $value): ?string
    {
        try {
            $this->parseNameserver($value);

            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Validator for DNSSEC DS records.
     */
    protected function secdnsError(string $value): ?string
    {
        try {
            $this->parseSecdns($value);

            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Validator for ISO 8601 date-times as required by xs:dateTime (e.g. 2024-01-15T10:30:00Z).
     */
    protected function dateTimeError(string $value): ?string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "'{$value}' is not an ISO 8601 date-time (e.g. 2024-01-15T10:30:00Z)";
        }

        return null;
    }

    /**
     * Record an input error reported by validateInput().
     */
    protected function addInputError(string $message): void
    {
        $this->inputErrors[] = $message;
    }

    /**
     * Format a date string to ISO 8601 if parseable.
     */
    protected function formatDate(?string $date): ?string
    {
        if (! $date) {
            return null;
        }

        if ($time = strtotime($date)) {
            return date('c', $time);
        }

        return $date;
    }

    protected function isInteractive(): bool
    {
        return $this->input->isInteractive();
    }

    /**
     * Resolve a single text value.
     *
     * Interactive: prompt, pre-filled with the command-line value, else $default.
     * Non-interactive: the command-line value only.
     */
    protected function resolveText(string $option, string $label, bool $required = false, ?string $default = null, string $hint = '', ?\Closure $validate = null): ?string
    {
        $value = $this->option($option);

        if ($this->isInteractive()) {
            $value = text($label, default: (string) ($value ?? $default ?? ''), required: $required, validate: $validate, hint: $hint);
        } elseif ($required && ($value === null || $value === '')) {
            $this->missingOptions[] = $option;
        } elseif ($value !== null && $validate && ($error = $validate($value))) {
            $this->inputErrors[] = "--{$option}: {$error}";
        }

        return $this->resolvedOptions[$option] = $value;
    }

    /**
     * Resolve a secret value (hidden input).
     *
     * Interactive: if a value was given on the command line, pressing Enter keeps it.
     */
    protected function resolveSecret(string $option, string $label, bool $required = false, string $hint = '', ?\Closure $validate = null): ?string
    {
        $value = $this->option($option);

        if ($this->isInteractive()) {
            $given = $value;
            $input = password(
                $label,
                required: $required && $given === null,
                validate: $validate ? fn (string $v) => ($v === '' && $given !== null) ? null : $validate($v) : null,
                hint: $given !== null ? 'Press Enter to use the value given on the command line' : $hint,
            );
            $value = $input === '' ? $given : $input;
        } elseif ($required && ($value === null || $value === '')) {
            $this->missingOptions[] = $option;
        } elseif ($value !== null && $validate && ($error = $validate($value))) {
            $this->inputErrors[] = "--{$option}: {$error}";
        }

        return $this->resolvedOptions[$option] = $value;
    }

    /**
     * Resolve a value from a fixed set of choices.
     *
     * @param  array<string, string>  $choices  value => label
     */
    protected function resolveChoice(string $option, string $label, array $choices, bool $required = true, ?string $default = null): ?string
    {
        $value = $this->option($option);

        if ($this->isInteractive()) {
            $preselected = $value ?? $default;
            $value = select($label, $choices, default: array_key_exists((string) $preselected, $choices) ? $preselected : null);
        } elseif ($value === null || $value === '') {
            if ($required) {
                $this->missingOptions[] = $option;
            }
        } elseif (! array_key_exists($value, $choices)) {
            $this->inputErrors[] = "--{$option} must be one of: ".implode(', ', array_keys($choices));
        }

        return $this->resolvedOptions[$option] = $value;
    }

    /**
     * Resolve a multi-value option.
     *
     * Interactive: one prompt per item, pre-filled with the command-line values (else $default);
     * clearing an item removes it, then further items can be added until an empty input
     * ($min is enforced here). Non-interactive: the command-line values only.
     *
     * @param  list<string>  $default
     * @return list<string>
     */
    protected function resolveList(string $option, string $label, bool $required = false, int $min = 0, array $default = [], string $hint = '', ?int $max = null, ?\Closure $validate = null): array
    {
        $values = array_values(array_filter((array) $this->option($option), fn ($v) => $v !== null && $v !== ''));

        if ($this->isInteractive()) {
            $values = $this->promptList($label, $values ?: $default, max($min, $required ? 1 : 0), $hint, $max, $validate);
        } else {
            if ($required && count($values) === 0) {
                $this->missingOptions[] = $option;
            }
            if ($max !== null && count($values) > $max) {
                $this->inputErrors[] = "--{$option}: at most {$max} values allowed";
            }
            foreach ($validate ? $values : [] as $value) {
                if ($error = $validate($value)) {
                    $this->inputErrors[] = "--{$option}: {$error}";
                }
            }
        }

        return $this->resolvedOptions[$option] = $values;
    }

    /**
     * Interactively edit a list: one prompt per existing item (clear to remove),
     * then add items until an empty input.
     *
     * @param  list<string>  $items
     * @return list<string>
     */
    protected function promptList(string $label, array $items, int $min = 0, string $hint = '', ?int $max = null, ?\Closure $validate = null): array
    {
        $check = $validate ? fn (string $value) => trim($value) === '' ? null : $validate(trim($value)) : null;

        $result = [];
        foreach (array_values($items) as $index => $existing) {
            $item = trim(text("{$label} #".($index + 1).':', default: (string) $existing, hint: 'Clear to remove', validate: $check));
            if ($item !== '') {
                $result[] = $item;
            }
        }

        while ($max === null || count($result) < $max) {
            $mustAdd = count($result) < $min;
            $item = trim(text(
                ($result ? "Add another {$label}" : $label).($mustAdd ? ':' : ' (leave empty to finish):'),
                required: $mustAdd,
                validate: $check,
                hint: $hint,
            ));
            if ($item === '') {
                break;
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Resolve a yes/no flag (VALUE_NONE option).
     */
    protected function resolveFlag(string $option, string $label, bool $default = false): bool
    {
        $value = (bool) $this->option($option);

        if ($this->isInteractive()) {
            $value = confirm($label, default: $value || $default);
        }

        return $this->resolvedOptions[$option] = $value;
    }

    /**
     * Override the value recorded for an option (e.g. a computed diff in update commands).
     */
    protected function setResolvedOption(string $name, mixed $value): void
    {
        $this->resolvedOptions[$name] = $value;
    }

    /**
     * Report missing or invalid options gathered in non-interactive mode.
     */
    protected function validateInput(): bool
    {
        if ($this->missingOptions) {
            $this->error('Missing required option(s): '.implode(', ', array_map(fn ($o) => "--{$o}", array_unique($this->missingOptions))));
        }
        foreach ($this->inputErrors as $error) {
            $this->error($error);
        }

        return ! $this->missingOptions && ! $this->inputErrors;
    }

    /**
     * Resolve the NIS2 verification report.
     *
     * Interactive: offers to attach a report, pre-filled from the command line.
     *
     * @throws InvalidArgumentException
     */
    protected function resolveVerificationReport(): ?atEppVerificationReport
    {
        if (! $this->isInteractive()) {
            return $this->buildVerificationReport();
        }

        $this->setResolvedOption('verification-report-status', null);
        $fields = ['result', 'date', 'method', 'reference', 'agent'];

        if (! confirm('Attach a NIS2 verification report?', default: $this->hasVerificationReportOptions())) {
            foreach ($fields as $field) {
                $this->setResolvedOption("verification-report-{$field}", null);
            }

            return null;
        }

        $result = select(
            'Verification result:',
            ['success' => 'Success', 'failure' => 'Failure'],
            default: $this->option('verification-report-result') ?? $this->option('verification-report-status') ?? 'success',
        );
        $this->setResolvedOption('verification-report-result', $result);
        $date = $this->resolveText('verification-report-date', 'Verification date (ISO 8601):', required: true, default: gmdate('Y-m-d\TH:i:s\Z'), validate: fn (string $value) => $this->dateTimeError($value));
        $method = $this->resolveText('verification-report-method', 'Verification method:', required: true, hint: 'e.g. id-document, video-ident');
        $reference = $this->resolveText('verification-report-reference', 'Verification reference:', required: true, hint: 'Your internal reference for this verification');
        $agent = $this->resolveText('verification-report-agent', 'Verification agent:', required: true, hint: 'Who performed the verification');

        return new atEppVerificationReport($result, $date, $method, $reference, $agent);
    }

    /**
     * Print the non-interactive equivalent of an interactive run.
     */
    protected function printCliEquivalent(): void
    {
        if (! $this->isInteractive()) {
            return;
        }

        $this->newLine();
        $this->line('CLI: '.$this->buildCommandLine());
    }

    /**
     * Append the non-interactive equivalent of this run to the history file.
     */
    protected function recordHistory(int $exitCode): void
    {
        $history = CommandHistory::inWorkingDirectory();

        if (! $history->append($this->buildCommandLine(), $exitCode)) {
            $this->io->getErrorStyle()->warning('Could not write command history to '.$history->path());
        }
    }

    /**
     * Build the replayable non-interactive command line (secrets masked).
     */
    protected function buildCommandLine(): string
    {
        $parts = [$this->binary(), $this->getName(), '-n'];

        foreach ($this->getDefinition()->getOptions() as $option) {
            $name = $option->getName();
            if (in_array($name, self::GLOBAL_OPTIONS, true)) {
                continue;
            }

            if (array_key_exists($name, $this->resolvedOptions)) {
                $value = $this->resolvedOptions[$name];
            } else {
                $value = $this->input->getOption($name);
                if ($value === $option->getDefault()) {
                    continue;
                }
            }

            if (in_array($name, static::SECRET_OPTIONS, true) && $value !== null && $value !== '') {
                $value = '***';
            }

            if ($value === '' && in_array($name, static::CLEARABLE_OPTIONS, true)) {
                $parts[] = '--'.$name."=''";

                continue;
            }

            $this->appendOptionParts($parts, $name, $value);
        }

        return implode(' ', $parts);
    }

    private function binary(): string
    {
        $script = $_SERVER['argv'][0] ?? 'epp';

        return is_file($script) && ! is_executable($script) ? 'php '.$script : $script;
    }

    /**
     * @param  list<string>  $parts
     */
    private function appendOptionParts(array &$parts, string $name, mixed $value): void
    {
        if ($value === null || $value === '' || $value === false || $value === []) {
            return;
        }

        if ($value === true) {
            $parts[] = '--'.$name;

            return;
        }

        foreach ((array) $value as $item) {
            if ($item !== null && $item !== '') {
                $parts[] = '--'.$name.'='.$this->escapeOptionValue((string) $item);
            }
        }
    }

    private function escapeOptionValue(string $value): string
    {
        if (preg_match('/[^A-Za-z0-9_.,:@\/+=-]/', $value)) {
            return "'".str_replace("'", "'\\''", $value)."'";
        }

        return $value;
    }
}
