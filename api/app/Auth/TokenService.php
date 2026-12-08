<?php

namespace App\Auth;

use App\Models\RefreshToken;
use App\Models\User;
use App\Support\Activity;
use Carbon\CarbonInterface;
use Firebase\JWT\JWT;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Issues access tokens (JWT, short-lived) and refresh tokens (opaque, rotated).
 *
 * A session is a refresh-token *family*. Each refresh revokes the presented token and
 * issues the next one in the same family. If a token that was already rotated is
 * presented again, someone copied it: the whole family is revoked.
 */
class TokenService
{
    /** New session for a user who just proved who they are. */
    public function startSession(User $user, ClientInfo $client): IssuedTokens
    {
        return $this->issue(
            $user,
            $client,
            (string) Str::uuid(),
            now(),
            now()->addDays(config('jwt.refresh_max_days')),
        )[0];
    }

    /** @throws AuthenticationException when the token is unknown, expired, revoked or reused */
    public function rotate(?string $rawToken, ClientInfo $client): IssuedTokens
    {
        if (! $rawToken) {
            throw new AuthenticationException('Your session has expired. Please sign in again.');
        }

        $result = DB::transaction(function () use ($rawToken, $client) {
            $current = RefreshToken::where('token_hash', hash('sha256', $rawToken))->lockForUpdate()->first();
            if (! $current) {
                return 'invalid';
            }
            if ($current->revoked_at) {
                if ($current->replaced_by_id) {
                    $this->revokeFamily($current->family_id);

                    return ['reuse', $current->user_id];
                }

                return 'invalid';
            }
            $user = $current->user;
            if ($current->expires_at->isPast() || $current->family_expires_at->isPast() || ! $user->is_active
                || ($current->device_id && ! $current->device?->is_active)) {
                return 'invalid';
            }

            [$tokens, $next] = $this->issue(
                $user,
                $client->withDevice($current->client, $current->device_name, $current->device_id),
                $current->family_id,
                $current->session_started_at,
                $current->family_expires_at,
            );
            $current->update(['revoked_at' => now(), 'last_used_at' => now(), 'replaced_by_id' => $next->id]);

            return $tokens;
        });

        if ($result instanceof IssuedTokens) {
            return $result;
        }
        if (is_array($result)) {
            Activity::log('auth.refresh-reuse', 'A refresh token was reused; the session was signed out', userId: $result[1]);
        }

        throw new AuthenticationException('Your session has expired. Please sign in again.');
    }

    public function revokeFamily(string $familyId): void
    {
        RefreshToken::where('family_id', $familyId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** @return array{0: IssuedTokens, 1: RefreshToken} */
    private function issue(User $user, ClientInfo $client, string $familyId, CarbonInterface $startedAt, CarbonInterface $familyExpiresAt): array
    {
        $refreshToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $sliding = now()->addDays(config('jwt.refresh_ttl_days'));
        $expiresAt = $sliding->lt($familyExpiresAt) ? $sliding : $familyExpiresAt;

        $row = RefreshToken::create([
            'user_id' => $user->id,
            'family_id' => $familyId,
            'token_hash' => hash('sha256', $refreshToken),
            'client' => $client->client,
            'device_id' => $client->deviceId,
            'device_name' => $client->deviceName ? mb_substr($client->deviceName, 0, 100) : null,
            'user_agent' => $client->userAgent ? mb_substr($client->userAgent, 0, 255) : null,
            'ip' => $client->ip,
            'session_started_at' => $startedAt,
            'last_used_at' => now(),
            'expires_at' => $expiresAt,
            'family_expires_at' => $familyExpiresAt,
        ]);

        $ttl = config('jwt.access_ttl');
        $accessToken = JWT::encode([
            'sub' => $user->id,
            'tv' => $user->token_version,
            'sid' => $familyId,
            'iat' => time(),
            'exp' => time() + $ttl,
        ], config('jwt.secret'), 'HS256');

        return [new IssuedTokens($accessToken, $ttl, $refreshToken, $expiresAt, $familyId), $row];
    }
}
