<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\Admin\I18n as AdminI18n;
use Velk\App;
use Velk\Config;
use Velk\MaintenanceException;
use Velk\Request;
use Velk\Response;
use Velk\Router;
use Velk\Services\ValidationException;

/**
 * Entrada da API REST em `/api/v1`. Recusa HTTP sem TLS fora de host local,
 * autentica pelo token, despacha a tabela de `routes()` e transforma qualquer
 * erro em JSON. Nada aqui lê ou grava a sessão do painel (`$app->session`,
 * `$app->auth`).
 */
final class ApiKernel
{
    public const PREFIX = '/api/v1';

    private const METHODS = ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'];

    private ApiThrottle $throttle;
    private \Closure $clock;

    /**
     * Os parâmetros existem para os testes: throttle falso, relógio fixo,
     * corpo no lugar de `php://input` e uma tabela de rotas própria. O Router
     * do site cria o kernel sem nenhum deles.
     *
     * @param ?\Closure(): string $clock  data `Y-m-d H:i:s`
     */
    public function __construct(
        ?ApiThrottle $throttle = null,
        ?\Closure $clock = null,
        private readonly ?string $body = null,
        private readonly ?ApiRouter $router = null,
    ) {
        $this->throttle = $throttle ?? new RateLimitedApiThrottle();
        $this->clock = $clock ?? static fn(): string => date('Y-m-d H:i:s');
    }

    /** Só com `api.enabled`; desligada, `/api/...` segue para o site (404). */
    public static function register(Router $router, Config $config): void
    {
        if (!$config->isApiEnabled()) {
            return;
        }
        foreach (self::METHODS as $method) {
            $router->add($method, self::PREFIX, [self::class, 'handle']);
            $router->add($method, self::PREFIX . '/{rest:.*}', [self::class, 'handle']);
        }
    }

    /**
     * A tabela de rotas da API, caminhos relativos a `/api/v1`. Cada handler
     * é `(ApiContext $ctx, array $params): Response`.
     */
    public static function routes(ApiRouter $r): void
    {
        $r->add('GET', '/schema', [Controllers\SchemaController::class, 'show']);

        $r->add('GET', '/items/{type}', [Controllers\ItemController::class, 'index']);
        $r->add('POST', '/items/{type}', [Controllers\ItemController::class, 'create']);
        $r->add('GET', '/items/{type}/{id:\d+}', [Controllers\ItemController::class, 'show']);
        $r->add('PATCH', '/items/{type}/{id:\d+}', [Controllers\ItemController::class, 'update']);
        $r->add('DELETE', '/items/{type}/{id:\d+}', [Controllers\ItemController::class, 'delete']);

        $r->add('GET', '/pages', [Controllers\PageController::class, 'index']);
        $r->add('POST', '/pages', [Controllers\PageController::class, 'create']);
        $r->add('GET', '/pages/{key}', [Controllers\PageController::class, 'show']);
        $r->add('PATCH', '/pages/{key}', [Controllers\PageController::class, 'update']);
        $r->add('DELETE', '/pages/{key}', [Controllers\PageController::class, 'delete']);

        // Sem DELETE nos termos: o roteador responde 405.
        $r->add('GET', '/terms/{taxonomy}', [Controllers\TermController::class, 'index']);
        $r->add('POST', '/terms/{taxonomy}', [Controllers\TermController::class, 'create']);
        $r->add('GET', '/terms/{taxonomy}/{id:\d+}', [Controllers\TermController::class, 'show']);
        $r->add('PATCH', '/terms/{taxonomy}/{id:\d+}', [Controllers\TermController::class, 'update']);

        $r->add('GET', '/media', [Controllers\MediaController::class, 'index']);
        $r->add('POST', '/media', [Controllers\MediaController::class, 'create']);
        $r->add('GET', '/media/{id:\d+}', [Controllers\MediaController::class, 'show']);
        $r->add('PATCH', '/media/{id:\d+}', [Controllers\MediaController::class, 'update']);
        $r->add('DELETE', '/media/{id:\d+}', [Controllers\MediaController::class, 'delete']);

        $r->add('GET', '/options/{group}', [Controllers\OptionController::class, 'show']);
        $r->add('PATCH', '/options/{group}', [Controllers\OptionController::class, 'update']);

        $r->add('GET', '/forms/{id}/submissions', [Controllers\FormController::class, 'submissions']);
        $r->add('GET', '/forms/{id}/submissions/{sid:\d+}', [Controllers\FormController::class, 'submission']);
        $r->add('GET', '/forms/{id}/submissions/{sid:\d+}/files/{field}', [Controllers\FormController::class, 'submissionFile']);
        $r->add('GET', '/forms/{id}/registrations', [Controllers\FormController::class, 'registrations']);
        $r->add('GET', '/forms/{id}/registrations/{rid:\d+}', [Controllers\FormController::class, 'registration']);
        $r->add('GET', '/forms/{id}/registrations/{rid:\d+}/files/{field}', [Controllers\FormController::class, 'registrationFile']);
    }

    public function handle(Request $request, array $params): Response
    {
        self::ensureCatalog();
        // Idiomas ativos lidos de novo a cada requisição (o cache do
        // Presenter vale só dentro de uma).
        Presenter::resetCache();
        try {
            $api = new ApiRequest($request);
            if ($this->body !== null) {
                $api = $api->withBody($this->body);
            }
            if (!$api->isSecure() && !$api->isLocalHost()) {
                throw ApiError::httpsRequired();
            }
            $token = (new ApiAuth($this->throttle))->authenticate($api, $request->ip(), ($this->clock)());
            self::pinDefaultLanguage();

            $route = ($this->router ?? self::table())->dispatch($request->method, self::apiPath($request->path));
            $response = ($route['handler'])(new ApiContext($api, $token), $route['params']);
            // Também vale para um handler que devolva um Response próprio.
            return $response->header('Cache-Control', 'no-store');
        } catch (ApiError $e) {
            return ApiResponse::error($e);
        } catch (ValidationException $e) {
            return ApiResponse::error(ApiError::validation($e->errors));
        } catch (\Throwable $e) {
            error_log(sprintf(
                '[Velk] API %s %s: %s: %s in %s:%d',
                $request->method,
                $request->path,
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
            return ApiResponse::error(ApiError::serverError());
        }
    }

    /**
     * O 503 em JSON quando o boot parou em manutenção, a API está ligada e o
     * pedido era dela; null em qualquer outro caso (o index.php mostra a
     * página HTML). Com a API desligada `/api/...` é do site, como fora da
     * manutenção.
     */
    public static function maintenanceResponse(string $mode): ?Response
    {
        if (!App::hasInstance() || !App::instance()->config->isApiEnabled()) {
            return null;
        }
        $uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = Request::stripBasePath(is_string($uri) && $uri !== '' ? $uri : '/', App::instance()->resolveBasePath());
        if (!str_starts_with($path, '/api/')) {
            return null;
        }
        self::ensureCatalog();
        // O mesmo Retry-After da página HTML de manutenção.
        return ApiResponse::error(ApiError::maintenance(MaintenanceException::retryAfter($mode)));
    }

    /**
     * A API fala no idioma padrão: o `?lang=` de prévia do site não vale
     * aqui, senão a `url` dos registros sairia com o prefixo de outro idioma
     * (as traduções vêm em `translations`).
     */
    private static function pinDefaultLanguage(): void
    {
        $app = App::instance();
        if (isset($app->i18n)) {
            $app->i18n->setCurrent($app->config->defaultLanguage());
        }
    }

    private static function table(): ApiRouter
    {
        $router = new ApiRouter();
        self::routes($router);
        return $router;
    }

    /** `/api/v1/items/post` → `/items/post`; `/api/v1` → `/`. */
    private static function apiPath(string $path): string
    {
        return '/' . ltrim(substr($path, strlen(self::PREFIX)), '/');
    }

    /**
     * As mensagens de erro saem do catálogo do painel. O App o monta no boot;
     * na manutenção o boot parou antes dele, então é carregado aqui.
     */
    private static function ensureCatalog(): void
    {
        $app = App::instance();
        if (!isset($app->adminI18n)) {
            $app->adminI18n = new AdminI18n(
                dirname(__DIR__) . '/Admin/lang',
                (string) $app->config->get('admin.locale', 'en'),
                'en',
            );
        }
    }
}
