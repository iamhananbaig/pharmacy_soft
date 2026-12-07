<?php

namespace App\Http\Controllers\Api;

use App\Auth\ClientInfo;
use App\Auth\IssuedTokens;
use App\Auth\TokenService;
use App\Http\Controllers\Controller;
use App\Http\Resources\MeResource;
use App\Http\Resources\SessionResource;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    public const REFRESH_COOKIE = 'refresh_token';

    private const COOKIE_PATH = '/api/v1/auth';

    public function __construct(private readonly TokenService $tokens) {}

    /**
     * Sign in. Web: refresh token as an HttpOnly cookie. Android (`X-Client: android`): in the body.
     *
     * @unauthenticated
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $email = strtolower(trim($data['email']));
        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            Activity::log('auth.failed', "Failed sign-in for {$email}", anonymous: true);
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }
        if (! $user->is_active) {
            return response()->json(['message' => 'Your account has been deactivated.'], 403);
        }

        $client = ClientInfo::fromRequest($request, $data['device_name'] ?? null);
        $user->forceFill(['last_login_at' => now()])->save();
        $tokens = $this->tokens->startSession($user, $client);
        Activity::log('auth.login', $user->name.' signed in'.($client->deviceName ? " on {$client->deviceName}" : ''), userId: $user->id);

        return $this->tokenResponse($client, $tokens, ['user' => new MeResource($user)]);
    }

    /**
     * New access token from the refresh token (cookie, or `refresh_token` in the body for Android).
     * The refresh token rotates; replaying an old one signs the whole session out.
     *
     * @unauthenticated
     */
    public function refresh(Request $request): JsonResponse
    {
        $client = ClientInfo::fromRequest($request);
        $raw = $client->isAndroid()
            ? $request->input('refresh_token')
            : ($request->cookie(self::REFRESH_COOKIE) ?? $request->input('refresh_token'));

        try {
            $tokens = $this->tokens->rotate(is_string($raw) ? $raw : null, $client);
        } catch (AuthenticationException $e) {
            $response = response()->json(['message' => $e->getMessage()], 401);

            return $client->isAndroid() ? $response : $response->withCookie($this->forgetCookie());
        }

        return $this->tokenResponse($client, $tokens);
    }

    /** Signs this device out (revokes its refresh token). */
    public function logout(Request $request): JsonResponse
    {
        if ($sid = $request->attributes->get('session_id')) {
            $this->tokens->revokeFamily($sid);
        }

        return response()->json(null, 204)->withCookie($this->forgetCookie());
    }

    public function me(Request $request): MeResource
    {
        return new MeResource($request->user());
    }

    /** Changes your own password. Every session is signed out; this one gets fresh tokens. */
    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }

        $client = ClientInfo::fromRequest($request);
        $tokens = DB::transaction(function () use ($user, $data, $client) {
            $user->update(['password' => $data['password']]);
            $user->signOutEverywhere();
            Activity::log('auth.password-changed', "{$user->name} changed their password", $user);

            return $this->tokens->startSession($user->fresh(), $client);
        });

        return $this->tokenResponse($client, $tokens, ['message' => 'Password changed. Other devices were signed out.']);
    }

    /** Your own active sessions (devices). */
    public function sessions(Request $request)
    {
        return SessionResource::collection(
            $request->user()->refreshTokens()->active()->latest('created_at')->get()
        );
    }

    /** Sign one of your own devices out. */
    public function revokeSession(Request $request, string $id): JsonResponse
    {
        abort_unless($request->user()->refreshTokens()->active()->where('family_id', $id)->exists(), 404);
        $this->tokens->revokeFamily($id);

        return response()->json(null, 204);
    }

    private function tokenResponse(ClientInfo $client, IssuedTokens $tokens, array $extra = []): JsonResponse
    {
        $body = [
            'access_token' => $tokens->accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $tokens->expiresIn,
            ...$extra,
        ];
        if ($client->isAndroid()) {
            return response()->json([
                ...$body,
                'refresh_token' => $tokens->refreshToken,
                'refresh_expires_at' => $tokens->refreshExpiresAt,
            ]);
        }

        return response()->json($body)->withCookie(new Cookie(
            self::REFRESH_COOKIE,
            $tokens->refreshToken,
            $tokens->refreshExpiresAt,
            self::COOKIE_PATH,
            null,
            config('jwt.cookie_secure'),
            true,
            false,
            Cookie::SAMESITE_STRICT,
        ));
    }

    private function forgetCookie(): Cookie
    {
        return new Cookie(self::REFRESH_COOKIE, '', 1, self::COOKIE_PATH, null, config('jwt.cookie_secure'), true, false, Cookie::SAMESITE_STRICT);
    }
}
