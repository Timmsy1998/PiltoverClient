# RiftJS alignment and migration

The reference for this checkout is RiftJS 4 at commit `070ab6d`. PHP retains associative arrays, named PHP helpers and separate production tournament credentials. Check [the catalogue](endpoints.md) for operation IDs shared by the two clients.

## Changes from v2

- Replace `match-v5.getReplay` and `replaysByPuuid()` with `match-v5.getReplayByAccessToken` and `matchReplays()`. Supply the player's RSO token. There is no PUUID argument.
- PH2 and TH2 platform requests go to SG2. Account requests for SEA still go to Asia. `forPlatform('me1')` returns a client sharing transport settings with the original.
- Use native integers for numeric queries. Match counts are 0–100. Tournament registration checks callback URL, region and provider ID. Code creation checks team size, map, pick and spectator options, participants and count.
- Local pacing applies before Riot returns headers. Configure `rateLimits` in seconds mapped to request counts. A method cooldown leaves unrelated operations available.
- Custom implementations of `RiotClientContract` must implement its new methods and `MatchHistoryContract`. The generated OpenAPI keeps canonical Account operations and lists aliases in `x-operation-aliases`.

## Match history

```php
$account = $client->accountByRiotId('Fixture Player#TEST');
$puuid = $account['puuid'];
$rank = $client->rankByPuuid($puuid); // solo, flex (with winRate), raw entries
foreach ($client->iterateMatches($puuid, ['queue' => 420], pageSize: 10, maxMatches: 25) as $id => $match) {
    $repository->upsert($id, $match);
}
```

Use `iterateMatchIds()` to skip detail requests. Both generators stop on a short page, a page without new IDs, the requested limit or an early break. For a resumable, one-time backfill use `importMatches()`. For repeated incremental runs use `syncMatches()`.

```php
$state = $client->syncMatches(
    $puuid,
    onMatch: fn (array $match, string $id) => $repository->upsert($id, $match),
    onCheckpoint: fn (array $state) => $checkpoints->save($puuid, $state),
    checkpoint: $checkpoints->load($puuid), // null on first run
    query: ['queue' => 420],
    maxMatches: 50,
    overlapSeconds: 300,
);
```

Persist each checkpoint atomically and privately. It contains player and match identifiers. Store separate states per operation, player, regional cluster and filters. PHP checkpoints are JSON-serializable and use lowercase regional clusters. Keep writes idempotent. If a callback fails, throw an exception and resume from the last durable checkpoint. A crash between the two writes can replay a match.

The import pins `endTime` in epoch seconds before its first page. `onProgress` receives phase, fetched, saved, totalSaved, pending, elapsedMs and done. Sync resumes its active window until all matches are acknowledged, then advances `syncedThrough`. Adjacent windows overlap by default and suppress duplicate callbacks. The per-run limit counts processed IDs, including overlap. PHP processes details sequentially. Use application jobs for parallel players, scheduling and cancellation between batches.

## Data Dragon

```php
use Timmsy\PiltoverClient\Http\DataDragon;
use Timmsy\PiltoverClient\Cache\MemoryCache;

$dragon = new DataDragon(locale: 'en_US', cache: new MemoryCache());
$patch = $dragon->forMatch($match);
$champion = $patch->findChampion(99);
$icon = $patch->getAssetUrl('champion', 'Lux.png');
```

Without an explicit version the first content request discovers the latest build. `forMatch()` selects the highest build for the game's major and minor version and throws if unavailable. It preserves locale and transport options. `findItem()`, `findSummonerSpell()`, `findRune()`, `findRunePath()` and `findChampion()` return null for missing IDs.

Use `getChampions()`, `getChampion('Lux')`, `getItems()`, `getSummonerSpells()`, `getRunes()`, `getProfileIcons()` and `getMaps()` with optional named `mode`. Metadata methods include `getVersions()`, `getLanguages()` and `getRealm('euw')`. Use `getRuneIconUrl()` for nested rune image paths. Data Dragon sends no Riot credentials.

## Transport options

```php
$client = new \Timmsy\PiltoverClient\Http\RiotClient(
    apiKey: getenv('RIOT_API_KEY'),
    cache: new MemoryCache(capacity: 200),
    cacheTtl: 60,
    validateResponses: true,
    onEvent: fn (array $event) => $logger->debug('Riot request', $event),
);
```

Both clients accept these options. Caching is opt-in, limited to successful GET responses and scoped by credentials. TTL is in seconds. Treat stored response bodies as private. Use `withoutCache()` for a bypassing clone or `clearCache()` to invalidate the namespace. Writes do not invalidate related GETs. Event callbacks receive operation names and diagnostics without URLs, credentials or player data. Observer failures are ignored.

Validation checks nested response fields before caching. `ResponseValidationException` includes the endpoint, schema path and expected type. For standalone checks call `Support\ResponseValidator::validate($endpoint, json_decode($json))` with JSON objects decoded as objects. HTTP exceptions expose `kind()` and `isRetryable()`. Retry status alone does not make writes safe to repeat.

## Shared workers

Bind adapters before resolving the Laravel client. Use a shared lock-capable cache store with a private application prefix. The rate limiter coordinates learned windows and cooldowns under a per-scope lock. Startup pacing remains per client.

```php
use Timmsy\PiltoverClient\Cache\{LaravelCache, ResponseCache};
use Timmsy\PiltoverClient\RateLimit\{LaravelRateLimiter, RateLimiter};

$store = $this->app['cache']->store('redis')->getStore();
$this->app->singleton(ResponseCache::class, fn () => new LaravelCache($store));
$this->app->singleton(RateLimiter::class, fn () => new LaravelRateLimiter($store));
```

## Offline tests and maintenance

```php
use Timmsy\PiltoverClient\Testing\MockRiotClient;

$mock = new MockRiotClient([
    'account-v1.getByRiotId' => MockRiotClient::accountFixture(),
    'match-v5.getMatch' => fn ($call) => MockRiotClient::matchFixture(['metadata' => $call['path']]),
], validateResponses: true);
$mock->accountByRiotId('Fixture Player#TEST');
$calls = $mock->calls();
```

Unconfigured operations throw. Call records include request parameters and should stay in tests. Use `resetCalls()`, `setHandler()` and `summonerFixture()` for other scenarios.

Run `php tools/check-riftjs.php /path/to/RiftJS` to compare IDs, verbs, paths, routing, authentication and the bundled response schemas. Review upstream changes before replacing `resources/response-schemas.json` from RiftJS's `src` directory. The schema licence is in `resources/RiftJS-LICENSE`. Run `composer generate` after editing the PHP catalogue. The offline comparison does not test the live Riot service or establish equivalence of runtime scheduling. RiftJS's asynchronous priority queue, in-flight deduplication, abort signals and concurrent detail workers have no direct implementation in this synchronous client.
