<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__) . '/fixtures/site_json_cli.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\App;
use Velk\Commands\CommandError;
use Velk\Commands\Content;
use Velk\Config;
use Velk\Models\Item;

/**
 * `item:create`, `item:update` e `page:update` gravam pelas mesmas regras do
 * painel e da API. Antes gravavam direto: um título longo derrubava o comando
 * com um erro do PHP no lugar do JSON, um template que não existe e um
 * `fields` que não é objeto eram aceitos, e a imagem ficava sem os tamanhos
 * do campo.
 */

if (!function_exists('ccr_boot')) {
    function ccr_boot(): App
    {
        $app = sib_boot();
        $root = dirname(__DIR__, 2);
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $site['item_types']['post'] = ['label' => 'Posts', 'slug' => 'post', 'templates' => [
            'padrao' => ['label' => 'Padrão', 'file' => 'single.php'],
            'destaque' => ['label' => 'Destaque', 'file' => 'single-destaque.php'],
        ], 'fields' => [
            ['name' => 'resumo', 'type' => 'textarea'],
            ['type' => 'group', 'label' => 'Detalhes', 'fields' => [
                ['name' => 'minutos', 'type' => 'number', 'label' => 'Minutos'],
                ['name' => 'tem_cta', 'type' => 'boolean'],
                ['name' => 'cta', 'type' => 'text', 'required' => true, 'show_if' => ['field' => 'tem_cta', 'equals' => true]],
            ]],
        ]];
        $site['item_types']['evento'] = ['label' => 'Eventos', 'slug' => 'evento', 'has_page' => false, 'templates' => [
            'online' => ['label' => 'On-line', 'file' => 'evento.php', 'fields' => [['name' => 'link', 'type' => 'url', 'label' => 'Link da sala']]],
        ]];
        $site['item_types']['autor'] = ['label' => 'Autores', 'has_page' => false, 'fields' => [
            ['name' => 'bio', 'type' => 'textarea'], ['name' => 'cargo', 'type' => 'text', 'required' => true],
        ]];
        $prop->setValue($app->config, $site);
        $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
        return $app;
    }

    /** Roda um comando em JSON; devolve o que ele respondeu, com o erro no mesmo formato. */
    function ccr_run(callable $command): array
    {
        ob_start();
        try {
            $command('json');
            return (array) json_decode((string) ob_get_contents(), true);
        } catch (CommandError $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'details' => $e->details];
        } finally {
            ob_end_clean();
        }
    }

    function ccr_create(string $type, array $input, bool $dry = false): array
    {
        return ccr_run(fn(string $f) => Content::itemCreate(App::instance(), $type, json_encode($input), $dry, $f));
    }

    function ccr_update(string $type, string $ref, array $input, bool $dry = false): array
    {
        return ccr_run(fn(string $f) => Content::itemUpdate(App::instance(), $type, $ref, json_encode($input), $dry, $f));
    }

    function ccr_count(): int
    {
        return (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM items');
    }
}

test('comandos: um erro inesperado também responde em JSON quando o JSON foi pedido', function () {
    $out = sjc_velk('item:list post --format=json', [], ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_CONNECT_RETRIES' => '0']);
    $lines = array_values(array_filter(explode("\n", trim($out))));
    $answer = json_decode((string) end($lines), true);
    check_same(false, $answer['ok'] ?? null, $out);
    check(str_contains((string) ($answer['error'] ?? ''), 'database'), $out);
});

test('item:create: título longo, título que não é texto e fields que não é objeto são recusados, também no --dry-run', function () {
    ccr_boot();
    foreach ([
        [['title' => str_repeat('x', 300), 'template' => 'padrao'], 'title'],
        [['title' => ['a'], 'template' => 'padrao'], 'title'],
        [['title' => 'A', 'template' => 'padrao', 'fields' => 'texto'], 'fields'],
        [['title' => 'A', 'template' => 'padrao', 'fields' => ['texto']], 'fields'],
        [['title' => 'A', 'template' => 'nao-existe'], 'padrao, destaque'],
        [['title' => 'A'], 'padrao, destaque'],
    ] as [$input, $says]) {
        foreach ([true, false] as $dry) {
            $r = ccr_create('post', $input, $dry);
            check_same(false, $r['ok'], json_encode($input));
            check(str_contains($r['error'] . ' ' . json_encode($r['details'], JSON_UNESCAPED_UNICODE), $says), json_encode($r, JSON_UNESCAPED_UNICODE));
        }
    }
    check_same(0, ccr_count());

    $r = ccr_create('post', ['title' => 'São Paulo', 'template' => 'destaque', 'status' => 'published', 'fields' => ['resumo' => 'x']]);
    check_same([true, 'sao-paulo', 'destaque', 'published'], [$r['ok'], $r['item']['slug'], $r['item']['template'], $r['item']['status']]);
    check($r['item']['published_at'] !== null, 'publicado leva a data');
});

test('item:create: endereço repetido é erro, não ganha -2', function () {
    ccr_boot();
    sib_item('post', 'ola');
    $r = ccr_create('post', ['title' => 'Olá', 'template' => 'padrao']);
    check_same(false, $r['ok']);
    check(str_contains($r['error'], 'Slug already exists'), $r['error']);
    check_same(1, ccr_count());
});

test('campos: os de dentro de um grupo são conferidos, e o obrigatório escondido não é cobrado', function () {
    ccr_boot();
    $base = ['title' => 'A', 'template' => 'padrao'];
    $r = ccr_create('post', $base + ['fields' => ['minutos' => 'muitos']]);
    check(str_contains((string) json_encode($r), "'minutos'"), json_encode($r));
    $r = ccr_create('post', $base + ['fields' => ['tem_cta' => true]]);
    check(str_contains((string) json_encode($r), "'cta' is required"), json_encode($r));
    check_same(true, ccr_create('post', $base + ['fields' => ['tem_cta' => false]])['ok'], 'escondido');
});

test('item:update: só o que veio é cobrado, e o resto do item fica', function () {
    ccr_boot();
    $id = sib_item('autor', 'ana');
    App::instance()->db->update('items', ['fields' => '{"bio":"antiga"}'], ['id' => $id]);
    // `cargo` virou obrigatório depois de a Ana existir: corrigir a bio não pode travar.
    $r = ccr_update('autor', 'ana', ['fields' => ['bio' => 'nova']]);
    check_same(true, $r['ok'], json_encode($r));
    check_same(['bio' => 'nova'], Item::find($id)->fields);
    check_same(false, ccr_update('autor', 'ana', ['fields' => ['cargo' => '']])['ok'], 'mandar o obrigatório vazio');
    check_same(false, ccr_update('autor', 'ana', ['title' => ' '])['ok'], 'título vazio');
});

test('hierárquico: o mesmo endereço debaixo de outro pai vale, e um endereço de dois itens pede o id', function () {
    ccr_boot();
    $a = sib_item('docs', 'a');
    $b = sib_item('docs', 'b');
    $x1 = sib_item('docs', 'inicio', [], $a);
    $x2 = sib_item('docs', 'inicio', [], $b);
    $r = ccr_update('docs', 'inicio', ['title' => 'Novo']);
    check_same(false, $r['ok'], 'qual dos dois?');
    check(str_contains((string) json_encode($r), (string) $x2), json_encode($r));
    check_same(false, ccr_run(fn($f) => Content::itemDelete(App::instance(), 'docs', 'inicio', true, $f))['ok'], 'nem apagar');
    $r = ccr_update('docs', (string) $x2, ['title' => 'Novo', 'slug' => 'inicio']);
    check_same(true, $r['ok'], json_encode($r));
    check_same(['Novo', 'inicio'], [Item::find($x2)->title, Item::find($x2)->slug]);
});

test('item:schema: mostra os campos dos grupos e os de cada template', function () {
    $app = ccr_boot();
    ob_start();
    Content::itemSchema($app, 'post', 'text');
    Content::itemSchema($app, 'evento', 'text');
    $text = (string) ob_get_clean();
    foreach (['minutos', 'cta', 'destaque', 'online', 'Link da sala'] as $shown) {
        check(str_contains($text, $shown), "{$shown}: {$text}");
    }
    $r = ccr_run(fn($f) => Content::itemSchema($app, 'evento', $f));
    check_same('link', $r['templates']['online']['fields'][0]['name'] ?? null, json_encode($r));
});

test('page:update: título longo é recusado, e a página personalizada de mesma chave fica intacta', function () {
    $app = ccr_boot();
    $page = fn(array $input) => ccr_run(fn($f) => Content::pageUpdate($app, 'sobre', json_encode($input), false, $f));
    check_same(false, $page(['title' => str_repeat('x', 300)])['ok']);
    check_same(false, $page(['fields' => 'texto'])['ok']);
    $r = $page(['title' => 'Sobre nós', 'fields' => ['meta_title' => 'Oi']]);
    check_same([true, 'Sobre nós', 'Oi'], [$r['ok'], $r['page']['title'], $r['page']['fields']['meta_title']]);

    $app->db->update('pages', ['template' => 'landing', 'slug' => 'sobre', 'fields' => '{"a":"1"}'], ['page_key' => 'sobre']);
    check_same(false, $page(['fields' => ['meta_title' => 'X']])['ok'], 'é personalizada');
    check_same('{"a":"1"}', (string) $app->db->fetchColumn("SELECT fields FROM pages WHERE page_key = 'sobre'"));
});
