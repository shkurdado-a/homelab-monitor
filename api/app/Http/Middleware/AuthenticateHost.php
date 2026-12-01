<?php

namespace App\Http\Middleware;

use App\Models\Host;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an agent by its host token: `Authorization: Bearer <token>`.
 *
 * The resolved host is put into the request attributes, not into the auth
 * guard: a host is not a user and must never pass a user-facing `auth` check.
 */
class AuthenticateHost
{
    public const string ATTRIBUTE = 'host';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        $host = $token === null || $token === ''
            ? null
            : Host::query()->where('token_hash', Host::hashToken($token))->first();

        if ($host === null) {
            // The same answer for a missing and a wrong token.
            return response()->json(['message' => 'Invalid host token.'], Response::HTTP_UNAUTHORIZED);
        }

        $request->attributes->set(self::ATTRIBUTE, $host);

        return $next($request);
    }

    public static function host(Request $request): Host
    {
        $host = $request->attributes->get(self::ATTRIBUTE);
        assert($host instanceof Host);

        return $host;
    }
}
