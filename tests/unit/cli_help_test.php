<?php

declare(strict_types=1);

test('bin/velk: --help e -h mostram a ajuda, como o help', function () {
    $run = static fn(string $args): string => (string) shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/velk') . " {$args} 2>&1"
    );
    $help = $run('help');
    check(str_contains($help, 'item:create'), $help);
    check_same($help, $run('--help'));
    check_same($help, $run('-h'));
    check(str_contains($run('--helpp'), 'Unknown command'));
});
