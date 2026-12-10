<?php

namespace Aisenger\HubConnector\Support;

/**
 * Checks the form of field values the Hub sends (by field key: strings, numbers, booleans or
 * a location). The store still checks them against its own rules.
 */
final class FieldValues
{
    public const KEY = '/^[a-z][a-zA-Z0-9_]{0,39}$/';

    public const MAX_FIELDS = 10;

    public const MAX_TEXT = 200;

    /** What is wrong with these values, or null when their form is fine. */
    public static function problem(mixed $values): ?string
    {
        if ($values === null) {
            return null;
        }
        if (! is_array($values) || ($values !== [] && array_is_list($values))) {
            return 'must be an object of field values';
        }
        if (count($values) > self::MAX_FIELDS) {
            return 'has more than '.self::MAX_FIELDS.' fields';
        }
        foreach ($values as $key => $value) {
            if (! is_string($key) || preg_match(self::KEY, $key) !== 1) {
                return 'has an invalid field key';
            }
            if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
                continue;
            }
            if (is_string($value)) {
                if (mb_strlen($value) > self::MAX_TEXT) {
                    return "field {$key} is longer than ".self::MAX_TEXT.' characters';
                }

                continue;
            }
            if (is_array($value) && self::isLocation($value)) {
                continue;
            }

            return "field {$key} has an invalid value";
        }

        return null;
    }

    /** ['latitude' => -90..90, 'longitude' => -180..180, 'name' => ?string, 'address' => ?string] */
    public static function isLocation(mixed $value): bool
    {
        if (! is_array($value) || array_diff(array_keys($value), ['latitude', 'longitude', 'name', 'address']) !== []) {
            return false;
        }
        $lat = $value['latitude'] ?? null;
        $lng = $value['longitude'] ?? null;
        if (! is_int($lat) && ! is_float($lat) || ! is_int($lng) && ! is_float($lng)) {
            return false;
        }
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return false;
        }
        foreach (['name', 'address'] as $text) {
            $v = $value[$text] ?? null;
            if ($v !== null && (! is_string($v) || mb_strlen($v) > 300)) {
                return false;
            }
        }

        return true;
    }
}
