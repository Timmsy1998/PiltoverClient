<?php

namespace Timmsy\PiltoverClient\Support;

use InvalidArgumentException;

final class RequestValidator
{
    public static function validate(string $endpoint, array $query, ?array $body): void
    {
        [, $operation] = explode('.', $endpoint);
        foreach ($query as $key => $value) {
            if ($key === 'type') {
                if (!in_array($value, ['ranked', 'normal', 'tourney', 'tutorial'], true)) {
                    throw new InvalidArgumentException('Invalid match type.');
                }
                continue;
            }
            $match = in_array($operation, ['getMatchIds', 'getMatchIdsByPUUID'], true);
            $max = $key === 'count' && $match ? 100 : ($operation === 'createTournamentCode' && $key === 'count' ? 1000 : PHP_INT_MAX);
            self::integer($value, $key, $match ? 0 : 1, $max);
        }
        if ($body === null) {
            return;
        }
        if (array_is_list($body)) {
            throw new InvalidArgumentException('Expected a tournament object.');
        }
        if ($operation === 'registerProviderData') {
            $regions = ['BR','EUNE','EUW','JP','LAN','LAS','NA','OCE','PBE','RU','TR','KR','PH','SG','TH','TW','VN'];
            if (!in_array($body['region'] ?? null, $regions, true)) {
                throw new InvalidArgumentException('Invalid tournament region.');
            }
            $url = $body['url'] ?? null;
            $parts = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
            $port = match (strtolower($parts['scheme'] ?? '')) {
                'http' => 80, 'https' => 443, default => null,
            };
            if (!$port || isset($parts['user']) || ($parts['port'] ?? $port) !== $port) {
                throw new InvalidArgumentException('Expected an HTTP(S) callback on the default port without credentials.');
            }
        } elseif ($operation === 'registerTournament') {
            self::integer($body['providerId'] ?? null, 'providerId', 1, PHP_INT_MAX);
        } else {
            $create = $operation === 'createTournamentCode';
            $maps = ['SUMMONERS_RIFT', 'HOWLING_ABYSS'];
            if ($create) {
                self::integer($body['teamSize'] ?? null, 'teamSize', 1, 5);
                $maps[] = 'LEAGUE_CLASSIC';
            }
            foreach (['mapType' => $maps, 'pickType' => ['BLIND_PICK', 'DRAFT_MODE', 'ALL_RANDOM', 'TOURNAMENT_DRAFT'],
                'spectatorType' => ['NONE', 'LOBBYONLY', 'ALL']] as $key => $choices) {
                if (($create || array_key_exists($key, $body)) && !in_array($body[$key] ?? null, $choices, true)) {
                    throw new InvalidArgumentException("Invalid {$key}.");
                }
            }
            if (array_key_exists('enoughPlayers', $body) && !is_bool($body['enoughPlayers'])) {
                throw new InvalidArgumentException('Expected boolean enoughPlayers.');
            }
            if (array_key_exists('allowedParticipants', $body)) {
                $players = $body['allowedParticipants'];
                if (!is_array($players) || !array_is_list($players) || array_filter($players, fn ($p) => !is_string($p) || $p === '')) {
                    throw new InvalidArgumentException('Expected a list of participant PUUIDs.');
                }
            }
        }
    }

    private static function integer(mixed $value, string $key, int $min, int $max): void
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("Expected {$key} to be an integer between {$min} and {$max}.");
        }
    }
}
