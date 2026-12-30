<?php

declare(strict_types=1);

use Velk\Request;
use Velk\ThemeAssetController;

/**
 * Arquivos que não podem sair pela web, mesmo esquecidos na pasta do tema:
 * a cópia que o editor deixa (`functions.php~`), o `.php.old`, um dump do
 * banco. O Apache não executa nenhum deles — entregava o código como texto.
 *
 * A mesma lista vale nos três lugares que entregam arquivo: o .htaccess, o
 * nginx e o ThemeAssetController (o servidor de desenvolvimento e quem não
 * usa nenhum dos dois).
 */

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/block_boot.php';

const PRV_BLOCKED = [
    '.env', '.htpasswd', 'functions.php~', 'functions.php.old', 'functions.php.bak', 'functions.php.save', 'functions.php.1',
    'functions.php.txt', 'x.phtml', 'x.php5', 'x.phar', 'x.phps', 'x.inc', 'dump.sql', 'dump.sql~', 'dump.sql.gz', 'config.ini',
    'site.json', 'notas.md', 'erros.log', 'style.css.swp', 'style.css.orig', 'style.css~', 'deploy.sh', 'nginx.conf.example',
];
const PRV_SERVED = [
    'style.css', 'app.js', 'app.min.js', 'app.js.map', 'logo.svg', 'foto.jpg', 'fonte.woff2', 'manual.pdf', 'video.mp4',
    'robots.txt', 'manifest.webmanifest', 'php.svg', 'sql.png', 'old-house.jpg', 'example.html',
];

test('.htaccess.example: nega os arquivos privados e deixa os do site', function () {
    $file = (string) file_get_contents(dirname(__DIR__, 2) . '/.htaccess.example');
    check(preg_match('/<FilesMatch "([^"]+)">\s*<IfModule mod_authz_core/', $file, $m) === 1);
    foreach ([...PRV_BLOCKED, 'LICENSE'] as $name) {
        check(preg_match('#' . $m[1] . '#', $name) === 1, 'deveria negar ' . $name);
    }
    foreach ([...PRV_SERVED, 'index.php'] as $name) {
        check(preg_match('#' . $m[1] . '#', $name) === 0, 'não deveria negar ' . $name);
    }
});

test('nginx.conf.example: nega os mesmos arquivos', function () {
    $file = (string) file_get_contents(dirname(__DIR__, 2) . '/nginx.conf.example');
    preg_match_all('/^\s*location\s+(=|~\*?)\s+(\S+)\s+\{ deny all; \}/m', $file, $rules, PREG_SET_ORDER);
    $denied = static function (string $path) use ($rules): bool {
        foreach ($rules as [, $kind, $rule]) {
            if ($kind === '=' ? $path === $rule : preg_match('#' . $rule . '#' . ($kind === '~*' ? 'i' : ''), $path) === 1) {
                return true;
            }
        }
        return false;
    };
    foreach (PRV_BLOCKED as $name) {
        check($denied('/theme/' . $name), 'deveria negar ' . $name);
    }
    check($denied('/LICENSE'), 'LICENSE');
    foreach (PRV_SERVED as $name) {
        check(!$denied('/theme/' . $name), 'não deveria negar ' . $name);
    }
    check(!$denied('/index.php'));
});

test('nginx.conf.example: o CSS e o JavaScript do painel chegam ao PHP', function () {
    // /admin/__static/css/admin.css não existe no disco: quem responde é o
    // motor. Sem o try_files, a regra dos arquivos estáticos dava 404.
    $file = (string) file_get_contents(dirname(__DIR__, 2) . '/nginx.conf.example');
    check(preg_match('/location ~\* \\\\\.\(css\|js[^{]*\{(.*?)\n    \}/s', $file, $m) === 1);
    check(preg_match('#try_files \$uri /index\.php\?\$query_string;#', $m[1]) === 1, trim($m[1]));
    check(str_contains($m[1], 'nosniff'), 'add_header aqui apaga os do servidor: precisam ser repetidos');
});

test('ThemeAssetController: não entrega os arquivos privados do tema', function () {
    $dir = sys_get_temp_dir() . '/velk-prv-' . bin2hex(random_bytes(4));
    mkdir($dir . '/assets/.git', 0777, true);
    try {
        foreach ([...PRV_BLOCKED, ...PRV_SERVED, 'assets/lottie.json', 'assets/.git/config', 'functions.php'] as $name) {
            file_put_contents($dir . '/' . $name, 'conteudo');
        }
        blkb_boot([], true, ['theme' => $dir]);
        $status = static fn(string $path): int => (new ThemeAssetController())
            ->serve(new Request('GET', '/theme/' . $path, [], [], [], [], []), ['path' => $path])->getStatus();
        foreach ([...PRV_BLOCKED, 'assets/.git/config', 'functions.php', 'FUNCTIONS.PHP'] as $name) {
            check_same(404, $status($name), $name);
        }
        foreach ([...PRV_SERVED, 'assets/lottie.json'] as $name) {
            check_same(200, $status($name), $name);
        }
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir((string) $f) : unlink((string) $f);
        }
        rmdir($dir);
    }
});
