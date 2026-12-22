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

    /** @var list<string> Probe order, most secure first. */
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
        );
    }

    /**
     * Connect and log in, probing TLS, TLS without certificate verification and plain TCP
     * in that order. The first mode that yields an EPP greeting is used.
     */
    public function connect(?string $newPassword = null, ?string $logDir = null): atEppConnection
    {
        $effectiveLogDir = $logDir ?: $this->logDir;
        $failures = [];

        foreach (self::MODES as $mode) {
            try {
                $this->connection = $this->open($mode, $effectiveLogDir);
                $this->mode = $mode;
                break;
            } catch (eppException $e) {
                $failures[] = "{$mode}: {$e->getMessage()}";

                if (! $this->isProtocolFailure($e->getMessage())) {
                    break;
                }
            }
        }

        if (! $this->connection) {
            throw new eppException("Connection to {$this->hostname}:{$this->port} failed (".implode('; ', $failures).')');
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
