<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\Router;

/**
 * Tabela de rotas da API, com caminhos relativos a `/api/v1` (`/schema`,
 * `/items/{type}/{id:\d+}`) no mesmo formato de padrão do Router do site.
 * Handler: `(ApiContext $ctx, array $params): Response`.
 */
final class ApiRouter
{
    /** @var list<array{method: string, regex: string, handler: callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => Router::compilePattern($pattern),
            'handler' => $handler,
        ];
    }

    /**
     * Caminho desconhecido é 404; caminho conhecido com outro método é 405,
     * com os métodos aceitos (cabeçalho `Allow`). HEAD é tratado como GET.
     *
     * @return array{handler: callable, params: array<string, string>}
     */
    public function dispatch(string $method, string $path): array
    {
        $method = strtoupper($method);
        $lookup = $method === 'HEAD' ? 'GET' : $method;
        $allow = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            if ($route['method'] === $lookup) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                return ['handler' => $route['handler'], 'params' => $params];
            }
            $allow[] = $route['method'];
        }

        if ($allow !== []) {
            throw ApiError::methodNotAllowed(array_values(array_unique($allow)));
        }
        throw ApiError::notFound();
    }
}
