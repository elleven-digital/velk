<?php

declare(strict_types=1);

use Velk\Admin\Controllers\ItemController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Request;
use Velk\Response;

/**
 * Rota `items/{tipo}/bulk` do painel: status, termos e exclusão em massa
 * numa só ação. O serviço (ItemBulkService) tem os testes das regras; aqui
 * se confere a casca — auth, CSRF, redirect com a query, flashes.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

function iba_boot(): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types']['post']['taxonomies'] = ['categoria', 'secao'];
    $site['taxonomies']['pais'] = ['label' => 'Países', 'slug' => 'pais'];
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

function iba_post(App $app, string $action, string $type, array $post, array $query = [], bool $csrf = true, string $path = 'bulk'): Response
{
    if ($csrf) {
        $post['_csrf'] = $app->session->csrfToken();
    }
    $request = new Request('POST', "/admin/items/{$type}/{$path}", $query, $post, [], [], []);
    return (new ItemController())->{$action}($request, ['type' => $type]);
}

function iba_status(int $id): string
{
    return (string) App::instance()->db->fetchColumn('SELECT status FROM items WHERE id = ?', [$id]);
}

function iba_count(): int
{
    return (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM items');
}

/** @return list<int> */
function iba_terms(int $itemId, string $taxonomy): array
{
    $rows = App::instance()->db->fetchAll(
        'SELECT t.id FROM item_term it INNER JOIN terms t ON t.id = it.term_id
         WHERE it.item_id = ? AND t.taxonomy = ? ORDER BY t.id',
        [$itemId, $taxonomy]
    );
    return array_map(fn($r) => (int) $r['id'], $rows);
}

test('bulk status: publica e volta para a lista com a mesma query', function () {
    $app = iba_boot();
    $a = sib_item('post', 'a', status: 'draft');
    $b = sib_item('post', 'b', status: 'draft');

    $res = iba_post($app, 'bulkAction', 'post', ['action' => 'status', 'status' => 'published', 'ids' => [$a, $b]], ['status' => 'draft', 'page' => '2']);

    check_same('/admin/items/post?status=draft&page=2', $res->getHeader('Location'));
    check_same('published', iba_status($a));
    check_same('published', iba_status($b));
    check_same('2 items updated.', $app->session->getFlash('success'));
});

test('bulk terms: replace via rota', function () {
    $app = iba_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    $b = sib_term('categoria', 'b');
    $app->db->query('INSERT INTO item_term (item_id, term_id) VALUES (?, ?)', [$item, $a]);

    $res = iba_post($app, 'bulkAction', 'post', ['action' => 'terms', 'taxonomy' => 'categoria', 'mode' => 'replace', 'terms' => [$b], 'ids' => [$item]]);

    check_same('/admin/items/post', $res->getHeader('Location'));
    check_same([$b], iba_terms($item, 'categoria'));
    check_same('1 item updated in Categorias.', $app->session->getFlash('success'));
});

test('bulk terms: taxonomia fora do tipo vira erro e não muda nada', function () {
    $app = iba_boot();
    $item = sib_item('post', 'p');
    $pais = sib_term('pais', 'br');

    iba_post($app, 'bulkAction', 'post', ['action' => 'terms', 'taxonomy' => 'pais', 'mode' => 'add', 'terms' => [$pais], 'ids' => [$item]]);

    check_same([], iba_terms($item, 'pais'));
    check_same('Invalid bulk action.', $app->session->getFlash('error'));
});

test('bulk delete via rota nova', function () {
    $app = iba_boot();
    $a = sib_item('post', 'a');
    $b = sib_item('post', 'b');
    $keep = sib_item('post', 'keep');

    iba_post($app, 'bulkAction', 'post', ['action' => 'delete', 'ids' => [$a, $b]]);

    check_same(1, iba_count());
    check_same('2 items deleted.', $app->session->getFlash('success'));
});

test('bulk: sem ids dá erro e não muda nada', function () {
    $app = iba_boot();
    $a = sib_item('post', 'a', status: 'draft');

    iba_post($app, 'bulkAction', 'post', ['action' => 'status', 'status' => 'published', 'ids' => []]);

    check_same('draft', iba_status($a));
    check_same('No items selected.', $app->session->getFlash('error'));
});

test('bulk: ação desconhecida dá erro', function () {
    $app = iba_boot();
    $a = sib_item('post', 'a');

    iba_post($app, 'bulkAction', 'post', ['action' => 'explode', 'ids' => [$a]]);

    check_same(1, iba_count());
    check_same('Invalid bulk action.', $app->session->getFlash('error'));
});

test('bulk: tipo inexistente dá 404', function () {
    $app = iba_boot();
    $res = iba_post($app, 'bulkAction', 'nada', ['action' => 'delete', 'ids' => [1]]);
    check_same(404, $res->getStatus());
});

test('bulk: sem CSRF não muda nada', function () {
    $app = iba_boot();
    $a = sib_item('post', 'a', status: 'draft');
    $b = sib_item('post', 'b');

    iba_post($app, 'bulkAction', 'post', ['action' => 'status', 'status' => 'published', 'ids' => [$a]], csrf: false);
    iba_post($app, 'bulkAction', 'post', ['action' => 'delete', 'ids' => [$b]], csrf: false);

    check_same('draft', iba_status($a));
    check_same(2, iba_count());
});

test('bulk status: conflito de slug traduzido vira aviso', function () {
    $app = iba_boot();
    sib_item('post', 'um', ['en' => 'my-post']);
    $draft = sib_item('post', 'dois', ['en' => 'my-post'], status: 'draft');

    iba_post($app, 'bulkAction', 'post', ['action' => 'status', 'status' => 'published', 'ids' => [$draft]]);

    check_same('published', iba_status($draft));
    $warnings = $app->session->getFlash('warnings');
    check(is_array($warnings) && count($warnings) === 1, 'deveria ter um aviso: ' . json_encode($warnings));
    check(str_contains($warnings[0], '/en/post/my-post'), $warnings[0]);
});

test('bulk-delete antigo continua funcionando', function () {
    $app = iba_boot();
    $a = sib_item('post', 'a');
    $b = sib_item('post', 'b');
    $doc = sib_item('docs', 'd');

    $res = iba_post($app, 'bulkDelete', 'post', ['ids' => [$a, $doc]], path: 'bulk-delete');

    check_same('/admin/items/post', $res->getHeader('Location'));
    check_same(2, iba_count());
    check_same('1 item deleted.', $app->session->getFlash('success'));
});

test('bulk terms: rótulo da taxonomia com & não sai escapado duas vezes', function () {
    $app = iba_boot();
    $site = (new ReflectionProperty(Config::class, 'site'))->getValue($app->config);
    $site['taxonomies']['categoria']['label'] = 'Q&A';
    (new ReflectionProperty(Config::class, 'site'))->setValue($app->config, $site);
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');

    iba_post($app, 'bulkAction', 'post', ['action' => 'terms', 'taxonomy' => 'categoria', 'mode' => 'add', 'terms' => [$a], 'ids' => [$item]]);

    $flash = (string) $app->session->getFlash('success');
    check(str_contains($flash, 'Q&A'), $flash);
    check(!str_contains($flash, '&amp;'), $flash);
});

test('bulk status: nada a mudar vira aviso neutro', function () {
    $app = iba_boot();
    $a = sib_item('post', 'a');
    $b = sib_item('post', 'b');

    iba_post($app, 'bulkAction', 'post', ['action' => 'status', 'status' => 'published', 'ids' => [$a, $b]]);

    check_same('No item needed changing.', $app->session->getFlash('success'));
    check_same(null, $app->session->getFlash('error'));
});

test('bulk terms: nada a mudar vira aviso neutro', function () {
    $app = iba_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    $app->db->query('INSERT INTO item_term (item_id, term_id) VALUES (?, ?)', [$item, $a]);

    iba_post($app, 'bulkAction', 'post', ['action' => 'terms', 'taxonomy' => 'categoria', 'mode' => 'add', 'terms' => [$a], 'ids' => [$item]]);

    check_same('No item needed changing.', $app->session->getFlash('success'));
    check_same(null, $app->session->getFlash('error'));
});
