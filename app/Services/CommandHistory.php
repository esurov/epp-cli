<?php

namespace App\Services;

/**
 * Appends executed commands, as replayable non-interactive command lines,
 * to the history file in the current working directory.
 */
class CommandHistory
{
    public const FILENAME = '.epp-cli.history';

    public function __construct(private string $path) {}

    public static function inWorkingDirectory(): self
    {
        return new self(getcwd().DIRECTORY_SEPARATOR.self::FILENAME);
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Append one entry. Returns false if the file could not be written.
     */
    public function append(string $commandLine, int $exitCode): bool
    {
        $entry = sprintf("# %s (exit %d)\n%s\n", date('Y-m-d H:i:s P'), $exitCode, $commandLine);

        return @file_put_contents($this->path, $entry, FILE_APPEND | LOCK_EX) !== false;
    }
}
