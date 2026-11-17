<?php

declare(strict_types=1);

use Velk\Admin\Controllers\ItemController;
use Velk\Admin\Controllers\TermController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Request;

/**
 * Tela da lista de itens: botão Selecionar, menu de ações e as janelas
 * (<dialog>) de cada ação em massa. Renderiza ItemController::index() de
 * verdade e confere o HTML — o JS que liga tudo não roda aqui (a suíte é
 * PHP), então o que se prova é a marcação que ele consome.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

function ibv_boot(): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    // `secao` fica sem termos de propósito: não deve virar opção no menu.
    $site['item_types']['post']['taxonomies'] = ['categoria', 'secao'];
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

function ibv_list(array $query = []): string
{
    $request = new Request('GET', '/admin/items/post', $query, [], [], [], []);
    $res = (new ItemController())->index($request, ['type' => 'post']);
    return $res->getBody();
}

function ibv_seed(): void
{
    sib_item('post', 'a');
    sib_item('post', 'b');
    sib_term('categoria', 'noticias');
    sib_term('categoria', 'eventos');
}

test('lista: menu de ações é um disclosure com status, uma entrada por taxonomia com termos e excluir', function () {
    ibv_boot();
    ibv_seed();
    $html = ibv_list();

    // Disclosure (botão + lista), não <select>: setas num select fechado
    // disparam `change` e prendem o teclado na primeira opção (WCAG 3.2.2).
    check(!str_contains($html, 'data-bulk-action-menu'), 'o <select> antigo saiu');
    check(str_contains($html, 'data-bulk-actions-toggle'), 'botão do menu');
    check(preg_match('/<button[^>]*data-bulk-actions-toggle[^>]*aria-haspopup="true"[^>]*aria-expanded="false"/', $html) === 1, 'toggle com aria-haspopup e aria-expanded=false');
    check(preg_match('/<button[^>]*data-bulk-actions-toggle[^>]*\sdisabled/', $html) === 1, 'toggle começa desabilitado');
    check(preg_match('/<div[^>]*data-bulk-actions-list[^>]*\shidden/', $html) === 1, 'lista começa escondida');
    check(str_contains($html, 'data-bulk-open="status"'), 'entrada status');
    check(str_contains($html, 'data-bulk-open="terms:categoria"'), 'entrada da taxonomia com termos');
    check(!str_contains($html, 'terms:secao'), 'taxonomia sem termos não entra no menu');
    check(str_contains($html, 'data-bulk-open="delete"'), 'entrada excluir');
    // Sem botão "Selecionar" (pedido do usuário): as caixas ficam sempre
    // visíveis e a barra de ações aparece quando há ao menos um marcado.
    check(!str_contains($html, 'data-bulk-toggle'), 'sem botão Selecionar');
    check(preg_match('/<div class="bulk-list is-bulk-always" data-bulk-list data-bulk-always>/', $html) === 1, 'lista em modo sempre ativo');
    check(str_contains($html, 'Assign Categorias'), 'rótulo "Atribuir {taxonomia}"');

    preg_match_all('/data-bulk-open="([^"]+)"/', $html, $m);
    check_same(['status', 'terms:categoria', 'delete'], $m[1], 'ordem das entradas');
});

test('lista: cada diálogo tem nome acessível (aria-labelledby aponta para o título)', function () {
    ibv_boot();
    ibv_seed();
    $html = ibv_list();

    preg_match_all('/<dialog[^>]*data-bulk-dialog="([^"]+)"[^>]*aria-labelledby="([^"]+)"/', $html, $m, PREG_SET_ORDER);
    check_same(3, count($m), 'status, termos(categoria) e excluir');
    $ids = [];
    foreach ($m as $row) {
        $ids[] = $row[2];
        check(preg_match('/<h2[^>]*class="bulk-dialog__title"[^>]*id="' . preg_quote($row[2], '/') . '"/', $html) === 1
            || preg_match('/<h2[^>]*id="' . preg_quote($row[2], '/') . '"[^>]*class="bulk-dialog__title"/', $html) === 1, "título com id {$row[2]}");
    }
    check_same(3, count(array_unique($ids)), 'ids únicos');
});

test('lista: diálogo de termos traz os modos com explicação e os termos', function () {
    ibv_boot();
    ibv_seed();
    $html = ibv_list();

    check(str_contains($html, 'data-bulk-dialog="terms:categoria"'), 'diálogo de termos da taxonomia');
    check(str_contains($html, 'name="mode" value="add"'), 'modo add');
    check(str_contains($html, 'name="mode" value="replace"'), 'modo replace');
    check(str_contains($html, __('items.bulk_mode_add_help')), 'ajuda do modo add');
    check(str_contains($html, __('items.bulk_mode_replace_help')), 'ajuda do modo replace');
    check_same(2, substr_count($html, 'name="terms[]"'), 'um checkbox por termo');
    check(str_contains($html, 'name="taxonomy" value="categoria"'), 'taxonomia escondida');
});

test('lista: diálogos de status e exclusão', function () {
    ibv_boot();
    ibv_seed();
    $html = ibv_list();

    check(str_contains($html, 'data-bulk-dialog="status"'), 'diálogo de status');
    // Status é um select (pedido do usuário), sem opção válida pré-escolhida:
    // o placeholder vazio + `required` obriga a escolher antes de aplicar.
    check(preg_match('#<select[^>]*name="status"[^>]*required#', $html) === 1, 'select de status obrigatório');
    check(str_contains($html, '<option value="" disabled selected>'), 'placeholder vazio pré-selecionado');
    check(str_contains($html, '<option value="published">'), 'opção published');
    check(str_contains($html, '<option value="draft">'), 'opção draft');
    check(!str_contains($html, 'type="radio" name="status"'), 'sem rádios de status');
    check(str_contains($html, 'data-bulk-dialog="delete"'), 'diálogo de exclusão');
    check(str_contains($html, 'data-bulk-dialog-count'), 'contagem no título');
});

test('lista: os formulários apontam para a rota bulk com a query da lista', function () {
    ibv_boot();
    ibv_seed();
    $html = ibv_list(['status' => 'published']);

    // A query da lista (filtro + página) viaja na action: o redirect do
    // controller devolve o usuário ao mesmo estado da lista.
    check_same(3, substr_count($html, 'action="/admin/items/post/bulk?status=published&amp;page=1"'), 'status, termos(categoria) e excluir');
    check(!str_contains($html, 'bulk-delete-form'), 'o form externo antigo saiu da lista de itens');
    check(!str_contains($html, 'form="bulk-delete'), 'as caixas não dependem mais do form externo');
    check(str_contains($html, 'data-bulk-checkbox'), 'caixas das linhas');
});

test('lista de termos de taxonomia segue com a exclusão em massa', function () {
    $app = ibv_boot();
    sib_term('categoria', 'noticias');
    $request = new Request('GET', '/admin/taxonomies/categoria', [], [], [], [], []);
    $html = (new TermController())->index($request, ['taxonomy' => 'categoria'])->getBody();

    check(str_contains($html, 'data-bulk-submit'), 'botão de exclusão');
    check(str_contains($html, 'bulk-delete-form'), 'form externo');
});

test('lista: o modo replace aparece como "Editar" (valor segue replace)', function () {
    $app = ibv_boot();
    ibv_seed();
    check(str_contains(ibv_list(), '<strong>Edit</strong>'), 'rótulo em en');
    check(!str_contains(ibv_list(), 'Replace</strong>'), 'sem "Replace"');

    // O idioma do painel vem do `locale` do usuário logado.
    $app->db->query("UPDATE users SET locale = 'pt' WHERE id = 1");
    $app->auth = new Auth($app->db, $app->session); // o usuário é lido de novo
    $html = ibv_list();
    check(str_contains($html, '<strong>Editar</strong>'), 'rótulo em pt');
    check(str_contains($html, 'name="mode" value="replace"'), 'valor segue replace');
});

test('aviso de limpar taxonomia lê bem com rótulo no plural e qualquer contagem', function () {
    foreach (['pt' => 'nenhum termo em', 'en' => 'no term in', 'es' => 'ningún término en'] as $lang => $trecho) {
        $c = require dirname(__DIR__, 2) . "/core/Admin/lang/{$lang}.php";
        check(str_contains($c['items.bulk_confirm_clear'], $trecho), "{$lang}: contém '{$trecho}'");
        check(str_contains($c['items.bulk_confirm_clear'], '{taxonomy}') && str_contains($c['items.bulk_confirm_clear'], '{count}'), "{$lang}: placeholders");
    }
});
