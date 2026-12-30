<?php

declare(strict_types=1);

use Velk\Admin\Controllers\MemberController;
use Velk\App;
use Velk\Config;
use Velk\Request;

require_once dirname(__DIR__) . '/fixtures/block_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Excluir um membro não cancela a assinatura dele no Stripe: a cobrança
 * continua, de alguém que já não tem conta para cancelar. O motor não cancela
 * sozinho (decisão de dinheiro sem humano), então a confirmação avisa. Avisar
 * em vez de proibir: assinatura feita com a chave de teste fica "ativa" aqui
 * para sempre, e proibir deixaria o membro de teste preso no painel.
 */
if (!function_exists('mds_boot')) {
    /** @param array<int, string> $subscriptions id do membro => status */
    function mds_boot(array $subscriptions): App
    {
        $app = blkb_boot([]);
        (new ReflectionProperty(Config::class, 'site'))->setValue($app->config, ['members' => ['enabled' => true]]);
        $pdo = (new ReflectionProperty($app->db, 'pdo'))->getValue($app->db);
        $pdo->exec("CREATE TABLE members (id INTEGER PRIMARY KEY, email TEXT, name TEXT, type TEXT, password_hash TEXT DEFAULT '',
            fields TEXT, two_factor_enabled INTEGER, email_verified_at TEXT, last_login_at TEXT, stripe_customer_id TEXT,
            created_at TEXT DEFAULT '2026-01-01 00:00:00', updated_at TEXT)");
        $pdo->exec('CREATE TABLE member_subscriptions (id INTEGER PRIMARY KEY, member_id INTEGER, plan_key TEXT, status TEXT)');
        $pdo->exec("INSERT INTO members (id, email, name) VALUES (1, 'ana@t.dev', 'Ana'), (2, 'bia@t.dev', 'Bia')");
        foreach ($subscriptions as $memberId => $status) {
            $pdo->exec("INSERT INTO member_subscriptions (member_id, plan_key, status) VALUES ({$memberId}, 'pro', '{$status}')");
        }
        return $app;
    }

    /** A pergunta que o painel faz antes de excluir cada membro da tela. */
    function mds_confirms(string $html): array
    {
        preg_match_all('~action="/admin/members/(\d+)/delete"[^>]*data-confirm="([^"]*)"~', $html, $m);
        return array_combine($m[1], $m[2]);
    }

    function mds_get(App $app, string $path): string
    {
        $request = new Request('GET', $path, [], [], [], [], []);
        $controller = new MemberController($app);
        $response = preg_match('~/(\d+)$~', $path, $m) === 1
            ? $controller->edit($request, ['id' => $m[1]])
            : $controller->index($request);
        check_same(200, $response->getStatus());
        return $response->getBody();
    }
}

test('excluir membro com assinatura ativa: a lista e a edição avisam que a cobrança continua', function () {
    $app = mds_boot([1 => 'active']);

    $list = mds_confirms(mds_get($app, '/admin/members'));
    check(str_contains($list['1'], 'Stripe'), 'Ana: ' . $list['1']);
    check(!str_contains($list['2'], 'Stripe'), 'Bia: ' . $list['2']);

    $edit = mds_confirms(mds_get($app, '/admin/members/1'));
    check(str_contains($edit['1'], 'Stripe'), $edit['1']);
    $edit = mds_confirms(mds_get($app, '/admin/members/2'));
    check(!str_contains($edit['2'], 'Stripe'), $edit['2']);
});

test('excluir membro com assinatura já cancelada: a pergunta de sempre', function () {
    $app = mds_boot([1 => 'canceled']);
    check(!str_contains(mds_confirms(mds_get($app, '/admin/members'))['1'], 'Stripe'));
    check(!str_contains(mds_confirms(mds_get($app, '/admin/members/1'))['1'], 'Stripe'));
});
