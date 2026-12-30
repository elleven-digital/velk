<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Models\Item;
use Velk\Models\Member;
use Velk\Models\User;

/**
 * Empate na data (uma importação grava tudo no mesmo segundo): sem um
 * desempate, o banco devolve os empatados em qualquer ordem, e a mesma linha
 * aparece em duas páginas enquanto outra não aparece em nenhuma. Medido no
 * MySQL com 300 posts da mesma data: 45 sumiam da paginação.
 *
 * Os índices daqui existem para o SQLite devolver os empatados fora da ordem
 * do id quando o motor não pede desempate.
 */

function sot_ids(array $rows): array
{
    return array_map(static fn($r): int => $r->id, $rows);
}

test('itens: a mesma data não embaralha as páginas, na ordem padrão e na pedida pelo tema', function () {
    $app = sib_boot();
    $app->db->query('CREATE INDEX empate ON items (type, status, published_at, created_at, slug)');
    $app->db->query('CREATE INDEX empate_titulo ON items (type, status, title, slug)');
    foreach (range(1, 6) as $id) {
        $app->db->insert('items', ['id' => $id, 'type' => 'post', 'slug' => 'p' . (9 - $id), 'title' => 'Igual', 'status' => 'published',
            'fields' => '{}', 'published_at' => '2027-01-01 10:00:00', 'created_at' => '2027-01-01 10:00:00']);
    }
    foreach (['', 'published_at DESC', 'title ASC', 'title DESC, slug ASC'] as $order) {
        $pages = [...sot_ids(Item::query('post', ['order' => $order, 'limit' => 3])),
            ...sot_ids(Item::query('post', ['order' => $order, 'limit' => 3, 'offset' => 3]))];
        check_same($order === 'title DESC, slug ASC' ? [6, 5, 4, 3, 2, 1] : [1, 2, 3, 4, 5, 6], $pages, "ordem '{$order}'");
    }
    check_same([6, 5, 4], sot_ids(Item::query('post', ['order' => 'published_at DESC, id DESC', 'limit' => 3])), 'o id pedido pelo tema vale');
    check_same([1, 2, 3, 4, 5, 6], sot_ids(Item::published('post')), 'published()');
});

test('membros e usuários: cadastros do mesmo segundo ficam na mesma ordem em todas as páginas', function () {
    $app = sib_boot();
    foreach (['members', 'users'] as $table) {
        $app->db->query("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, email TEXT, name TEXT, password_hash TEXT, type TEXT, role TEXT,
            fields TEXT, stripe_customer_id TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT NULL, email_verified_at TEXT,
            last_login_at TEXT, created_at TEXT, updated_at TEXT)");
        $app->db->query("CREATE INDEX empate_{$table} ON {$table} (created_at, email)");
        foreach (range(1, 4) as $id) {
            // Endereços na ordem inversa do id para usuários (lista do mais
            // antigo) e na do id para membros (lista do mais novo).
            $email = ($table === 'users' ? 9 - $id : $id * 7 % 10) . '@velk.test';
            $app->db->insert($table, ['id' => $id, 'email' => $email, 'name' => 'X', 'password_hash' => '', 'role' => 'editor',
                'fields' => '{}', 'type' => 'a', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
        }
    }
    check_same([4, 3, 2, 1], [...sot_ids(Member::all(2)), ...sot_ids(Member::all(2, 2))], 'membros');
    check_same([4, 3, 2, 1], sot_ids(Member::all(9, 0, 'a')), 'membros de um tipo');
    check_same([1, 2, 3, 4], [...sot_ids(User::all(2)), ...sot_ids(User::all(2, 2))], 'usuários');
});
