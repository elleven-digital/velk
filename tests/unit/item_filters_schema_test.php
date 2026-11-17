<?php

declare(strict_types=1);

/**
 * `"filterable"` nos campos de item_types, no schema:validate.
 *
 * Um `filterable` num tipo que não dá filtro (texto livre) ou dentro de um
 * repetidor seria ignorado em silêncio — o dev marcaria o campo e o filtro
 * nunca apareceria. O linter é onde isso vira erro legível.
 *
 * Molde: form_step_schema_test.php — altera e restaura o theme/site.json real.
 */

if (!function_exists('ifs_validate')) {
    /** Acrescenta $fields aos campos do item type `autor` e roda o validate. */
    function ifs_validate(array $fields): string
    {
        $raiz = dirname(__DIR__, 2);
        $origem = $raiz . '/theme/site.json';
        if (!is_file($origem)) {
            throw new RuntimeException('ifs_validate: theme/site.json ausente — este teste precisa de um theme/ real');
        }
        $backup = $origem . '.ifs-backup';
        if (is_file($backup)) { rename($backup, $origem); }

        $site = json_decode((string) file_get_contents($origem), true);
        $site['item_types']['autor']['fields'] = array_merge((array) ($site['item_types']['autor']['fields'] ?? []), $fields);

        if (!copy($origem, $backup)) { throw new RuntimeException('ifs_validate: backup falhou'); }
        try {
            file_put_contents($origem, json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($raiz . '/bin/velk') . ' schema:validate 2>&1');
        } finally {
            if (!rename($backup, $origem)) { throw new RuntimeException('ifs_validate: restore falhou'); }
        }
        return is_string($out) ? $out : '';
    }
}

test('filterable: tipos de valor fechado passam, inclusive dentro de grupo', function () {
    $out = ifs_validate([
        ['name' => 'f_sel', 'type' => 'select', 'label' => 'S', 'filterable' => true, 'options' => ['a' => 'A']],
        ['name' => 'f_bool', 'type' => 'boolean', 'label' => 'B', 'filterable' => true],
        ['name' => 'f_data', 'type' => 'date', 'label' => 'D', 'filterable' => false],
        ['type' => 'group', 'label' => 'G', 'fields' => [
            ['name' => 'f_num', 'type' => 'number', 'label' => 'N', 'filterable' => true],
        ]],
    ]);
    check(!str_contains($out, 'filterable'), $out);
    check(str_contains($out, 'site.json is valid'), $out);
});

test('filterable: texto livre é recusado', function () {
    $out = ifs_validate([['name' => 'f_txt', 'type' => 'text', 'label' => 'T', 'filterable' => true]]);
    check(str_contains($out, 'field "f_txt" is "text", which can\'t be filterable (filterable types: select, boolean, date, number, item).'), $out);
});

test('filterable: precisa ser booleano', function () {
    $out = ifs_validate([['name' => 'f_sel2', 'type' => 'select', 'label' => 'S', 'filterable' => 'true', 'options' => ['a' => 'A']]]);
    check(str_contains($out, 'field "f_sel2": \'filterable\' must be a boolean (true/false, unquoted).'), $out);
});

test('filterable: dentro de repetidor é recusado', function () {
    $out = ifs_validate([['name' => 'f_rep', 'type' => 'repeater', 'label' => 'R', 'fields' => [
        ['name' => 'f_sub', 'type' => 'select', 'label' => 'S', 'filterable' => true, 'options' => ['a' => 'A']],
    ]]]);
    check(str_contains($out, 'field "f_sub" is inside a repeater or flexible field and can\'t be filterable.'), $out);
});

test('filterable: fora de item type não tem efeito e é recusado', function () {
    $raiz = dirname(__DIR__, 2);
    $origem = $raiz . '/theme/site.json';
    $backup = $origem . '.ifs-backup';
    $site = json_decode((string) file_get_contents($origem), true);
    $key = array_key_first($site['pages']);
    $site['pages'][$key]['fields'] = array_merge((array) ($site['pages'][$key]['fields'] ?? []), [
        ['name' => 'f_pag', 'type' => 'select', 'label' => 'S', 'filterable' => true, 'options' => ['a' => 'A']],
    ]);
    copy($origem, $backup);
    try {
        file_put_contents($origem, json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($raiz . '/bin/velk') . ' schema:validate 2>&1');
    } finally {
        rename($backup, $origem);
    }
    check(str_contains($out, 'field "f_pag": \'filterable\' only works on item type fields (it filters the admin item list).'), $out);
});
