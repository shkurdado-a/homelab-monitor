<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Session login for the dashboard (Sanctum SPA authentication): no token is
 * handed to JavaScript, the browser keeps an HttpOnly cookie.
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        // A session exists only for requests coming from the dashboard's own
        // origin. Anything else has nowhere to keep a login.
        abort_unless($request->hasSession(), 400, 'Log in from the dashboard: this endpoint needs its session cookie.');

        if (! Auth::guard('web')->attempt($credentials, remember: true)) {
            throw ValidationException::withMessages(['email' => 'The email or password is incorrect.']);
        }

        // A new session id after login: one planted before it is worthless.
        $request->session()->regenerate();

        return $this->user($request);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->user($request);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->noContent();
    }

    private function user(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]]);
    }
}
