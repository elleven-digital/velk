<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Models\Item;
use Velk\Models\Option;
use Velk\Models\Page;
use Velk\Models\Term;
use Velk\Richtext;

/**
 * A conversão das traduções que já existiam para a regra da tradução ativa
 * (migrations/2026_12_30_000001_active_translations.php).
 *
 * Até a v3.11.0 um campo em branco numa tradução mostrava o do idioma padrão.
 * Na regra nova ele ficaria vazio, então a conversão grava em cada tradução o
 * que a página mostrava: nenhuma muda na atualização.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('atm_boot')) {
    /** As tabelas como a v3.11.0 as deixa, com os campos declarados no site.json. */
    function atm_boot(): App
    {
        $app = sib_boot('en');
        Option::flushCache();
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $fields = [
            ['name' => 'resumo', 'type' => 'text'],
            ['name' => 'texto', 'type' => 'richtext'],
            ['name' => 'foto', 'type' => 'image'],
            ['type' => 'group', 'label' => 'Exibição', 'fields' => [
                ['name' => 'destaque', 'type' => 'boolean'],
                ['name' => 'cor', 'type' => 'select', 'options' => ['azul' => 'Azul', 'verde' => 'Verde']],
            ]],
            ['name' => 'fone', 'type' => 'text', 'translatable' => false],
        ];
        $site['item_types']['post']['fields'] = $fields;
        $site['taxonomies']['categoria']['fields'] = $fields;
        $site['pages']['sobre']['fields'] = $fields;
        $site['page_templates']['landing']['fields'] = $fields;
        $site['options'] = ['rodape' => ['label' => 'Rodapé', 'fields' => $fields]];
        $prop->setValue($app->config, $site);

        $pdo = (new ReflectionProperty(\Velk\Database::class, 'pdo'))->getValue($app->db);
        $define = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
        $pdo->{$define}('DATABASE', static fn(): string => 'velk', 0);
        $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.columns (table_schema TEXT, table_name TEXT, column_name TEXT)');
        foreach (['items', 'terms', 'pages'] as $table) {
            $pdo->exec("ALTER TABLE {$table} DROP COLUMN active_translations");
        }
        $pdo->exec('ALTER TABLE terms ADD COLUMN updated_at TEXT NULL');
        $pdo->exec('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT NULL, updated_at TEXT NULL)');
        return $app;
    }

    function atm_fields(): array
    {
        return ['resumo' => 'Olá', 'texto' => '<p>Corpo</p>', 'foto' => 7, 'destaque' => true, 'cor' => 'azul', 'fone' => '11 4000'];
    }

    function atm_post(string $slug, array $titles, array $slugs, array $packs): int
    {
        $id = sib_item('post', $slug, $slugs);
        App::instance()->db->update('items', [
            'fields' => json_encode(atm_fields()),
            'title_translations' => $titles === [] ? null : json_encode($titles),
            'fields_translations' => $packs === [] ? null : json_encode($packs),
        ], ['id' => $id]);
        return $id;
    }

    function atm_migrate(): void
    {
        (require dirname(__DIR__, 2) . '/migrations/2026_12_30_000001_active_translations.php')(App::instance()->db);
    }

    /** O que a v3.11.0 mostrava: em branco na tradução, o do idioma padrão. */
    function atm_shown(array $default, array $pack, string $name): mixed
    {
        $own = $pack[$name] ?? null;
        return $own !== null && $own !== '' && !Richtext::isEmptyDocument($own) ? $own : ($default[$name] ?? null);
    }
}

test('conversão: a tradução vira ativa, e os vazios recebem o que a página mostra', function () {
    atm_boot();
    $pack = ['resumo' => 'Hi', 'texto' => '<p></p>', 'destaque' => false, 'cor' => ''];
    $id = atm_post('meu-post', ['en' => 'My post'], ['en' => 'my-post'], ['en' => $pack]);
    atm_migrate();
    $post = Item::find($id);
    check_same(['en' => true], $post->activeTranslations);
    check_same(['resumo' => 'Hi', 'destaque' => false, 'texto' => '<p>Corpo</p>', 'foto' => 7, 'cor' => 'azul'], $post->fieldsTranslations['en'], 'o campo comum não é copiado');
    foreach (atm_fields() as $name => $value) {
        check_same(atm_shown(atm_fields(), $pack, $name), $post->fieldIn($name, 'en'), $name);
    }
    check_same(['My post', 'my-post'], [$post->titleIn('en'), $post->slugIn('en')]);
    check_same(false, $post->hasTranslationIn('es'));
});

test('conversão: título em branco vira o do idioma padrão; o slug fica em branco', function () {
    atm_boot();
    $semTitulo = atm_post('meu-post', [], [], ['en' => ['resumo' => 'Hi']]);
    $soSlug = atm_post('outro', [], ['en' => 'other'], []);
    $soTitulo = atm_post('mais-um', ['en' => 'One more'], [], []);
    atm_migrate();
    $post = Item::find($semTitulo);
    check_same([['en' => 'Meu-post'], [], ['en' => true]], [$post->titleTranslations, $post->slugTranslations, $post->activeTranslations]);
    foreach ([$soSlug, $soTitulo] as $id) {
        $post = Item::find($id);
        check_same(['en' => true], $post->activeTranslations);
        check_same('Olá', $post->fieldIn('resumo', 'en'));
        check_same(7, $post->fieldIn('foto', 'en'));
    }
});

test('conversão: só com respostas de checkbox ou dropdown, a tradução fica inativa e guardada', function () {
    atm_boot();
    // O painel gravava essas respostas sozinho ao salvar em português.
    $ids = [
        atm_post('a', [], [], ['en' => ['destaque' => false]]),
        atm_post('b', [], [], ['en' => ['destaque' => false, 'cor' => 'verde', 'texto' => '<p></p>', 'resumo' => '']]),
        atm_post('c', ['en' => ''], [], ['en' => ['campo_que_saiu_do_tema' => true]]),
    ];
    $antes = App::instance()->db->fetchAll('SELECT id, title_translations, fields_translations FROM items');
    atm_migrate();
    foreach ($ids as $id) {
        $post = Item::find($id);
        check_same(['en' => false], $post->activeTranslations);
        check_same(atm_fields(), $post->fieldsIn('en'), 'segue o idioma padrão');
    }
    check_same($antes, App::instance()->db->fetchAll('SELECT id, title_translations, fields_translations FROM items'));
});

test('conversão: um valor escrito em qualquer campo é tradução', function () {
    atm_boot();
    foreach ([
        ['resumo' => 'Hi'], ['foto' => 9], ['resumo' => '<i class="fi fi-us"></i>'], ['texto' => '<img src="/a.jpg" alt="">'],
        ['meta_title' => 'About us'], ['campo_que_saiu_do_tema' => 'texto'],
    ] as $i => $pack) {
        $id = atm_post("p{$i}", [], [], ['en' => $pack, 'es' => ['destaque' => true]]);
        $ids[$id] = $pack;
    }
    atm_migrate();
    foreach ($ids as $id => $pack) {
        check_same(['en' => true, 'es' => false], Item::find($id)->activeTranslations, json_encode($pack));
        check_same(reset($pack), Item::find($id)->fieldIn((string) key($pack), 'en'));
    }
});

test('conversão: termos, páginas e opções', function () {
    $app = atm_boot();
    $packs = json_encode(['en' => ['resumo' => 'Hi'], 'es' => ['destaque' => false]]);
    $term = sib_term('categoria', 'a');
    sib_page('sobre');
    sib_page('promo', [], 'promo', 'landing');
    foreach (['terms', 'pages'] as $table) {
        $app->db->query("UPDATE {$table} SET fields = ?, fields_translations = ?", [json_encode(atm_fields()), $packs]);
    }
    $app->db->insert('settings', ['setting_key' => 'options.rodape', 'value' => json_encode(atm_fields()), 'value_translations' => $packs]);
    $app->db->insert('settings', ['setting_key' => 'versao', 'value' => '"1"']);
    atm_migrate();
    foreach (['termo' => Term::find($term), 'página do site.json' => Page::findByKey('sobre'), 'página personalizada' => Page::findByKey('promo')] as $kind => $record) {
        check_same(['en' => true, 'es' => false], $record->activeTranslations, $kind);
        check_same(['resumo' => 'Hi'] + atm_fields(), $record->fieldsIn('en') + ['fone' => ''], $kind);
        check(!isset($record->fieldsTranslations['en']['fone']), "{$kind}: o campo comum não é copiado");
    }
    check_same('A', Term::find($term)->nameIn('en'));
    check_same(['en' => true, 'es' => false], Option::getActiveTranslations('rodape'));
    check_same('Hi', option('rodape.resumo'));
    check_same('azul', option('rodape.cor'));
    check_same(null, $app->db->fetch("SELECT active_translations FROM settings WHERE setting_key = 'versao'")['active_translations']);
    Option::flushCache();
});

test('conversão: não toca em quem não tem tradução nem no "atualizado em", e pode rodar de novo', function () {
    $app = atm_boot();
    $sem = sib_item('post', 'sem');
    $vazia = atm_post('vazia', ['en' => ''], [], ['en' => []]);
    $com = atm_post('com', ['en' => 'With'], [], ['en' => ['resumo' => 'Hi']]);
    atm_migrate();
    $rows = static fn(): array => $app->db->fetchAll('SELECT * FROM items ORDER BY id');
    $depois = $rows();
    check_same([null, null, '{"en":true}'], array_column($depois, 'active_translations'));
    check_same(['2026-01-01'], array_values(array_unique(array_column($depois, 'updated_at'))));

    // De novo, com a coluna já criada e uma tradução que alguém esvaziou.
    foreach (['items', 'terms', 'pages', 'settings'] as $table) {
        $app->db->query('INSERT INTO information_schema.columns VALUES (?, ?, ?)', ['velk', $table, 'active_translations']);
    }
    $app->db->query('UPDATE items SET fields_translations = ? WHERE id = ?', ['{"en":{"resumo":""}}', $com]);
    $antes = $rows();
    atm_migrate();
    check_same($antes, $rows());
});
