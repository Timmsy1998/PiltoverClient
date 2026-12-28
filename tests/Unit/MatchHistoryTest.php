<?php

namespace Timmsy\PiltoverClient\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Timmsy\PiltoverClient\Http\RiotClient;

class MatchHistoryTest extends TestCase
{
    private MockHandler $mock;

    private function client(string ...$responses): RiotClient
    {
        $this->mock = new MockHandler(array_map(fn ($json) => new Response(200, [], $json), $responses));
        return new RiotClient('key', handler: HandlerStack::create($this->mock), clock: fn () => 1234);
    }

    public function test_lazy_paging_and_early_exit(): void
    {
        $client = $this->client('["a","b"]', '["b","c"]', '["c","c"]');
        $ids = $client->iterateMatchIds('player', ['start' => 5, 'queue' => 420], 2);
        self::assertCount(3, $this->mock);
        self::assertSame(['a', 'b', 'c'], iterator_to_array($ids));
        parse_str($this->mock->getLastRequest()->getUri()->getQuery(), $query);
        self::assertSame(['start' => '9', 'count' => '2', 'queue' => '420'], $query);
        $client = $this->client('["a","b"]', '{"detail":1}');
        foreach ($client->iterateMatches('player', maxMatches: 2) as $id => $match) {
            self::assertSame('a', $id);
            self::assertSame(1, $match['detail']);
            break;
        }
        self::assertCount(0, $this->mock);
    }

    public function test_failed_persistence_resumes_from_pending_ids(): void
    {
        $client = $this->client('["a","b"]', '{}', '{}', '{}');
        $checkpoint = null;
        $save = function ($cp) use (&$checkpoint) { $checkpoint = json_decode(json_encode($cp), true); };
        try {
            $client->importMatches('player', function ($match, $id) {
                if ($id === 'b') {
                    throw new \RuntimeException('save failed');
                }
            }, $save);
            self::fail('Expected failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('save failed', $e->getMessage());
        }
        self::assertSame(['b'], $checkpoint['pendingIds']);
        self::assertSame(1234, $checkpoint['query']['endTime']);
        $events = [];
        $result = $client->importMatches('player', fn ($match, $id) => self::assertSame('b', $id),
            $save, $checkpoint, onProgress: function ($event) use (&$events) { $events[] = $event; });
        self::assertTrue($result['done']);
        self::assertSame(2, end($events)['totalSaved']);
        self::assertSame(1, end($events)['saved']);
        self::assertSame('completed', end($events)['phase']);
    }

    public function test_incremental_sync_pins_window_until_acknowledged_and_deduplicates_overlap(): void
    {
        $client = $this->client('["a","b"]', '{}', '{}', '["c","b"]', '{}', '{}');
        $ids = [];
        $save = function ($match, $id) use (&$ids) { $ids[] = $id; };
        $partial = $client->syncMatches('p', $save, maxMatches: 1, endTime: 1000);
        self::assertNull($partial['syncedThrough']);
        $first = $client->syncMatches('p', $save, checkpoint: $partial);
        self::assertSame(1000, $first['syncedThrough']);
        $second = $client->syncMatches('p', $save, checkpoint: $first, endTime: 2000,
            onCheckpoint: function ($cp) {
                if (isset($cp['active'])) {
                    self::assertSame(700, $cp['active']['checkpoint']['query']['startTime']);
                    self::assertSame(1000, $cp['syncedThrough']);
                }
            });
        self::assertSame(['a', 'b', 'c'], $ids);
        self::assertSame(2000, $second['syncedThrough']);
        self::assertArrayNotHasKey('active', $second);
    }

    public function test_rejects_mismatched_checkpoints_before_requests(): void
    {
        $client = $this->client();
        $cp = $client->syncMatches('player', fn () => null, maxMatches: 0);
        foreach ([['puuid' => 'different'], ['region' => 'asia'], ['overlapSeconds' => -1],
            ['active' => ['seenIds' => [], 'checkpoint' => []]]] as $override) {
            try {
                $client->syncMatches('player', fn () => null, checkpoint: $override + $cp);
                self::fail('Expected a checkpoint error.');
            } catch (\InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }
}
