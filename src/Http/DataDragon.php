<?php

namespace Timmsy\PiltoverClient\Http;

use InvalidArgumentException;
use Timmsy\PiltoverClient\Cache\ResponseCache;

final class DataDragon
{
    private const ROOT = 'https://ddragon.leagueoflegends.com';
    private JsonTransport $transport;
    private bool $useCache = true;

    public function __construct(
        private ?string $version = null,
        private string $locale = 'en_US',
        float $timeout = 10,
        int $maxRetries = 2,
        float $maxWaitSeconds = 30,
        ?callable $handler = null,
        ?callable $clock = null,
        ?callable $sleep = null,
        ?ResponseCache $cache = null,
        int $cacheTtl = 3600,
        bool $validateResponses = false,
        ?callable $onEvent = null,
    ) {
        if (!preg_match('/^[a-z]{2}_[A-Z]{2}$/D', $locale) || ($version !== null && !self::validVersion($version))) {
            throw new InvalidArgumentException('Invalid Data Dragon locale or version.');
        }
        $this->transport = new JsonTransport(hash('sha256', self::ROOT), $timeout, $maxRetries, $maxWaitSeconds,
            null, $handler, $clock, $sleep, $cache, $cacheTtl, $validateResponses, $onEvent);
    }

    public function clearCache(): void
    {
        $this->transport->clearCache();
    }

    public function withoutCache(): self
    {
        $client = clone $this;
        $client->useCache = false;
        return $client;
    }

    private static function validVersion(mixed $version): bool
    {
        return is_string($version) && preg_match('/^\d+\.\d+\.\d+$/D', $version);
    }

    public function version(): string
    {
        if ($this->version === null) {
            $latest = $this->getVersions()[0] ?? null;
            if (!self::validVersion($latest)) {
                throw new \UnexpectedValueException('Invalid latest Data Dragon version.');
            }
            $this->version = $latest;
        }
        return $this->version;
    }

    public static function resolveVersion(string $gameVersion, array $versions): string
    {
        if (!preg_match('/^(\d+\.\d+)(?:\.\d+)*$/D', $gameVersion, $match)) {
            throw new InvalidArgumentException('Invalid game version.');
        }
        $best = null;
        foreach ($versions as $version) {
            if (self::validVersion($version) && str_starts_with($version, $match[1] . '.')
                && ($best === null || version_compare($version, $best, '>'))) {
                $best = $version;
            }
        }
        return $best ?? throw new \UnexpectedValueException('No Data Dragon build for this patch.');
    }

    public function getVersionForGame(string $gameVersion): string
    {
        return self::resolveVersion($gameVersion, $this->getVersions());
    }

    public function forMatch(array $match): self
    {
        $version = $match['info']['gameVersion'] ?? null;
        if (!is_string($version) || !preg_match('/^\d+\.\d+(?:\.\d+)*$/D', $version)) {
            throw new InvalidArgumentException('Invalid match game version.');
        }
        $client = clone $this;
        $client->version = $this->getVersionForGame($version);
        return $client;
    }

    private static function segment(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            throw new InvalidArgumentException('Invalid Data Dragon path segment.');
        }
        return $value;
    }

    private static function mode(?string $mode): string
    {
        return $mode === null ? '' : '/mode/' . self::segment($mode);
    }

    private function get(string $name, string $path): array
    {
        $endpoint = 'datadragon.' . $name;
        return $this->transport->request($endpoint, $endpoint, 'GET', self::ROOT, self::ROOT . $path, [], $this->useCache);
    }

    private function data(string $name, string $file, ?string $mode): array
    {
        $suffix = self::mode($mode);
        return $this->get($name, "/cdn/{$this->version()}/data/{$this->locale}{$suffix}/{$file}.json");
    }

    public function getVersions(): array
    {
        return $this->get(__FUNCTION__, '/api/versions.json');
    }

    public function getLanguages(): array
    {
        return $this->get(__FUNCTION__, '/cdn/languages.json');
    }

    public function getRealm(string $realm): array
    {
        return $this->get(__FUNCTION__, '/realms/' . strtolower(self::segment($realm)) . '.json');
    }

    public function getChampion(string $id, ?string $mode = null): array
    {
        return $this->data(__FUNCTION__, 'champion/' . self::segment($id), $mode);
    }

    public function getChampions(?string $mode = null): array
    {
        return $this->data(__FUNCTION__, 'champion', $mode);
    }

    public function getItems(?string $mode = null): array
    {
        return $this->data(__FUNCTION__, 'item', $mode);
    }

    public function getSummonerSpells(?string $mode = null): array
    {
        return $this->data(__FUNCTION__, 'summoner', $mode);
    }

    public function getRunes(?string $mode = null): array
    {
        return $this->data(__FUNCTION__, 'runesReforged', $mode);
    }

    public function getProfileIcons(?string $mode = null): array
    {
        return $this->data(__FUNCTION__, 'profileicon', $mode);
    }

    public function getMaps(?string $mode = null): array
    {
        return $this->data(__FUNCTION__, 'map', $mode);
    }

    private static function numericId(int|string $id): string
    {
        if (!preg_match('/^\d+$/D', (string) $id)) {
            throw new InvalidArgumentException('Invalid numeric Data Dragon ID.');
        }
        $id = ltrim((string) $id, '0');
        return $id === '' ? '0' : $id;
    }

    private static function find(array $entries, string $key, string $id): ?array
    {
        foreach ($entries as $entry) {
            if ((string) ($entry[$key] ?? '') === $id) {
                return $entry;
            }
        }
        return null;
    }

    public function findChampion(int|string $id, ?string $mode = null): ?array
    {
        $key = self::numericId($id);
        return self::find($this->getChampions($mode)['data'], 'key', $key);
    }

    public function findItem(int|string $id, ?string $mode = null): ?array
    {
        $key = self::numericId($id);
        return $this->getItems($mode)['data'][$key] ?? null;
    }

    public function findSummonerSpell(int|string $id, ?string $mode = null): ?array
    {
        $key = self::numericId($id);
        return self::find($this->getSummonerSpells($mode)['data'], 'key', $key);
    }

    public function findRunePath(int|string $id, ?string $mode = null): ?array
    {
        $key = self::numericId($id);
        return self::find($this->getRunes($mode), 'id', $key);
    }

    public function findRune(int|string $id, ?string $mode = null): ?array
    {
        $key = self::numericId($id);
        foreach ($this->getRunes($mode) as $path) {
            foreach ($path['slots'] as $slot) {
                if ($rune = self::find($slot['runes'], 'id', $key)) {
                    return $rune;
                }
            }
        }
        return null;
    }

    public function getAssetUrl(string $kind, string $filename, ?string $mode = null): string
    {
        if (!in_array($kind, ['champion', 'item', 'spell', 'passive', 'profileicon', 'map', 'sprite'], true)
            || !preg_match('/^[A-Za-z0-9_-]+\.(png|jpg)$/D', $filename)) {
            throw new InvalidArgumentException('Invalid Data Dragon asset.');
        }
        $suffix = self::mode($mode);
        return self::ROOT . "/cdn/{$this->version()}/img{$suffix}/{$kind}/{$filename}";
    }

    public function getRuneIconUrl(string $path): string
    {
        if (!preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\.(png|jpg)$~D', $path)) {
            throw new InvalidArgumentException('Invalid rune icon path.');
        }
        return self::ROOT . '/cdn/img/' . $path;
    }
}
