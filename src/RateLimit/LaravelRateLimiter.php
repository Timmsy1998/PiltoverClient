<?php

namespace Timmsy\PiltoverClient\RateLimit;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Psr\Http\Message\ResponseInterface;

/** Use one lock-capable shared store (e.g. Redis) across all workers. */
final class LaravelRateLimiter implements RateLimiter
{
    public function __construct(private Store&LockProvider $store)
    {
    }

    public function reserve(string $scope, string $method, float $now): float
    {
        return $this->transaction($scope, $now, fn (InMemoryRateLimiter $limiter) => $limiter->reserve($scope, $method, $now));
    }

    public function observe(string $scope, string $method, ResponseInterface $response, float $now): void
    {
        $this->transaction($scope, $now, function (InMemoryRateLimiter $limiter) use ($scope, $method, $response, $now) {
            $limiter->observe($scope, $method, $response, $now);
        });
    }

    private function transaction(string $scope, float $now, callable $operation): mixed
    {
        $key = 'piltover:limits:' . hash('sha256', $scope);
        try {
            return $this->store->lock($key . ':lock', 10)->block(3, function () use ($key, $now, $operation) {
                $limiter = new InMemoryRateLimiter($this->store->get($key) ?? []);
                $result = $operation($limiter);
                $state = $limiter->state();
                $expires = max([$now, ...array_values($state['cooldowns'])]);
                foreach ($state['windows'] as $windows) {
                    foreach ($windows as $window) {
                        $expires = max($expires, $window['reset']);
                    }
                }
                if ($expires > $now && !$this->store->put($key, $state, (int) ceil($expires - $now))) {
                    throw new \RuntimeException('Write failed.');
                }
                return $result;
            });
        } catch (\Throwable) {
            throw new \RuntimeException('Unable to coordinate shared rate limits.');
        }
    }
}
