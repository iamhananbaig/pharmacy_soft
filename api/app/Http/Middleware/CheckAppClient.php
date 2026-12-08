<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every API request from the Android app (`X-Client: android`):
 * - `X-App-Version` below the `android.min_version` setting → 426 with where to get the update;
 * - `X-Device-Id` of a blocked device → 403 (`code: device_blocked`);
 * - otherwise the device is put on the request (`device` attribute) and its last-seen time
 *   is refreshed (at most once a minute).
 * The web app passes straight through.
 */
class CheckAppClient
{
    public function handle(Request $request, Closure $next): Response
    {
        if (strtolower((string) $request->header('X-Client')) !== 'android' || $request->is('api/v1/app/*')) {
            return $next($request);
        }

        $android = Setting::get('android');
        $version = trim((string) $request->header('X-App-Version'));
        if ($android['min_version'] !== '' && ($version === '' || version_compare($version, $android['min_version'], '<'))) {
            return response()->json([
                'message' => "This app is too old. Install version {$android['min_version']} or newer.",
                'code' => 'upgrade_required',
                'min_version' => $android['min_version'],
                'latest_version' => $android['latest_version'] ?: null,
                'download_url' => $android['download_url'] ?: null,
                'sha256' => $android['sha256'] ?: null,
            ], 426);
        }

        $uuid = trim((string) $request->header('X-Device-Id'));
        if ($uuid !== '' && $device = Device::where('uuid', $uuid)->first()) {
            if (! $device->is_active) {
                return response()->json(['message' => 'This device has been blocked. Ask an admin.', 'code' => 'device_blocked'], 403);
            }
            if (! $device->last_seen_at || $device->last_seen_at->lt(now()->subMinute()) || ($version !== '' && $device->app_version !== $version)) {
                $device->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip(), 'app_version' => $version ?: $device->app_version])->saveQuietly();
            }
            $request->attributes->set('device', $device);
        }

        return $next($request);
    }
}
