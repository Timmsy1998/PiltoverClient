<?php

namespace Timmsy\PiltoverClient\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Timmsy\PiltoverClient\Exceptions\RateLimitException;
use Timmsy\PiltoverClient\Exceptions\RiotApiException;
use Timmsy\PiltoverClient\Exceptions\TransportException;
use Timmsy\PiltoverClient\RateLimit\InMemoryRateLimiter;
use Timmsy\PiltoverClient\RateLimit\RateLimiter;
use Timmsy\PiltoverClient\Cache\ResponseCache;
use Timmsy\PiltoverClient\Support\ResponseValidator;

/** @internal Shared retry, rate-limit and JSON handling for fixed-origin clients. */
final class JsonTransport
{
    private Client $http;
    private RateLimiter $rateLimiter;
    private \Closure $clock;
    private \Closure $sleep;

    private ?\Closure $onEvent;
    private array $windows = [];

    public function __construct(
        private string $namespace,
        float $timeout,
        private int $maxRetries,
        private float $maxWaitSeconds,
        ?RateLimiter $rateLimiter,
        ?callable $handler,
        ?callable $clock,
        ?callable $sleep,
        private ?ResponseCache $cache,
        private int $cacheTtl,
        private bool $validateResponses,
        ?callable $onEvent,
        private array $rateLimits = [],
    ) {
        foreach ($rateLimits as $seconds => $limit) {
            if (!is_int($seconds) || $seconds < 1 || !is_int($limit) || $limit < 1) {
                throw new \InvalidArgumentException('Rate windows require positive integer seconds and counts.');
            }
        }
        if ($cacheTtl < 1) {
            throw new \InvalidArgumentException('Cache TTL must be positive.');
        }
        $this->onEvent = $onEvent === null ? null : \Closure::fromCallable($onEvent);
        if (!is_finite($timeout) || $timeout <= 0 || !is_finite($maxWaitSeconds) || $maxWaitSeconds < 0 || $maxRetries < 0 || $maxRetries > 10) {
            throw new \InvalidArgumentException('Invalid timeout, wait budget, or retry count.');
        }
        $this->rateLimiter = $rateLimiter ?? new InMemoryRateLimiter();
        $this->clock = \Closure::fromCallable($clock ?? static fn () => microtime(true));
        $this->sleep = \Closure::fromCallable($sleep ?? static fn (float $seconds) => usleep((int) ceil($seconds * 1_000_000)));
        $options = ['timeout' => $timeout, 'connect_timeout' => min(5.0, $timeout),
            'http_errors' => false, 'allow_redirects' => false, 'verify' => true];
        if ($handler !== null) {
            $options['handler'] = $handler;
        }
        $this->http = new Client($options);
    }

    public function now(): int
    {
        return (int) ($this->clock)();
    }

    public function clearCache(): void
    {
        try {
            $this->cache?->clear($this->namespace);
        } catch (\Throwable) {
            throw new \RuntimeException('Unable to clear response cache.');
        }
    }

    private function emit(string $type, string $endpoint, array $details = []): void
    {
        if ($this->onEvent) {
            try {
                ($this->onEvent)(compact('type', 'endpoint') + $details);
            } catch (\Throwable) {
                // Diagnostics must never interrupt requests.
            }
        }
    }

    public function request(string $endpoint, string $operation, string $method, string $scope,
        #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $options, bool $useCache = true): mixed
    {
        $key = null;
        $raw = null;
        if ($useCache && $method === 'GET' && $this->cache) {
            $query = $options['query'] ?? [];
            ksort($query);
            $key = hash('sha256', serialize([$scope, $operation, $url, $query]));
            try {
                $raw = $this->cache->get($this->namespace, $key, ($this->clock)());
            } catch (\Throwable) {
                throw new \RuntimeException('Unable to read response cache.');
            }
            $this->emit($raw === null ? 'cache-miss' : 'cache-hit', $endpoint);
        }
        $hit = $raw !== null;
        $raw ??= $this->send($endpoint, $operation, $method, $scope, $url, $options);
        $json = trim($raw) === '' ? 'null' : $raw;
        try {
            if ($this->validateResponses) {
                ResponseValidator::validate($endpoint, json_decode($json, false, 512, JSON_THROW_ON_ERROR));
            }
            $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \UnexpectedValueException('Invalid JSON for ' . $endpoint . '.');
        }
        if (!$hit && $key !== null) {
            try {
                $this->cache->put($this->namespace, $key, $raw, ($this->clock)() + $this->cacheTtl);
            } catch (\Throwable) {
                throw new \RuntimeException('Unable to write response cache.');
            }
        }
        return $result;
    }

    public function getRateLimitState(): array
    {
        $now = ($this->clock)();
        $snapshot = [];
        foreach ($this->windows as $scope => $buckets) {
            $host = parse_url(substr($scope, strpos($scope, ':') + 1), PHP_URL_HOST);
            foreach ($buckets as $seconds => $bucket) {
                $snapshot[] = ['host' => $host, 'seconds' => $seconds, 'limit' => $this->rateLimits[$seconds],
                    'count' => $now >= $bucket['reset'] ? 0 : $bucket['count'], 'reset' => $bucket['reset']];
            }
        }
        return $snapshot;
    }

    private function reserve(string $scope, string $operation): float
    {
        $now = ($this->clock)();
        $delay = 0.0;
        foreach ($this->rateLimits as $seconds => $limit) {
            $bucket = $this->windows[$scope][$seconds] ?? null;
            if ($bucket && $bucket['count'] >= $limit) {
                $delay = max($delay, $bucket['reset'] - $now);
            }
        }
        if ($delay > 0) {
            return $delay;
        }
        $delay = $this->rateLimiter->reserve($scope, $operation, $now);
        if ($delay <= 0) {
            foreach ($this->rateLimits as $seconds => $limit) {
                if (($this->windows[$scope][$seconds]['reset'] ?? -INF) <= $now) {
                    $this->windows[$scope][$seconds] = ['count' => 0, 'reset' => $now + $seconds];
                }
                $this->windows[$scope][$seconds]['count']++;
            }
        }
        return $delay;
    }

    private function send(string $endpoint, string $operation, string $method, string $scope,
        #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $options): string
    {
        $waited = 0.0;
        for ($attempt = 0; ; $attempt++) {
            while (($delay = $this->reserve($scope, $operation)) > 0) {
                $this->wait($delay, $waited, $endpoint);
            }
            $this->emit('request', $endpoint, ['attempt' => $attempt]);
            try {
                $response = $this->http->request($method, $url, $options);
            } catch (GuzzleException) {
                // Transport failures may have sent a write. Never retry them or expose the original request.
                throw new TransportException('Riot API transport failed for ' . $endpoint . '.');
            }
            $now = ($this->clock)();
            $this->rateLimiter->observe($scope, $operation, $response, $now);
            $status = $response->getStatusCode();
            $this->emit('response', $endpoint, ['status' => $status]);
            if ($status >= 200 && $status < 300) {
                return $status === 204 ? '' : (string) $response->getBody();
            }
            $error = new RiotApiException($status, $endpoint);
            $safeRetry = $method === 'GET' && $attempt < $this->maxRetries;
            if ($status === 429) {
                $delay = InMemoryRateLimiter::retryAfter($response, $now);
                $type = $response->getHeaderLine('X-Rate-Limit-Type');
                $type = in_array($type, ['application', 'method', 'service'], true) ? $type : 'unknown';
                if (!$safeRetry || $waited + $delay > $this->maxWaitSeconds) {
                    throw new RateLimitException($endpoint, $delay, $type);
                }
                $this->emit('retry', $endpoint, ['status' => $status, 'delay' => $delay]);
                // The limiter retains Retry-After, so the next reservation waits even on a later call.
                continue;
            }
            if ($safeRetry && $error->isRetryable()) {
                $delay = max(2 ** $attempt, $response->hasHeader('Retry-After') ? InMemoryRateLimiter::retryAfter($response, $now) : 0);
                if ($waited + $delay <= $this->maxWaitSeconds) {
                    $this->emit('retry', $endpoint, ['status' => $status, 'delay' => $delay]);
                    $this->wait($delay, $waited, $endpoint);
                    continue;
                }
            }
            throw $error;
        }
    }

    private function wait(float $delay, float &$waited, string $endpoint): void
    {
        if (!is_finite($delay) || $waited + $delay > $this->maxWaitSeconds) {
            throw new RateLimitException($endpoint, $delay);
        }
        $this->emit('wait', $endpoint, ['delay' => $delay]);
        ($this->sleep)($delay);
        $waited += $delay;
    }

}
