<?php

declare(strict_types=1);

use Velk\Config;

/**
 * `forms.<id>.registration` (spec 2026-11-13): a leitura normalizada.
 *
 * Malformado devolve null, ou seja "formulário comum": mesma política de
 * `formSteps()`. O `schema:validate` é quem recusa a configuração errada; em
 * runtime, cair no comportamento de hoje é a degradação segura — o contrário
 * (adivinhar uma inscrição a partir de lixo) criaria vagas sem e-mail para
 * confirmar.
 */

if (!function_exists('rgc_cfg')) {
    function rgc_cfg(array $form): Config
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, []);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, ['forms' => ['f' => $form]]);
        return $config;
    }
}

if (!function_exists('rgc_fields')) {
    function rgc_fields(): array
    {
        return [
            ['name' => 'nome', 'type' => 'text', 'required' => true],
            ['name' => 'email', 'type' => 'email', 'required' => true],
        ];
    }
}

test('registration: sem a chave, null', function () {
    $c = rgc_cfg(['fields' => rgc_fields()]);
    check_same(null, $c->formRegistration('f'));
    check_same(false, $c->formHasRegistration('f'));
    check_same(null, $c->formRegistration('inexistente'));
});

test('registration: defaults preenchidos', function () {
    $c = rgc_cfg(['fields' => rgc_fields(), 'registration' => ['email_field' => 'email', 'page' => '/w']]);
    check_same([
        'email_field' => 'email', 'page' => '/w', 'confirm' => true, 'confirm_hours' => 24,
        'emails' => 'registration', 'webhook' => null,
    ], $c->formRegistration('f'));
    check_same(true, $c->formHasRegistration('f'));
});

test('registration: valores declarados são respeitados', function () {
    $c = rgc_cfg(['fields' => rgc_fields(), 'registration' => [
        'email_field' => 'email', 'page' => '/w', 'confirm' => false, 'confirm_hours' => 48,
        'emails' => 'inscricao', 'webhook' => 'sync',
    ]]);
    check_same([
        'email_field' => 'email', 'page' => '/w', 'confirm' => false, 'confirm_hours' => 48,
        'emails' => 'inscricao', 'webhook' => 'sync',
    ], $c->formRegistration('f'));
});

test('registration: email_field ausente, inexistente ou não-email: null', function () {
    $f = rgc_fields();
    check_same(null, rgc_cfg(['fields' => $f, 'registration' => ['page' => '/w']])->formRegistration('f'));
    check_same(null, rgc_cfg(['fields' => $f, 'registration' => ['email_field' => 'zzz', 'page' => '/w']])->formRegistration('f'));
    check_same(null, rgc_cfg(['fields' => $f, 'registration' => ['email_field' => 'nome', 'page' => '/w']])->formRegistration('f'));
});

test('registration: page sem barra inicial: null', function () {
    $c = rgc_cfg(['fields' => rgc_fields(), 'registration' => ['email_field' => 'email', 'page' => 'workshop']]);
    check_same(null, $c->formRegistration('f'));
    check_same(false, $c->formHasRegistration('f'));
});

test('registration: com steps, null (v1 proíbe os dois juntos)', function () {
    $c = rgc_cfg(['fields' => rgc_fields(), 'steps' => [['nome'], ['email']],
        'registration' => ['email_field' => 'email', 'page' => '/w']]);
    check_same(null, $c->formRegistration('f'));
});

test('registration: confirm_hours inválido (0, "x", -3) cai em 24', function () {
    foreach ([0, 'x', -3] as $h) {
        $c = rgc_cfg(['fields' => rgc_fields(), 'registration' => ['email_field' => 'email', 'page' => '/w', 'confirm_hours' => $h]]);
        check_same(24, $c->formRegistration('f')['confirm_hours']);
    }
});

test('registration: confirm não booleano e emails inválido caem no padrão', function () {
    $c = rgc_cfg(['fields' => rgc_fields(), 'registration' => ['email_field' => 'email', 'page' => '/w', 'confirm' => 'false', 'emails' => '../x']]);
    $r = $c->formRegistration('f');
    check_same(true, $r['confirm']);
    check_same('registration', $r['emails']);
});

test('registration: não-array vira null', function () {
    check_same(null, rgc_cfg(['fields' => rgc_fields(), 'registration' => 'x'])->formRegistration('f'));
});
