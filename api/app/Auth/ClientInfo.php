<?php

namespace App\Auth;

use Illuminate\Http\Request;

/** Who is asking for tokens. `X-Client: android` → refresh token in the body; otherwise the web app (cookie). */
final readonly class ClientInfo
{
    public function __construct(
        public string $client,
        public ?string $deviceName,
        public ?string $userAgent,
        public ?string $ip,
        public ?int $deviceId = null,
    ) {}

    public static function fromRequest(Request $request, ?string $deviceName = null): self
    {
        return new self(
            strtolower((string) $request->header('X-Client')) === 'android' ? 'android' : 'web',
            $deviceName,
            $request->userAgent(),
            $request->ip(),
        );
    }

    public function isAndroid(): bool
    {
        return $this->client === 'android';
    }

    public function withDevice(string $client, ?string $deviceName, ?int $deviceId = null): self
    {
        return new self($client, $deviceName, $this->userAgent, $this->ip, $deviceId);
    }
}
