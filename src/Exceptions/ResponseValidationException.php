<?php

namespace Timmsy\PiltoverClient\Exceptions;

final class ResponseValidationException extends \UnexpectedValueException
{
    public function __construct(public readonly string $endpoint, public readonly string $path, public readonly string $expected)
    {
        parent::__construct("Invalid response for {$endpoint} at {$path}, expected {$expected}.");
    }
}
