<?php

namespace Timmsy\PiltoverClient\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Timmsy\PiltoverClient\Testing\MockRiotClient;

class MockRiotClientTest extends TestCase
{
    public function test_offline_fixtures_follow_real_routing_and_validation(): void
    {
        $client = new MockRiotClient([
            'account-v1.getByRiotId' => MockRiotClient::accountFixture(),
            'summoner-v4.getByPUUID' => MockRiotClient::summonerFixture(),
            'match-v5.getMatch' => fn ($call) => MockRiotClient::matchFixture(['metadata' => $call['path']]),
        ], validateResponses: true);
        $client->forPlatform('ph2')->accountByRiotId('Fixture Player#TEST');
        $client->summonerByPuuid('player');
        self::assertSame('EUW1_9', $client->matchById('EUW1_9')['metadata']['matchId']);
        self::assertSame('asia.api.riotgames.com', $client->calls()[0]['host']);
        self::assertSame('TEST', $client->calls()[0]['path']['tagLine']);
        self::assertSame('euw1.api.riotgames.com', $client->calls()[1]['host']);
        $client->resetCalls();
        self::assertSame([], $client->calls());
        $this->expectException(\LogicException::class);
        $client->championRotations();
    }

    public function test_rank_metrics_preserve_raw_entries(): void
    {
        $client = new MockRiotClient();
        $client->setHandler('league-v4.getLeagueEntriesByPUUID', [
            ['queueType' => 'RANKED_SOLO_5x5', 'wins' => 2, 'losses' => 1],
        ]);
        $rank = $client->rankByPuuid('player');
        self::assertSame(66.67, $rank['solo']['winRate']);
        self::assertNull($rank['flex']);
        self::assertArrayNotHasKey('winRate', $rank['entries'][0]);
    }
}
