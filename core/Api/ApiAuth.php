<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\Models\ApiToken;

/**
 * Autenticação da API: só pelo token. A sessão do painel e os cookies nunca
 * entram aqui.
 */
final class ApiAuth
{
    public function __construct(private readonly ApiThrottle $throttle)
    {
    }

    /**
     * IP travado é 429 sem nem olhar o token. Sem token, token de outro
     * formato, errado, revogado ou expirado: a mesma resposta 401, e conta
     * uma falha para o IP.
     */
    public function authenticate(ApiRequest $r, string $ip, string $now): ApiToken
    {
        $retryAfter = $this->throttle->locked($ip);
        if ($retryAfter !== null) {
            throw ApiError::tooManyAttempts($retryAfter);
        }

        $plain = $r->token();
        $token = $plain !== null && str_starts_with($plain, ApiToken::PREFIX)
            ? ApiToken::findActiveByPlain($plain, $now)
            : null;
        if ($token === null) {
            $this->throttle->fail($ip);
            throw ApiError::unauthorized();
        }

        $token->touch($now);
        return $token;
    }
}
