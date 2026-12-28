<?php

namespace Timmsy\PiltoverClient\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Timmsy\PiltoverClient\Cache\MemoryCache;
use Timmsy\PiltoverClient\Exceptions\ResponseValidationException;
use Timmsy\PiltoverClient\Exceptions\RiotApiException;
use Timmsy\PiltoverClient\Http\RiotClient;

class TransportOptionsTest extends TestCase
{
    public function test_cache_is_scoped_bounded_and_bypassable(): void
    {
        $now = 0;
        $cache = new MemoryCache(2);
        $handler = HandlerStack::create(new MockHandler(array_map(fn ($v) => new Response(200, [], "[$v]"), range(1, 6))));
        $clock = function () use (&$now) { return $now; };
        $a = new RiotClient('a', handler: $handler, clock: $clock, cache: $cache);
        $b = new RiotClient('b', handler: $handler, clock: $clock, cache: $cache);
        self::assertSame([1], $a->platformStatus());
        self::assertSame([2], $a->withoutCache()->platformStatus());
        self::assertSame([3], $b->platformStatus());
        self::assertSame([1], $a->platformStatus());
        self::assertSame([4], $a->championRotations());
        self::assertSame([1], $a->platformStatus());
        $b->clearCache();
        self::assertSame([1], $a->platformStatus());
        $now = 60;
        self::assertSame([5], $a->platformStatus());
        $a->clearCache();
        self::assertSame([6], $a->platformStatus());
    }

    public function test_validation_precedes_caching_and_observers_are_isolated(): void
    {
        $events = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"puuid":123,"private":"secret"}'),
            new Response(200, [], '{"puuid":"player","extra":true}'),
        ]));
        $client = new RiotClient('secret', handler: $handler, cache: new MemoryCache(), validateResponses: true,
            onEvent: function ($event) use (&$events) {
                $events[] = $event;
                throw new \RuntimeException();
            });
        try {
            $client->accountByPuuid('player');
            self::fail('Expected validation failure.');
        } catch (ResponseValidationException $e) {
            self::assertSame('$.puuid', $e->path);
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
        self::assertTrue($client->accountByPuuid('player')['extra']);
        self::assertTrue($client->esportsAccountByPuuid('player')['extra']);
        self::assertSame('cache-hit', end($events)['type']);
        self::assertStringNotContainsString('secret', json_encode($events));
        self::assertStringNotContainsString('player', json_encode($events));
    }

    public function test_local_rate_windows_apply_before_headers_and_hide_credentials(): void
    {
        $now = 100;
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]));
        $client = new RiotClient('secret', handler: $handler, clock: function () use (&$now) { return $now; },
            sleep: function ($seconds) use (&$now) { $now += $seconds; }, rateLimits: [3 => 1]);
        $client->platformStatus();
        $client->platformStatus();
        self::assertSame(103.0, $now);
        self::assertSame([['host' => 'euw1.api.riotgames.com', 'seconds' => 3, 'limit' => 1,
            'count' => 1, 'reset' => 106.0]], $client->getRateLimitState());
    }

    public function test_error_categories_and_retry_statuses(): void
    {
        foreach ([401 => 'authentication', 403 => 'authentication', 404 => 'not-found', 429 => 'rate-limit',
            400 => 'request', 501 => 'upstream', 503 => 'upstream', 302 => 'unknown'] as $code => $kind) {
            $error = new RiotApiException($code, 'test');
            self::assertSame($kind, $error->kind());
            self::assertSame(in_array($code, [429, 503]), $error->isRetryable());
        }
    }
}
