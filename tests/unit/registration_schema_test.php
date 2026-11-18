<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/schema_validate_form.php';

/**
 * `forms.<id>.registration` no schema:validate (spec 2026-11-13, "site.json").
 *
 * Em runtime a configuração malformada degrada para "formulário comum" sem
 * dizer nada; o linter é o único lugar onde isso vira erro legível.
 */

if (!function_exists('rgs_reg')) {
    /** @param array<string,mixed> $over */
    function rgs_reg(array $over = []): array
    {
        return array_merge(['email_field' => 'email', 'page' => '/w'], $over);
    }
}

if (!function_exists('rgs_with_templates')) {
    /** Cria theme/emails/tmp-svf/{confirm,already}.php e apaga sempre. */
    function rgs_with_templates(callable $fn): mixed
    {
        $dir = dirname(__DIR__, 2) . '/theme/emails/tmp-svf';
        $parent = dirname($dir);
        $madeParent = !is_dir($parent);
        try {
            if (!is_dir($dir)) { mkdir($dir, 0775, true); }
            file_put_contents($dir . '/confirm.php', '<?php');
            file_put_contents($dir . '/already.php', '<?php');
            return $fn();
        } finally {
            @unlink($dir . '/confirm.php');
            @unlink($dir . '/already.php');
            @rmdir($dir);
            if ($madeParent) { @rmdir($parent); }
        }
    }
}

test('registration schema: não-objeto', function () {
    check(str_contains(svf_validate(['registration' => 'x']), "'registration' must be an object"));
});

test('registration schema: email_field ausente, inexistente, não-email, não obrigatório', function () {
    $out = svf_validate(['registration' => ['page' => '/w', 'emails' => 'x', 'confirm' => false]]);
    check(str_contains($out, "'email_field'"));
    $out = svf_validate(['registration' => rgs_reg(['email_field' => 'zzz', 'confirm' => false])]);
    check(str_contains($out, "'email_field'") && str_contains($out, 'zzz') && str_contains($out, 'Available:'));
    $out = svf_validate(['registration' => rgs_reg(['email_field' => 'nome', 'confirm' => false])]);
    check(str_contains($out, "'email_field'") && str_contains($out, 'type "email"'));
    $out = svf_validate(['fields' => [['name' => 'email', 'type' => 'email']], 'registration' => rgs_reg(['confirm' => false])]);
    check(str_contains($out, "'email_field'") && str_contains($out, 'required'));
});

test('registration schema: page sem barra', function () {
    check(str_contains(svf_validate(['registration' => rgs_reg(['page' => 'workshop', 'confirm' => false])]), "'page' must start with \"/\""));
});

test('registration schema: confirm não booleano', function () {
    check(str_contains(svf_validate(['registration' => rgs_reg(['confirm' => 'true'])]), "'confirm' must be a boolean"));
});

test('registration schema: confirm_hours inválido', function () {
    foreach ([0, '5', -1, 1.5] as $h) {
        $out = svf_validate(['registration' => rgs_reg(['confirm' => false, 'confirm_hours' => $h])]);
        check(str_contains($out, "'confirm_hours' must be an integer ≥ 1"), 'confirm_hours=' . json_encode($h));
    }
});

test('registration schema: emails fora do padrão', function () {
    $out = svf_validate(['registration' => rgs_reg(['confirm' => false, 'emails' => '../x'])]);
    check(str_contains($out, "'emails' must match [a-z0-9_-]+"));
});

test('registration schema: pasta sem confirm.php/already.php com confirm true', function () {
    $out = svf_validate(['registration' => rgs_reg(['emails' => 'nao-existe-svf'])]);
    check(str_contains($out, 'theme/emails/nao-existe-svf/confirm.php'));
    check(str_contains($out, 'theme/emails/nao-existe-svf/already.php'));
});

test('registration schema: com confirm false, nenhum modelo é exigido', function () {
    $out = svf_validate(['registration' => rgs_reg(['confirm' => false, 'emails' => 'nao-existe-svf'])]);
    check(!str_contains($out, 'theme/emails/nao-existe-svf'), $out);
    check(!str_contains($out, 'confirm.php') && !str_contains($out, 'already.php'), $out);
    check(str_contains($out, 'site.json is valid.'), $out);
});

test('registration schema: junto com steps', function () {
    $out = svf_validate([
        'fields' => [['name' => 'nome', 'type' => 'text'], ['name' => 'email', 'type' => 'email', 'required' => true]],
        'steps' => [['nome'], ['email']],
        'registration' => rgs_reg(['confirm' => false]),
    ]);
    check(str_contains($out, "'registration' cannot be combined with 'steps'"));
});

test('registration schema: webhook inválido', function () {
    foreach ([3, '', [], ['a', 4]] as $w) {
        $out = svf_validate(['registration' => rgs_reg(['confirm' => false, 'webhook' => $w])]);
        check(str_contains($out, "'webhook' must be a function name or a list of them"), 'webhook=' . json_encode($w));
    }
});

test('registration schema: chave desconhecida é aviso, não erro', function () {
    $out = rgs_with_templates(fn() => svf_validate(['registration' => rgs_reg(['emails' => 'tmp-svf', 'confrim' => true])]));
    check(str_contains($out, 'Warnings:') && str_contains($out, 'confrim'), $out);
    check(str_contains($out, 'site.json is valid.'), $out);
});

test('registration schema: definição válida não gera issue de registration', function () {
    $out = rgs_with_templates(fn() => svf_validate(['registration' => rgs_reg(['emails' => 'tmp-svf', 'webhook' => ['a', 'b'], 'confirm_hours' => 12])]));
    // O aviso de APP_URL vazio depende do .env da máquina, não da definição.
    $semAviso = implode("\n", array_filter(explode("\n", $out), fn($l) => !str_contains($l, 'APP_URL is empty')));
    check(!str_contains($semAviso, 'registration'), $out);
    check(str_contains($out, 'site.json is valid.'), $out);
});
