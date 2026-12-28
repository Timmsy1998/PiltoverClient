<?php

namespace Timmsy\PiltoverClient\Http;

use Timmsy\PiltoverClient\Cache\ResponseCache;
use Timmsy\PiltoverClient\Contracts\RiotClientContract;
use Timmsy\PiltoverClient\RateLimit\RateLimiter;
use Timmsy\PiltoverClient\Support\Endpoints;
use Timmsy\PiltoverClient\Support\Routing;

class RiotClient implements RiotClientContract
{
    use LeagueEndpoints, MatchHistory;

    private string $regional;

    private JsonTransport $transport;
    private array $hosts;
    private bool $useCache = true;

    public function __construct(
        #[\SensitiveParameter] private string $apiKey,
        string $platform = 'euw1',
        ?string $regional = null,
        string $platformTpl = 'https://{platform}.api.riotgames.com',
        string $regionalTpl = 'https://{regional}.api.riotgames.com',
        float $timeout = 10.0,
        #[\SensitiveParameter] private ?string $tournamentApiKey = null,
        #[\SensitiveParameter] private ?string $rsoAccessToken = null,
        private int $maxRetries = 2,
        private float $maxWaitSeconds = 30.0,
        ?RateLimiter $rateLimiter = null,
        ?callable $handler = null,
        ?callable $clock = null,
        ?callable $sleep = null,
        ?ResponseCache $cache = null,
        int $cacheTtl = 60,
        bool $validateResponses = false,
        ?callable $onEvent = null,
        array $rateLimits = [1 => 20, 120 => 100],
    ) {
        foreach ([$apiKey, $tournamentApiKey, $rsoAccessToken] as $credential) {
            if ($credential !== null && preg_match('/[\x00-\x20\x7f]/', $credential)) {
                throw new \InvalidArgumentException('Credentials must not contain whitespace or control characters.');
            }
        }
        $this->configureRouting($platform, $regional, $platformTpl, $regionalTpl);
        $namespace = hash('sha256', serialize([$apiKey, $tournamentApiKey, $rsoAccessToken]));
        $this->transport = new JsonTransport($namespace, $timeout, $maxRetries, $maxWaitSeconds,
            $rateLimiter, $handler, $clock, $sleep, $cache, $cacheTtl, $validateResponses, $onEvent, $rateLimits);
    }

    private function configureRouting(string $platform, ?string $regional, string $platformTpl, string $regionalTpl): void
    {
        $platform = match (strtolower($platform)) {
            'ph2', 'th2' => 'sg2',
            default => strtolower($platform),
        };
        $derived = Routing::regionalFromPlatform($platform);
        $this->regional = $regional = Routing::validateRegional($regional ?: $derived);
        $this->hosts = [
            'platform' => Routing::host($platformTpl, 'platform', $platform),
            'regional' => Routing::host($regionalTpl, 'regional', $regional),
            // Account-v1 has three clusters; SEA accounts use Asia.
            'account' => Routing::host($regionalTpl, 'regional', $regional === 'sea' ? 'asia' : $regional),
            'tournament' => 'https://americas.api.riotgames.com',
        ];
    }

    public function forPlatform(string $platform, ?string $regional = null): static
    {
        $client = clone $this;
        $client->configureRouting($platform, $regional, 'https://{platform}.api.riotgames.com', 'https://{regional}.api.riotgames.com');
        return $client;
    }

    public function rankByPuuid(string $puuid): array
    {
        $entries = $this->leagueEntriesByPuuid($puuid);
        $result = ['solo' => null, 'flex' => null, 'entries' => $entries];
        foreach ($entries as $entry) {
            $queue = match ($entry['queueType'] ?? null) {
                'RANKED_SOLO_5x5' => 'solo',
                'RANKED_FLEX_SR' => 'flex',
                default => null,
            };
            if ($queue && $result[$queue] === null) {
                $wins = $entry['wins'] ?? 0;
                $games = $wins + ($entry['losses'] ?? 0);
                $entry['winRate'] = $games > 0 ? round($wins / $games * 100, 2) : 0;
                $result[$queue] = $entry;
            }
        }
        return $result;
    }

    public function getRateLimitState(): array
    {
        return $this->transport->getRateLimitState();
    }

    public function clearCache(): void
    {
        $this->transport->clearCache();
    }

    public function withoutCache(): static
    {
        $client = clone $this;
        $client->useCache = false;
        return $client;
    }

    public function ping(): string
    {
        return 'piltover-online';
    }

    public function endpoints(): array
    {
        return Endpoints::all();
    }

    /** Invoke a catalogue operation with encoded path values, query parameters, and an optional JSON body. */
    public function call(string $endpoint, array $path = [], array $query = [], ?array $body = null): mixed
    {
        $definition = Endpoints::get($endpoint);
        preg_match_all('/{(\w+)}/', $definition['path'], $matches);
        if (array_diff(array_keys($path), $matches[1]) || array_diff($matches[1], array_keys($path))) {
            throw new \InvalidArgumentException('Supply exactly the path parameters declared by the endpoint.');
        }
        $urlPath = $definition['path'];
        foreach ($path as $key => $value) {
            if ((!is_string($value) && !is_int($value)) || trim((string) $value) === '' || (is_int($value) && $value < 0) || in_array((string) $value, ['.', '..'], true)) {
                throw new \InvalidArgumentException('Path parameters must be nonempty strings or integers, excluding dot segments.');
            }
            $urlPath = str_replace('{' . $key . '}', rawurlencode((string) $value), $urlPath);
        }
        $allowedQuery = array_column($definition['query'], 'name');
        if (array_diff(array_keys($query), $allowedQuery)) {
            throw new \InvalidArgumentException('Unknown query parameter for this endpoint.');
        }
        foreach ($definition['query'] as $parameter) {
            if ($parameter['required'] && !isset($query[$parameter['name']])) {
                throw new \InvalidArgumentException('Missing required query parameter: ' . $parameter['name']);
            }
        }
        if ($definition['body'] !== ($body !== null)) {
            throw new \InvalidArgumentException($definition['body'] ? 'A JSON body is required.' : 'This endpoint does not accept a JSON body.');
        }
        \Timmsy\PiltoverClient\Support\RequestValidator::validate($endpoint, $query, $body);
        $credential = match ($definition['auth']) {
            'rso' => $this->rsoAccessToken,
            'tournament' => $this->tournamentApiKey,
            default => $this->apiKey,
        };
        if ($credential === null || $credential === '') {
            throw new \InvalidArgumentException('Missing credential for endpoint authentication: ' . $definition['auth']);
        }
        $host = $this->hosts[$definition['route']];
        $scope = hash('sha256', $credential) . ':' . $host;
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'PiltoverClient/' . trim(file_get_contents(__DIR__ . '/../../VERSION'))];
        $headers[$definition['auth'] === 'rso' ? 'Authorization' : 'X-Riot-Token'] = $definition['auth'] === 'rso' ? 'Bearer ' . $credential : $credential;
        $options = ['headers' => $headers, 'query' => $query, 'piltover' => compact('endpoint', 'path', 'query', 'body')];
        if ($body !== null) {
            $options['json'] = $body;
        }
        return $this->transport->request($endpoint, $definition['aliasOf'] ?? $endpoint, $definition['method'],
            $scope, $host . $urlPath, $options, $this->useCache);
    }

    public function __debugInfo(): array
    {
        return ['hosts' => $this->hosts, 'maxRetries' => $this->maxRetries, 'maxWaitSeconds' => $this->maxWaitSeconds];
    }
}
