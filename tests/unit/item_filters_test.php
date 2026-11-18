<?php

declare(strict_types=1);

use Velk\Admin\ItemFilters;
use Velk\App;
use Velk\Config;
use Velk\Models\Item;

/**
 * Filtros avançados da lista de itens do painel: taxonomias, datas de criação
 * e atualização, e campos marcados com `"filterable": true` no site.json.
 *
 * Roda no SQLite do `sib_boot()`, que registra JSON_EXTRACT/JSON_UNQUOTE com o
 * comportamento do MySQL (texto JSON; `true` vira 'true', número vira '5') —
 * o mesmo SQL que vai para produção.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';

if (!function_exists('ift_boot')) {
    function ift_boot(): App
    {
        $app = sib_boot();
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $site['item_types']['post']['taxonomies'] = ['categoria', 'secao'];
        $site['item_types']['post']['fields'] = [
            ['name' => 'cor', 'type' => 'select', 'label' => 'Cor', 'filterable' => true,
                'options' => ['azul' => 'Azul', 'verde' => 'Verde']],
            ['name' => 'destaque', 'type' => 'boolean', 'label' => 'Destaque', 'filterable' => true],
            ['name' => 'evento', 'type' => 'date', 'label' => 'Data do evento', 'filterable' => true],
            ['name' => 'preco', 'type' => 'number', 'label' => 'Preço', 'filterable' => true],
            ['name' => 'autor', 'type' => 'item', 'label' => 'Autor', 'item_type' => 'docs', 'filterable' => true],
            ['name' => 'resumo', 'type' => 'text', 'label' => 'Resumo'],
            ['name' => 'tipo', 'type' => 'select', 'label' => 'Tipo', 'options' => ['a' => 'A']],
            ['type' => 'group', 'label' => 'Extra', 'fields' => [
                ['name' => 'nivel', 'type' => 'select', 'label' => 'Nível', 'filterable' => true, 'options' => ['1' => 'Um', '2' => 'Dois']],
            ]],
            ['name' => 'lista', 'type' => 'repeater', 'label' => 'Lista', 'fields' => [
                ['name' => 'sub', 'type' => 'select', 'filterable' => true, 'options' => ['x' => 'X']],
            ]],
        ];
        $prop->setValue($app->config, $site);
        return $app;
    }

    /** Um post com campos e datas dados. */
    function ift_item(string $slug, array $fields = [], string $created = '2026-01-10 10:00:00', string $updated = '2026-01-10 10:00:00'): int
    {
        $db = App::instance()->db;
        $db->query(
            'INSERT INTO items (type, slug, title, status, fields, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            ['post', $slug, ucfirst($slug), 'published', json_encode($fields), $created, $updated]
        );
        return (int) $db->fetchColumn('SELECT MAX(id) FROM items');
    }

    function ift_tag(int $itemId, int $termId): void
    {
        App::instance()->db->query('INSERT INTO item_term (item_id, term_id) VALUES (?, ?)', [$itemId, $termId]);
    }

    /** Os slugs que a lista do painel mostra com estes parâmetros de URL. */
    function ift_slugs(array $query): array
    {
        $defs = ItemFilters::definitions('post');
        $active = ItemFilters::fromQuery($query, $defs);
        $items = Item::listAdmin('post', null, null, 0, 0, ItemFilters::where($active));
        $slugs = array_map(fn(Item $i) => $i->slug, $items);
        sort($slugs);
        check_same(count($slugs), Item::countAdmin('post', null, null, ItemFilters::where($active)), 'listAdmin e countAdmin concordam');
        return $slugs;
    }
}

test('definitions: só campos filterable dos tipos de valor fechado, inclusive em grupo; repetidor fica de fora', function () {
    ift_boot();
    $names = array_map(fn($f) => $f['name'], ItemFilters::definitions('post')['fields']);
    check_same(['cor', 'destaque', 'evento', 'preco', 'autor', 'nivel'], $names);
});

test('definitions: as taxonomias do tipo, com os termos em ordem de árvore', function () {
    ift_boot();
    $pai = sib_term('secao', 'pai');
    sib_term('secao', 'filho', [], $pai);
    sib_term('categoria', 'a');
    $defs = ItemFilters::definitions('post');
    check_same(['categoria', 'secao'], array_map(fn($t) => $t['key'], $defs['taxonomies']));
    $secao = $defs['taxonomies'][1];
    check_same(true, $secao['hierarchical']);
    check_same([['Pai', 0], ['Filho', 1]], array_map(fn($t) => [$t['label'], $t['depth']], $secao['terms']));
});

test('fromQuery: ignora taxonomia, termo, campo e valor desconhecidos', function () {
    ift_boot();
    $a = sib_term('categoria', 'a');
    $outra = sib_term('tag', 'x');
    $defs = ItemFilters::definitions('post');
    $active = ItemFilters::fromQuery([
        'tax' => ['categoria' => (string) $a, 'tag' => (string) $outra, 'secao' => 'abc'],
        'f' => ['cor' => 'roxo', 'resumo' => 'oi', 'destaque' => 'talvez', 'nao_existe' => '1'],
        'created_from' => '2026-13-40',
    ], $defs);
    check_same(['categoria' => $a], $active['taxonomies']);
    check_same([], $active['fields']);
    check_same(null, $active['created']['from']);
    check_same(1, ItemFilters::activeCount($active));
});

test('filtro por taxonomia', function () {
    ift_boot();
    $a = sib_term('categoria', 'a');
    $b = sib_term('categoria', 'b');
    ift_tag(ift_item('um'), $a);
    ift_tag(ift_item('dois'), $b);
    ift_item('tres');
    check_same(['um'], ift_slugs(['tax' => ['categoria' => (string) $a]]));
});

test('filtro por taxonomia hierárquica: o pai traz os itens dos filhos', function () {
    ift_boot();
    $pai = sib_term('secao', 'pai');
    $filho = sib_term('secao', 'filho', [], $pai);
    $neto = sib_term('secao', 'neto', [], $filho);
    ift_tag(ift_item('no-pai'), $pai);
    ift_tag(ift_item('no-neto'), $neto);
    ift_item('fora');
    check_same(['no-neto', 'no-pai'], ift_slugs(['tax' => ['secao' => (string) $pai]]));
    check_same(['no-neto'], ift_slugs(['tax' => ['secao' => (string) $filho]]));
});

test('filtro por data de criação e de atualização (dias inteiros, de/até)', function () {
    ift_boot();
    ift_item('jan', [], '2026-01-05 08:00:00', '2026-03-01 09:00:00');
    ift_item('fev', [], '2026-02-10 23:59:59', '2026-02-10 23:59:59');
    ift_item('mar', [], '2026-03-01 00:00:00', '2026-03-02 00:00:00');
    check_same(['fev'], ift_slugs(['created_from' => '2026-02-01', 'created_to' => '2026-02-10']));
    check_same(['fev', 'mar'], ift_slugs(['created_from' => '2026-02-01']));
    check_same(['fev', 'jan'], ift_slugs(['updated_to' => '2026-03-01']));
});

test('filtro por campo de seleção, inclusive dentro de grupo', function () {
    ift_boot();
    ift_item('azul', ['cor' => 'azul', 'nivel' => '2']);
    ift_item('verde', ['cor' => 'verde', 'nivel' => '1']);
    ift_item('sem');
    check_same(['azul'], ift_slugs(['f' => ['cor' => 'azul']]));
    check_same(['azul'], ift_slugs(['f' => ['nivel' => '2']]));
});

test('filtro por checkbox: Sim pega true; Não pega false e quem nunca salvou o campo', function () {
    ift_boot();
    ift_item('sim', ['destaque' => true]);
    ift_item('nao', ['destaque' => false]);
    ift_item('vazio');
    check_same(['sim'], ift_slugs(['f' => ['destaque' => '1']]));
    check_same(['nao', 'vazio'], ift_slugs(['f' => ['destaque' => '0']]));
});

test('filtro por data e número: faixas com um ou os dois lados', function () {
    ift_boot();
    ift_item('barato', ['preco' => 10, 'evento' => '2026-05-01']);
    ift_item('medio', ['preco' => 50.5, 'evento' => '2026-06-15']);
    ift_item('caro', ['preco' => 200, 'evento' => '2026-07-30']);
    check_same(['caro', 'medio'], ift_slugs(['f' => ['preco' => ['min' => '50']]]));
    check_same(['barato', 'medio'], ift_slugs(['f' => ['preco' => ['max' => '50.5']]]));
    check_same(['medio'], ift_slugs(['f' => ['evento' => ['from' => '2026-06-01', 'to' => '2026-06-30']]]));
});

test('filtro por campo item', function () {
    ift_boot();
    $doc = sib_item('docs', 'manual');
    ift_item('com', ['autor' => $doc]);
    ift_item('outro', ['autor' => $doc + 100]);
    check_same(['com'], ift_slugs(['f' => ['autor' => (string) $doc]]));
});

test('filtros combinados valem todos ao mesmo tempo', function () {
    ift_boot();
    $a = sib_term('categoria', 'a');
    ift_tag(ift_item('certo', ['cor' => 'azul']), $a);
    ift_item('so-cor', ['cor' => 'azul']);
    ift_tag(ift_item('so-tax', ['cor' => 'verde']), $a);
    check_same(['certo'], ift_slugs(['tax' => ['categoria' => (string) $a], 'f' => ['cor' => 'azul']]));
});

test('nome de campo vai no caminho JSON só depois de validado contra o schema', function () {
    ift_boot();
    $defs = ItemFilters::definitions('post');
    $active = ItemFilters::fromQuery(['f' => ['cor") OR 1=1 --' => 'azul']], $defs);
    check_same([], $active['fields']);
    check_same([[], []], ItemFilters::where($active));
});

test('faixa de número deixa de fora quem salvou o campo em branco (null) ou vazio', function () {
    ift_boot();
    ift_item('com', ['preco' => 10]);
    ift_item('nulo', ['preco' => null]);
    ift_item('vazio', ['preco' => '']);
    ift_item('sem');
    check_same(['com'], ift_slugs(['f' => ['preco' => ['max' => '50']]]));
    check_same(['com'], ift_slugs(['f' => ['preco' => ['min' => '-5']]]));
});

test('faixa de data deixa de fora quem salvou a data em branco', function () {
    ift_boot();
    ift_item('com', ['evento' => '2026-06-10']);
    ift_item('vazio', ['evento' => '']);
    ift_item('nulo', ['evento' => null]);
    check_same(['com'], ift_slugs(['f' => ['evento' => ['to' => '2026-12-31']]]));
});

test('número infinito na URL é ignorado', function () {
    ift_boot();
    $active = ItemFilters::fromQuery(['f' => ['preco' => ['min' => '1e999']]], ItemFilters::definitions('post'));
    check_same([], $active['fields']);
});

test('campos por template: seleção com o mesmo nome junta as opções de todos os templates', function () {
    $app = ift_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types']['post']['fields_mode'] = 'per_template';
    $site['item_types']['post']['templates'] = [
        'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => [
            ['name' => 'cor', 'type' => 'select', 'filterable' => true, 'options' => ['azul' => 'Azul']],
        ]],
        'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => [
            ['name' => 'cor', 'type' => 'select', 'filterable' => true, 'options' => ['verde' => 'Verde']],
            ['name' => 'destaque', 'type' => 'text', 'filterable' => true],
        ]],
    ];
    $prop->setValue($app->config, $site);
    $fields = ItemFilters::definitions('post')['fields'];
    check_same(['cor'], array_map(fn($f) => $f['name'], $fields));
    check_same(['azul' => 'Azul', 'verde' => 'Verde'], $fields[0]['options']);
});

test('data no ano 9999 ou além é ignorada (o "até" somaria um dia e passaria de 9999)', function () {
    ift_boot();
    $active = ItemFilters::fromQuery(['created_to' => '9999-12-31', 'updated_from' => '9998-01-01'], ItemFilters::definitions('post'));
    check_same(null, $active['created']['to']);
    check_same('9998-01-01', $active['updated']['from']);
});
