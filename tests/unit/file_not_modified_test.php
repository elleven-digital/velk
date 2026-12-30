<?php

declare(strict_types=1);

use Velk\Admin\Controllers\AssetController;
use Velk\Request;
use Velk\ThemeAssetController;
use Velk\UploadController;

/**
 * Arquivo servido pelo PHP (painel, tema no servidor de desenvolvimento,
 * uploads de um site com .htaccess antigo): quem já tem a cópia recebe 304,
 * sem baixar tudo de novo quando a validade do cache acaba.
 */

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/block_boot.php';

if (!function_exists('fnm_request')) {
    function fnm_request(?string $ifNoneMatch, array $server = []): Request
    {
        return new Request('GET', '/', [], [], [], $server + ($ifNoneMatch === null ? [] : ['HTTP_IF_NONE_MATCH' => $ifNoneMatch]), []);
    }

    /** @return array<string, Closure(Request): \Velk\Response> */
    function fnm_sources(): array
    {
        $dir = sys_get_temp_dir() . '/velk-fnm';
        is_dir($dir) || mkdir($dir);
        file_put_contents($dir . '/a.css', 'body{}');
        blkb_boot([], true, ['theme' => $dir, 'uploads' => $dir]);
        return [
            'painel' => static fn(Request $r) => (new AssetController())->css($r, ['file' => 'admin.css']),
            'tema' => static fn(Request $r) => (new ThemeAssetController())->serve($r, ['path' => 'a.css']),
            'uploads' => static fn(Request $r) => (new UploadController())->serve($r, ['path' => 'a.css']),
        ];
    }
}

test('arquivo: a primeira resposta traz a ETag; a repetida é 304 sem conteúdo', function () {
    foreach (fnm_sources() as $name => $get) {
        $first = $get(fnm_request(null));
        check_same(200, $first->getStatus(), $name);
        $etag = (string) $first->getHeader('ETag');
        check(preg_match('/^"[^"]+"$/', $etag) === 1, $name . ' ETag: ' . $etag);
        // Proxies e o mod_deflate mexem na ETag que devolvem.
        foreach ([$etag, 'W/' . $etag, '"outra", ' . $etag, substr($etag, 0, -1) . '-gzip"', '*'] as $sent) {
            $again = $get(fnm_request($sent));
            check_same(304, $again->getStatus(), $name . ' com ' . $sent);
            check_same('', $again->getBody());
            check_same($etag, $again->getHeader('ETag'), 'o 304 repete a ETag');
            check_same($first->getHeader('Cache-Control'), $again->getHeader('Cache-Control'), 'e renova a validade');
        }
    }
});

test('arquivo: mudou, vem inteiro de novo', function () {
    $sources = fnm_sources();
    foreach (['tema', 'uploads'] as $name) {
        $etag = (string) $sources[$name](fnm_request(null))->getHeader('ETag');
        file_put_contents(sys_get_temp_dir() . '/velk-fnm/a.css', 'body{color:red}' . $name);
        clearstatcache();
        check_same(200, $sources[$name](fnm_request($etag))->getStatus(), $name);
    }
    check_same(200, $sources['painel'](fnm_request('"velha"'))->getStatus());
});

test('uploads: continuar um download só vale para a mesma versão do arquivo (If-Range)', function () {
    $get = fnm_sources()['uploads'];
    $etag = (string) $get(fnm_request(null))->getHeader('ETag');
    check_same(206, $get(fnm_request(null, ['HTTP_RANGE' => 'bytes=2-', 'HTTP_IF_RANGE' => $etag]))->getStatus());
    check_same(200, $get(fnm_request(null, ['HTTP_RANGE' => 'bytes=2-', 'HTTP_IF_RANGE' => '"velha"']))->getStatus());
    check_same(206, $get(fnm_request(null, ['HTTP_RANGE' => 'bytes=2-']))->getStatus());
});
