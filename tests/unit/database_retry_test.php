<?php

declare(strict_types=1);

use Velk\Database;
use Velk\Maintenance;

if (!function_exists('dbr_error')) {
    function dbr_error(int $code, string $message): PDOException
    {
        $e = new PDOException("SQLSTATE[HY000] [{$code}] {$message}", $code);
        $e->errorInfo = ['HY000', $code, $message];
        return $e;
    }

    /** @return array{tries:int, waits:list<int>, ok:bool} */
    function dbr_run(PDOException $error, int $failures): array
    {
        $tries = 0;
        $waits = [];
        try {
            Database::retry(function () use (&$tries, $error, $failures): PDO {
                if (++$tries <= $failures) {
                    throw $error;
                }
                return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
            }, function (int $ms) use (&$waits): void {
                $waits[] = $ms;
            });
            $ok = true;
        } catch (PDOException) {
            $ok = false;
        }
        return ['tries' => $tries, 'waits' => $waits, 'ok' => $ok];
    }
}

test('conexão: recusa por limite tenta de novo e conecta', function () {
    $r = dbr_run(dbr_error(2002, 'Operation not permitted'), 2);
    check_same(true, $r['ok']);
    check_same(3, $r['tries']);
    check_same(2, count($r['waits']));
});

test('conexão: desiste depois de três novas tentativas, em até 2 s de espera', function () {
    $r = dbr_run(dbr_error(1040, 'Too many connections'), 99);
    check_same(false, $r['ok']);
    check_same(4, $r['tries']);
    check(array_sum($r['waits']) >= 1000 && array_sum($r['waits']) <= 2000, 'espera total: ' . array_sum($r['waits']));
});

test('conexão: erro de configuração não é repetido', function () {
    foreach ([
        dbr_error(1045, 'Access denied for user'),
        dbr_error(1049, "Unknown database 'x'"),
        dbr_error(2002, 'Connection refused'),
        dbr_error(1226, "User 'x' has exceeded the 'max_connections_per_hour' resource"),
    ] as $e) {
        check_same(1, dbr_run($e, 99)['tries'], $e->getMessage());
    }
    check(Database::isConnectionLimit(dbr_error(1226, "User 'x' has exceeded the 'max_user_connections' resource")), '1226 por conta');
    check(Database::isConnectionLimit(dbr_error(1203, 'User x already has more than max_user_connections')), '1203');
});

test('indisponível: página genérica; o detalhe só entra quando passado, escapado', function () {
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'pt-BR';
    $html = Maintenance::render('unavailable');
    check(str_contains($html, 'Site temporariamente indisponível'), 'título');
    check(!str_contains($html, 'http-equiv="refresh"'), 'sem auto-refresh, que somaria carga');
    check(stripos($html, 'setup') === false, 'nada de instalação');
    check(str_contains(Maintenance::render('unavailable', '<b>erro'), '&lt;b&gt;erro'), 'detalhe escapado');
});
