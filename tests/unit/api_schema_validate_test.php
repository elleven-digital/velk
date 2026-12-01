<?php

declare(strict_types=1);

/**
 * schema:validate e a API REST: com `api.enabled`, `/api` e tudo abaixo dele
 * é da API (o ApiKernel entra antes do painel, dos membros, da loja e do
 * FrontRouter). Página, tipo de item, taxonomia ou rota de membros/loja ali
 * ficaria inalcançável. Com a API desligada nada disso é checado.
 *
 * Molde: forms_reserved_schema_test.php — altera e restaura o theme/site.json
 * real (o restore fica no `finally`, e um backup esquecido por uma execução
 * interrompida é devolvido antes de começar).
 */

if (!function_exists('asv_validate')) {
    function asv_validate(array $rootPatch): string
    {
        $raiz = dirname(__DIR__, 2);
        $origem = $raiz . '/theme/site.json';
        if (!is_file($origem)) {
            throw new RuntimeException('asv_validate: theme/site.json ausente — este teste precisa de um theme/ real');
        }
        $backup = $origem . '.asv-backup';
        if (is_file($backup)) { rename($backup, $origem); }

        $site = json_decode((string) file_get_contents($origem), true);
        unset($site['api']); // o tema local pode estar com a API ligada
        $site = array_replace_recursive($site, $rootPatch);

        if (!copy($origem, $backup)) { throw new RuntimeException('asv_validate: backup falhou'); }
        try {
            file_put_contents($origem, json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($raiz . '/bin/velk') . ' schema:validate 2>&1');
        } finally {
            if (!rename($backup, $origem)) { throw new RuntimeException('asv_validate: restore falhou'); }
        }
        return is_string($out) ? $out : '';
    }

    /** O site.json com tudo o que cai em `/api`: página, subpágina, tipo, taxonomia e rotas. */
    function asv_clashes(): array
    {
        return [
            'pages' => [
                'api' => ['label' => 'API', 'template' => 'page.php'],
                'docs' => ['label' => 'Docs', 'template' => 'page.php', 'url' => 'documentacao', 'parent' => 'api'],
                'apiario' => ['label' => 'Apiário', 'template' => 'page.php'],
            ],
            'item_types' => [
                'endpoint' => ['label' => 'Endpoints', 'slug' => 'api', 'template' => 'single.php', 'fields' => []],
            ],
            'taxonomies' => [
                'api' => ['label' => 'API', 'template' => 'taxonomy.php'],
            ],
            'members' => ['routes' => ['login' => '/api/login']],
            'store' => ['routes' => ['checkout' => '/api']],
        ];
    }

    /** O fim de toda mensagem de caminho reservado. */
    function asv_reserved(): string
    {
        return '"/api" is reserved for the REST API (api.enabled); change the path.';
    }
}

test('com a API ligada, tudo o que cai em /api é recusado', function () {
    $out = asv_validate(asv_clashes() + ['api' => ['enabled' => true]]);
    check(str_contains($out, 'Issues found in site.json'), $out);
    check(str_contains($out, 'Page "api" (path "/api"): ' . asv_reserved()), $out);
    check(str_contains($out, 'Page "docs" (path "/api/documentacao"): ' . asv_reserved()), $out);
    check(str_contains($out, 'Item type "endpoint" (slug "api"): ' . asv_reserved()), $out);
    // Taxonomia sem `slug` usa a chave: `api` cai em /api.
    check(str_contains($out, 'Taxonomy "api" (slug "api"): ' . asv_reserved()), $out);
    check(str_contains($out, 'members.routes.login ("/api/login"): ' . asv_reserved()), $out);
    check(str_contains($out, 'store.routes.checkout ("/api"): ' . asv_reserved()), $out);
    // `/apiario` não é `/api`.
    check(!str_contains($out, 'Page "apiario"'), $out);
});

test('com a API desligada (ou sem a chave), /api fica com o site', function () {
    foreach ([['api' => ['enabled' => false]], []] as $api) {
        $out = asv_validate(asv_clashes() + $api);
        check(!str_contains($out, 'reserved for the REST API'), $out);
        check(!str_contains($out, '"api" must') && !str_contains($out, '"api.enabled" must'), $out);
    }
});

test('"api" que não é objeto, ou "api.enabled" que não é booleano, é erro', function () {
    $out = asv_validate(['api' => ['enabled' => 'sim']]);
    check(str_contains($out, '"api.enabled" must be true or false (unquoted).'), $out);
    $out = asv_validate(['api' => true]);
    check(str_contains($out, '"api" must be an object, e.g. {"enabled": true}.'), $out);
    // Sem `enabled` a API fica desligada, e não é erro.
    $out = asv_validate(['api' => new stdClass()]);
    check(!str_contains($out, '"api" must') && !str_contains($out, '"api.enabled" must'), $out);
});
