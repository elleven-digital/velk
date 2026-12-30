<?php

declare(strict_types=1);

use Velk\Request;
use Velk\Session;

/**
 * O cookie de sessão vale só para este Velk.
 *
 * O navegador não separa cookies por porta nem por pasta. Com o mesmo nome e
 * o caminho `/`, dois sites do mesmo endereço (`previas.exemplo.com/a` e
 * `/b`, ou dois sites locais em portas diferentes) usavam o mesmo cookie, e
 * abrir um derrubava o login do outro.
 */

if (!function_exists('scs_scope')) {
    /** @return array{0: string, 1: string} nome e caminho do cookie */
    function scs_scope(string $host, string $uri, string $basePath = ''): array
    {
        $request = new Request('GET', '/', [], [], [], ['HTTP_HOST' => $host, 'REQUEST_URI' => $uri], []);
        $session = Session::forSite(['name' => 'velk_session'], $request, $basePath);

        return [$session->cookieName(), $session->cookiePath()];
    }
}

test('cookie de sessão: na raiz do domínio, nada muda', function () {
    check_same(['velk_session', '/'], scs_scope('site.com.br', '/admin'));
    check_same(['velk_session', '/'], scs_scope('site.com.br:8443', '/admin'), 'porta em endereço público');
    check_same(['velk_session', '/'], scs_scope('localhost', '/admin'));
    check_same('/', (new Session(['name' => 'x']))->cookiePath());
});

test('cookie de sessão: numa subpasta, vale só dentro dela', function () {
    check_same(['velk_session', '/clientes/velk'], scs_scope('previas.exemplo.com', '/clientes/velk/admin?x=1', '/clientes/velk'));
    check_same(['velk_session', '/clientes/velk'], scs_scope('previas.exemplo.com', '/clientes/velk', '/clientes/velk'));
    // Hospedagem que entrega a pasta na raiz do domínio: o navegador não
    // mandaria de volta um cookie preso a um caminho que ele não vê.
    check_same(['velk_session', '/'], scs_scope('site.com.br', '/admin', '/velk'));
    check_same(['velk_session', '/'], scs_scope('site.com.br', '/velkaria', '/velk'));
});

test('cookie de sessão: sites locais em portas diferentes não dividem o login', function () {
    check_same(['velk_session_8080', '/'], scs_scope('localhost:8080', '/admin'));
    check_same(['velk_session_8102', '/'], scs_scope('127.0.0.1:8102', '/admin'));
    check_same(['velk_session_8080', '/'], scs_scope('[::1]:8080', '/admin'));
    check_same(['velk_session_8080', '/velk'], scs_scope('loja.test:8080', '/velk/admin', '/velk'));
});
