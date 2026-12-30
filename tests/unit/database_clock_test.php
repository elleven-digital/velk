<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Database;
use Velk\Services\EmailOtpService;
use Velk\Services\LoginAttemptService;
use Velk\Services\MemberLoginAttemptService;
use Velk\Services\RateLimiterService;

require_once dirname(__DIR__) . '/fixtures/mysql_dates_pdo.php';

/**
 * Um relógio só. As colunas de data que o banco preenche (`created_at` de um
 * lead, de um item, de um pedido) saíam na hora do servidor MySQL, quase
 * sempre UTC: num site de São Paulo, um contato das 20h30 aparecia no painel
 * às 23h30. A conexão agora acerta o relógio do MySQL pelo do site.
 *
 * Na atualização, as linhas das últimas horas ficam com data no futuro (foram
 * gravadas em UTC). Os limites de tentativas não podem contá-las: quem errou a
 * senha pouco antes ficaria trancado por mais três horas.
 */
if (!function_exists('dbc_in_zone')) {
    function dbc_in_zone(string $zone, Closure $do): mixed
    {
        $before = date_default_timezone_get();
        date_default_timezone_set($zone);
        try {
            return $do();
        } finally {
            date_default_timezone_set($before);
        }
    }

    function dbc_boot(): MysqlDatesPdo
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, []);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, []);
        $app = new App($config);
        $pdo = new MysqlDatesPdo();
        foreach (['login_attempts', 'member_login_attempts'] as $table) {
            $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, email TEXT, ip TEXT, succeeded INTEGER, attempted_at TEXT)");
        }
        $pdo->exec('CREATE TABLE rate_limit_hits (id INTEGER PRIMARY KEY, bucket TEXT, key_value TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE email_otp_codes (id INTEGER PRIMARY KEY, subject_type TEXT, subject_id INTEGER,
            code_hash TEXT, attempts INTEGER DEFAULT 0, expires_at TEXT, used_at TEXT, ip TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);
        $app->db = $db;
        return $pdo;
    }
}

test('conexão: o relógio do MySQL segue o fuso do site', function () {
    check_same("SET time_zone = '-03:00'", dbc_in_zone('America/Sao_Paulo', Database::clockSql(...)));
    check_same("SET time_zone = '+00:00'", dbc_in_zone('UTC', Database::clockSql(...)));
    check_same("SET time_zone = '+05:30'", dbc_in_zone('Asia/Kolkata', Database::clockSql(...)));
});

test('conexão: no MySQL 8 a ordenação cabe uma página grande', function () {
    // Dali em diante uma linha maior que o sort_buffer_size (256 KB) derruba
    // o ORDER BY da lista inteira. Os outros ordenam sem carregar a linha.
    $clock = "SET time_zone = '+00:00'";
    foreach ([
        '8.0.20-log' => true, '8.0.36-0ubuntu0.22.04.1' => true, '8.4.3' => true, '26.7.0' => true,
        '8.0.19' => false, '5.7.44-log' => false, '10.11.8-MariaDB-log' => false, '5.5.5-10.6.12-MariaDB' => false, '' => false,
    ] as $version => $big) {
        check_same($clock . ($big ? ', sort_buffer_size = 4194304' : ''), dbc_in_zone('UTC', fn() => Database::sessionSql((string) $version)), (string) $version);
    }
});

test('login do painel e dos membros: tentativa com data no futuro não tranca', function () {
    foreach (['login_attempts' => new LoginAttemptService(), 'member_login_attempts' => new MemberLoginAttemptService()] as $table => $service) {
        foreach (['+2 hours' => false, '-2 minutes' => true] as $when => $locked) {
            $pdo = dbc_boot();
            for ($i = 0; $i < 25; $i++) {
                $pdo->exec("INSERT INTO {$table} (email, ip, succeeded, attempted_at) VALUES ('a@b.c', '1.1.1.1', 0, datetime('now', '{$when}'))");
            }
            check_same($locked, $service->checkLock('a@b.c', '9.9.9.9')['locked'], "{$table}, por e-mail, {$when}");
            check_same($locked, $service->checkLock('x@y.z', '1.1.1.1')['locked'], "{$table}, por IP, {$when}");
        }
    }
});

test('limite de envios: registro com data no futuro não conta', function () {
    foreach (['+2 hours' => false, '-2 minutes' => true] as $when => $locked) {
        $pdo = dbc_boot();
        for ($i = 0; $i < 3; $i++) {
            $pdo->exec("INSERT INTO rate_limit_hits (bucket, key_value, created_at) VALUES ('forgot', '1.1.1.1', datetime('now', '{$when}'))");
        }
        check_same($locked, (new RateLimiterService('forgot', 15, 3))->checkLock('1.1.1.1')['locked'], $when);
    }
});

test('código por e-mail: data no futuro não segura o próximo código', function () {
    foreach (['+2 hours' => false, '-10 seconds' => true] as $when => $held) {
        $pdo = dbc_boot();
        for ($i = 0; $i < 5; $i++) {
            $pdo->exec("INSERT INTO email_otp_codes (subject_type, subject_id, code_hash, created_at) VALUES ('user', 1, 'x', datetime('now', '{$when}'))");
        }
        $otp = new EmailOtpService();
        check_same($held, $otp->secondsUntilResend('user', 1) > 0, "reenvio, {$when}");
        check_same($held, $otp->issue('user', 1) === null, "limite por hora, {$when}");
    }
});
