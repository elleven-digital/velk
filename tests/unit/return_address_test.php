<?php

declare(strict_types=1);

use Velk\Front\MemberController;
use Velk\Request;

/**
 * Para onde a pessoa volta depois do login (ou de um erro no painel).
 *
 * O destino guardado era o REQUEST_URI cru. "//outro-site.com/minha-conta" é
 * roteado como /minha-conta, e o tema mandava para o login guardando o
 * endereço inteiro: depois da senha certa, a pessoa caía no outro site — uma
 * página igual à do login, pedindo a senha de novo.
 */

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/member_boot.php';

if (!function_exists('rad_login')) {
    /** Login do membro com um destino guardado na sessão. */
    function rad_login(mixed $intended, array $server = []): \Velk\Response
    {
        $app = sg_boot([]);
        $app->session->forget('member_id');
        // O limitador de tentativas usa SQL do MySQL; aqui interessa o fim do
        // login, que as duas etapas compartilham.
        $app->session->put('_member_intended', $intended);
        $request = new Request('POST', '/member/login', [], [], [], $server + ['HTTP_HOST' => 'site.com', 'HTTP_REFERER' => 'https://site.com/entrar'], []);
        return (new ReflectionMethod(MemberController::class, 'signedIn'))->invoke(new MemberController(), $request, 'https://site.com/entrar');
    }
}

test('endereço da requisição: sempre um caminho deste site', function () {
    foreach ([
        '/minha-conta' => '/minha-conta',
        '/minha-conta?aba=pedidos&x=1' => '/minha-conta?aba=pedidos&x=1',
        '/velk/en/area/' => '/velk/en/area/',
        '//evil.com/minha-conta' => '/minha-conta',
        '//evil.com/minha-conta?x=1' => '/minha-conta?x=1',
        '///evil.com/minha-conta' => '/',
        '/\\evil.com/minha-conta' => '/evil.com/minha-conta',
        'https://evil.com/minha-conta' => '/minha-conta',
        '' => '/',
    ] as $uri => $expected) {
        check_same($expected, Request::selfUrl(['REQUEST_URI' => $uri]), $uri);
    }
    check_same('/', Request::selfUrl([]));
});

test('nada guarda ou devolve o REQUEST_URI cru como destino', function () {
    $core = dirname(__DIR__, 2) . '/core';
    $files = [$core . '/helpers.php', ...glob($core . '/Front/*.php'), ...glob($core . '/Admin/Controllers/*.php')];
    foreach ($files as $file) {
        foreach (file($file) as $n => $line) {
            if (str_contains($line, 'REQUEST_URI') && !str_contains($line, 'selfUrl(')) {
                check(!preg_match('/redirect\(|session->put\(|header\(/', $line), basename($file) . ':' . ($n + 1) . ' ' . trim($line));
            }
        }
    }
});

test('login: volta para a página que pediu o login', function () {
    $res = rad_login('/area?x=1');
    check_same(302, $res->getStatus());
    check_same('/area?x=1', $res->getHeader('Location'));
    check(!isset($_SESSION['_member_intended']), 'o destino é usado uma vez');
});

test('login: destino de fora guardado por uma versão anterior não é seguido', function () {
    foreach (['//evil.com/x', '/\\evil.com/x', 'https://evil.com/', 'javascript:alert(1)', ['x'], ''] as $ruim) {
        check_same('https://site.com/entrar', rad_login($ruim)->getHeader('Location'), var_export($ruim, true));
    }
});

test('login por fetch: responde JSON com o destino, em vez de um redirect para uma página HTML', function () {
    $res = rad_login('/area', ['HTTP_ACCEPT' => 'application/json']);
    check_same(200, $res->getStatus());
    check_same(['status' => 'success', 'code' => 'signed_in', 'redirect' => '/area'], json_decode($res->getBody(), true));
    $res = rad_login(null, ['HTTP_ACCEPT' => 'application/json']);
    check_same(['status' => 'success', 'code' => 'signed_in'], json_decode($res->getBody(), true));
});

test('assinar sem login: depois do login volta para a página dos planos, não para o endereço do envio', function () {
    $app = sg_boot([]);
    $app->session->forget('member_id');
    $req = new Request('POST', '/member/subscribe', [], ['_csrf' => $app->session->csrfToken(), 'plan' => 'pro'], [],
        ['HTTP_HOST' => 'site.com', 'HTTP_REFERER' => 'https://site.com/planos?ref=1', 'REQUEST_URI' => '/member/subscribe'], []);
    (new MemberController())->subscribe($req);
    check_same('/planos?ref=1', $app->session->get('_member_intended'));
});
