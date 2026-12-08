<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

class JwtService
{
    /**
     * Issue a signed HS256 JWT token for an authenticated API client.
     *
     * @param  array<string, mixed>  $extraClaims
     * @return array{access_token: string, token_type: string, expires_in: int, expires_at: string, claims: array<string, mixed>}
     */
    public function issueToken(string $subject, ?int $ttlMinutes = null, array $extraClaims = []): array
    {
        $ttlMin     = max(1, $ttlMinutes ?? (int) config('hyu_api.jwt_ttl_minutes', 60));
        $ttlSeconds = $ttlMin * 60;
        $now        = time();
        $exp        = $now + $ttlSeconds;

        $header = [
            'alg' => 'HS256',
            'typ' => 'JWT',
        ];

        $payload = array_merge($extraClaims, [
            'iss' => rtrim((string) config('app.url', 'http://localhost'), '/'),
            'sub' => $subject,
            'jti' => bin2hex(random_bytes(16)),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $exp,
            'typ' => 'access',
        ]);

        $segments = [
            $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR)),
            $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR)),
        ];

        $signingInput = implode('.', $segments);
        $signature    = hash_hmac('sha256', $signingInput, $this->getSigningKey(), true);
        $segments[]   = $this->base64UrlEncode($signature);

        return [
            'access_token' => implode('.', $segments),
            'token_type'   => 'Bearer',
            'expires_in'   => $ttlSeconds,
            'expires_at'   => date(DATE_ATOM, $exp),
            'claims'       => $payload,
        ];
    }

    /**
     * Verify signature, algorithm, and temporal claims of an HS256 JWT.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function verifyToken(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Malformed JWT token.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $headerJson  = $this->base64UrlDecode($encodedHeader);
        $payloadJson = $this->base64UrlDecode($encodedPayload);
        $signature   = $this->base64UrlDecode($encodedSignature);

        $header  = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);

        if (!is_array($header) || !is_array($payload)) {
            throw new InvalidArgumentException('Invalid JWT encoding.');
        }

        if (($header['alg'] ?? null) !== 'HS256' || ($header['typ'] ?? null) !== 'JWT') {
            throw new InvalidArgumentException('Unsupported JWT header or algorithm.');
        }

        $expectedSig = hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $this->getSigningKey(), true);
        if (!hash_equals($expectedSig, $signature)) {
            throw new InvalidArgumentException('Invalid JWT signature.');
        }

        $now = time();

        if (!isset($payload['exp']) || !is_numeric($payload['exp'])) {
            throw new InvalidArgumentException('JWT token is missing expiration claim.');
        }

        if ($now >= (int) $payload['exp']) {
            throw new InvalidArgumentException('JWT token has expired.');
        }

        if (isset($payload['nbf']) && is_numeric($payload['nbf']) && $now < (int) $payload['nbf']) {
            throw new InvalidArgumentException('JWT token is not yet valid.');
        }

        return $payload;
    }

    private function getSigningKey(): string
    {
        $secret = (string) (config('hyu_api.jwt_secret') ?: config('app.key', ''));

        if ($secret === '') {
            throw new RuntimeException('JWT signing secret is not configured.');
        }

        if (str_starts_with($secret, 'base64:')) {
            $decoded = base64_decode(substr($secret, 7), true);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }

        return $secret;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url segment in JWT.');
        }

        return $decoded;
    }
}

