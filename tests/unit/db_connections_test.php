<?php

declare(strict_types=1);

/**
 * /uploads/ não pode abrir conexão com o banco.
 *
 * Hospedagem compartilhada limita as conexões NOVAS por segundo (na Hostinger,
 * 20 para a conta toda). Com o boot completo em cada imagem, uma página com 50
 * fotos estourava o limite sozinha e metade delas voltava 503.
 *
 * O teste sobe o index.php de verdade no servidor embutido do PHP, com o
 * "MySQL" apontando para um socket nosso que só conta quem bate nele.
 */

if (!function_exists('uwd_port')) {
    function uwd_port(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    function uwd_request(int $port, string $path, string $method = 'GET', array $headers = []): array
    {
        $fh = fsockopen('127.0.0.1', $port, $errno, $errstr, 2);
        stream_set_timeout($fh, 2);
        fwrite($fh, "{$method} {$path} HTTP/1.0\r\nHost: site.test\r\n" . implode('', array_map(fn($h) => $h . "\r\n", $headers)) . "\r\n");
        $raw = (string) stream_get_contents($fh);
        fclose($fh);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $out = [];
        foreach (array_slice($lines, 1) as $line) {
            [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
            $out[strtolower($k)] = trim($v);
        }
        return ['status' => (int) (explode(' ', $lines[0])[1] ?? 0), 'headers' => $out, 'body' => $body];
    }

    /** Quantas conexões chegaram ao "MySQL" desde a última contagem. */
    function uwd_connections(mixed $mysql): int
    {
        $n = 0;
        while (($c = @stream_socket_accept($mysql, 0)) !== false) {
            fclose($c);
            $n++;
        }
        return $n;
    }

    /** Sobe um Velk numa pasta temporária e entrega (porta http, socket do "MySQL"). */
    function uwd_with_site(callable $fn, string $basePath = ''): void
    {
        $repo = dirname(__DIR__, 2);
        $root = sys_get_temp_dir() . '/velk_uwd_' . bin2hex(random_bytes(4));
        mkdir($root . '/storage/uploads/_variants/thumb', 0775, true);
        mkdir($root . '/storage/form-uploads', 0775, true);
        mkdir($root . '/config');
        mkdir($root . '/theme');
        symlink($repo . '/core', $root . '/core');
        copy($repo . '/config/env.php', $root . '/config/env.php');
        copy($repo . '/index.php', $root . '/index.php');
        file_put_contents($root . '/theme/site.json', '{"site":{"name":"t"}}');
        file_put_contents($root . '/storage/uploads/a.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        copy($root . '/storage/uploads/a.png', $root . '/storage/uploads/_variants/thumb/a.png');
        file_put_contents($root . '/storage/uploads/a.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect/></svg>');
        file_put_contents($root . '/storage/uploads/x.php', '<?php echo "segredo";');
        copy($root . '/storage/uploads/x.php', $root . '/storage/uploads/x.php.jpg');
        file_put_contents($root . '/storage/form-uploads/lead.txt', 'segredo');

        $mysql = stream_socket_server('tcp://127.0.0.1:0');
        $dbPort = substr((string) strrchr((string) stream_socket_get_name($mysql, false), ':'), 1);
        file_put_contents($root . '/.env', "DB_HOST=127.0.0.1\nDB_PORT={$dbPort}\nDB_DATABASE=x\nDB_USERNAME=x\nAPP_BASE_PATH={$basePath}\n");

        $port = uwd_port();
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root, $root . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        try {
            for ($i = 0; $i < 100 && ($c = @fsockopen('127.0.0.1', $port)) === false; $i++) {
                usleep(50000);
            }
            if (is_resource($c)) {
                fclose($c);
            }
            $fn($port, $mysql, $root);
        } finally {
            proc_terminate($proc, 9);
            proc_close($proc);
            fclose($mysql);
            unlink($root . '/core');
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($root);
        }
    }
}

test('/uploads/ é servido sem abrir conexão com o banco', function () {
    uwd_with_site(function (int $port, mixed $mysql): void {
        $png = uwd_request($port, '/uploads/a.png');
        check_same(200, $png['status']);
        check_same('image/png', $png['headers']['content-type'] ?? null);
        check_same('public, max-age=2592000', $png['headers']['cache-control'] ?? null);
        check_same("\x89PNG", substr($png['body'], 0, 4));

        check_same(200, uwd_request($port, '/uploads/_variants/thumb/a.png?v=1')['status'], 'variante');

        $svg = uwd_request($port, '/uploads/a.svg');
        check_same('sandbox', $svg['headers']['content-security-policy'] ?? null, 'csp do svg');

        $range = uwd_request($port, '/uploads/a.png', 'GET', ['Range: bytes=1-3']);
        check_same(206, $range['status']);
        check_same('PNG', $range['body']);
        check_same(416, uwd_request($port, '/uploads/a.png', 'GET', ['Range: bytes=9999-'])['status']);

        $head = uwd_request($port, '/uploads/a.png', 'HEAD');
        check_same(200, $head['status']);
        check_same('', $head['body']);

        check_same(0, uwd_connections($mysql), 'conexões abertas');
    });
});

test('/uploads/ inexistente, fora da pasta ou .php → 404, também sem banco', function () {
    uwd_with_site(function (int $port, mixed $mysql): void {
        foreach (['/uploads/nada.png', '/uploads/../form-uploads/lead.txt', '/uploads/%2e%2e/form-uploads/lead.txt', '/uploads/x.php', '/uploads/x.php.jpg'] as $path) {
            $r = uwd_request($port, $path);
            check_same(404, $r['status'], $path);
            check(!str_contains($r['body'], 'segredo'), $path . ' vazou o conteúdo');
        }
        check_same(0, uwd_connections($mysql), 'conexões abertas');
    });
});

test('/uploads/ sem banco também em subpasta', function () {
    uwd_with_site(function (int $port, mixed $mysql): void {
        check_same(200, uwd_request($port, '/blog/uploads/a.png')['status']);
        check_same(0, uwd_connections($mysql), 'conexões abertas');
    }, '/blog');
});

test('controle: uma página, e um POST em /uploads/, seguem pelo boot completo', function () {
    uwd_with_site(function (int $port, mixed $mysql): void {
        uwd_request($port, '/');
        check(uwd_connections($mysql) > 0, 'a página deveria ter ido ao banco');
    });
    uwd_with_site(function (int $port, mixed $mysql): void {
        uwd_request($port, '/uploads/a.png', 'POST');
        check(uwd_connections($mysql) > 0, 'o POST deveria seguir pelo boot completo');
    });
});

if (!function_exists('uwd_page_with_error')) {
    /**
     * Pede uma página (a home) com o "MySQL" recusando toda conexão com o erro dado.
     *
     * @return array{response:string, connections:int}
     */
    function uwd_page_with_error(int $port, mixed $mysql, int $code, string $message, string $path = '/'): array
    {
        $payload = "\xff" . pack('v', $code) . $message;
        $packet = substr(pack('V', strlen($payload)), 0, 3) . "\0" . $payload;
        $http = fsockopen('127.0.0.1', $port);
        fwrite($http, "GET {$path} HTTP/1.0\r\nHost: site.test\r\n\r\n");
        stream_set_blocking($http, false);
        $response = '';
        $connections = 0;
        $deadline = microtime(true) + 6;
        while (!feof($http) && microtime(true) < $deadline) {
            $read = [$http, $mysql];
            $w = $x = null;
            stream_select($read, $w, $x, 1);
            if (in_array($mysql, $read, true) && ($c = @stream_socket_accept($mysql, 0)) !== false) {
                fwrite($c, $packet);
                fclose($c);
                $connections++;
            }
            $response .= (string) fread($http, 65536);
        }
        fclose($http);
        return ['response' => $response, 'connections' => $connections];
    }
}

test('banco lotado: tenta de novo e mostra "indisponível", nunca a instalação', function () {
    uwd_with_site(function (int $port, mixed $mysql): void {
        $r = uwd_page_with_error($port, $mysql, 1040, 'Too many connections');
        check(str_contains($r['response'], ' 503 '), 'status 503');
        check(str_contains($r['response'], 'Retry-After: 10'), 'Retry-After');
        check(str_contains($r['response'], 'Site temporariamente indisponível'), 'página');
        check(!str_contains($r['response'], 'Too many'), 'o erro não vai para o visitante');
        check_same(4, $r['connections'], 'conexões');
    });
});

test('erro de senha: instalação no site novo, "indisponível" no já instalado, com uma conexão só', function () {
    uwd_with_site(function (int $port, mixed $mysql, string $root): void {
        $r = uwd_page_with_error($port, $mysql, 1045, 'Access denied');
        check(str_contains($r['response'], 'Setup required'), 'site novo vê a instalação');
        check_same(1, $r['connections'], 'conexões no site novo');

        mkdir($root . '/storage/cache');
        touch($root . '/storage/cache/installed');
        $r = uwd_page_with_error($port, $mysql, 1045, 'Access denied');
        check(str_contains($r['response'], 'Site temporariamente indisponível'), 'site instalado');
        check_same(1, $r['connections'], 'conexões no site instalado');
    });
});

test('banco lotado com a API ligada: /api/ responde JSON com Retry-After, o site segue em HTML', function () {
    uwd_with_site(function (int $port, mixed $mysql, string $root): void {
        file_put_contents($root . '/theme/site.json', '{"site":{"name":"t"},"api":{"enabled":true}}');
        $r = uwd_page_with_error($port, $mysql, 1040, 'Too many connections', '/api/v1/schema');
        check(str_contains($r['response'], ' 503 '), 'status 503');
        check(str_contains($r['response'], 'Retry-After: 10'), 'Retry-After');
        check(str_contains($r['response'], 'application/json'), 'JSON');
        check(str_contains($r['response'], '"maintenance"'), 'código do erro');
        check(!str_contains($r['response'], 'Too many'), 'o erro não vai para o cliente da API');

        $r = uwd_page_with_error($port, $mysql, 1040, 'Too many connections');
        check(str_contains($r['response'], 'Site temporariamente indisponível'), 'página');
    });
});
