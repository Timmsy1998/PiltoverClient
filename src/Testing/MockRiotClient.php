<?php

namespace Timmsy\PiltoverClient\Testing;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Timmsy\PiltoverClient\Http\RiotClient;
use Timmsy\PiltoverClient\Support\Endpoints;

/** Offline endpoint fixtures and callbacks. Never falls through to the network. */
final class MockRiotClient extends RiotClient
{
    private \stdClass $registry;

    public function __construct(array $handlers = [], string $platform = 'euw1', bool $validateResponses = false)
    {
        $this->registry = (object) ['calls' => [], 'handlers' => $handlers];
        $handler = function (RequestInterface $request, array $options) {
            $call = $options['piltover'] + ['host' => $request->getUri()->getHost()];
            $this->registry->calls[] = $call;
            $endpoint = $call['endpoint'];
            if (!array_key_exists($endpoint, $this->registry->handlers)) {
                throw new \LogicException("Missing mock handler for {$endpoint}.");
            }
            $value = $this->registry->handlers[$endpoint];
            if ($value instanceof \Closure) {
                $value = $value($call);
            }
            $response = $value === null ? new Response(204) : new Response(200, [], json_encode($value, JSON_THROW_ON_ERROR));
            return new FulfilledPromise($response);
        };
        parent::__construct('offline', $platform, tournamentApiKey: 'offline', rsoAccessToken: 'offline',
            handler: HandlerStack::create($handler), validateResponses: $validateResponses, rateLimits: []);
    }

    public function calls(): array
    {
        return $this->registry->calls;
    }

    public function resetCalls(): void
    {
        $this->registry->calls = [];
    }

    public function setHandler(string $endpoint, mixed $handler): void
    {
        Endpoints::get($endpoint);
        $this->registry->handlers[$endpoint] = $handler;
    }

    public static function accountFixture(array $overrides = []): array
    {
        return $overrides + ['puuid' => 'fixture-puuid', 'gameName' => 'Fixture Player', 'tagLine' => 'TEST'];
    }

    public static function summonerFixture(array $overrides = []): array
    {
        return $overrides + ['puuid' => 'fixture-puuid', 'profileIconId' => 1, 'revisionDate' => 0, 'summonerLevel' => 30];
    }

    public static function matchFixture(array $overrides = []): array
    {
        return array_replace_recursive([
            'metadata' => ['dataVersion' => '2', 'matchId' => 'EUW1_1', 'participants' => []],
            'info' => [
                'endOfGameResult' => 'GameComplete', 'gameCreation' => 0, 'gameDuration' => 1800,
                'gameEndTimestamp' => 1800000, 'gameId' => 1, 'gameMode' => 'CLASSIC', 'gameName' => 'fixture',
                'gameStartTimestamp' => 0, 'gameType' => 'MATCHED_GAME', 'gameVersion' => '16.24.1',
                'mapId' => 11, 'participants' => [], 'platformId' => 'EUW1', 'queueId' => 420,
                'teams' => [], 'tournamentCode' => '',
            ],
        ], $overrides);
    }
}
