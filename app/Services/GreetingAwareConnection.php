<?php

namespace App\Services;

use Metaregistrar\EPP\atEppConnection;

/**
 * nic.at EPP connection that remembers whether the server sent an EPP greeting on connect,
 * so connection probing can tell a working mode from a socket that merely opened.
 */
class GreetingAwareConnection extends atEppConnection
{
    private ?bool $greeted = null;

    /**
     * @param  bool  $nonBlocking
     * @return string|false
     */
    public function read($nonBlocking = false)
    {
        $content = parent::read($nonBlocking);

        if ($this->greeted === null) {
            $this->greeted = is_string($content) && str_contains($content, '<greeting');
        }

        return $content;
    }

    public function greeted(): bool
    {
        return (bool) $this->greeted;
    }
}
