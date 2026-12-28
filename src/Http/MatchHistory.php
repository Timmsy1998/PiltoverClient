<?php

namespace Timmsy\PiltoverClient\Http;

use Generator;
use InvalidArgumentException;
use Timmsy\PiltoverClient\Support\RequestValidator;

trait MatchHistory
{
    private function page(string $puuid, array $query, int $start, int $count): array
    {
        $ids = $this->matchesByPuuid($puuid, ['start' => $start, 'count' => $count] + $query);
        if (!self::validIds($ids) || count($ids) > $count) {
            throw new \UnexpectedValueException('Invalid match history page.');
        }
        return $ids;
    }

    private static function validIds(mixed $ids): bool
    {
        return is_array($ids) && array_is_list($ids)
            && !array_filter($ids, fn ($id) => !is_string($id) || trim($id) === '' || $id === '.' || $id === '..');
    }

    private static function filters(array $query, bool $sync = false): array
    {
        $allowed = ['queue', 'type', 'startTime'];
        if (!$sync) {
            $allowed[] = 'endTime';
        }
        if (array_diff(array_keys($query), $allowed)) {
            throw new InvalidArgumentException('Invalid history filters.');
        }
        RequestValidator::validate('match-v5.getMatchIdsByPUUID', $query, null);
        ksort($query);
        return $query;
    }

    private static function pagination(mixed $start, mixed $size, int $maxMatches): void
    {
        if (!is_int($start) || $start < 0 || !is_int($size) || $size < 1 || $size > 100 || $maxMatches < 0) {
            throw new InvalidArgumentException('Invalid match pagination.');
        }
    }

    public function iterateMatchIds(string $puuid, array $query = [], ?int $pageSize = null, int $maxMatches = PHP_INT_MAX): Generator
    {
        $start = $query['start'] ?? 0;
        $pageSize ??= $query['count'] ?? 100;
        self::pagination($start, $pageSize, $maxMatches);
        unset($query['start'], $query['count']);
        $query = self::filters($query);
        $seen = [];
        while (count($seen) < $maxMatches) {
            $count = min($pageSize, $maxMatches - count($seen));
            $ids = $this->page($puuid, $query, $start, $count);
            $before = count($seen);
            foreach ($ids as $id) {
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    yield $id;
                }
            }
            if (count($ids) < $count || count($seen) === $before) {
                return;
            }
            $start += count($ids);
        }
    }

    public function iterateMatches(string $puuid, array $query = [], ?int $pageSize = null, int $maxMatches = PHP_INT_MAX): Generator
    {
        foreach ($this->iterateMatchIds($puuid, $query, $pageSize, $maxMatches) as $id) {
            yield $id => $this->matchById($id);
        }
    }

    private function checkImport(array $state, string $puuid, array $filters, int $size): void
    {
        $pending = $state['pendingIds'] ?? null;
        $last = $state['lastPageIds'] ?? null;
        if (($state['version'] ?? null) !== 1 || ($state['puuid'] ?? null) !== $puuid
            || ($state['region'] ?? null) !== $this->regional || ($state['pageSize'] ?? null) !== $size
            || !is_array($state['query'] ?? null) || self::filters($state['query']) !== $filters
            || !is_int($state['imported'] ?? null) || $state['imported'] < 0
            || !self::validIds($pending) || !self::validIds($last) || count($last) > $size
            || count(array_unique($pending)) !== count($pending) || array_diff($pending, $last)
            || !is_bool($state['exhausted'] ?? null) || ($state['done'] ?? null) !== ($state['exhausted'] && !$pending)) {
            throw new InvalidArgumentException('Checkpoint does not match import.');
        }
    }

    public function importMatches(string $puuid, callable $onMatch, ?callable $onCheckpoint = null,
        ?array $checkpoint = null, ?array $query = null, ?int $pageSize = null, int $maxMatches = PHP_INT_MAX,
        ?callable $onProgress = null): array
    {
        if (trim($puuid) === '' || ($checkpoint !== null && (isset($query['start']) || !is_array($checkpoint['query'] ?? null)))) {
            throw new InvalidArgumentException('Invalid import options.');
        }
        $query ??= $checkpoint['query'] ?? [];
        $size = $pageSize ?? $query['count'] ?? $checkpoint['pageSize'] ?? 100;
        $start = $checkpoint === null ? ($query['start'] ?? 0) : ($checkpoint['nextStart'] ?? null);
        self::pagination($start, $size, $maxMatches);
        unset($query['start'], $query['count']);
        $query['endTime'] ??= $checkpoint['query']['endTime'] ?? $this->transport->now();
        $filters = self::filters($query);
        $state = $checkpoint ?? [
            'version' => 1, 'puuid' => $puuid, 'region' => $this->regional, 'query' => $filters,
            'pageSize' => $size, 'nextStart' => $start, 'pendingIds' => [], 'lastPageIds' => [],
            'imported' => 0, 'exhausted' => false, 'done' => false,
        ];
        $this->checkImport($state, $puuid, $filters, $size);
        $seen = array_fill_keys(array_diff($state['lastPageIds'], $state['pendingIds']), true);
        $saved = $fetched = 0;
        $started = hrtime(true);
        $progress = static function (string $phase) use ($onProgress, &$state, &$saved, &$fetched, $started) {
            if ($onProgress) {
                try {
                    $onProgress(compact('phase', 'saved', 'fetched') + [
                        'totalSaved' => $state['imported'], 'pending' => count($state['pendingIds']),
                        'elapsedMs' => (hrtime(true) - $started) / 1e6, 'done' => $state['done'],
                    ]);
                } catch (\Throwable) {
                    // Progress observers cannot interrupt persistence.
                }
            }
        };
        $save = static function (array $snapshot) use ($onCheckpoint) {
            if ($onCheckpoint) {
                $onCheckpoint($snapshot);
            }
        };
        $progress('started');
        try {
            $save($state);
            while (!$state['done'] && $saved < $maxMatches) {
                if (!$state['pendingIds']) {
                    $ids = $this->page($puuid, $filters, $state['nextStart'], $size);
                    $state['nextStart'] += count($ids);
                    $state['lastPageIds'] = array_values(array_unique($ids));
                    $state['pendingIds'] = array_values(array_filter($state['lastPageIds'], fn ($id) => !isset($seen[$id])));
                    $state['exhausted'] = count($ids) < $size || !$state['pendingIds'];
                    $state['done'] = !$state['pendingIds'];
                    $save($state);
                    $progress('page');
                    continue;
                }
                $id = $state['pendingIds'][0];
                $match = $this->matchById($id);
                $fetched++;
                $progress('fetched');
                $onMatch($match, $id);
                array_shift($state['pendingIds']);
                $state['imported']++;
                $state['done'] = $state['exhausted'] && !$state['pendingIds'];
                $save($state);
                $seen[$id] = true;
                $saved++;
                $progress('saved');
            }
            $progress('completed');
            return $state;
        } catch (\Throwable $error) {
            $progress('error');
            throw $error;
        }
    }

    public function syncMatches(string $puuid, callable $onMatch, ?callable $onCheckpoint = null,
        ?array $checkpoint = null, ?array $query = null, ?int $pageSize = null, int $maxMatches = PHP_INT_MAX,
        ?int $overlapSeconds = null, ?int $endTime = null): array
    {
        if ($checkpoint !== null && !is_array($checkpoint['query'] ?? null)) {
            throw new InvalidArgumentException('Invalid sync checkpoint.');
        }
        $filters = self::filters($query ?? $checkpoint['query'] ?? [], true);
        $overlap = $overlapSeconds ?? $checkpoint['overlapSeconds'] ?? 300;
        $state = $checkpoint ?? [
            'version' => 1, 'puuid' => $puuid, 'region' => $this->regional, 'query' => $filters,
            'overlapSeconds' => $overlap, 'syncedThrough' => null, 'recentIds' => [],
        ];
        $through = $state['syncedThrough'] ?? null;
        $active = $state['active'] ?? null;
        if (($state['version'] ?? null) !== 1 || ($state['puuid'] ?? null) !== $puuid
            || ($state['region'] ?? null) !== $this->regional || self::filters($state['query'], true) !== $filters
            || !is_int($overlap) || $overlap < 0 || ($state['overlapSeconds'] ?? null) !== $overlap
            || !array_key_exists('syncedThrough', $state) || ($through !== null && (!is_int($through) || $through < 0))
            || !self::validIds($state['recentIds'] ?? null)
            || ($active !== null && (!self::validIds($active['seenIds'] ?? null) || !is_array($active['checkpoint'] ?? null)))) {
            throw new InvalidArgumentException('Checkpoint does not match sync.');
        }
        $end = $endTime ?? $active['checkpoint']['query']['endTime'] ?? $this->transport->now();
        $start = max($filters['startTime'] ?? 0, ($through ?? 0) - $overlap);
        if (!is_int($end) || $end < max($start, $through ?? 0)) {
            throw new InvalidArgumentException('Invalid sync end time.');
        }
        $window = ['startTime' => $start, 'endTime' => $end] + $filters;
        $seen = array_fill_keys($active['seenIds'] ?? [], true);
        $known = array_fill_keys($state['recentIds'], true);
        $import = $this->importMatches($puuid,
            function (array $match, string $id) use ($onMatch, $known, &$seen) {
                if (!isset($known[$id]) && !isset($seen[$id])) {
                    $onMatch($match, $id);
                }
                $seen[$id] = true;
            },
            function (array $checkpoint) use (&$state, &$seen, $onCheckpoint) {
                $state['active'] = ['checkpoint' => $checkpoint, 'seenIds' => array_map('strval', array_keys($seen))];
                if ($onCheckpoint) {
                    $onCheckpoint($state);
                }
            },
            $active['checkpoint'] ?? null, $window, $pageSize, $maxMatches);
        if ($import['done']) {
            $state['recentIds'] = $state['active']['seenIds'];
            $state['syncedThrough'] = $end;
            unset($state['active']);
            if ($onCheckpoint) {
                $onCheckpoint($state);
            }
        }
        return $state;
    }
}
