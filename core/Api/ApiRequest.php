<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\PublicCsp;
use Velk\Request;

/**
 * O pedido visto pela API: token, corpo JSON, paginação e as regras de
 * transporte (TLS, host local). Embrulha o Request do site sem mudá-lo.
 */
final class ApiRequest
{
    /**
     * Teto de `?page=`: sem ele, `(page - 1) * per_page` passa do inteiro
     * do PHP e vira TypeError (500) no LIMIT/OFFSET.
     */
    public const MAX_PAGE = 1_000_000;

    private ?string $body = null;

    public function __construct(public readonly Request $request)
    {
    }

    /** Cópia com o corpo dado no lugar de `php://input` (testes). */
    public function withBody(string $body): self
    {
        $clone = clone $this;
        $clone->body = $body;
        return $clone;
    }

    /**
     * O corpo como objeto JSON. Vazio, inválido ou outra coisa que não um
     * objeto (lista, texto, número) é 422 `invalid_json`.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        $this->body ??= (string) file_get_contents('php://input');
        $raw = ltrim($this->body);
        // JSON válido que começa com `{` é sempre objeto; `{}` decodifica
        // para [] e continua valendo.
        $decoded = str_starts_with($raw, '{') ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw ApiError::invalidJson();
        }
        return $decoded;
    }

    /**
     * O token, na ordem: `Authorization: Bearer`, o mesmo cabeçalho que o
     * Apache repassa como `REDIRECT_HTTP_AUTHORIZATION` quando descarta o
     * original, e `X-Velk-Token`.
     */
    public function token(): ?string
    {
        $server = $this->request->server;
        foreach ([$server['HTTP_AUTHORIZATION'] ?? null, $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null] as $header) {
            if (is_string($header) && preg_match('/^\s*bearer\s+(\S+)\s*$/i', $header, $m) === 1) {
                return $m[1];
            }
        }
        $token = trim((string) ($this->request->headers['x-velk-token'] ?? ''));
        return $token !== '' ? $token : null;
    }

    public function page(): int
    {
        return min(self::MAX_PAGE, max(1, $this->intQuery('page') ?? 1));
    }

    public function perPage(): int
    {
        return min(100, max(1, $this->intQuery('per_page') ?? 20));
    }

    /** A mesma regra do PublicCsp (e do Session): HTTPS direto ou atrás de proxy. */
    public function isSecure(): bool
    {
        return PublicCsp::isHttps($this->request);
    }

    /** Host de desenvolvimento, onde a API aceita HTTP sem TLS. */
    public function isLocalHost(): bool
    {
        $host = strtolower(trim((string) ($this->request->server['HTTP_HOST'] ?? '')));
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $host, $m) === 1) {
            $host = $m[1]; // IPv6: [::1]:8080
        } else {
            $host = (string) preg_replace('/:\d+$/', '', $host);
        }
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }

    /** Inteiro da query string, ou null se ausente ou não numérico. */
    private function intQuery(string $key): ?int
    {
        $value = $this->request->query[$key] ?? null;
        if (!is_string($value) || preg_match('/^\s*-?\d+\s*$/', $value) !== 1) {
            return null;
        }
        return (int) $value;
    }
}
