<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/member_boot.php';
require_once dirname(__DIR__) . '/fixtures/mysql_dates_pdo.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Front\MemberController;
use Velk\Request;

/**
 * `name[]=x` no lugar de `name=x`: só um robô manda, mas o cadastro criava um
 * membro chamado "Array" e cada envio enchia o log do servidor de avisos.
 */
test('Request::text(): o campo como texto; uma lista vale vazio', function () {
    $request = new Request('POST', '/x', [], ['a' => ' oi ', 'b' => ['x'], 'n' => 12], [], [], []);
    check_same([' oi ', '', '12', '', 'month'], [
        $request->text('a'), $request->text('b'), $request->text('n'), $request->text('nada'), $request->text('b', 'month'),
    ]);
});

test('cadastro de membro: uma lista no lugar de um campo não vira a palavra "Array"', function () {
    $app = sg_boot([]);
    $prop = new ReflectionProperty(\Velk\Config::class, 'site');
    $prop->setValue($app->config, ['members' => ['enabled' => true, 'public_registration' => true]] + $prop->getValue($app->config));
    $pdo = new MysqlDatesPdo();
    $pdo->exec('CREATE TABLE members (id INTEGER PRIMARY KEY, email TEXT, name TEXT, password_hash TEXT, type TEXT, fields TEXT,
        two_factor_enabled INTEGER DEFAULT 0, email_verified_at TEXT, last_login_at TEXT, stripe_customer_id TEXT, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE rate_limit_hits (id INTEGER PRIMARY KEY, bucket TEXT, key_value TEXT, created_at TEXT)');
    $pdo->exec('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT, active_translations TEXT NULL)');
    (new ReflectionProperty(\Velk\Database::class, 'pdo'))->setValue($app->db, $pdo);
    $app->session->forget('member_id');
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;
        return true;
    });
    try {
        $post = ['_csrf' => $app->session->csrfToken(), 'email' => 'bia@velk.test', 'password' => 'uma-senha-boa', 'name' => ['x'], 'type' => ['y']];
        (new MemberController())->register(new Request('POST', '/member/register', [], $post, [], ['HTTP_HOST' => 'velk.test'], []));
    } finally {
        restore_error_handler();
    }
    check_same([], array_values(preg_grep('/Array to string/', $warnings)));
    check_same([null], array_column($app->db->fetchAll("SELECT name FROM members WHERE email = 'bia@velk.test'"), 'name'));
});

test('parte pública: nenhum campo do visitante vira texto com (string)', function () {
    $core = dirname(__DIR__, 2) . '/core';
    foreach (['Front/MemberController.php', 'Front/StoreController.php', 'PublicFormController.php', 'RegistrationController.php', 'I18n.php'] as $file) {
        preg_match_all('/\(string\) \(\$(?:this->)?request->(?:post|query)\[[^\n]*/', (string) file_get_contents("{$core}/{$file}"), $m);
        check_same([], $m[0], $file);
    }
});
