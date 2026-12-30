<?php

declare(strict_types=1);

namespace Velk;

final class Request
{
    public string $method;
    public string $path;
    public array $query;
    public array $post;
    public array $files;
    public array $server;
    public array $cookies;
    public array $headers;

    /**
     * O Referer, mas só quando aponta para ESTE host; senão null.
     *
     * Serve para "voltar de onde veio" depois de um POST. O Referer é um
     * header que o cliente controla — via navegador ele sempre reflete a
     * página que hospedou o formulário, então não vira open redirect por
     * si só; mas era o único ponto do engine que devolvia um header cru
     * como destino de redirect, e um cliente não-navegador manda o que
     * quiser. Comparar o host fecha isso sem custo: quem chegou de fora
     * do site volta para a raiz do site, não para fora.
     *
     * A comparação ignora porta e caixa: `Site.com:443` e `site.com` são
     * o mesmo host para este fim, e proxies reescrevem porta com frequência.
     */
    public function refererSameHost(): ?string
    {
        $referer = trim((string) ($this->server['HTTP_REFERER'] ?? ''));
        if ($referer === '') {
            return null;
        }

        $refHost = parse_url($referer, PHP_URL_HOST);
        $ownHost = (string) ($this->server['HTTP_HOST'] ?? '');
        if (!is_string($refHost) || $refHost === '' || $ownHost === '') {
            return null;
        }

        $norm = static fn(string $h): string => strtolower(preg_replace('/:\d+$/', '', $h) ?? $h);

        return $norm($refHost) === $norm($ownHost) ? $referer : null;
    }

    /**
     * HTTPS direto (`HTTPS`, do Apache ou do nginx) ou atrás de quem termina
     * o TLS e fala HTTP com o servidor (`X-Forwarded-Proto`, de uma CDN ou de
     * um balanceador).
     *
     * @param array<string,mixed> $server `$_SERVER`
     */
    public static function isHttps(array $server): bool
    {
        return (!empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off')
            || ($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    /** Host de desenvolvimento: localhost, loopback, *.test e *.localhost. */
    public function isLocalHost(): bool
    {
        $host = strtolower(trim((string) ($this->server['HTTP_HOST'] ?? '')));
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $host, $m) === 1) {
            $host = $m[1]; // IPv6: [::1]:8080
        } else {
            $host = (string) preg_replace('/:\d+$/', '', $host);
        }
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }

    public function __construct(
        string $method,
        string $path,
        array $query,
        array $post,
        array $files,
        array $server,
        array $cookies
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->query = $query;
        $this->post = $post;
        $this->files = $files;
        $this->server = $server;
        $this->cookies = $cookies;
        $this->headers = self::parseHeaders($server);
    }

    public static function capture(string $basePath = ''): Request
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = self::stripBasePath(parse_url($uri, PHP_URL_PATH) ?: '/', $basePath);

        return new self(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $path,
            $_GET,
            $_POST,
            $_FILES,
            $_SERVER,
            $_COOKIE
        );
    }

    /**
     * O endereço de uma requisição como destino de redirect: caminho e query
     * string, sempre deste site.
     *
     * O REQUEST_URI cru não serve: `//outro.com/minha-conta` é roteado como
     * `/minha-conta`, e num `Location` o navegador lê as duas barras como o
     * começo de outro domínio (a barra invertida vale o mesmo para ele).
     *
     * @param array<string,mixed> $server `$_SERVER`
     */
    public static function selfUrl(array $server): string
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '');
        $path = parse_url($uri, PHP_URL_PATH);
        $query = parse_url($uri, PHP_URL_QUERY);

        return '/' . ltrim(is_string($path) ? $path : '', '/\\')
            . (is_string($query) && $query !== '' ? '?' . $query : '');
    }

    /**
     * O caminho como o roteador o vê: barras das pontas normalizadas e o
     * base path da instalação (`APP_BASE_PATH`, subdiretório) tirado — só
     * quando ele é o segmento inteiro (`/velk` ou `/velk/…`, nunca
     * `/velkaria`).
     *
     * Público para quem precisa ler OUTRA URL do próprio site do mesmo jeito
     * que o request atual foi lido — o idioma de uma inscrição sai do
     * prefixo do Referer (RegistrationService), e o prefixo vem depois do
     * base path.
     */
    public static function stripBasePath(string $path, string $basePath): string
    {
        $path = '/' . trim($path, '/');

        if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath));
            $path = $path === '' ? '/' : '/' . trim($path, '/');
        }

        return $path;
    }

    private static function parseHeaders(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            }
        }
        return $headers;
    }

    /**
     * O navegador já tem esta versão do arquivo (`If-None-Match`)? A lista
     * pode trazer várias, com `W/` na frente ou o sufixo que o mod_deflate
     * põe ao comprimir (`"abc-gzip"`).
     */
    public function hasVersion(string $etag): bool
    {
        $sent = trim((string) ($this->headers['if-none-match'] ?? ''));
        if ($sent === '*') {
            return true;
        }
        preg_match_all('/"([^"]*)"/', $sent, $m);
        foreach ($m[1] as $tag) {
            if (preg_replace('/-(gzip|br)$/', '', $tag) === trim($etag, '"')) {
                return true;
            }
        }
        return false;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    /**
     * Um campo do formulário como texto. Uma lista no lugar dele (`nome[]=x`,
     * que só um robô manda) vale como se não tivesse vindo.
     */
    public function text(string $key, string $default = ''): string
    {
        $value = $this->post[$key] ?? null;
        return is_scalar($value) ? (string) $value : $default;
    }

    public function all(): array
    {
        return array_merge($this->query, $this->post);
    }

    public function file(string $key): ?array
    {
        return $this->files[$key] ?? null;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function isGet(): bool
    {
        return $this->method === 'GET';
    }

    public function isHead(): bool
    {
        return $this->method === 'HEAD';
    }

    public function isAjax(): bool
    {
        return ($this->headers['x-requested-with'] ?? '') === 'XMLHttpRequest';
    }

    /**
     * Whether the caller asked for a JSON response, via the `Accept` header.
     *
     * This is the switch that decides whether a public controller answers
     * with JSON or falls back to the flash-and-redirect flow every existing
     * theme depends on — so it errs narrow on purpose. Matching too widely
     * would break every plain `<form>` POST on every site out there.
     *
     * `Accept` and not `X-Requested-With` (which `isAjax()` above covers):
     * `fetch()` doesn't send the latter on its own, so it can't decide this
     * for modern code. A theme opts in explicitly with
     * `headers: {'Accept': 'application/json'}`.
     *
     * Parses the header properly instead of a substring scan, so neighbours
     * like `application/ld+json` and `application/jsonp` don't count as a
     * request for OUR json.
     */
    public function wantsJson(): bool
    {
        $accept = strtolower(trim($this->headers['accept'] ?? ''));
        if ($accept === '') {
            return false;
        }
        foreach (explode(',', $accept) as $part) {
            // "application/json;q=0.9" → "application/json"
            $type = trim(explode(';', $part, 2)[0]);
            if ($type === 'application/json') {
                return true;
            }
        }
        return false;
    }

    public function ip(): string
    {
        return $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public function userAgent(): string
    {
        return $this->headers['user-agent'] ?? '';
    }
}
