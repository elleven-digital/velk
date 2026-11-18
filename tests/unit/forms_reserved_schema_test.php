<?php

declare(strict_types=1);

/**
 * schema:validate e duas armadilhas dos formulários (3.11):
 *
 * - id `new` ou `create` num formulário do site.json: `/admin/forms/new` é a
 *   tela de criar formulário do painel, e a página dele ficaria inacessível;
 * - inscrição com APP_URL vazio: o link do e-mail sairia com o host do
 *   cabeçalho da requisição, que quem envia o formulário controla.
 *
 * Molde: form_step_schema_test.php — altera e restaura o theme/site.json real.
 */

if (!function_exists('frs_validate')) {
    function frs_validate(array $extraForms, array $env = [], array $rootPatch = []): string
    {
        $raiz = dirname(__DIR__, 2);
        $origem = $raiz . '/theme/site.json';
        if (!is_file($origem)) {
            throw new RuntimeException('frs_validate: theme/site.json ausente — este teste precisa de um theme/ real');
        }
        $backup = $origem . '.frs-backup';
        if (is_file($backup)) { rename($backup, $origem); }

        $site = json_decode((string) file_get_contents($origem), true);
        $site['forms'] = $extraForms + (array) ($site['forms'] ?? []);
        $site = array_replace_recursive($site, $rootPatch);

        if (!copy($origem, $backup)) { throw new RuntimeException('frs_validate: backup falhou'); }
        try {
            file_put_contents($origem, json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $prefix = '';
            foreach ($env as $k => $v) {
                $prefix .= $k . '=' . escapeshellarg($v) . ' ';
            }
            $out = shell_exec($prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($raiz . '/bin/velk') . ' schema:validate 2>&1');
        } finally {
            if (!rename($backup, $origem)) { throw new RuntimeException('frs_validate: restore falhou'); }
        }
        return is_string($out) ? $out : '';
    }
}

test('formulário do site.json com id "new" é recusado; "create" não (nenhuma rota usa)', function () {
    $def = ['label' => 'X', 'fields' => [['name' => 'nome', 'type' => 'text']]];
    $out = frs_validate(['new' => $def, 'create' => $def]);
    check(str_contains($out, 'Form "new": the id "new" is reserved by the admin (/admin/forms/new); rename the form.'), $out);
    check(!str_contains($out, 'Form "create": the id'), $out);
});

test('rota de membros em /registration com formulário de inscrição é recusada', function () {
    $out = frs_validate([], [], ['members' => ['routes' => ['register' => '/registration']]]);
    check(str_contains($out, "members.routes.register is \"/registration\", which the registration buttons post to"), $out);
});

test('inscrição com APP_URL vazio gera aviso; com APP_URL, não', function () {
    $out = frs_validate([], ['APP_URL' => '']);
    check(str_contains($out, 'APP_URL is empty'), $out);
    $out = frs_validate([], ['APP_URL' => 'https://site.test']);
    check(!str_contains($out, 'APP_URL is empty'), $out);
});
