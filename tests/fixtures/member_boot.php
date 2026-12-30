<?php

declare(strict_types=1);

/**
 * Boot dos testes do MemberController: site com área de membros e dois
 * planos, SQLite em memória, o membro 7 logado.
 */

use Velk\App;
use Velk\Config;
use Velk\Database;
use Velk\MemberAuth;
use Velk\Session;

if (!function_exists('sg_boot')) {
    /**
     * @param list<array{0:int,1:int,2:string,3?:string}> $subs [id, member_id, status, plan_key='pro']
     * @param bool $multiple site.json → members.multiple_plans
     */
    function sg_boot(array $subs, bool $multiple = false): App
    {
        $_ENV['STRIPE_SECRET_KEY'] = 'sk_test_x';
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_x';
        $rootPath = dirname(__DIR__, 2);
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, ['paths' => ['core' => $rootPath . '/core']]);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, [
            'members' => [
                'enabled' => true,
                'multiple_plans' => $multiple,
                'plans' => [
                    'pro' => ['name' => 'Pro', 'intervals' => ['month']],
                    'basic' => ['name' => 'Basic', 'intervals' => ['month']],
                ],
            ],
            'item_types' => [], 'taxonomies' => [],
        ]);
        $app = new App($config);
        $app->basePath = '';

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE members (id INTEGER PRIMARY KEY, email TEXT, name TEXT, password_hash TEXT, type TEXT,
                    fields TEXT, stripe_customer_id TEXT, two_factor_enabled INTEGER DEFAULT 0, email_verified_at TEXT,
                    last_login_at TEXT, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE member_subscriptions (id INTEGER PRIMARY KEY, member_id INTEGER, plan_key TEXT,
                    billing_interval TEXT, status TEXT, stripe_customer_id TEXT, stripe_subscription_id TEXT UNIQUE,
                    current_period_end TEXT, cancel_at_period_end INTEGER DEFAULT 0, last_event_ts INTEGER,
                    created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
        $pdo->exec("INSERT INTO members (id, email, name, password_hash, type, fields, email_verified_at, created_at, updated_at)
                    VALUES (7, 'ana@t.dev', 'Ana', '', 'member', '[]', '2026-01-01', '2026-01-01', '2026-01-01')");
        // planos ativos com preço: sem isto findPlan(..., true) devolve null antes da guarda
        $pdo->exec("INSERT INTO settings (setting_key, value) VALUES ('options.subscriptions', '" .
            json_encode(['pro_active' => true, 'pro_price_month' => '29,90', 'basic_active' => true, 'basic_price_month' => '9,90', 'currency' => 'BRL']) . "')");
        $ins = $pdo->prepare("INSERT INTO member_subscriptions (id, member_id, plan_key, billing_interval, status, stripe_customer_id, stripe_subscription_id, created_at, updated_at)
                              VALUES (?, ?, ?, 'month', ?, 'cus_x', ?, '2026-01-01', '2026-01-01')");
        foreach ($subs as $row) {
            [$id, $memberId, $status] = $row;
            $ins->execute([$id, $memberId, $row[3] ?? 'pro', $status, 'sub_' . $id]);
        }

        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);
        $app->db = $db;
        \Velk\Models\Option::flushCache(); // o cache estático de Option sobrevive entre boots no mesmo processo
        $_SESSION = [];
        $app->session = new Session();
        $app->memberAuth = new MemberAuth($app->db, $app->session);
        $app->session->put('member_id', 7);
        return $app;
    }
}
