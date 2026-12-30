<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Database;
use Velk\Services\EmailOtpService;

/**
 * O limite de 5 tentativas por código vale também para pedidos simultâneos.
 *
 * O contador era lido, a senha conferida (devagar, é bcrypt) e só então
 * gravado o valor lido + 1. Vários pedidos ao mesmo tempo liam o mesmo
 * número, e o código aguentava muito mais que 5 tentativas.
 */

require_once dirname(__DIR__) . '/fixtures/mysql_dates_pdo.php';

if (!function_exists('otr_boot')) {
    function otr_boot(int $attempts = 0): MysqlDatesPdo
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        $app = new App($config);
        $pdo = new MysqlDatesPdo();
        $pdo->exec('CREATE TABLE email_otp_codes (id INTEGER PRIMARY KEY, subject_type TEXT, subject_id INTEGER, code_hash TEXT,
                    attempts INTEGER DEFAULT 0, expires_at TEXT, used_at TEXT, ip TEXT, created_at TEXT)');
        $pdo->prepare("INSERT INTO email_otp_codes (id, subject_type, subject_id, code_hash, attempts, expires_at, created_at)
                       VALUES (1, 'member', 7, ?, ?, DATE_ADD(NOW(), INTERVAL 600 SECOND), NOW())")
            ->execute([password_hash('123456', PASSWORD_BCRYPT, ['cost' => 4]), $attempts]);
        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);
        $app->db = $db;
        return $pdo;
    }

    /** Roda $sql uma vez, logo depois de o código pendente ser lido. */
    function otr_after_read(MysqlDatesPdo $pdo, string $sql): void
    {
        $read = false;
        $pdo->between = function (string $query) use ($pdo, $sql, &$read): void {
            if (str_starts_with(ltrim($query), 'SELECT')) {
                $read = true;
            } elseif ($read) {
                $pdo->between = null;
                $pdo->exec($sql);
            }
        };
    }
}

test('código por e-mail: o certo entra, uma vez só', function () {
    otr_boot();
    $otp = new EmailOtpService();
    check($otp->verify('member', 7, ' 123456 '), 'o código certo precisa entrar');
    check(!$otp->verify('member', 7, '123456'), 'usado não entra de novo');
});

test('código por e-mail: cinco erros matam o código; o certo ainda entra na quinta tentativa', function () {
    $pdo = otr_boot();
    $otp = new EmailOtpService();
    for ($i = 0; $i < 4; $i++) {
        check(!$otp->verify('member', 7, '000000'));
    }
    check($otp->verify('member', 7, '123456'), 'a quinta tentativa ainda vale');

    $pdo = otr_boot();
    for ($i = 0; $i < 5; $i++) {
        check(!$otp->verify('member', 7, '000000'));
    }
    check(!$otp->verify('member', 7, '123456'), 'depois de cinco erros nem o certo entra');
    check($pdo->query('SELECT used_at FROM email_otp_codes')->fetchColumn() !== null);
});

test('código por e-mail: tentativas simultâneas contam todas', function () {
    $pdo = otr_boot(3);
    otr_after_read($pdo, 'UPDATE email_otp_codes SET attempts = attempts + 1');
    check(!(new EmailOtpService())->verify('member', 7, '000000'));
    check_same(5, (int) $pdo->query('SELECT attempts FROM email_otp_codes')->fetchColumn(), 'a do outro pedido e a deste');
});

test('código por e-mail: com as tentativas gastas por outros pedidos, nem o certo entra', function () {
    $pdo = otr_boot(4);
    otr_after_read($pdo, 'UPDATE email_otp_codes SET attempts = 5');
    check(!(new EmailOtpService())->verify('member', 7, '123456'));
});

test('código por e-mail: usado por outro pedido no mesmo instante não entra duas vezes', function () {
    $pdo = otr_boot();
    $pdo->between = function (string $query) use ($pdo): void {
        if (str_contains($query, 'SET used_at')) {
            $pdo->between = null;
            $pdo->exec("UPDATE email_otp_codes SET used_at = datetime('now')");
        }
    };
    check(!(new EmailOtpService())->verify('member', 7, '123456'));
});
