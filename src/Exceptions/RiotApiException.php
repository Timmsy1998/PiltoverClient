<?php

namespace Timmsy\PiltoverClient\Exceptions;

class RiotApiException extends \RuntimeException
{
    public function __construct(public readonly int $statusCode, public readonly string $endpoint)
    {
        // Do not retain the request, response body, URL identifiers, credentials, or a Guzzle exception.
        parent::__construct("Riot API request failed (HTTP {$statusCode}) for {$endpoint}.", $statusCode);
    }

    public function kind(): string
    {
        return match (true) {
            in_array($this->statusCode, [401, 403], true) => 'authentication',
            $this->statusCode === 404 => 'not-found',
            $this->statusCode === 429 => 'rate-limit',
            $this->statusCode >= 500 && $this->statusCode < 600 => 'upstream',
            $this->statusCode >= 400 && $this->statusCode < 500 => 'request',
            default => 'unknown',
        };
    }

    public function isRetryable(): bool
    {
        return in_array($this->statusCode, [429, 500, 502, 503, 504], true);
    }
}
