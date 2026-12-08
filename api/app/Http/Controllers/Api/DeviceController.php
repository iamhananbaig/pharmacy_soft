<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Setting;
use App\Support\Activity;
use Illuminate\Http\Request;

/** Phones / handhelds running the Android app (`devices:manage`), and the public update info. */
class DeviceController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));

        return Device::with(['branch:id,code,name', 'lastUser:id,name'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('model', 'like', "%{$search}%")))
            ->orderByDesc('is_active')->orderByDesc('last_seen_at')
            ->get()
            ->map(fn (Device $d) => $this->row($d));
    }

    /** `{ name?, branch_id? (null = any branch), is_active? }` — blocking signs the device out. */
    public function update(Request $request, Device $device): array
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $before = $device->only(array_keys($data));
        $device->update($data);
        if (array_key_exists('is_active', $data) && ! $data['is_active']) {
            $device->signOut();
        }
        if ($device->wasChanged()) {
            $what = ! $device->is_active && $device->wasChanged('is_active') ? 'blocked' : ($device->wasChanged('is_active') ? 'unblocked' : 'changed');
            Activity::log("device.{$what}", "Device “{$device->name}” {$what}", $device, ['before' => $before, 'after' => $device->only(array_keys($data))]);
        }

        return $this->row($device->load(['branch:id,code,name', 'lastUser:id,name']));
    }

    /**
     * What the Android app offers as an update (the `android` setting).
     *
     * @unauthenticated
     */
    public function appInfo(): array
    {
        $s = Setting::get('android');

        return collect(['latest_version', 'download_url', 'sha256', 'notes', 'min_version'])
            ->mapWithKeys(fn ($k) => [$k => $s[$k] !== '' ? $s[$k] : null])->all();
    }

    private function row(Device $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'platform' => $d->platform,
            'model' => $d->model,
            'os_version' => $d->os_version,
            'app_version' => $d->app_version,
            'branch' => $d->branch ? ['id' => $d->branch->id, 'code' => $d->branch->code, 'name' => $d->branch->name] : null,
            'last_user' => $d->lastUser ? ['id' => $d->lastUser->id, 'name' => $d->lastUser->name] : null,
            'last_seen_at' => $d->last_seen_at?->toIso8601String(),
            'last_ip' => $d->last_ip,
            'is_active' => $d->is_active,
            'sessions' => $d->refreshTokens()->active()->distinct()->count('family_id'),
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }
}
