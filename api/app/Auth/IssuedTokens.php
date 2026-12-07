<?php

namespace App\Auth;

use Carbon\CarbonInterface;

final readonly class IssuedTokens
{
    public function __construct(
        public string $accessToken,
        public int $expiresIn,
        public string $refreshToken,
        public CarbonInterface $refreshExpiresAt,
        public string $sessionId,
    ) {}
}
