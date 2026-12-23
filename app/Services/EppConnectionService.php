<?php

namespace App\Services;

use App\Config;
use Metaregistrar\EPP\atEppConnection;
use Metaregistrar\EPP\eppException;

class EppConnectionService
{
    public const MODE_TLS = 'TLS';

    public const MODE_TLS_UNVERIFIED = 'TLS without certificate verification';

    public const MODE_PLAIN = 'unencrypted TCP';

    /** @var list<string> Probe order, most secure first. Fallbacks are used for local servers only. */
    private const MODES = [self::MODE_TLS, self::MODE_TLS_UNVERIFIED, self::MODE_PLAIN];

    private ?atEppConnection $connection = null;

    private ?string $mode = null;

    public function __construct(
        private string $hostname,
        private int $port,
        private string $username,
        private string $password,
        private int $timeout = 10,
        private string $logDir = '',
        private ?ConnectionModeCache $modeCache = null,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            hostname: Config::get('epp.host'),
            port: Config::get('epp.port'),
            username: Config::get('epp.username'),
            password: Config::get('epp.password'),
            timeout: Config::get('epp.timeout'),
            logDir: Config::get('epp.log_dir') ?? '',
            modeCache: ConnectionModeCache::inUserCacheDirectory(),
        );
    }

    /**
     * Connect and log in. For local servers (localhost, private networks) TLS, TLS without
     * certificate verification and plain TCP are probed in that order and the first mode that
     * yields an EPP greeting is used. Remote servers require verified TLS, so that a network
     * attacker cannot force a downgrade and capture the credentials.
     *
     * The mode that worked for a local server is remembered and tried first next time, so a
     * local registry with a self-signed certificate is not hit by a failed TLS attempt (which
     * it logs as a write error) on every run.
     */
    public function connect(?string $newPassword = null, ?string $logDir = null): atEppConnection
    {
        $effectiveLogDir = $logDir ?: $this->logDir;
        $failures = [];

        $local = $this->isLocalServer();
        $modes = $local ? $this->localProbeOrder() : [self::MODE_TLS];

        foreach ($modes as $mode) {
            try {
                $this->connection = $this->open($mode, $effectiveLogDir);
                $this->mode = $mode;
                if ($local) {
                    $this->modeCache?->put($this->hostname, $this->port, $mode);
                }
                break;
            } catch (eppException $e) {
                $failures[] = "{$mode}: {$e->getMessage()}";

                if (! $this->isProtocolFailure($e->getMessage())) {
                    break;
                }
            }
        }

        if (! $this->connection) {
            $hint = count($modes) === 1 ? ' Remote servers require a verified TLS connection.' : '';

            throw new eppException("Connection to {$this->hostname}:{$this->port} failed (".implode('; ', $failures).').'.$hint);
        }

        $this->connection->setUsername($this->username);
        $this->connection->setPassword($this->password);

        if ($newPassword !== null) {
            $this->connection->setNewPassword($newPassword);
        }

        $this->connection->login();

        return $this->connection;
    }

    /**
     * Probe order for a local server: the remembered mode first, then the others, most secure first.
     *
     * @return list<string>
     */
    private function localProbeOrder(): array
    {
        $remembered = $this->modeCache?->get($this->hostname, $this->port);

        if (! in_array($remembered, self::MODES, true)) {
            return self::MODES;
        }

        return array_values(array_unique([$remembered, ...self::MODES]));
    }

    /**
     * The connection mode that succeeded (one of the MODE_* constants), or null before connecting.
     */
    public function mode(): ?string
    {
        return $this->mode;
    }

    public function isSecure(): bool
    {
        return $this->mode === self::MODE_TLS;
    }

    /**
     * Whether the server is on this machine or a private network: localhost, or a host name
     * whose addresses are all loopback, private or link-local.
     */
    private function isLocalServer(): bool
    {
        $host = strtolower(trim($this->hostname, '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

        foreach ($addresses as $address) {
            if (! $this->isLocalAddress($address)) {
                return false;
            }
        }

        return $addresses !== [];
    }

    private function isLocalAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false) {
            return true;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return str_starts_with($address, '127.') || str_starts_with($address, '169.254.');
        }

        $lower = strtolower($address);

        return $lower === '::1' || str_starts_with($lower, 'fe80:');
    }

    private function open(string $mode, string $logDir): atEppConnection
    {
        $connection = new GreetingAwareConnection((bool) $logDir);
        $connection->setHostname(($mode === self::MODE_PLAIN ? 'tcp://' : 'ssl://').$this->hostname);
        $connection->setPort($this->port);
        $connection->setTimeout($this->timeout);

        if ($mode === self::MODE_TLS_UNVERIFIED) {
            $connection->setVerifyPeer(false);
            $connection->setVerifyPeerName(false);
        }

        if ($logDir) {
            $connection->setLogFile(rtrim($logDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.date('Y-m-d').'.log');
        }

        $warnings = [];
        set_error_handler(function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = preg_replace('/^stream_socket_client\(\): /', '', $errstr);

            return true;
        });

        try {
            $connected = $connection->connect();
        } catch (eppException $e) {
            $connection->disconnect();
            $warnings[] = $e->getMessage();
            $connected = false;
        } finally {
            restore_error_handler();
        }

        if (! $connected || ! $connection->greeted()) {
            if ($connected) {
                $connection->disconnect();
            }

            throw new eppException($warnings ? implode(' ', array_unique($warnings)) : 'no EPP greeting received');
        }

        return $connection;
    }

    /**
     * Whether a failure is specific to the attempted mode (TLS handshake, certificate, missing
     * greeting), so another mode may work. Network failures (DNS, refused, unreachable) end probing.
     */
    private function isProtocolFailure(string $message): bool
    {
        return ! preg_match('/refused|getaddrinfo|unreachable|no route to host|timed out/i', $message);
    }

    public function disconnect(): void
    {
        if (! $this->connection) {
            return;
        }

        try {
            $this->connection->logout();
            $this->connection->disconnect();
        } catch (eppException) {
            // Silently handle disconnect errors
        }
    }

    public function getConnection(): atEppConnection
    {
        return $this->connection;
    }
}
