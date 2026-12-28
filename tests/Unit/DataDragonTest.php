<?php

namespace Timmsy\PiltoverClient\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Timmsy\PiltoverClient\Cache\MemoryCache;
use Timmsy\PiltoverClient\Http\DataDragon;

class DataDragonTest extends TestCase
{
    public function test_patch_pinning_and_public_requests(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '["16.3.1","16.2.2","16.2.10"]'),
            new Response(200, [], '{"data":{"Lux":{"key":"99"}}}'),
            new Response(200, [], '{"data":{"1001":{"name":"Boots"}}}'),
            new Response(200, [], '{"data":{"Flash":{"key":"4"}}}'),
            new Response(200, [], '[{"id":8000,"slots":[{"runes":[{"id":8005}]}]}]'),
        ]);
        $dragon = new DataDragon(locale: 'fr_FR', handler: HandlerStack::create($mock), cache: new MemoryCache());
        $pinned = $dragon->forMatch(['info' => ['gameVersion' => '16.2.100.42']]);
        self::assertSame('16.3.1', $dragon->version());
        self::assertSame('16.2.10', $pinned->version());
        self::assertSame('99', $pinned->findChampion('099', 'arena')['key']);
        $request = $mock->getLastRequest();
        self::assertSame('https://ddragon.leagueoflegends.com/cdn/16.2.10/data/fr_FR/mode/arena/champion.json', (string) $request->getUri());
        self::assertFalse($request->hasHeader('X-Riot-Token'));
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertSame('Boots', $pinned->findItem(1001)['name']);
        self::assertNull($pinned->findItem(999));
        self::assertSame('4', $pinned->findSummonerSpell(4)['key']);
        self::assertSame(8000, $pinned->findRunePath(8000)['id']);
        self::assertSame(8005, $pinned->findRune(8005)['id']);
        self::assertStringEndsWith('/16.2.10/img/champion/Lux.png', $pinned->getAssetUrl('champion', 'Lux.png'));
        self::assertStringEndsWith('/cdn/img/perk-images/test.png', $pinned->getRuneIconUrl('perk-images/test.png'));
    }

    public function test_unknown_patch_never_falls_back(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        DataDragon::resolveVersion('16.1.234', ['16.10.1', '16.2.1']);
    }

    public function test_invalid_paths_fail_before_discovery(): void
    {
        $client = new DataDragon(handler: HandlerStack::create(new MockHandler()));
        foreach ([fn () => $client->getAssetUrl('item', '../test.png'), fn () => $client->getChampion('..'),
            fn () => $client->getRuneIconUrl('a/b.png?x'), fn () => $client->getItems('../mode'),
            fn () => $client->findChampion(-1), fn () => new DataDragon('latest')] as $call) {
            try {
                $call();
                self::fail('Expected invalid input.');
            } catch (\InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }
}
