<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Database;
use Velk\I18n;
use Velk\Models\Item;
use Velk\Models\Member;
use Velk\Models\Option;
use Velk\Request;
use Velk\Services\OrderService;
use Velk\Services\StripeClient;
use Velk\Services\StripeException;
use Velk\Services\SubscriptionService;

require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Os ids que o motor guarda do Stripe (cliente do membro, produto e preço de
 * cada plano) valem para uma conta e um modo. O caminho normal de todo site é
 * testar com a chave de teste e depois pôr a de produção: os ids guardados
 * deixam de existir para o Stripe, e o checkout falhava até alguém limpar o
 * banco à mão. E o preço guardado não dizia a moeda: trocar de real para
 * dólar mantendo o número continuava cobrando em real.
 *
 * O Stripe aqui é um substituto no transporte do StripeClient: conhece só os
 * ids que criou, e responde como a API quando recebe um que não conhece.
 */
if (!function_exists('sid_boot')) {
    /**
     * @param array<string,mixed> $plans valores da tela de assinaturas
     * @param array<string,mixed> $cache o que está guardado em _stripe_billing
     */
    function sid_boot(array $plans = [], array $cache = [], ?string $customerId = null, string $storeCurrency = 'BRL'): App
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, []);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, [
            'members' => ['enabled' => true, 'plans' => ['pro' => ['name' => 'Pro', 'intervals' => ['month']]]],
            'item_types' => ['produto' => ['label' => 'Produtos', 'sellable' => true]],
            'store' => ['currency' => $storeCurrency],
        ]);
        $app = new App($config);

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT NULL, active_translations TEXT NULL)');
        $pdo->exec("CREATE TABLE members (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, name TEXT, type TEXT,
            fields TEXT, two_factor_enabled INTEGER, email_verified_at TEXT, last_login_at TEXT, stripe_customer_id TEXT,
            created_at TEXT DEFAULT '2026-01-01 00:00:00', updated_at TEXT)");
        $pdo->exec("CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT, slug TEXT, title TEXT,
            template TEXT, fields TEXT, status TEXT, published_at TEXT,
            created_at TEXT DEFAULT '2026-01-01 00:00:00', updated_at TEXT DEFAULT '2026-01-01 00:00:00')");
        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);
        $app->db = $db;
        $app->i18n = new I18n($config, $db, new Request('GET', '/', [], [], [], [], []));
        Option::flushCache();

        Option::setGroup('subscriptions', $plans + ['pro_active' => true, 'pro_price_month' => '59,90', 'currency' => 'BRL']);
        if ($cache !== []) {
            Option::setGroup('_stripe_billing', $cache);
        }
        $db->insert('members', ['email' => 'ana@exemplo.com', 'name' => 'Ana', 'fields' => '{}', 'stripe_customer_id' => $customerId]);
        return $app;
    }

    /**
     * Um Stripe que só conhece $known e o que ele mesmo criar.
     *
     * @param list<string> $known
     * @param list<array{0:string,1:array<string,mixed>}> $log caminho e parâmetros de cada pedido
     */
    function sid_stripe(array $known, array &$log): StripeClient
    {
        $n = 0;
        $missing = static fn(string $what, string $id, string $param) => [404, json_encode(['error' => [
            'type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => $param,
            'message' => "No such {$what}: '{$id}'; a similar object exists in test mode, but a live mode key was used to make this request.",
        ]])];
        return new StripeClient('sk_live_x', '', function (string $method, string $path, ?array $params) use (&$known, &$log, &$n, $missing): array {
            $log[] = [$path, $params ?? []];
            $prefix = ['/v1/customers' => 'cus_', '/v1/products' => 'prod_', '/v1/prices' => 'price_', '/v1/checkout/sessions' => 'cs_'][$path];
            if ($path === '/v1/prices' && !in_array($params['product'], $known, true)) {
                return $missing('product', $params['product'], 'product');
            }
            if ($path === '/v1/checkout/sessions') {
                if (!in_array($params['customer'], $known, true)) {
                    return $missing('customer', $params['customer'], 'customer');
                }
                if (!in_array($params['line_items'][0]['price'], $known, true)) {
                    return $missing('price', $params['line_items'][0]['price'], 'line_items[0][price]');
                }
            }
            $known[] = $id = $prefix . 'novo_' . ++$n;
            return [200, json_encode(['id' => $id, 'url' => 'https://checkout.stripe.com/c/' . $id])];
        });
    }

    /** @param list<array{0:string,1:array<string,mixed>}> $log */
    function sid_paths(array $log): array
    {
        return array_map(static fn(array $r) => basename($r[0]), $log);
    }
}

const SID_CACHE = ['pro' => ['product_id' => 'prod_teste', 'month' => ['amount' => 5990, 'currency' => 'BRL', 'price_id' => 'price_teste']]];

test('assinatura: da chave de teste para a de produção, o checkout troca os ids que não existem mais', function () {
    sid_boot([], SID_CACHE, 'cus_teste');
    $log = [];
    $service = new SubscriptionService(sid_stripe([], $log));

    $url = $service->createCheckoutSession(Member::find(1), 'pro', 'month', 'https://x/ok', 'https://x/nao');

    check(str_starts_with($url, 'https://checkout.stripe.com/'), $url);
    check(str_starts_with((string) Member::find(1)->stripeCustomerId, 'cus_novo_'), 'cliente novo guardado');
    $cache = Option::getGroup('_stripe_billing')['pro'];
    check(str_starts_with($cache['product_id'], 'prod_novo_'), 'produto novo guardado');
    check(str_starts_with($cache['month']['price_id'], 'price_novo_'), 'preço novo guardado');
});

test('assinatura: só o id que falta é trocado', function () {
    sid_boot([], SID_CACHE, 'cus_real');
    $log = [];
    $service = new SubscriptionService(sid_stripe(['cus_real'], $log));

    $service->createCheckoutSession(Member::find(1), 'pro', 'month', 'https://x/ok', 'https://x/nao');

    check_same('cus_real', Member::find(1)->stripeCustomerId, 'cliente continua o mesmo');
    check(!in_array('customers', sid_paths($log), true), 'não cria outro cliente');
});

test('assinatura: com tudo guardado e válido, é um pedido só ao Stripe', function () {
    sid_boot([], SID_CACHE, 'cus_real');
    $log = [];
    $service = new SubscriptionService(sid_stripe(['cus_real', 'prod_teste', 'price_teste'], $log));

    $service->createCheckoutSession(Member::find(1), 'pro', 'month', 'https://x/ok', 'https://x/nao');

    check_same(['sessions'], sid_paths($log));
});

test('assinatura: outro erro do Stripe não é repetido nem apaga o que está guardado', function () {
    sid_boot([], SID_CACHE, 'cus_real');
    $calls = 0;
    $service = new SubscriptionService(new StripeClient('sk_live_x', '', function () use (&$calls): array {
        $calls++;
        return [400, json_encode(['error' => ['code' => 'amount_too_small', 'message' => 'Amount must be at least R$0.50 brl']])];
    }));

    $caught = null;
    try {
        $service->createCheckoutSession(Member::find(1), 'pro', 'month', 'https://x/ok', 'https://x/nao');
    } catch (StripeException $e) {
        $caught = $e;
    }
    check_same('amount_too_small', $caught?->stripeCode);
    check(str_contains((string) $caught?->getMessage(), 'Amount must be at least'), 'a mensagem do Stripe chega ao log');
    check_same(1, $calls);
    check_same('cus_real', Member::find(1)->stripeCustomerId);
    check_same('price_teste', Option::getGroup('_stripe_billing')['pro']['month']['price_id']);
});

test('assinatura: um Stripe que nega sempre não prende o pedido em repetição', function () {
    sid_boot([], SID_CACHE, 'cus_real');
    $calls = 0;
    $service = new SubscriptionService(new StripeClient('sk_live_x', '', function (string $method, string $path) use (&$calls): array {
        $calls++;
        return $path === '/v1/checkout/sessions'
            ? [404, json_encode(['error' => ['code' => 'resource_missing', 'param' => 'customer', 'message' => 'No such customer']])]
            : [200, json_encode(['id' => 'x_' . $calls])];
    }));
    $failed = false;
    try {
        $service->createCheckoutSession(Member::find(1), 'pro', 'month', 'https://x/ok', 'https://x/nao');
    } catch (StripeException) {
        $failed = true;
    }
    check($failed, 'desiste e avisa');
    check($calls <= 10, "pedidos: {$calls}");
});

test('assinatura: trocar a moeda no painel cria outro preço, mesmo com o mesmo número', function () {
    sid_boot(['currency' => 'USD'], SID_CACHE, 'cus_real');
    $log = [];
    $service = new SubscriptionService(sid_stripe(['cus_real', 'prod_teste', 'price_teste'], $log));

    $priceId = $service->ensurePrice('pro', 'month');

    check($priceId !== 'price_teste', 'o preço em real não serve para dólar');
    check_same('usd', $log[0][1]['currency']);
    check_same($priceId, $service->ensurePrice('pro', 'month'), 'o novo fica guardado');
    check_same(1, count($log));
});

test('assinatura: preço guardado antes da v3.12.0, sem moeda, não é reaproveitado', function () {
    check_same(null, SubscriptionService::priceCacheLookup(
        ['pro' => ['month' => ['amount' => 5990, 'price_id' => 'price_antigo']]],
        'pro',
        'month',
        5990,
        'BRL'
    ));
});

// ─── A moeda chega a quem converte o preço ────────────────────

test('preço em iene: planos, item_price() e carrinho não multiplicam por 100', function () {
    $plans = SubscriptionService::buildPlans(
        ['pro' => ['name' => 'Pro', 'intervals' => ['month']]],
        ['pro_active' => true, 'pro_price_month' => '1500', 'currency' => 'jpy']
    );
    check_same(['amount' => 1500, 'formatted' => 'JPY 1,500'], $plans[0]['prices']['month']);

    $app = sid_boot([], [], null, 'JPY');
    $app->db->insert('items', [
        'type' => 'produto', 'slug' => 'x', 'title' => 'X', 'status' => 'published',
        'fields' => json_encode(['price' => '1500']), 'published_at' => '2026-01-01 00:00:00',
    ]);
    check_same(['amount' => 1500, 'formatted' => 'JPY 1,500'], item_price(Item::find(1)));

    $log = [];
    $lines = (new OrderService(sid_stripe([], $log)))->resolveCart([['id' => 1, 'qty' => 2]]);
    check_same(1500, $lines[0]['unit_amount']);
});
