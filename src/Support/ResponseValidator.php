<?php

namespace Timmsy\PiltoverClient\Support;

use Timmsy\PiltoverClient\Exceptions\ResponseValidationException;

/** Validate decoded JSON before converting objects to associative arrays. */
final class ResponseValidator
{
    private static array $schemas;

    public static function validate(string $endpoint, #[\SensitiveParameter] mixed $value): void
    {
        self::$schemas ??= json_decode(file_get_contents(__DIR__ . '/../../resources/response-schemas.json'), true, 512, JSON_THROW_ON_ERROR);
        $schema = self::$schemas['endpoints'][$endpoint] ?? throw new \InvalidArgumentException('Unknown response schema.');
        self::check($endpoint, $schema, $value, '$', 0);
    }

    private static function check(string $endpoint, array $schema, #[\SensitiveParameter] mixed $value, string $path, int $depth): void
    {
        if ($depth > 100) {
            throw new ResponseValidationException($endpoint, $path, 'maximum depth 100');
        }
        if (isset($schema['ref'])) {
            self::check($endpoint, self::$schemas['definitions'][$schema['ref']], $value, $path, $depth + 1);
            return;
        }
        if (isset($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $variant) {
                try {
                    self::check($endpoint, $variant, $value, $path, $depth + 1);
                    return;
                } catch (ResponseValidationException) {
                    continue;
                }
            }
            throw new ResponseValidationException($endpoint, $path, 'one of the declared types');
        }
        if (array_key_exists('const', $schema) && $schema['const'] !== $value) {
            throw new ResponseValidationException($endpoint, $path, 'declared constant');
        }
        $type = $schema['type'] ?? null;
        $valid = match ($type) {
            null => true,
            'object' => $value instanceof \stdClass,
            'array' => is_array($value) && array_is_list($value),
            'number' => (is_int($value) || is_float($value)) && is_finite($value),
            'boolean' => is_bool($value),
            'string' => is_string($value),
            'null', 'undefined' => $value === null,
            default => false,
        };
        if (!$valid) {
            throw new ResponseValidationException($endpoint, $path, $type);
        }
        if ($type === 'array') {
            foreach ($value as $index => $item) {
                self::check($endpoint, $schema['items'], $item, "{$path}[{$index}]", $depth + 1);
            }
        } elseif ($type === 'object') {
            foreach ($schema['properties'] ?? [] as $key => $property) {
                if (!property_exists($value, $key)) {
                    if ($property['optional']) {
                        continue;
                    }
                    throw new ResponseValidationException($endpoint, "{$path}.{$key}", 'required field');
                }
                self::check($endpoint, $property['schema'], $value->$key, "{$path}.{$key}", $depth + 1);
            }
            if (isset($schema['values'])) {
                foreach ($value as $key => $item) {
                    if (!isset($schema['properties'][$key])) {
                        self::check($endpoint, $schema['values'], $item, $path . '[*]', $depth + 1);
                    }
                }
            }
        }
    }
}
