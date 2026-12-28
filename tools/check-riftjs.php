<?php

// Offline comparison with a local RiftJS checkout. Never update transport rules automatically.
require dirname(__DIR__) . '/vendor/autoload.php';

use Timmsy\PiltoverClient\Support\Endpoints;

$root = $argv[1] ?? getenv('RIFTJS_PATH');
if (!$root) {
    fwrite(STDERR, "Usage: php tools/check-riftjs.php /path/to/RiftJS\n");
    exit(2);
}

function readJson(string $path): array
{
    if (!is_readable($path)) {
        throw new RuntimeException("Unable to read {$path}");
    }
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

try {
    $catalog = readJson($root . '/src/endpoints/catalog.json');
    $schemas = readJson($root . '/src/response-schemas.json');
    $local = Endpoints::all();
    $differences = [];
    foreach ($catalog as $entry) {
        $id = $entry['id'];
        if (!isset($local[$id])) {
            $differences[] = "Missing operation or duplicate RiftJS ID {$id}";
            continue;
        }
        foreach (['method', 'route', 'path'] as $key) {
            if ($local[$id][$key] !== $entry[$key]) {
                $differences[] = "{$id} {$key} differs";
            }
        }
        $auth = $entry['rso'] ? 'rso' : (str_starts_with($id, 'tournament-v5.') ? 'tournament' : 'api');
        if ($local[$id]['auth'] !== $auth) {
            $differences[] = "{$id} authentication differs";
        }
        if (!isset($schemas['endpoints'][$id])) {
            $differences[] = "Missing response schema for {$id}";
        }
        unset($local[$id]);
    }
    foreach (array_keys($local) as $id) {
        $differences[] = "PHP-only operation {$id}";
    }
    if ($schemas !== readJson(dirname(__DIR__) . '/resources/response-schemas.json')) {
        $differences[] = 'Response schemas differ';
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}
if ($differences) {
    fwrite(STDERR, implode("\n", $differences) . "\n");
    exit(1);
}
echo count($catalog) . " Riot operations and " . count($schemas['endpoints']) . " response schemas match RiftJS.\n";
