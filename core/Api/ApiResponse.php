<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\Response;

/**
 * As respostas da API. Toda uma leva `Cache-Control: no-store`: carregam
 * conteúdo lido com um token e não podem ficar em cache de borda.
 */
final class ApiResponse
{
    /** @param list<array<string, mixed>> $warnings  avisos que não impediram a gravação */
    public static function data(mixed $data, int $status = 200, array $warnings = []): Response
    {
        $body = ['data' => $data];
        if ($warnings !== []) {
            $body['warnings'] = $warnings;
        }
        return self::json($body, $status);
    }

    /** @param list<mixed> $rows */
    public static function list(array $rows, int $page, int $perPage, int $total): Response
    {
        return self::json([
            'data' => $rows,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ], 200);
    }

    public static function error(ApiError $e): Response
    {
        $error = ['code' => $e->errorCode, 'message' => $e->getMessage()];
        if ($e->fields !== []) {
            // Objeto sempre: uma chave numérica (`{"0": ...}`) viraria lista no JSON.
            $error['fields'] = (object) $e->fields;
        }
        $response = self::json(['error' => $error], $e->status);
        if ($e->retryAfter !== null) {
            $response->header('Retry-After', (string) $e->retryAfter);
        }
        if ($e->allow !== []) {
            $response->header('Allow', implode(', ', $e->allow));
        }
        return $response;
    }

    public static function noContent(): Response
    {
        return (new Response())->status(204)->header('Cache-Control', 'no-store');
    }

    /**
     * Como o Response::json do painel, mas sem corpo vazio com o status
     * pretendido quando a codificação falha: UTF-8 inválido vira U+FFFD, e
     * qualquer outra falha (NAN, INF, profundidade) lança JsonException, que
     * o ApiKernel responde como 500.
     */
    private static function json(array $body, int $status): Response
    {
        $encoded = json_encode(
            $body,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        return (new Response())
            ->status($status)
            ->header('Content-Type', 'application/json; charset=UTF-8')
            ->header('Cache-Control', 'no-store')
            ->body($encoded);
    }
}
