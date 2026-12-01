<?php

declare(strict_types=1);

namespace Velk\Api;

/**
 * Limite de tokens inválidos por IP. Interface porque o limitador de verdade
 * (RateLimiterService) usa SQL do MySQL; os testes usam um falso.
 */
interface ApiThrottle
{
    /** Segundos até o IP poder tentar de novo, ou null se não está travado. */
    public function locked(string $ip): ?int;

    /** Registra uma tentativa com token inválido. */
    public function fail(string $ip): void;
}
