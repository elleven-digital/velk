<?php

declare(strict_types=1);

use Velk\Admin\Controllers\DashboardController;
use Velk\Config;
use Velk\Request;

/**
 * Sem APP_URL, os links dos e-mails (senha nova, inscrição) usam o endereço
 * que veio na requisição — e quem pede a senha nova de outra pessoa pode
 * mandar um falso. O painel avisa quem pode resolver.
 */

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/block_boot.php';

if (!function_exists('dau_notice')) {
    function dau_notice(string $host, string $appUrl = '', string $role = 'admin'): bool
    {
        $app = blkb_boot([]);
        $app->db->update('users', ['role' => $role], ['id' => 1]);
        $env = new ReflectionProperty(Config::class, 'env');
        $env->setValue($app->config, ['app' => ['url' => $appUrl]] + $env->getValue($app->config));
        return DashboardController::missingAppUrl(new Request('GET', '/admin', [], [], [], ['HTTP_HOST' => $host], []));
    }
}

test('painel: avisa o administrador quando APP_URL está vazio num site no ar', function () {
    check(dau_notice('site.com'));
    check(dau_notice('www.site.com:8443'));
});

test('painel: não avisa com APP_URL, no computador de quem desenvolve, nem o editor', function () {
    check(!dau_notice('site.com', 'https://site.com'));
    check(!dau_notice('localhost:8080'));
    check(!dau_notice('site.test'));
    check(!dau_notice('site.com', '', 'editor'));
});
