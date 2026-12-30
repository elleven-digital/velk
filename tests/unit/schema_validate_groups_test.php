<?php

declare(strict_types=1);

/**
 * `bin/velk schema:validate`: referência a grupo reutilizável que não existe
 * e listas de campos que a conferência não olhava — os `fields` próprios das
 * taxonomias, os dos modelos (`templates`) e os de `page_templates`. O
 * resolveFields() descarta a referência errada sem avisar: aqui é o aviso.
 */

require_once dirname(__DIR__) . '/fixtures/site_json_cli.php';

if (!function_exists('svg_site')) {
    /** O site.json do tema, com as chaves alteradas pela função. */
    function svg_saida(callable $change): string
    {
        $site = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/theme/site.json'), true);
        return sjc_velk('schema:validate', $change($site));
    }
}

test('schema:validate: grupo que não existe é apontado em qualquer nível e em qualquer lista', function () {
    $out = svg_saida(function (array $site): array {
        $page = array_key_first($site['pages']);
        $site['pages'][$page]['fields'][] = ['name' => 'svg_r', 'type' => 'repeater', 'fields' => [['group' => 'g_no_repetidor']]];
        $type = array_key_first($site['item_types']);
        $site['item_types'][$type]['fields'][] = ['name' => 'svg_f', 'type' => 'flexible', 'layouts' => ['l' => ['fields' => [['group' => 'g_no_layout']]]]];
        $tax = array_key_first($site['taxonomies']);
        $site['taxonomies'][$tax]['fields'][] = ['group' => 'g_na_taxonomia'];
        $site['page_templates']['svg_modelo'] = ['label' => 'Modelo', 'file' => 'landing.php', 'fields' => [['group' => 'g_no_modelo']]];
        $site['item_types']['svg_tipo'] = ['label' => 'Tipo', 'slug' => 'svg-tipo', 'has_page' => false, 'fields' => [], 'templates' => [
            'um' => ['label' => 'Um', 'file' => 'landing.php', 'fields' => [['group' => 'g_no_template']]],
        ]];
        $site['field_groups']['svg_grupo'] = ['label' => 'G', 'fields' => [['group' => 'g_no_grupo']]];
        return $site;
    });
    foreach (['g_no_repetidor', 'g_no_layout', 'g_na_taxonomia', 'g_no_modelo', 'g_no_template', 'g_no_grupo'] as $nome) {
        check(str_contains($out, "unknown field group reference \"{$nome}\" (not declared in field_groups)."), "{$nome} não apontado:\n{$out}");
    }
});

test('schema:validate: grupo que inclui a si mesmo é apontado', function () {
    $out = svg_saida(function (array $site): array {
        $site['field_groups']['svg_a'] = ['label' => 'A', 'fields' => [['group' => 'svg_b']]];
        $site['field_groups']['svg_b'] = ['label' => 'B', 'fields' => [['name' => 'r', 'type' => 'repeater', 'fields' => [['group' => 'svg_a']]]]];
        return $site;
    });
    check(str_contains($out, 'field_groups "svg_a": includes itself'), $out);
});

test('schema:validate: os campos próprios de uma taxonomia e de um modelo de página são conferidos', function () {
    $out = svg_saida(function (array $site): array {
        $repetido = [['name' => 'svg_x', 'type' => 'text'], ['name' => 'svg_x', 'type' => 'text']];
        $tax = array_key_first($site['taxonomies']);
        $site['taxonomies'][$tax]['fields'] = $repetido;
        $site['page_templates']['svg_modelo'] = ['label' => 'Modelo', 'file' => 'landing.php', 'fields' => $repetido];
        return $site;
    });
    check(preg_match('/Taxonomy "[^"]+": duplicate field name "svg_x"/', $out) === 1, $out);
    check(str_contains($out, 'Page template "svg_modelo": duplicate field name "svg_x"'), $out);
});
