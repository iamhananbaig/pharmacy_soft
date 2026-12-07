<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** An active session (the live refresh token of a family). @mixin \App\Models\RefreshToken */
class SessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->family_id,
            'client' => $this->client,
            'device_name' => $this->device_name,
            'user_agent' => $this->user_agent,
            'ip' => $this->ip,
            'started_at' => $this->session_started_at,
            'last_used_at' => $this->last_used_at,
            'current' => $this->family_id === $request->attributes->get('session_id'),
        ];
    }
}
