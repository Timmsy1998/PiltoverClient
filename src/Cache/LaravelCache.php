<?php

namespace Timmsy\PiltoverClient\Cache;

use Illuminate\Contracts\Cache\Store;

final class LaravelCache implements ResponseCache
{
    public function __construct(private Store $store)
    {
    }

    private function key(string $namespace, string $key): string
    {
        $generation = $this->store->get('piltover:generation:' . $namespace);
        if ($generation === null) {
            $this->clear($namespace);
            $generation = $this->store->get('piltover:generation:' . $namespace)
                ?? throw new \RuntimeException('Missing cache generation.');
        }
        return 'piltover:response:' . hash('sha256', $namespace . ':' . $generation . ':' . $key);
    }

    public function get(string $namespace, string $key, float $now): ?string
    {
        $entry = $this->store->get($this->key($namespace, $key));
        return $entry && $entry[0] > $now ? $entry[1] : null;
    }

    public function put(string $namespace, string $key, string $body, float $expiresAt): void
    {
        $ttl = max(1, (int) ceil($expiresAt - microtime(true)));
        if (!$this->store->put($this->key($namespace, $key), [$expiresAt, $body], $ttl)) {
            throw new \RuntimeException('Cache write failed.');
        }
    }

    public function clear(string $namespace): void
    {
        // Old responses expire on their original TTL. Never flush the application store.
        if (!$this->store->forever('piltover:generation:' . $namespace, bin2hex(random_bytes(16)))) {
            throw new \RuntimeException('Cache invalidation failed.');
        }
    }
}
