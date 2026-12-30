<?php

declare(strict_types=1);

/**
 * `bin/velk serve` sobe o servidor com o mesmo PHP que rodou o comando. Quem
 * chamava o PHP pelo caminho (sem `php` no PATH, ou com outro no lugar)
 * recebia "php: command not found", ou o site rodava em outra versão.
 */
test('serve: usa o PHP que rodou o comando', function () {
    $root = dirname(__DIR__, 2);
    // Uma porta que não existe: o PHP recusa e sai, sem deixar servidor de pé.
    $out = (string) shell_exec('PATH=/nada ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/velk') . ' serve 99999999 2>&1');
    check(!str_contains($out, 'not found'), $out);
    check(str_contains($out, 'nvalid address') || str_contains($out, 'Failed to listen'), $out);
});
