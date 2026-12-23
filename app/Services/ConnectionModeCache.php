<?php

namespace App\Services;

/**
 * Remembers which connection mode worked for each local EPP server (host:port), so later
 * runs connect on the first attempt instead of probing. Stored as JSON in the user's cache
 * directory ($XDG_CACHE_HOME/epp-cli, else ~/.cache/epp-cli). Failures to read or write the
 * file are ignored: the cache only saves connection attempts.
 */
class ConnectionModeCache
{
    public const FILENAME = 'connection-modes.json';

    public function __construct(private ?string $path) {}

    public static function inUserCacheDirectory(): self
    {
        $base = getenv('XDG_CACHE_HOME') ?: ((getenv('HOME') ?: getenv('USERPROFILE')) ? (getenv('HOME') ?: getenv('USERPROFILE')).DIRECTORY_SEPARATOR.'.cache' : null);

        return new self($base ? $base.DIRECTORY_SEPARATOR.'epp-cli'.DIRECTORY_SEPARATOR.self::FILENAME : null);
    }

    public function path(): ?string
    {
        return $this->path;
    }

    public function get(string $host, int $port): ?string
    {
        $mode = $this->read()[$this->key($host, $port)] ?? null;

        return is_string($mode) ? $mode : null;
    }

    public function put(string $host, int $port, string $mode): void
    {
        if ($this->path === null) {
            return;
        }

        $modes = $this->read();
        if (($modes[$this->key($host, $port)] ?? null) === $mode) {
            return;
        }

        $modes[$this->key($host, $port)] = $mode;
        ksort($modes);

        $directory = dirname($this->path);
        if (! is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }

        @file_put_contents($this->path, json_encode($modes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        if ($this->path === null || ! is_file($this->path)) {
            return [];
        }

        $modes = json_decode((string) @file_get_contents($this->path), true);

        return is_array($modes) ? $modes : [];
    }

    private function key(string $host, int $port): string
    {
        return strtolower($host).':'.$port;
    }
}
