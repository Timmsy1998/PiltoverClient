<?php

namespace Timmsy\PiltoverClient\Contracts;

use Generator;

interface MatchHistoryContract
{
    public function iterateMatchIds(string $puuid, array $query = [], ?int $pageSize = null, int $maxMatches = PHP_INT_MAX): Generator;

    public function iterateMatches(string $puuid, array $query = [], ?int $pageSize = null, int $maxMatches = PHP_INT_MAX): Generator;

    public function importMatches(string $puuid, callable $onMatch, ?callable $onCheckpoint = null,
        ?array $checkpoint = null, ?array $query = null, ?int $pageSize = null, int $maxMatches = PHP_INT_MAX,
        ?callable $onProgress = null): array;

    public function syncMatches(string $puuid, callable $onMatch, ?callable $onCheckpoint = null,
        ?array $checkpoint = null, ?array $query = null, ?int $pageSize = null, int $maxMatches = PHP_INT_MAX,
        ?int $overlapSeconds = null, ?int $endTime = null): array;
}
