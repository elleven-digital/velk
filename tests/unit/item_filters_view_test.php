<?php

declare(strict_types=1);

use Velk\Admin\Controllers\ItemController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Request;

/**
 * O painel de filtros na lista de itens: o que aparece, o que volta marcado,
 * e que a lista, a paginação e as ações em massa carregam os filtros.
 */

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';

if (!function_exists('ifv_boot')) {
    function ifv_boot(): App
    {
        $app = sib_boot();
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $site['item_types']['post']['taxonomies'] = ['categoria'];
        $site['item_types']['post']['fields'] = [
            ['name' => 'cor', 'type' => 'select', 'label' => 'Cor', 'filterable' => true,
                'options' => ['azul' => 'Azul', 'verde' => 'Verde']],
            ['name' => 'destaque', 'type' => 'boolean', 'label' => 'Destaque', 'filterable' => true],
            ['name' => 'evento', 'type' => 'date', 'label' => 'Evento', 'filterable' => true],
            ['name' => 'preco', 'type' => 'number', 'label' => 'Preço', 'filterable' => true],
            ['name' => 'resumo', 'type' => 'text', 'label' => 'Resumo'],
        ];
        $prop->setValue($app->config, $site);

        $root = dirname(__DIR__, 2);
        $env = new ReflectionProperty(Config::class, 'env');
        $values = $env->getValue($app->config);
        $values['paths']['core'] = $root . '/core';
        $env->setValue($app->config, $values);

        $app->db->query('CREATE TABLE users (
            id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
            role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
        )');
        $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
            VALUES (1, 'admin@teste.dev', '', 'Admin', 'admin', 0, NULL, '2026-01-01 00:00:00')");
        $app->session = new \Velk\Session();
        $app->auth = new Auth($app->db, $app->session);
        $app->session->put('user_id', 1);
        $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
        return $app;
    }

    function ifv_list(array $query = []): string
    {
        $request = new Request('GET', '/admin/items/post', $query, [], [], [], []);
        return (new ItemController())->index($request, ['type' => 'post'])->getBody();
    }

    function ifv_post(string $slug, array $fields): int
    {
        $db = App::instance()->db;
        $db->query(
            'INSERT INTO items (type, slug, title, status, fields, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            ['post', $slug, 'Titulo ' . $slug, 'published', json_encode($fields), '2026-01-10 10:00:00', '2026-01-10 10:00:00']
        );
        return (int) $db->fetchColumn('SELECT MAX(id) FROM items');
    }
}

test('painel: taxonomia, datas e os campos filtráveis; campo não filtrável fica de fora', function () {
    ifv_boot();
    sib_term('categoria', 'noticias');
    ifv_post('a', []);
    $html = ifv_list();
    check(str_contains($html, 'data-filters-toggle'), 'botão Filtros');
    check(str_contains($html, 'name="tax[categoria]"'), 'taxonomia');
    foreach (['created_from', 'created_to', 'updated_from', 'updated_to'] as $n) {
        check(str_contains($html, 'name="' . $n . '"'), $n);
    }
    check(str_contains($html, 'name="f[cor]"'), 'seleção');
    check(str_contains($html, 'name="f[destaque]"'), 'checkbox');
    check(str_contains($html, 'name="f[evento][from]"') && str_contains($html, 'name="f[evento][to]"'), 'faixa de data');
    check(str_contains($html, 'name="f[preco][min]"') && str_contains($html, 'name="f[preco][max]"'), 'faixa de número');
    check(!str_contains($html, 'f[resumo]'), 'texto livre não vira filtro');
    check(preg_match('/<div[^>]*data-filters-panel[^>]*hidden/', $html) === 1, 'sem filtro ativo o painel começa fechado');
});

test('painel: filtro ativo volta marcado, abre o painel e conta no botão', function () {
    ifv_boot();
    $cat = sib_term('categoria', 'noticias');
    ifv_post('a', ['cor' => 'azul']);
    $html = ifv_list(['tax' => ['categoria' => (string) $cat], 'f' => ['cor' => 'azul'], 'created_from' => '2026-01-01']);
    check(preg_match('/<option value="' . $cat . '" selected>/', $html) === 1, 'termo marcado');
    check(str_contains($html, '<option value="azul" selected>'), 'opção marcada');
    check(str_contains($html, 'name="created_from" value="2026-01-01"'), 'data preenchida');
    check(preg_match('/<div[^>]*data-filters-panel(?![^>]*hidden)[^>]*>/', $html) === 1, 'painel aberto');
    check(str_contains($html, 'data-filters-count>3<'), 'botão conta 3 filtros');
});

test('lista: só os itens que batem com os filtros, e o contador acompanha', function () {
    ifv_boot();
    ifv_post('azul-1', ['cor' => 'azul']);
    ifv_post('azul-2', ['cor' => 'azul']);
    ifv_post('verde-1', ['cor' => 'verde']);
    $html = ifv_list(['f' => ['cor' => 'azul']]);
    check(str_contains($html, 'Titulo azul-1') && str_contains($html, 'Titulo azul-2'), 'os azuis');
    check(!str_contains($html, 'Titulo verde-1'), 'o verde não');
    check(str_contains($html, '2 items'), 'contador com o total filtrado');
});

test('ações em massa e paginação carregam os filtros na URL', function () {
    ifv_boot();
    ifv_post('azul-1', ['cor' => 'azul']);
    $html = ifv_list(['f' => ['cor' => 'azul']]);
    check(str_contains($html, '/admin/items/post/bulk?f%5Bcor%5D=azul'), 'o form da ação em massa leva o filtro');
});

test('filtro avançado ativo mostra o Limpar, que volta para a lista sem filtros', function () {
    ifv_boot();
    ifv_post('azul-1', ['cor' => 'azul']);
    check(!str_contains(ifv_list(), 'class="tbl-clear"'), 'sem filtro, sem Limpar');
    check(str_contains(ifv_list(['f' => ['cor' => 'azul']]), 'class="tbl-clear" href="/admin/items/post"'), 'com filtro, Limpar');
});
