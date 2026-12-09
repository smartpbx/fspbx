<?php

namespace App\Services\PatchbayChange;

/** Strict readers for the request JSON: wrong type or unknown key is a refusal. */
final class Input
{
    /** @param string[] $required @param string[] $optional */
    public static function keys(mixed $value, array $required, array $optional, string $where): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw Refusal::invalid("{$where} must be an object.");
        }
        if (array_diff(array_keys($value), $required, $optional) !== []) {
            throw Refusal::invalid("{$where} has an unknown key.");
        }
        foreach ($required as $key) {
            if (! array_key_exists($key, $value)) {
                throw Refusal::invalid("{$where}.{$key} is missing.");
            }
        }

        return $value;
    }

    public static function match(mixed $value, string $pattern, string $where): string
    {
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw Refusal::invalid("{$where} is not valid.");
        }

        return $value;
    }

    public static function bool(mixed $value, string $where): bool
    {
        if (! is_bool($value)) {
            throw Refusal::invalid("{$where} must be true or false.");
        }

        return $value;
    }

    public static function items(mixed $value, int $max, string $where): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > $max) {
            throw Refusal::invalid("{$where} must be a list of at most {$max}.");
        }

        return $value;
    }

    /** FusionPBX keeps booleans as text on some installs and as booleans on others. */
    public static function isOn(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
