<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\JwtService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private readonly JwtService $jwtService) {}

    /**
     * Exchange a configured API key (X-API-Key header or body.api_key) for a time-limited Bearer JWT.
     */
    public function token(Request $request): JsonResponse
    {
        $configuredKeys = config('hyu_api.keys', []);
        if (empty($configuredKeys)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'API access is disabled because HYU_API_KEYS is not configured on the server.',
            ], 503);
        }

        $validated = $request->validate([
            'api_key'   => 'nullable|string|max:255',
            'client_id' => 'nullable|string|max:100|regex:/^[A-Za-z0-9_\-\.]+$/',
        ]);

        $providedKey = $this->extractApiKey($request, $validated['api_key'] ?? null);
        if ($providedKey === null || $providedKey === '') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized. Provide a valid API key via X-API-Key header or api_key body field.',
            ], 401);
        }

        $matched = false;
        foreach ($configuredKeys as $validKey) {
            if (is_string($validKey) && $validKey !== '' && hash_equals($validKey, $providedKey)) {
                $matched = true;
                break;
            }
        }

        if (!$matched) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized. Invalid API key.',
            ], 401);
        }

        $subject = !empty($validated['client_id'])
            ? trim($validated['client_id'])
            : 'client_' . substr(hash('sha256', $providedKey), 0, 12);

        $issued = $this->jwtService->issueToken($subject);

        return response()->json([
            'status'       => 'success',
            'token_type'   => $issued['token_type'],
            'access_token' => $issued['access_token'],
            'expires_in'   => $issued['expires_in'],
            'expires_at'   => $issued['expires_at'],
            'subject'      => $subject,
        ]);
    }

    /**
     * Return claims for the currently authenticated Bearer JWT.
     */
    public function me(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $claims */
        $claims = $request->attributes->get('jwt_claims', []);

        return response()->json([
            'status'     => 'success',
            'subject'    => $claims['sub'] ?? null,
            'issuer'     => $claims['iss'] ?? null,
            'token_id'   => $claims['jti'] ?? null,
            'issued_at'  => isset($claims['iat']) ? date(DATE_ATOM, (int) $claims['iat']) : null,
            'expires_at' => isset($claims['exp']) ? date(DATE_ATOM, (int) $claims['exp']) : null,
        ]);
    }

    /**
     * Issue a fresh Bearer JWT for an already-authenticated, non-expired token.
     */
    public function refresh(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $claims */
        $claims  = $request->attributes->get('jwt_claims', []);
        $subject = (string) ($claims['sub'] ?? 'client');

        $issued = $this->jwtService->issueToken($subject);

        return response()->json([
            'status'       => 'success',
            'token_type'   => $issued['token_type'],
            'access_token' => $issued['access_token'],
            'expires_in'   => $issued['expires_in'],
            'expires_at'   => $issued['expires_at'],
            'subject'      => $subject,
        ]);
    }

    private function extractApiKey(Request $request, ?string $bodyKey): ?string
    {
        $headerKey = $request->header('X-API-Key');
        if (is_string($headerKey) && trim($headerKey) !== '') {
            return trim($headerKey);
        }

        if (is_string($bodyKey) && trim($bodyKey) !== '') {
            return trim($bodyKey);
        }

        return null;
    }
}

