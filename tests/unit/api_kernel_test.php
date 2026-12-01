<?php

declare(strict_types=1);

use Velk\Api\ApiContext;
use Velk\Api\ApiError;
use Velk\Api\ApiKernel;
use Velk\Api\ApiRequest;
use Velk\Api\ApiResponse;
use Velk\Api\ApiRouter;
use Velk\Api\ApiThrottle;
use Velk\App;
use Velk\Config;
use Velk\Models\ApiToken;
use Velk\Request;
use Velk\Response;
use Velk\Router;
use Velk\Services\ValidationException;

/**
 * Núcleo HTTP da API REST: autenticação por token, HTTPS, roteamento, corpo
 * JSON e o formato dos erros. Tudo pelo ApiKernel, com throttle falso,
 * relógio fixo, corpo injetado e rotas de teste.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('apk_boot')) {
    final class ApkFakeThrottle implements ApiThrottle
    {
        /** @var list<string> */
        public array $fails = [];
        /** @var list<string> */
        public array $checked = [];

        public function __construct(public ?int $lockedFor = null)
        {
        }

        public function locked(string $ip): ?int
        {
            $this->checked[] = $ip;
            return $this->lockedFor;
        }

        public function fail(string $ip): void
        {
            $this->fails[] = $ip;
        }
    }

    define('APK_NOW', '2026-06-01 12:00:00');

    /** Site com a API ligada, tabela de tokens e o catálogo do painel em pt. */
    function apk_boot(bool $apiEnabled = true): App
    {
        $app = sib_boot();
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $site['api'] = ['enabled' => $apiEnabled];
        $prop->setValue($app->config, $site);

        $app->db->query(
            'CREATE TABLE api_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT,
                token_hash TEXT NOT NULL UNIQUE, token_hint TEXT NOT NULL,
                permissions TEXT NOT NULL, expires_at TEXT, last_used_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )'
        );
        $app->adminI18n = new Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
        return $app;
    }

    /** Texto do catálogo pt do painel. */
    function apk_msg(string $key): string
    {
        static $pt = null;
        $pt ??= require dirname(__DIR__, 2) . '/core/Admin/lang/pt.php';
        return $pt[$key] ?? throw new RuntimeException("chave {$key} ausente do pt.php");
    }

    /** @param array<string, mixed> $server */
    function apk_request(string $method, string $path, array $server = [], array $cookies = [], array $query = []): Request
    {
        $server += ['HTTP_HOST' => 'site.com', 'HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.5', 'REQUEST_METHOD' => $method];
        return new Request($method, $path, $query, [], [], $server, $cookies);
    }

    function apk_bearer(string $plain): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain];
    }

    /** Rotas de teste: GET/HEAD /ping, POST /echo, GET /boom, GET /invalid, GET /items/{id:\d+}. */
    function apk_router(): ApiRouter
    {
        $r = new ApiRouter();
        $r->add('GET', '/ping', fn(ApiContext $ctx, array $p) => ApiResponse::data(['token' => $ctx->token->id]));
        $r->add('POST', '/echo', fn(ApiContext $ctx, array $p) => ApiResponse::data($ctx->request->json()));
        $r->add('GET', '/boom', function () {
            throw new RuntimeException('SQLSTATE segredo interno');
        });
        $r->add('GET', '/invalid', function () {
            throw new ValidationException(['title' => 'Título obrigatório.']);
        });
        $r->add('GET', '/items/{id:\d+}', fn(ApiContext $ctx, array $p) => ApiResponse::data(['id' => $p['id']]));
        $r->add('PATCH', '/items/{id:\d+}', fn(ApiContext $ctx, array $p) => ApiResponse::noContent());
        return $r;
    }

    function apk_kernel(?ApkFakeThrottle $throttle = null, ?string $body = null): ApiKernel
    {
        return new ApiKernel(
            throttle: $throttle ?? new ApkFakeThrottle(),
            clock: fn() => APK_NOW,
            body: $body,
            router: apk_router(),
        );
    }

    /**
     * O corpo JSON de uma resposta, conferindo o que vale para toda resposta
     * da API: `Cache-Control: no-store` e JSON no Content-Type.
     */
    function apk_json(Response $r): array
    {
        check_same('no-store', $r->getHeader('Cache-Control'), 'Cache-Control');
        check(str_starts_with((string) $r->getHeader('Content-Type'), 'application/json'), 'Content-Type não é JSON: ' . $r->getHeader('Content-Type'));
        $decoded = json_decode($r->getBody(), true);
        check(is_array($decoded), 'corpo não é JSON: ' . $r->getBody());
        return $decoded;
    }

    function apk_error(Response $r, int $status, string $code): array
    {
        check_same($status, $r->getStatus(), 'status');
        $body = apk_json($r);
        check_same($code, $body['error']['code'] ?? null, 'code');
        return $body['error'];
    }

    /** `$fn` com o error_log do PHP num arquivo; devolve o que foi registrado. */
    function apk_log(callable $fn): string
    {
        $file = tempnam(sys_get_temp_dir(), 'velk_api_log_');
        $old = ini_set('error_log', $file);
        try {
            $fn();
        } finally {
            ini_set('error_log', $old === false ? '' : $old);
        }
        $out = (string) file_get_contents($file);
        @unlink($file);
        return $out;
    }
}

// ─── Autenticação ──────────────────────────────────────────────────────

test('ApiKernel: sem token dá 401 invalid_token em JSON, com a mensagem do catálogo', function () {
    apk_boot();
    $throttle = new ApkFakeThrottle();
    $r = apk_kernel($throttle)->handle(apk_request('GET', '/api/v1/ping'), []);
    $err = apk_error($r, 401, 'invalid_token');
    check_same(apk_msg('api.error.invalid_token'), $err['message']);
    check(!array_key_exists('fields', $err), 'fields só quando há');
    check_same(['203.0.113.5'], $throttle->fails);
});

test('ApiKernel: token errado ou sem o prefixo dá 401 com a mesma mensagem e conta a falha', function () {
    apk_boot();
    ApiToken::create('A', null, [], null);
    $throttle = new ApkFakeThrottle();
    $wrong = apk_kernel($throttle)->handle(apk_request('GET', '/api/v1/ping', apk_bearer(ApiToken::generatePlain())), []);
    $noPrefix = apk_kernel($throttle)->handle(apk_request('GET', '/api/v1/ping', apk_bearer('abc123')), []);
    check_same(apk_msg('api.error.invalid_token'), apk_error($wrong, 401, 'invalid_token')['message']);
    check_same(apk_msg('api.error.invalid_token'), apk_error($noPrefix, 401, 'invalid_token')['message']);
    check_same(2, count($throttle->fails));
});

test('ApiKernel: token expirado dá 401', function () {
    apk_boot();
    $t = ApiToken::create('A', null, [], '2026-05-31 00:00:00');
    $r = apk_kernel()->handle(apk_request('GET', '/api/v1/ping', apk_bearer($t['plain'])), []);
    check_same(apk_msg('api.error.invalid_token'), apk_error($r, 401, 'invalid_token')['message']);
});

test('ApiKernel: IP travado dá 429 com Retry-After, mesmo com token válido, sem contar falha', function () {
    apk_boot();
    $t = ApiToken::create('A', null, [], null);
    $throttle = new ApkFakeThrottle(lockedFor: 120);
    $r = apk_kernel($throttle)->handle(apk_request('GET', '/api/v1/ping', apk_bearer($t['plain'])), []);
    check_same(apk_msg('api.error.too_many_attempts'), apk_error($r, 429, 'too_many_attempts')['message']);
    check_same('120', $r->getHeader('Retry-After'));
    check_same([], $throttle->fails);
    check_same(null, ApiToken::find($t['token']->id)->lastUsedAt, 'token travado não marca uso');
});

test('ApiKernel: sucesso marca o uso do token com o relógio e não conta falha', function () {
    apk_boot();
    $t = ApiToken::create('A', null, [], null);
    $throttle = new ApkFakeThrottle();
    $r = apk_kernel($throttle)->handle(apk_request('GET', '/api/v1/ping', apk_bearer($t['plain'])), []);
    check_same(200, $r->getStatus());
    check_same(['data' => ['token' => $t['token']->id]], apk_json($r));
    check_same(APK_NOW, ApiToken::find($t['token']->id)->lastUsedAt);
    check_same([], $throttle->fails);
});

test('ApiKernel (Foco 4): token por X-Velk-Token, REDIRECT_HTTP_AUTHORIZATION e "bearer" minúsculo com espaços', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $variants = [
        'X-Velk-Token' => ['HTTP_X_VELK_TOKEN' => $plain],
        'REDIRECT_HTTP_AUTHORIZATION' => ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . $plain],
        'bearer minúsculo' => ['HTTP_AUTHORIZATION' => 'bearer   ' . $plain . '  '],
        'Basic não tapa o X-Velk-Token' => ['HTTP_AUTHORIZATION' => 'Basic dXNlcjpwYXNz', 'HTTP_X_VELK_TOKEN' => $plain],
    ];
    foreach ($variants as $label => $server) {
        $r = apk_kernel()->handle(apk_request('GET', '/api/v1/ping', $server), []);
        check_same(200, $r->getStatus(), $label);
    }
});

test('ApiRequest::token: Authorization antes de REDIRECT_HTTP_AUTHORIZATION antes de X-Velk-Token', function () {
    $req = fn(array $s) => new ApiRequest(apk_request('GET', '/api/v1/ping', $s));
    check_same('velk_a', $req(['HTTP_AUTHORIZATION' => 'Bearer velk_a', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer velk_b', 'HTTP_X_VELK_TOKEN' => 'velk_c'])->token());
    check_same('velk_b', $req(['REDIRECT_HTTP_AUTHORIZATION' => 'BEARER velk_b', 'HTTP_X_VELK_TOKEN' => 'velk_c'])->token());
    check_same('velk_c', $req(['HTTP_X_VELK_TOKEN' => '  velk_c '])->token());
    check_same(null, $req([])->token());
    check_same(null, $req(['HTTP_AUTHORIZATION' => 'Bearer   '])->token());
});

test('ApiKernel: cookie de sessão sem token dá 401 (a sessão do painel não autentica)', function () {
    apk_boot();
    $r = apk_kernel()->handle(apk_request('GET', '/api/v1/ping', [], ['velk_session' => 'abc123', 'PHPSESSID' => 'abc123']), []);
    apk_error($r, 401, 'invalid_token');
});

// ─── HTTPS ─────────────────────────────────────────────────────────────

test('ApiKernel: HTTP sem TLS fora de host local dá 403 https_required, antes de olhar o token', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $throttle = new ApkFakeThrottle();
    $r = apk_kernel($throttle)->handle(apk_request('GET', '/api/v1/ping', apk_bearer($plain) + ['HTTPS' => 'off']), []);
    check_same(apk_msg('api.error.https_required'), apk_error($r, 403, 'https_required')['message']);
    check_same([], $throttle->checked, 'nem consulta o throttle');

    $noVar = apk_request('GET', '/api/v1/ping', apk_bearer($plain));
    unset($noVar->server['HTTPS']);
    apk_error(apk_kernel()->handle($noVar, []), 403, 'https_required');
});

test('ApiKernel: host local sem TLS e X-Forwarded-Proto https passam', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $cases = [
        'site.test' => ['HTTP_HOST' => 'site.test', 'HTTPS' => 'off'],
        'localhost:8080' => ['HTTP_HOST' => 'localhost:8080', 'HTTPS' => 'off'],
        'X-Forwarded-Proto' => ['HTTP_HOST' => 'site.com', 'HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https'],
    ];
    foreach ($cases as $label => $server) {
        $r = apk_kernel()->handle(apk_request('GET', '/api/v1/ping', apk_bearer($plain) + $server), []);
        check_same(200, $r->getStatus(), $label);
    }
});

test('ApiRequest::isLocalHost: localhost, loopback, *.test e *.localhost, com ou sem porta', function () {
    $local = fn(string $host) => (new ApiRequest(apk_request('GET', '/', ['HTTP_HOST' => $host])))->isLocalHost();
    foreach (['localhost', 'LOCALHOST:80', '127.0.0.1', '127.0.0.1:8000', '[::1]', '[::1]:8080', 'velk.test', 'a.b.localhost:3000'] as $h) {
        check($local($h), "{$h} é local");
    }
    foreach (['site.com', 'test', 'mytest.com', 'localhost.com', 'site.test.com', '127.0.0.2', ''] as $h) {
        check(!$local($h), "{$h} não é local");
    }
});

// ─── Roteamento ────────────────────────────────────────────────────────

test('ApiKernel: rota desconhecida dá 404 JSON; método errado dá 405 com Allow; HEAD vale como GET', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $k = apk_kernel();

    $nf = $k->handle(apk_request('GET', '/api/v1/nada', apk_bearer($plain)), []);
    check_same(apk_msg('api.error.not_found'), apk_error($nf, 404, 'not_found')['message']);
    apk_error($k->handle(apk_request('GET', '/api/v1/items/abc', apk_bearer($plain)), []), 404, 'not_found');

    $na = $k->handle(apk_request('DELETE', '/api/v1/items/7', apk_bearer($plain)), []);
    check_same(apk_msg('api.error.method_not_allowed'), apk_error($na, 405, 'method_not_allowed')['message']);
    check_same('GET, PATCH', $na->getHeader('Allow'));

    $head = $k->handle(apk_request('HEAD', '/api/v1/items/7', apk_bearer($plain)), []);
    check_same(200, $head->getStatus());
    check_same(['data' => ['id' => '7']], apk_json($head));

    $root = $k->handle(apk_request('GET', '/api/v1', apk_bearer($plain)), []);
    apk_error($root, 404, 'not_found');
});

test('ApiKernel: sem token, rota desconhecida dá 401 e não 404 (autentica antes de rotear)', function () {
    apk_boot();
    apk_error(apk_kernel()->handle(apk_request('GET', '/api/v1/nada'), []), 401, 'invalid_token');
});

// ─── Corpo JSON (Foco 3) ───────────────────────────────────────────────

test('ApiKernel (Foco 3): corpo {x, [1,2] e vazio num POST dão 422 invalid_json', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    foreach (['{x', '[1,2]', '', '   ', '"texto"', '12', 'null'] as $body) {
        $r = apk_kernel(body: $body)->handle(apk_request('POST', '/api/v1/echo', apk_bearer($plain)), []);
        $err = apk_error($r, 422, 'invalid_json');
        check_same(apk_msg('api.error.invalid_json'), $err['message'], "corpo " . var_export($body, true));
    }
});

test('ApiKernel: corpo objeto JSON chega ao handler, com acento intacto na saída', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $r = apk_kernel(body: '{"título": "Ação/1", "n": [1, 2]}')->handle(apk_request('POST', '/api/v1/echo', apk_bearer($plain)), []);
    check_same(200, $r->getStatus());
    check_same('{"data":{"título":"Ação/1","n":[1,2]}}', $r->getBody());

    $empty = apk_kernel(body: '{}')->handle(apk_request('POST', '/api/v1/echo', apk_bearer($plain)), []);
    check_same(200, $empty->getStatus(), 'objeto vazio é válido');
});

// ─── Erros dos handlers ────────────────────────────────────────────────

test('ApiKernel: exceção qualquer no handler dá 500 server_error sem a mensagem interna, que vai para o log', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $r = null;
    $log = apk_log(function () use (&$r, $plain) {
        $r = apk_kernel()->handle(apk_request('GET', '/api/v1/boom', apk_bearer($plain)), []);
    });
    $err = apk_error($r, 500, 'server_error');
    check_same(apk_msg('api.error.server_error'), $err['message']);
    check(!str_contains($r->getBody(), 'segredo'), 'vazou a mensagem interna');
    check(str_contains($log, 'SQLSTATE segredo interno'), 'não foi para o error_log: ' . $log);
});

test('ApiKernel: ValidationException dá 422 validation_failed com fields', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $r = apk_kernel()->handle(apk_request('GET', '/api/v1/invalid', apk_bearer($plain)), []);
    $err = apk_error($r, 422, 'validation_failed');
    check_same(apk_msg('api.error.validation_failed'), $err['message']);
    check_same(['title' => 'Título obrigatório.'], $err['fields']);
});

test('ApiKernel: toda resposta leva Cache-Control no-store, inclusive o 204', function () {
    apk_boot();
    $plain = ApiToken::create('A', null, [], null)['plain'];
    $r = apk_kernel()->handle(apk_request('PATCH', '/api/v1/items/3', apk_bearer($plain)), []);
    check_same(204, $r->getStatus());
    check_same('', $r->getBody());
    check_same('no-store', $r->getHeader('Cache-Control'));

    // Handler que devolve um Response cru também sai com no-store.
    $router = new ApiRouter();
    $router->add('GET', '/raw', fn() => Response::html('x'));
    $raw = (new ApiKernel(new ApkFakeThrottle(), fn() => APK_NOW, null, $router))
        ->handle(apk_request('GET', '/api/v1/raw', apk_bearer($plain)), []);
    check_same('no-store', $raw->getHeader('Cache-Control'));
});

// ─── Peças avulsas ─────────────────────────────────────────────────────

test('ApiResponse: data com e sem warnings, list com meta', function () {
    apk_boot();
    check_same('{"data":{"a":"/x"}}', ApiResponse::data(['a' => '/x'])->getBody());
    $w = ApiResponse::data(['a' => 1], 201, [['code' => 'slug_adjusted']]);
    check_same(201, $w->getStatus());
    check_same(['data' => ['a' => 1], 'warnings' => [['code' => 'slug_adjusted']]], apk_json($w));
    $l = ApiResponse::list([['id' => 1]], 2, 20, 21);
    check_same(['data' => [['id' => 1]], 'meta' => ['page' => 2, 'per_page' => 20, 'total' => 21]], apk_json($l));
});

test('ApiError: fábricas com status, code e mensagem do catálogo', function () {
    apk_boot();
    $cases = [
        [ApiError::notFound(), 404, 'not_found'],
        [ApiError::forbidden(), 403, 'forbidden'],
        [ApiError::unauthorized(), 401, 'invalid_token'],
        [ApiError::validation(['a' => 'b']), 422, 'validation_failed'],
        [ApiError::methodNotAllowed(['GET']), 405, 'method_not_allowed'],
        [ApiError::tooLarge(), 413, 'too_large'],
        [ApiError::invalidJson(), 422, 'invalid_json'],
        [ApiError::tooManyAttempts(30), 429, 'too_many_attempts'],
        [ApiError::httpsRequired(), 403, 'https_required'],
        [ApiError::serverError(), 500, 'server_error'],
        [ApiError::maintenance(3), 503, 'maintenance'],
    ];
    foreach ($cases as [$e, $status, $code]) {
        check_same($status, $e->status, $code);
        check_same($code, $e->errorCode);
        check_same(apk_msg('api.error.' . $code), $e->getMessage(), $code);
    }
});

test('ApiContext::requirePermission: 403 forbidden sem a ação, passa com ela (write implica read)', function () {
    apk_boot();
    $t = ApiToken::create('A', null, ['items:post' => ['write']], null)['token'];
    $ctx = new ApiContext(new ApiRequest(apk_request('GET', '/api/v1/x')), $t);
    $ctx->requirePermission('items:post', 'read');
    $ctx->requirePermission('items:post', 'write');
    try {
        $ctx->requirePermission('items:post', 'delete');
        check(false, 'deveria lançar');
    } catch (ApiError $e) {
        check_same(403, $e->status);
        check_same('forbidden', $e->errorCode);
    }
});

test('ApiRequest: page mínimo 1, per_page padrão 20 entre 1 e 100', function () {
    $req = fn(array $q) => new ApiRequest(apk_request('GET', '/api/v1/x', [], [], $q));
    check_same(1, $req([])->page());
    check_same(3, $req(['page' => '3'])->page());
    check_same(1, $req(['page' => '0'])->page());
    check_same(1, $req(['page' => '-2'])->page());
    check_same(1, $req(['page' => 'abc'])->page());
    check_same(1, $req(['page' => ['1']])->page());
    check_same(20, $req([])->perPage());
    check_same(50, $req(['per_page' => '50'])->perPage());
    check_same(100, $req(['per_page' => '500'])->perPage());
    check_same(1, $req(['per_page' => '0'])->perPage());
    check_same(20, $req(['per_page' => 'x'])->perPage());
});

test('ApiRequest::json: lê o corpo uma vez e devolve o mesmo nas chamadas seguintes', function () {
    apk_boot();
    $r = (new ApiRequest(apk_request('POST', '/api/v1/x')))->withBody('{"a":1}');
    check_same(['a' => 1], $r->json());
    check_same(['a' => 1], $r->json());
});

// ─── Registro no roteador do site ──────────────────────────────────────

test('ApiKernel::register: com a API desligada não registra nada; ligada, /api/v1 chega no kernel', function () {
    $app = apk_boot(apiEnabled: false);
    $off = new Router();
    ApiKernel::register($off, $app->config);
    $r = $off->dispatch(apk_request('GET', '/api/v1/schema'));
    check_same(404, $r->getStatus());
    check(str_starts_with((string) $r->getHeader('Content-Type'), 'text/html'), 'o kernel respondeu com a API desligada');

    $app = apk_boot(apiEnabled: true);
    $on = new Router();
    ApiKernel::register($on, $app->config);
    // HTTP fora de host local: o kernel recusa antes de chegar ao throttle real.
    foreach (['GET', 'POST', 'PATCH', 'PUT', 'DELETE'] as $method) {
        foreach (['/api/v1', '/api/v1/schema', '/api/v1/items/post/3'] as $path) {
            $resp = $on->dispatch(apk_request($method, $path, ['HTTPS' => 'off']));
            apk_error($resp, 403, 'https_required');
        }
    }
    // Fora de /api/v1 o kernel não responde.
    check_same(404, $on->dispatch(apk_request('GET', '/api/v2/x', ['HTTPS' => 'off']))->getStatus());
    check(str_starts_with((string) $on->dispatch(apk_request('GET', '/apix', ['HTTPS' => 'off']))->getHeader('Content-Type'), 'text/html'), '/apix é do site');
});

// ─── Manutenção ────────────────────────────────────────────────────────

test('ApiKernel::maintenanceResponse: 503 JSON em /api/, com Retry-After no updating; null fora da API', function () {
    $app = apk_boot();
    $prevUri = $_SERVER['REQUEST_URI'] ?? null;
    try {
        $_SERVER['REQUEST_URI'] = '/api/v1/items/post?page=2';
        $r = ApiKernel::maintenanceResponse('updating');
        check($r !== null, 'deveria responder');
        check_same(apk_msg('api.error.maintenance'), apk_error($r, 503, 'maintenance')['message']);
        check_same('3', $r->getHeader('Retry-After'));

        $failed = ApiKernel::maintenanceResponse('failed');
        apk_error($failed, 503, 'maintenance');
        check_same(null, $failed->getHeader('Retry-After'));

        foreach (['/', '/sobre', '/apix', '/blog/api/x'] as $uri) {
            $_SERVER['REQUEST_URI'] = $uri;
            check_same(null, ApiKernel::maintenanceResponse('updating'), $uri);
        }

        // Boot interrompido antes do catálogo do painel: ainda sai a mensagem.
        $_SERVER['REQUEST_URI'] = '/api/v1/schema';
        $fresh = sib_boot();
        $prop = new ReflectionProperty(Config::class, 'site');
        $prop->setValue($fresh->config, ['api' => ['enabled' => true]] + $prop->getValue($fresh->config));
        check(!isset($fresh->adminI18n), 'pré-condição: sem catálogo');
        $r = ApiKernel::maintenanceResponse('failed');
        $en = require dirname(__DIR__, 2) . '/core/Admin/lang/en.php';
        check_same($en['api.error.maintenance'], apk_error($r, 503, 'maintenance')['message'], 'admin.locale ausente cai no en');
    } finally {
        if ($prevUri === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $prevUri;
        }
    }
});
