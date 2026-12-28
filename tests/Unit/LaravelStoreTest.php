<?php

namespace Timmsy\PiltoverClient\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use PHPUnit\Framework\TestCase;
use Timmsy\PiltoverClient\Cache\LaravelCache;
use Timmsy\PiltoverClient\RateLimit\LaravelRateLimiter;

class LaravelStoreTest extends TestCase
{
    public function test_workers_share_reservations_and_cooldowns(): void
    {
        $store = new ArrayStore();
        $first = new LaravelRateLimiter($store);
        $second = new LaravelRateLimiter($store);
        $first->observe('scope', 'method', new Response(200, ['X-App-Rate-Limit' => '2:10']), 100);
        self::assertSame(0.0, $second->reserve('scope', 'method', 100));
        self::assertSame(10.0, $first->reserve('scope', 'other', 100));
        $second->observe('scope', 'method', new Response(429, ['Retry-After' => '30']), 101);
        self::assertSame(28.0, $first->reserve('scope', 'method', 103));
        self::assertSame(0.0, $first->reserve('different', 'method', 103));
    }

    public function test_scoped_clear_preserves_unrelated_entries(): void
    {
        $store = new ArrayStore();
        $first = new LaravelCache($store);
        $second = new LaravelCache($store);
        $now = microtime(true);
        $first->put('a', 'key', 'one', $now + 10);
        $first->put('b', 'key', 'two', $now + 10);
        self::assertSame('one', $second->get('a', 'key', $now));
        $second->clear('a');
        self::assertNull($first->get('a', 'key', $now));
        self::assertSame('two', $first->get('b', 'key', $now));
        self::assertNull($first->get('b', 'key', $now + 11));
    }
}
