<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\Services\RateLimiterService;

/** 30 tokens inválidos em 10 minutos travam o IP. Token válido não conta. */
final class RateLimitedApiThrottle implements ApiThrottle
{
    private RateLimiterService $limiter;

    public function __construct()
    {
        $this->limiter = new RateLimiterService('api_token_ip', 10, 30);
    }

    public function locked(string $ip): ?int
    {
        $lock = $this->limiter->checkLock($ip);
        return $lock['locked'] ? $lock['retry_after_seconds'] : null;
    }

    public function fail(string $ip): void
    {
        $this->limiter->record($ip);
    }
}
