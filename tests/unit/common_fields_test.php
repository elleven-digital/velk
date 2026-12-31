<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\FieldRenderer;
use Velk\Models\Item;
use Velk\Models\Option;
use Velk\Models\Page;
use Velk\Models\Term;
use Velk\Services\ItemService;

/**
 * Campos iguais em todos os idiomas (`"translatable": false` no site.json):
 * uma foto, uma data, um telefone. Só o idioma padrão os guarda, e toda
 * tradução ativa lê o valor de lá.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__) . '/fixtures/site_json_cli.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('cf_defs')) {
    /** Um comum em cada lugar em que a marcação vale: solto, em grupo e em aba. */
    function cf_defs(): array
    {
        return [
            ['name' => 'texto', 'type' => 'text'],
            ['name' => 'foto', 'type' => 'image', 'translatable' => false],
            ['type' => 'group', 'label' => 'Contato', 'fields' => [['name' => 'fone', 'type' => 'text', 'translatable' => false]]],
            ['type' => 'tabs', 'tabs' => [
                ['label' => 'Agenda', 'fields' => [['name' => 'dia', 'type' => 'date', 'translatable' => false]]],
                ['label' => 'Notas', 'fields' => [['name' => 'nota', 'type' => 'text', 'translatable' => true]]],
            ]],
        ];
    }

    /** Muda o site.json do App montado por sib_boot(). */
    function cf_site(callable $change): Config
    {
        $config = App::instance()->config;
        $prop = new ReflectionProperty(Config::class, 'site');
        $prop->setValue($config, $change($prop->getValue($config)));
        return $config;
    }
}

test('FieldRenderer::commonFields: acha a marcação solta, em grupo e em aba', function () {
    check_same(['foto', 'fone', 'dia'], FieldRenderer::commonFields(cf_defs()));
    check_same([], FieldRenderer::commonFields([['name' => 'texto', 'type' => 'text']]));
});

test('FieldRenderer::translatable: tira os comuns, e o grupo ou aba que ficou sem campo', function () {
    check_same([
        ['name' => 'texto', 'type' => 'text'],
        ['type' => 'tabs', 'tabs' => [
            ['label' => 'Notas', 'fields' => [['name' => 'nota', 'type' => 'text', 'translatable' => true]]],
        ]],
    ], FieldRenderer::translatable(cf_defs()));

    $semAba = [['type' => 'tabs', 'tabs' => [['label' => 'Agenda', 'fields' => [['name' => 'dia', 'type' => 'date', 'translatable' => false]]]]]];
    check_same([], FieldRenderer::translatable($semAba));

    // Uma lista marcada sai inteira; a de dentro de uma linha não é olhada.
    $listas = [
        ['name' => 'fotos', 'type' => 'repeater', 'translatable' => false, 'fields' => [['name' => 'alt', 'type' => 'text']]],
        ['name' => 'cards', 'type' => 'repeater', 'fields' => [['name' => 'alt', 'type' => 'text']]],
    ];
    check_same([$listas[1]], FieldRenderer::translatable($listas));
});

test('Config::commonFields: item, termo, página do site.json, página personalizada e opções', function () {
    sib_boot();
    $config = cf_site(function (array $site): array {
        $comum = static fn(string $name): array => ['fields' => [['name' => $name, 'type' => 'text', 'translatable' => false]]];
        $site['field_groups'] = ['contato' => $comum('fone')];
        $site['item_types']['post']['fields'] = [['group' => 'contato'], ['name' => 'texto', 'type' => 'text']];
        $site['item_types']['produto'] = ['label' => 'Produtos', 'slug' => 'produtos', 'sellable' => true] + $comum('peso');
        $site['item_types']['docs']['templates'] = ['a' => ['label' => 'A', 'file' => 'a.php'] + $comum('versao'), 'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => []]];
        $site['taxonomies']['categoria'] += $comum('cor');
        $site['pages']['sobre'] += $comum('foto');
        $site['page_templates']['landing'] += $comum('fundo');
        $site['options'] = ['rodape' => ['label' => 'Rodapé'] + $comum('fone')];
        return $site;
    });
    check_same(['fone'], $config->commonFields('item', 'post'));
    check_same(['peso', 'price'], $config->commonFields('item', 'produto'), 'o preço da loja é comum sem ninguém marcar');
    check_same(['versao'], $config->commonFields('item', 'docs', 'a'));
    check_same([], $config->commonFields('item', 'docs', 'b'));
    check_same(['cor'], $config->commonFields('term', 'categoria'));
    check_same(['foto'], $config->commonFields('page', 'sobre'));
    check_same(['fundo'], $config->commonFields('page', 'minha-pagina', 'landing'));
    check_same(['fone'], $config->commonFields('option', 'rodape'));
    check_same([], $config->commonFields('option', 'nao-existe'));
    check_same([], $config->commonFields('item', 'nao-existe'));
});

test('campo comum: a tradução ativa mostra o do idioma padrão, mesmo com um valor antigo guardado', function () {
    $app = sib_boot('en');
    cf_site(function (array $site): array {
        $fields = [['name' => 'texto', 'type' => 'text'], ['name' => 'fone', 'type' => 'text', 'translatable' => false]];
        $site['item_types']['post']['fields'] = $fields;
        $site['taxonomies']['categoria']['fields'] = $fields;
        $site['page_templates']['landing']['fields'] = $fields;
        $site['options'] = ['rodape' => ['label' => 'Rodapé', 'fields' => $fields]];
        return $site;
    });
    $post = sib_item('post', 'a');
    $term = sib_term('categoria', 'a');
    sib_page('a', [], 'a', 'landing');
    $app->db->query('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT NULL, active_translations TEXT NULL, updated_at TEXT NULL)');
    $app->db->insert('settings', ['setting_key' => 'options.rodape', 'value' => '{}']);
    Option::flushCache();
    $data = ['texto' => 'Olá', 'fone' => '11 4000'];
    $pack = json_encode(['en' => ['texto' => 'Hi', 'fone' => '555']]);
    foreach (['items', 'terms', 'pages'] as $table) {
        $app->db->query("UPDATE {$table} SET fields = ?, fields_translations = ?", [json_encode($data), $pack]);
    }
    $app->db->query('UPDATE settings SET value = ?, value_translations = ?', [json_encode($data), $pack]);

    foreach (['item' => Item::find($post), 'termo' => Term::find($term), 'página' => Page::findByKey('a')] as $kind => $record) {
        check_same('11 4000', $record->field('fone'), $kind);
        check_same(['texto' => 'Hi', 'fone' => '11 4000'], $record->fieldsIn('en'), $kind);
        $record->fields['fone'] = '11 5000';
        check_same('11 5000', $record->field('fone'), "{$kind}: trocado no idioma padrão, troca em todos");
    }
    check_same('11 4000', option('rodape.fone'));
    check_same(['texto' => 'Hi', 'fone' => '11 4000'], options('rodape'));
    Option::flushCache();
});

test('validateFields: translatable é booleano, no campo inteiro', function () {
    $issues = static fn(array $fields, bool $translated = true): string => implode("\n", FieldRenderer::validateFields($fields, 'Page "x"', $translated));
    check_same('', $issues(cf_defs()));
    check(str_contains($issues([['name' => 'a', 'type' => 'text', 'translatable' => 'false']]), "field \"a\": 'translatable' must be a boolean"), 'texto');

    $row = [['name' => 'alt', 'type' => 'text', 'translatable' => false]];
    foreach ([
        ['name' => 'fotos', 'type' => 'repeater', 'fields' => $row],
        ['name' => 'fotos', 'type' => 'repeater', 'fields' => [['type' => 'group', 'label' => 'G', 'fields' => $row]]],
        ['name' => 'fotos', 'type' => 'flexible', 'layouts' => ['a' => ['label' => 'A', 'fields' => $row]]],
    ] as $list) {
        $out = $issues([$list]);
        check(str_contains($out, "\"alt\"") && str_contains($out, "on the whole field \"fotos\""), "dentro de {$list['type']}: {$out}");
    }
    foreach ([
        ['type' => 'group', 'label' => 'Contato', 'translatable' => false, 'fields' => [['name' => 'a', 'type' => 'text']]],
        ['type' => 'tabs', 'translatable' => false, 'tabs' => [['label' => 'A', 'fields' => [['name' => 'a', 'type' => 'text']]]]],
        ['type' => 'tabs', 'tabs' => [['label' => 'A', 'translatable' => false, 'fields' => [['name' => 'a', 'type' => 'text']]]]],
    ] as $container) {
        check(str_contains($issues([$container]), "'translatable' goes on each field"), json_encode($container));
    }
    check(str_contains($issues([['name' => 'a', 'type' => 'text', 'translatable' => false]], false), "'translatable' only works"), 'lista sem idiomas');
});

test('preço da loja: a marcação vem do motor, e a aba de tradução não tem o campo', function () {
    $app = sib_boot();
    $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
    cf_site(function (array $site): array {
        $site['item_types']['produto'] = ['label' => 'Produtos', 'slug' => 'produtos', 'sellable' => true, 'fields' => [['name' => 'resumo', 'type' => 'text']]];
        return $site;
    });
    $defs = ItemService::fieldDefs('produto', null);
    check_same(['resumo', 'price', 'meta_title', 'meta_description', 'og_image'], array_column($defs, 'name'));
    check_same(['price'], FieldRenderer::commonFields($defs));
});

test('schema:validate: acusa translatable fora do lugar', function () {
    $row = ['name' => 'alt', 'type' => 'text', 'translatable' => false];
    $out = sjc_velk('schema:validate', [
        'options' => ['geral' => ['label' => 'Geral', 'fields' => [
            ['name' => 'fone', 'type' => 'text', 'translatable' => false],
            ['name' => 'fotos', 'type' => 'repeater', 'fields' => [$row]],
        ]]],
        'members' => ['enabled' => true, 'fields' => [['name' => 'cargo', 'type' => 'text', 'translatable' => false]]],
    ]);
    check(str_contains($out, 'Options "geral": field "alt" is inside a list'), $out);
    check(str_contains($out, "field \"cargo\": 'translatable' only works on"), $out);
    check(!str_contains($out, '"fone"'), $out);
});
