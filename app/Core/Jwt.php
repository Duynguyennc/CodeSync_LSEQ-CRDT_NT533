<?php
/**
 * Pure PHP HS256 JWT Encoder/Decoder
 * Dung de cap ve xac thuc ngan han tu PHP sang WebSocket Relay Server
 */
class Jwt
{
    public static function encode(array $payload, string $secret, int $ttl = 3600): string
    {
        $now = time();
        $header = [
            'alg' => 'HS256',
            'typ' => 'JWT',
        ];

        $claims = array_merge($payload, [
            'iat' => $now,
            'exp' => $now + $ttl,
        ]);

        $segments = [
            base64UrlEncode(json_encode($header, JSON_UNESCAPED_UNICODE)),
            base64UrlEncode(json_encode($claims, JSON_UNESCAPED_UNICODE)),
        ];

        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[] = base64UrlEncode($signature);

        return implode('.', $segments);
    }

    public static function decode(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $headerJson = base64UrlDecode($headerB64);
        $payloadJson = base64UrlDecode($payloadB64);
        $signature = base64UrlDecode($sigB64);

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);

        if (!is_array($header) || !is_array($payload)) {
            return null;
        }
        if (($header['alg'] ?? '') !== 'HS256') {
            return null;
        }

        $expectedSig = hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $secret, true);
        if (!hash_equals($expectedSig, $signature)) {
            return null;
        }

        if (isset($payload['exp']) && time() >= (int)$payload['exp']) {
            return null;
        }

        return $payload;
    }
}
