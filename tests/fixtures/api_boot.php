<?php

declare(strict_types=1);

use Velk\Api\ApiKernel;
use Velk\Api\ApiThrottle;
use Velk\App;
use Velk\Config;
use Velk\Models\ApiToken;
use Velk\Request;
use Velk\Response;

/**
 * Os endpoints da API pelo ApiKernel de verdade (a tabela de `routes()`),
 * num site do sib_boot() com a API ligada: token com as permissões dadas,
 * corpo JSON injetado, throttle falso. Compartilhado pelos testes de cada
 * recurso (itens, páginas, termos, opções, mídia, formulários).
 */

require_once __DIR__ . '/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('api_boot')) {
    final class ApiTestThrottle implements ApiThrottle
    {
        public function locked(string $ip): ?int
        {
            return null;
        }

        public function fail(string $ip): void
        {
        }
    }

    /**
     * Site do sib_boot() com a API ligada, a tabela de tokens e o catálogo
     * do painel em pt. `$site` recebe e devolve o site.json, para cada teste
     * declarar os tipos e campos de que precisa.
     *
     * @param ?\Closure(array): array $site
     */
    function api_boot(?\Closure $site = null): App
    {
        $app = sib_boot();
        $prop = new ReflectionProperty(Config::class, 'site');
        $values = $prop->getValue($app->config);
        $values['api'] = ['enabled' => true];
        if ($site !== null) {
            $values = $site($values);
        }
        $prop->setValue($app->config, $values);

        $root = dirname(__DIR__, 2);
        $env = new ReflectionProperty(Config::class, 'env');
        $envValues = $env->getValue($app->config);
        $envValues['paths']['core'] = $root . '/core';
        $env->setValue($app->config, $envValues);

        $app->db->query(
            'CREATE TABLE api_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT,
                token_hash TEXT NOT NULL UNIQUE, token_hint TEXT NOT NULL,
                permissions TEXT NOT NULL, expires_at TEXT, last_used_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )'
        );
        $app->adminI18n = new Velk\Admin\I18n($root . '/core/Admin/lang', 'pt', 'en');
        return $app;
    }

    /**
     * Um token com as permissões dadas; devolve o texto do token.
     *
     * @param array<string, list<string>> $permissions
     */
    function api_token(array $permissions): string
    {
        return ApiToken::create('Teste', null, $permissions, null)['plain'];
    }

    /**
     * Um pedido à API pelo kernel, em HTTPS. `$body` vira o JSON do corpo
     * (string passa como veio); `$query` é a query string já decodificada.
     * `$files` e `$post` são o `$_FILES` e o `$_POST` de um multipart;
     * `$server` acrescenta ou sobrescreve entradas do `$_SERVER`
     * (`CONTENT_TYPE`, `CONTENT_LENGTH`, cabeçalhos `HTTP_*`).
     */
    function api_call(
        string $method,
        string $path,
        string $token,
        mixed $body = null,
        array $query = [],
        array $files = [],
        array $post = [],
        array $server = []
    ): Response {
        $base = [
            'HTTP_HOST' => 'site.com',
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '203.0.113.5',
            'REQUEST_METHOD' => $method,
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ];
        $server += $base;
        $raw = $body === null ? null : (is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $kernel = new ApiKernel(new ApiTestThrottle(), static fn(): string => '2026-06-01 12:00:00', $raw);
        return $kernel->handle(new Request($method, '/api/v1' . $path, $query, $post, $files, $server, []), []);
    }

    /** O corpo JSON da resposta, conferindo o status. */
    function api_json(Response $r, int $status = 200): array
    {
        check_same($status, $r->getStatus(), 'status (corpo: ' . $r->getBody() . ')');
        check_same('no-store', $r->getHeader('Cache-Control'), 'Cache-Control');
        $decoded = json_decode($r->getBody(), true);
        check(is_array($decoded), 'corpo não é JSON: ' . $r->getBody());
        return $decoded;
    }

    /** O `error` de uma resposta de erro, conferindo status e code. */
    function api_error(Response $r, int $status, string $code): array
    {
        $body = api_json($r, $status);
        check_same($code, $body['error']['code'] ?? null, 'code');
        return $body['error'];
    }
}
