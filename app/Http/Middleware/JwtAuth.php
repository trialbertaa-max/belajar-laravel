<?php

namespace App\Http\Middleware;

use App\Services\JwtService;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class JwtAuth
{
    public function __construct(private readonly JwtService $jwtService) {}

    /**
     * Validate short-lived Authorization: Bearer <jwt> tokens on /api/v1/* routes.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (!is_string($token) || trim($token) === '') {
            $message = $request->header('X-API-Key')
                ? 'Unauthorized. Exchange your API key at POST /api/v1/auth/token for a short-lived Authorization: Bearer <jwt> token.'
                : 'Unauthorized. Provide a valid Authorization: Bearer <jwt> token.';

            return response()->json([
                'status'  => 'error',
                'message' => $message,
            ], 401);
        }

        try {
            $claims = $this->jwtService->verifyToken($token);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 401);
        } catch (RuntimeException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 503);
        }

        $request->attributes->set('jwt_claims', $claims);

        return $next($request);
    }
}

