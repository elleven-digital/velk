<?php

declare(strict_types=1);

use Velk\App;
use Velk\Models\Item;

/**
 * A troca de template pela API (itens, termos, páginas): o campo com o mesmo
 * nome e o mesmo tipo nos dois templates mantém o valor; o que muda de tipo
 * zera (senão um texto nunca limpo viraria richtext); o resto do template
 * antigo sai. Vale também para as traduções. E, com um template que o
 * site.json não tem mais, os campos não são regravados.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

function ats_boot(): App
{
    $sub = fn(string $type): array => [['name' => 't', 'type' => $type]];
    $a = [
        ['name' => 'texto', 'type' => 'text'],
        ['name' => 'corpo', 'type' => 'textarea'],
        ['name' => 'banner', 'type' => 'text'],
        ['type' => 'group', 'name' => 'g', 'fields' => [['name' => 'dentro', 'type' => 'text']]],
        ['name' => 'lista', 'type' => 'repeater', 'fields' => $sub('text')],
        ['name' => 'linhas', 'type' => 'repeater', 'fields' => $sub('textarea')],
    ];
    $b = [
        ['name' => 'dentro', 'type' => 'text'],
        ['name' => 'texto', 'type' => 'text', 'label' => 'Outro rótulo'],
        ['name' => 'corpo', 'type' => 'richtext'],
        ['name' => 'video', 'type' => 'text'],
        ['name' => 'lista', 'type' => 'repeater', 'fields' => $sub('text')],
        ['name' => 'linhas', 'type' => 'repeater', 'fields' => $sub('richtext')],
    ];
    return api_boot(function (array $site) use ($a, $b): array {
        $templates = [
            'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => $a],
            'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => $b],
        ];
        $site['item_types']['pagina'] = ['label' => 'Páginas', 'slug' => 'pagina', 'templates' => $templates];
        $site['taxonomies']['pais'] = ['label' => 'Países', 'slug' => 'pais', 'templates' => $templates];
        $site['page_templates'] = $templates;
        return $site;
    });
}

function ats_token(): string
{
    return api_token(['items:pagina' => ['read', 'write'], 'terms:pais' => ['read', 'write'], 'pages' => ['read', 'write']]);
}

/** Corpo de criação no template `a`, com inglês. */
function ats_body(string $nameKey): array
{
    return [
        $nameKey => 'Um',
        'template' => 'a',
        'fields' => [
            'texto' => 'fica', 'corpo' => '<script>x</script>', 'banner' => 'sai', 'dentro' => 'd',
            'lista' => [['t' => 'l']], 'linhas' => [['t' => '<script>y</script>']],
        ],
        'translations' => ['en' => [$nameKey => 'One', 'fields' => ['texto' => 'stays', 'corpo' => '<script>z</script>', 'banner' => 'goes']]],
    ];
}

/** Rota base, tabela e coluna da chave, por recurso. */
function ats_resources(): array
{
    return [
        'item' => ['/items/pagina', 'title', 'id', 'items', 'id'],
        'termo' => ['/terms/pais', 'name', 'id', 'terms', 'id'],
        'página' => ['/pages', 'title', 'key', 'pages', 'page_key'],
    ];
}

function ats_row(string $table, string $column, mixed $key): array
{
    $row = App::instance()->db->fetch("SELECT fields, fields_translations FROM {$table} WHERE {$column} = ?", [$key]);
    return [json_decode((string) $row['fields'], true), json_decode((string) ($row['fields_translations'] ?? ''), true)];
}

test('API troca de template: campo de mesmo nome e tipo fica; tipo diferente zera; traduções seguem a mesma regra', function () {
    foreach (ats_resources() as $label => [$path, $nameKey, $idKey, $table, $column]) {
        ats_boot();
        $token = ats_token();
        $id = api_json(api_call('POST', $path, $token, ats_body($nameKey)), 201)['data'][$idKey];

        $data = api_json(api_call('PATCH', "{$path}/{$id}", $token, ['template' => 'b']))['data'];
        check_same('b', $data['template'], $label);
        check_same('fica', $data['fields']['texto'], "{$label}: mesmo nome e tipo");
        check_same('d', $data['fields']['dentro'], "{$label}: dentro de group");
        check_same([['t' => 'l']], $data['fields']['lista'], "{$label}: repeater igual");
        check_same(null, $data['fields']['video'], "{$label}: campo novo");

        [$fields, $translations] = ats_row($table, $column, $id);
        check(!array_key_exists('banner', $fields), "{$label}: campo só do antigo");
        check(!str_contains(json_encode($fields), '<script'), "{$label}: texto não vira richtext sem limpeza: " . json_encode($fields));
        check_same(['en' => ['texto' => 'stays']], $translations, "{$label}: traduções");
    }
});

test('API troca de template: o valor mandado no corpo vale e as traduções do corpo se juntam às que ficaram', function () {
    foreach (ats_resources() as $label => [$path, $nameKey, $idKey, $table, $column]) {
        ats_boot();
        $token = ats_token();
        $id = api_json(api_call('POST', $path, $token, ats_body($nameKey)), 201)['data'][$idKey];
        api_json(api_call('PATCH', "{$path}/{$id}", $token, [
            'template' => 'b',
            'fields' => ['texto' => 'novo', 'corpo' => '<p>ok</p>'],
            'translations' => ['en' => ['fields' => ['corpo' => '<p>yes</p>']]],
        ]));
        [$fields, $translations] = ats_row($table, $column, $id);
        check_same(['novo', '<p>ok</p>', 'd'], [$fields['texto'], $fields['corpo'], $fields['dentro']], $label);
        $en = $translations['en'];
        ksort($en);
        check_same(['corpo' => '<p>yes</p>', 'texto' => 'stays'], $en, $label);
    }
});

test('API: template que o site.json não tem mais — gravar campos dá 422 e nada se perde; escolher outro mantém o que serve, limpo', function () {
    foreach (ats_resources() as $label => [$path, $nameKey, $idKey, $table, $column]) {
        $app = ats_boot();
        $token = ats_token();
        $id = api_json(api_call('POST', $path, $token, ats_body($nameKey)), 201)['data'][$idKey];
        $app->db->query("UPDATE {$table} SET template = 'velho' WHERE {$column} = ?", [$id]);
        $before = ats_row($table, $column, $id);

        $get = api_json(api_call('GET', "{$path}/{$id}", $token))['data'];
        foreach ([['fields' => []], ['seo' => ['meta_title' => 'M']], ['translations' => ['en' => ['fields' => []]]], $get] as $body) {
            if (isset($body['seo']) && $label === 'termo') {
                continue;
            }
            $err = api_error(api_call('PATCH', "{$path}/{$id}", $token, $body), 422, 'validation_failed');
            check(isset($err['fields']['template']), $label . ': ' . json_encode($err));
        }
        check_same($before, ats_row($table, $column, $id), "{$label}: nada gravado");
        api_json(api_call('PATCH', "{$path}/{$id}", $token, [$nameKey => 'Dois']));
        check_same($before[0], ats_row($table, $column, $id)[0], "{$label}: só o nome não mexe nos campos");

        $warnings = api_json(api_call('PATCH', "{$path}/{$id}", $token, ['template' => 'b']))['warnings'] ?? [];
        check(in_array('richtext_cleaned', array_column($warnings, 'code'), true), $label . ': ' . json_encode($warnings));
        [$fields] = ats_row($table, $column, $id);
        check_same('fica', $fields['texto'], $label);
        check_same('d', $fields['dentro'], $label);
        check(!str_contains(json_encode($fields), '<script'), "{$label}: o que fica passa pela limpeza: " . json_encode($fields));
    }
});

test('API: site.json com fields só em parte dos templates — gravar campos dá 422 e nada se perde', function () {
    foreach (['item' => 'item_types', 'termo' => 'taxonomies'] as $label => $section) {
        [$path, $nameKey, $idKey, $table, $column] = ats_resources()[$label];
        $app = ats_boot();
        $token = ats_token();
        $id = api_json(api_call('POST', $path, $token, ats_body($nameKey)), 201)['data'][$idKey];
        $before = ats_row($table, $column, $id);
        $prop = new ReflectionProperty(Velk\Config::class, 'site');
        $site = $prop->getValue($app->config);
        unset($site[$section][basename($path)]['templates']['b']['fields']);
        $prop->setValue($app->config, $site);

        foreach ([['fields' => []], ['template' => 'b'], ['translations' => ['en' => ['fields' => []]]]] as $body) {
            $err = api_error(api_call('PATCH', "{$path}/{$id}", $token, $body), 422, 'validation_failed');
            check(isset($err['fields']['template']), $label);
        }
        check_same($before, ats_row($table, $column, $id), $label);
        api_json(api_call('PATCH', "{$path}/{$id}", $token, [$nameKey => 'Dois']));
        check_same($before, ats_row($table, $column, $id), "{$label}: só o nome");
    }
});

test('API troca de template: item vendável com flexible mantém preço, SEO e o flexible igual; i18n desligado não quebra', function () {
    $flex = fn(string $type): array => ['name' => 'blocos', 'type' => 'flexible', 'layouts' => ['l' => ['label' => 'L', 'fields' => [['name' => 't', 'type' => $type]]]]];
    foreach (['text' => [['_layout' => 'l', 't' => 'v']], 'richtext' => []] as $newType => $expected) {
        $app = api_boot(function (array $site) use ($flex, $newType): array {
            $site['i18n'] = ['enabled' => false];
            $site['item_types']['pagina'] = ['label' => 'P', 'slug' => 'pagina', 'sellable' => true, 'templates' => [
                'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => [$flex('text')]],
                'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => [$flex($newType)]],
            ]];
            return $site;
        });
        $token = api_token(['items:pagina' => ['read', 'write']]);
        $id = api_json(api_call('POST', '/items/pagina', $token, [
            'title' => 'Um', 'template' => 'a',
            'fields' => ['blocos' => [['_layout' => 'l', 't' => 'v']], 'price' => '10'], 'seo' => ['meta_title' => 'M'],
        ]), 201)['data']['id'];
        $data = api_json(api_call('PATCH', "/items/pagina/{$id}", $token, ['template' => 'b']))['data'];
        check_same($expected, $data['fields']['blocos'], $newType);
        check_same('10', $data['fields']['price']);
        check_same('M', $data['seo']['meta_title']);
    }
});

test('API: sair de um template que o site.json não tem mais avisa o que zerou, menos o que veio no corpo', function () {
    foreach ([[], ['sel' => 'y']] as $fields) {
        $app = api_boot(function (array $site): array {
            $site['item_types']['pagina'] = ['label' => 'P', 'slug' => 'pagina', 'templates' => [
                'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => [['name' => 'sel', 'type' => 'text']]],
                'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => [['name' => 'sel', 'type' => 'select', 'options' => ['y' => 'Y']]]],
            ]];
            return $site;
        });
        $token = api_token(['items:pagina' => ['read', 'write']]);
        $id = api_json(api_call('POST', '/items/pagina', $token, ['title' => 'Um', 'template' => 'a', 'fields' => ['sel' => 'x']]), 201)['data']['id'];
        $app->db->query("UPDATE items SET template = 'velho' WHERE id = ?", [$id]);
        $r = api_json(api_call('PATCH', "/items/pagina/{$id}", $token, ['template' => 'b'] + ($fields !== [] ? ['fields' => $fields] : [])));
        check_same($fields['sel'] ?? null, $r['data']['fields']['sel']);
        check_same($fields === [] ? [['field_reset', 'fields.sel']] : [], array_map(fn($w) => [$w['code'], $w['field']], $r['warnings'] ?? []));
    }
});
