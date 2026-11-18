<?php

declare(strict_types=1);

use Velk\App;
use Velk\PublicFormController;
use Velk\RegistrationController;
use Velk\Request;

/**
 * Inscrição num formulário criado no painel (spec 2026-11-16 templates de
 * formulário, "Página da inscrição").
 *
 * Formulário de template não tem `registration.page`: o mesmo formulário pode
 * estar em várias páginas criadas pelo cliente. O link de confirmação volta
 * para a página de onde a pessoa se inscreveu — o `referer` gravado na
 * inscrição —, só se for do mesmo host e só o caminho. Sem isso, a home.
 */

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

if (!function_exists('rpf_boot')) {
    function rpf_boot(): App
    {
        $app = reg_boot([], [], ['form_templates' => [
            'evento' => [
                'label' => 'Evento',
                'partial' => 'forms/evento',
                'success_message' => 'Recebido.',
                'fields' => [
                    ['name' => 'nome', 'type' => 'text', 'required' => true],
                    ['name' => 'email', 'type' => 'email', 'required' => true],
                ],
                'registration' => ['email_field' => 'email'],
            ],
        ]]);
        $app->config->mergePanelForms([['id' => 'evento-marco', 'template' => 'evento', 'label' => 'Evento de março']]);
        return $app;
    }
}

if (!function_exists('rpf_signup')) {
    /** Inscreve no `evento-marco` com este Referer e devolve o token do e-mail. */
    function rpf_signup(App $app, ?string $referer, array $extraPost = []): string
    {
        $server = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => 'site.com',
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($referer !== null) {
            $server['HTTP_REFERER'] = $referer;
        }
        $post = ['nome' => 'Ana', 'email' => 'ana@x.dev', '_csrf' => $app->session->csrfToken()] + $extraPost;
        $req = new Request('POST', '/forms/evento-marco', [], $post, [], $server, []);
        $res = (new PublicFormController())->submit($req, ['id' => 'evento-marco']);
        check_same(200, $res->getStatus(), 'inscrição aceita');
        $mails = reg_mails();
        return reg_token_from($mails[count($mails) - 1]['html']);
    }
}

if (!function_exists('rpf_open')) {
    function rpf_open(App $app, string $token): string
    {
        $req = new Request('GET', '/registration/' . $token, [], [], [], [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'site.com',
        ], []);
        $res = (new RegistrationController())->open($req, ['token' => $token]);
        check_same(302, $res->getStatus());
        return (string) $res->getHeader('Location');
    }
}

test('template: o link volta para a página onde a pessoa se inscreveu', function () {
    $app = rpf_boot();
    $token = rpf_signup($app, 'https://site.com/eventos/marco?utm_source=x#topo');
    check_same('/eventos/marco', rpf_open($app, $token));
});

test('template: Referer de outro host cai na home', function () {
    $app = rpf_boot();
    $token = rpf_signup($app, 'https://evil.example/eventos/marco');
    check_same('/', rpf_open($app, $token));
});

test('template: sem Referer cai na home', function () {
    $app = rpf_boot();
    $token = rpf_signup($app, null);
    check_same('/', rpf_open($app, $token));
});

test('template: botão sem Referer do mesmo host volta para a página da inscrição', function () {
    $app = rpf_boot();
    $token = rpf_signup($app, 'https://site.com/eventos/marco');
    rpf_open($app, $token);
    $post = ['_csrf' => $app->session->csrfToken(), 'form' => 'evento-marco', 'action' => 'confirm'];
    $req = new Request('POST', '/registration', [], $post, [], [
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'site.com',
        'HTTP_REFERER' => 'https://evil.example/x',
    ], []);
    $res = (new RegistrationController())->act($req, []);
    check_same(302, $res->getStatus());
    check_same('/eventos/marco', $res->getHeader('Location'));
});

test('formulário do site.json continua indo para registration.page', function () {
    $app = rpf_boot();
    $res = reg_post($app, ['nome' => 'Bia', 'email' => 'bia@x.dev'], true, [], ['HTTP_REFERER' => 'https://site.com/outra']);
    check_same(200, $res['status']);
    $mails = reg_mails();
    check_same('/workshop', rpf_open($app, reg_token_from($mails[count($mails) - 1]['html'])));
});

test('template: Referer do mesmo host com // ou /\\ no caminho não vira redirecionamento para fora', function () {
    foreach (['https://site.com//evil.example/phish', 'https://site.com/\\evil.example/phish', 'https://site.com/%2F%2Fevil.example'] as $ref) {
        $app = rpf_boot();
        $token = rpf_signup($app, $ref);
        $to = rpf_open($app, $token);
        check(!str_starts_with($to, '//') && !str_starts_with($to, '/\\'), "Location segura para {$ref}: {$to}");
    }
});

test('template: sem Referer, o campo _page do formulário leva o link de volta à página', function () {
    $app = rpf_boot();
    $token = rpf_signup($app, null, ['_page' => '/eventos/marco']);
    check_same('/eventos/marco', rpf_open($app, $token));
});

test('template: _page vale mesmo com Referer só da origem (política strict-origin)', function () {
    $app = rpf_boot();
    $token = rpf_signup($app, 'https://site.com/', ['_page' => '/eventos/marco']);
    check_same('/eventos/marco', rpf_open($app, $token));
});

test('template: _page hostil ou de outro host é ignorado', function () {
    foreach (['//evil.example/x', '/\\evil.example/x', 'https://evil.example/x', 'eventos', '/eventos?x=1'] as $bad) {
        $app = rpf_boot();
        $token = rpf_signup($app, null, ['_page' => $bad]);
        $to = rpf_open($app, $token);
        check(in_array($to, ['/', '/eventos'], true), "_page {$bad} não vira redirecionamento para fora: {$to}");
    }
});

test('template: Referer em www.site.com volta para a página mesmo com o link em site.com', function () {
    $app = rpf_boot();
    $token = rpf_signup($app, 'https://www.site.com/eventos/marco');
    check_same('/eventos/marco', rpf_open($app, $token));
});

test('form_page_field(): campo escondido com o caminho da página atual', function () {
    $app = rpf_boot();
    $app->request = new Request('GET', '/eventos/marco', [], [], [], ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'site.com'], []);
    check_same('<input type="hidden" name="_page" value="/eventos/marco">', form_page_field());
});

test('pagePath: recusa /registration/..., UTF-8 inválido e mais de 500 bytes', function () {
    rpf_boot();
    check_same(null, \Velk\Services\RegistrationService::pagePath('/registration/' . str_repeat('a', 64)), 'não leva a outro link de inscrição');
    check_same(null, \Velk\Services\RegistrationService::pagePath("/\xFF"), 'UTF-8 inválido');
    check_same(null, \Velk\Services\RegistrationService::pagePath('/' . str_repeat('a', 500)), 'mais de 500 bytes');
    check_same('/eventos/marco', \Velk\Services\RegistrationService::pagePath('/eventos/marco'));
});
