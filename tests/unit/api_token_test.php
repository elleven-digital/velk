<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Database;
use Velk\Models\ApiToken;

/**
 * Tokens da API REST: geração, hash, busca por validade e touch.
 */

if (!function_exists('apt_boot')) {
    function apt_boot(array $site = []): void
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, ['paths' => []]);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, $site);

        $app = new App($config);
        $app->basePath = '';

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec(
            'CREATE TABLE api_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT,
                token_hash TEXT NOT NULL UNIQUE, token_hint TEXT NOT NULL,
                permissions TEXT NOT NULL, expires_at TEXT, last_used_at TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )'
        );

        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);
        $app->db = $db;
    }
}

test('ApiToken::generatePlain: velk_ + 40 base62, valores distintos', function () {
    $a = ApiToken::generatePlain();
    $b = ApiToken::generatePlain();
    check(preg_match('/^velk_[A-Za-z0-9]{40}$/', $a) === 1, "formato: {$a}");
    check($a !== $b, 'duas chamadas iguais');
    check_same(9, strlen(rtrim(ApiToken::hint($a), '…')) , 'hint tem 9 chars antes da reticência');
    check_same(substr($a, 0, 9) . '…', ApiToken::hint($a));
    check_same(hash('sha256', $a), ApiToken::hash($a));
});

test('ApiToken::create: grava só o hash, nunca o token puro', function () {
    apt_boot();
    $r = ApiToken::create('CI', 'deploy', ['items' => ['read']], null);
    $plain = $r['plain'];
    check_same(ApiToken::hash($plain), App::instance()->db->fetchColumn('SELECT token_hash FROM api_tokens'));
    $row = App::instance()->db->fetch('SELECT * FROM api_tokens');
    foreach ($row as $col => $val) {
        check(!str_contains((string) $val, $plain), "coluna {$col} contém o token puro");
    }
    check_same('CI', $r['token']->name);
    check_same(['items' => ['read']], $r['token']->permissions);
    check_same(substr($plain, 0, 9) . '…', $r['token']->tokenHint);
});

test('ApiToken::findActiveByPlain: acha o certo, recusa o errado', function () {
    apt_boot();
    $r = ApiToken::create('A', null, [], null);
    $found = ApiToken::findActiveByPlain($r['plain'], '2026-01-01 00:00:00');
    check($found !== null && $found->id === $r['token']->id, 'não achou');
    check_same(null, ApiToken::findActiveByPlain(ApiToken::generatePlain(), '2026-01-01 00:00:00'));
});

test('ApiToken::findActiveByPlain: respeita expires_at', function () {
    apt_boot();
    $r = ApiToken::create('A', null, [], '2026-01-01 00:00:00');
    check_same(null, ApiToken::findActiveByPlain($r['plain'], '2026-01-01 00:00:01'));
    check_same(null, ApiToken::findActiveByPlain($r['plain'], '2026-01-01 00:00:00'));
    check(ApiToken::findActiveByPlain($r['plain'], '2025-12-31 23:59:59') !== null, 'deveria achar antes de expirar');
});

test('ApiToken::touch: só grava se passou mais de 60s', function () {
    apt_boot();
    $r = ApiToken::create('A', null, [], null);
    $id = $r['token']->id;
    $last = fn() => App::instance()->db->fetchColumn('SELECT last_used_at FROM api_tokens WHERE id = ?', [$id]);
    $r['token']->touch('2026-01-01 10:00:00');
    check_same('2026-01-01 10:00:00', $last());
    $r['token']->touch('2026-01-01 10:00:30');
    check_same('2026-01-01 10:00:00', $last());
    $r['token']->touch('2026-01-01 10:01:01');
    check_same('2026-01-01 10:01:01', $last());
});

test('ApiToken::delete e save', function () {
    apt_boot();
    $r = ApiToken::create('A', null, [], null);
    $t = $r['token'];
    $t->save('B', 'desc', ['items' => ['write']], '2030-01-01 00:00:00');
    $f = ApiToken::find($t->id);
    check_same('B', $f->name);
    check_same('desc', $f->description);
    check_same(['items' => ['write']], $f->permissions);
    check_same('2030-01-01 00:00:00', $f->expiresAt);
    check_same(1, count(ApiToken::all()));
    $t->delete();
    check_same(null, ApiToken::findActiveByPlain($r['plain'], '2026-01-01 00:00:00'));
    check_same(null, ApiToken::find($t->id));
});

test('ApiToken: permissions que não é array vira []', function () {
    apt_boot();
    $r = ApiToken::create('A', null, [], null);
    App::instance()->db->query("UPDATE api_tokens SET permissions = '\"x\"'");
    check_same([], ApiToken::find($r['token']->id)->permissions);
});

test('Config::isApiEnabled: true só com api.enabled === true', function () {
    foreach ([
        [['api' => ['enabled' => true]], true],
        [[], false],
        [['api' => ['enabled' => false]], false],
        [['api' => ['enabled' => 'yes']], false],
        [['api' => ['enabled' => 1]], false],
        [['api' => true], false],
    ] as [$site, $expected]) {
        apt_boot($site);
        check_same($expected, App::instance()->config->isApiEnabled(), json_encode($site));
    }
});
