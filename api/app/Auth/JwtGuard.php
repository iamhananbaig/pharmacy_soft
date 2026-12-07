<?php

namespace App\Auth;

use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Throwable;

/**
 * The `jwt` guard (registered in AppServiceProvider with Auth::viaRequest).
 *
 * The user is reloaded on every request — permissions are never trusted from the
 * token — and a token whose `tv` no longer matches users.token_version is rejected,
 * so deactivation and password changes sign people out immediately.
 */
class JwtGuard
{
    public function __invoke(Request $request): ?User
    {
        $token = $request->bearerToken();
        if (! $token) {
            return null;
        }

        try {
            $claims = JWT::decode($token, new Key(config('jwt.secret'), 'HS256'));
        } catch (Throwable) {
            return null;
        }

        $user = User::with('branches')->find($claims->sub ?? 0);
        if (! $user || ! $user->is_active || $user->token_version !== ($claims->tv ?? -1)) {
            return null;
        }

        // Session id (refresh-token family) for logout / "this device".
        $request->attributes->set('session_id', $claims->sid ?? null);

        return $user;
    }
}
