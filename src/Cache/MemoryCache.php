<?php

namespace Timmsy\PiltoverClient\Cache;

final class MemoryCache implements ResponseCache
{
    private array $entries = [];

    public function __construct(private int $capacity = 100)
    {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('Cache capacity must be positive.');
        }
    }

    public function get(string $namespace, string $key, float $now): ?string
    {
        $id = $namespace . ':' . $key;
        $entry = $this->entries[$id] ?? null;
        unset($this->entries[$id]);
        if (!$entry || $entry[1] <= $now) {
            return null;
        }
        $this->entries[$id] = $entry;
        return $entry[0];
    }

    public function put(string $namespace, string $key, string $body, float $expiresAt): void
    {
        $id = $namespace . ':' . $key;
        unset($this->entries[$id]);
        $this->entries[$id] = [$body, $expiresAt];
        if (count($this->entries) > $this->capacity) {
            array_shift($this->entries);
        }
    }

    public function clear(string $namespace): void
    {
        foreach (array_keys($this->entries) as $id) {
            if (str_starts_with($id, $namespace . ':')) {
                unset($this->entries[$id]);
            }
        }
    }
}
