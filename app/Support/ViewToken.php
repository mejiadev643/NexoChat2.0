<?php

namespace App\Support;

/**
 * Token firmado (HMAC-SHA256 con APP_KEY) para descargar el adjunto de un
 * mensaje de una sola vez tras invocar /view. Vincula mensaje, usuario y
 * expiración (~120 s); el token no contiene datos cifrados ni PII.
 */
final class ViewToken
{
    public const TTL_SECONDS = 120;

    public static function issue(int $messageId, int $userId, ?int $ttlSeconds = null): string
    {
        $payload = self::encode((string) json_encode([
            'message_id' => $messageId,
            'user_id' => $userId,
            'exp' => now()->timestamp + ($ttlSeconds ?? self::TTL_SECONDS),
        ], JSON_THROW_ON_ERROR));

        $signature = self::encode(hash_hmac('sha256', $payload, self::key(), true));

        return $payload.'.'.$signature;
    }

    public static function verify(?string $token, int $messageId, int $userId): bool
    {
        if (! is_string($token) || $token === '') {
            return false;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return false;
        }

        [$payload, $signature] = $parts;
        $expected = self::encode(hash_hmac('sha256', $payload, self::key(), true));
        if (! hash_equals($expected, $signature)) {
            return false;
        }

        $decoded = self::decode($payload);
        if ($decoded === false) {
            return false;
        }

        $data = json_decode($decoded, true);
        if (! is_array($data) || ! isset($data['message_id'], $data['user_id'], $data['exp'])) {
            return false;
        }

        if ((int) $data['message_id'] !== $messageId || (int) $data['user_id'] !== $userId) {
            return false;
        }

        return is_numeric($data['exp']) && (int) $data['exp'] >= now()->timestamp;
    }

    private static function key(): string
    {
        return (string) config('app.key');
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decode(string $value): string|false
    {
        $remainder = strlen($value) % 4;
        if ($remainder !== 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($value, '-_', '+/'), true);
    }
}
