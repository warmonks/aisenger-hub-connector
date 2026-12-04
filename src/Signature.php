<?php

namespace Aisenger\HubConnector;

/**
 * The Hub's request signature, identical to packages/server/src/integrations/connector-signature.ts:
 *
 *   X-Hub-Key:       the integration's public key id
 *   X-Hub-Timestamp: Unix seconds
 *   X-Hub-Signature: v1=<hex HMAC-SHA256(secret, "<timestamp>\n<METHOD>\n<path with query>\n<sha256(body)>")>
 */
final class Signature
{
    public const KEY_HEADER = 'X-Hub-Key';
    public const TIMESTAMP_HEADER = 'X-Hub-Timestamp';
    public const SIGNATURE_HEADER = 'X-Hub-Signature';

    public static function sign(string $secret, string $method, string $path, string $body, int $timestamp): string
    {
        $base = $timestamp."\n".strtoupper($method)."\n".$path."\n".hash('sha256', $body);

        return 'v1='.hash_hmac('sha256', $base, $secret);
    }

    /** @return array<string, string> */
    public static function headers(string $key, string $secret, string $method, string $path, string $body, ?int $now = null): array
    {
        $timestamp = $now ?? time();

        return [
            self::KEY_HEADER => $key,
            self::TIMESTAMP_HEADER => (string) $timestamp,
            self::SIGNATURE_HEADER => self::sign($secret, $method, $path, $body, $timestamp),
        ];
    }

    /**
     * Null when the request is valid, otherwise why not: "missing", "stale" or "mismatch".
     */
    public static function check(
        string $secret,
        string $method,
        string $path,
        string $body,
        ?string $timestamp,
        ?string $given,
        int $tolerance = 300,
        ?int $now = null,
    ): ?string {
        if ($given === null || $given === '' || $timestamp === null || ! ctype_digit($timestamp)) {
            return 'missing';
        }
        if (abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            return 'stale';
        }

        return hash_equals(self::sign($secret, $method, $path, $body, (int) $timestamp), $given) ? null : 'mismatch';
    }
}
