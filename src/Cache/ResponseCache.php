<?php

namespace Timmsy\PiltoverClient\Cache;

/** Keys and namespaces are opaque hashes. Values are private raw response bodies. */
interface ResponseCache
{
    public function get(string $namespace, string $key, float $now): ?string;
    public function put(string $namespace, string $key, string $body, float $expiresAt): void;
    public function clear(string $namespace): void;
}
