<?php

declare(strict_types=1);

use Velk\App;
use Velk\Front\MemberController;
use Velk\Request;

/**
 * Revisão de pagamentos 2026-09: um membro com assinatura ativa não abre um
 * segundo checkout.
 *
 * Nem subscribe() nem createCheckoutSession() conferiam activeForMember().
 * Um segundo envio do formulário — clique duplo, aba antiga, F5 — criava
 * uma SEGUNDA subscription no Stripe e o membro era cobrado duas vezes.
 *
 * O controle positivo (membro SEM assinatura) precisa passar pela guarda e
 * chegar ao Stripe. Sem chave de verdade a chamada falha e vira
 * `checkout_failed` — que é exatamente a prova de que a guarda deixou
 * passar e o próximo passo foi o Stripe.
 */

require_once dirname(__DIR__, 2) . '/core/helpers.php';

require_once dirname(__DIR__) . '/fixtures/member_boot.php';

if (!function_exists('sg_subscribe')) {
    /** @return array{status:int, code:?string, subs:int} */
    function sg_subscribe(App $app, string $plan = 'pro'): array
    {
        $token = $app->session->csrfToken();
        $req = new Request('POST', '/member/subscribe', [], ['_csrf' => $token, 'plan' => $plan, 'interval' => 'month'], [],
            ['HTTP_HOST' => 'site.com', 'HTTP_REFERER' => 'https://site.com/planos'], []);
        $r = (new MemberController())->subscribe($req);
        $flash = $_SESSION['_member_status'] ?? null;
        $n = (int) $app->db->fetchColumn('SELECT COUNT(*) FROM member_subscriptions');
        return ['status' => $r->getStatus(), 'code' => is_array($flash) ? ($flash['code'] ?? null) : null, 'subs' => $n];
    }
}

test('subscribe: membro com assinatura ATIVA é barrado com already_subscribed', function () {
    $app = sg_boot([[1, 7, 'active']]);
    $r = sg_subscribe($app);
    check_same(302, $r['status']);
    check_same('already_subscribed', $r['code'], 'a guarda precisa explicar por quê');
    check_same(1, $r['subs'], 'nenhuma linha nova');
});

test('subscribe: trialing e past_due também contam como ativa', function () {
    foreach (['trialing', 'past_due'] as $st) {
        $r = sg_subscribe(sg_boot([[1, 7, $st]]));
        check_same('already_subscribed', $r['code'], "status {$st} é ativo e precisa barrar");
    }
});

test('subscribe: assinatura CANCELADA não barra — chega ao Stripe', function () {
    // Controle positivo: passou pela guarda, o próximo passo foi o Stripe
    // (que falha sem chave real) → checkout_failed. Se a guarda barrasse
    // indevidamente, o código seria already_subscribed.
    $r = sg_subscribe(sg_boot([[1, 7, 'canceled']]));
    check_same('checkout_failed', $r['code'], 'cancelada não é ativa; o fluxo tinha que seguir até o Stripe');
});

test('subscribe: assinatura de OUTRO membro não barra este', function () {
    $r = sg_subscribe(sg_boot([[1, 99, 'active']]));
    check_same('checkout_failed', $r['code']);
});

test('subscribe: sem assinatura nenhuma chega ao Stripe', function () {
    $r = sg_subscribe(sg_boot([]));
    check_same('checkout_failed', $r['code']);
});

// ─── Cardinalidade (spec 2026-09-07) ───────────────────────────────────

test('subscribe/único: ativa de OUTRO plano também barra — é uma por membro', function () {
    $r = sg_subscribe(sg_boot([[1, 7, 'active', 'basic']]), 'pro');
    check_same('already_subscribed', $r['code'], 'modo único: qualquer ativa barra');
    check_same(1, $r['subs']);
});

test('subscribe/múltiplo: ativa de OUTRO plano não barra — chega ao Stripe', function () {
    $r = sg_subscribe(sg_boot([[1, 7, 'active', 'basic']], true), 'pro');
    check_same('checkout_failed', $r['code'], 'basic + pro cabe; o fluxo tinha que seguir até o Stripe');
});

test('subscribe/múltiplo: o MESMO plano ativo barra — uma por plano', function () {
    $r = sg_subscribe(sg_boot([[1, 7, 'active', 'pro']], true), 'pro');
    check_same('already_subscribed', $r['code'], 'pro + pro é cobrança dupla pelo mesmo acesso');
    check_same(1, $r['subs']);
});

test('subscribe/múltiplo: o mesmo plano CANCELADO não barra', function () {
    $r = sg_subscribe(sg_boot([[1, 7, 'canceled', 'pro']], true), 'pro');
    check_same('checkout_failed', $r['code']);
});

$_ENV['STRIPE_SECRET_KEY'] = ''; $_ENV['STRIPE_WEBHOOK_SECRET'] = '';
