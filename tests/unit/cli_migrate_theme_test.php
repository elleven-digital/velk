<?php

declare(strict_types=1);

/**
 * `bin/velk migrate` roda com o motor novo e o banco ainda velho. O
 * functions.php do tema pode, ao carregar, pedir algo que só existe depois da
 * migration (o endereço de uma página): se o comando passasse por ele, morria
 * antes de aplicar a migration que resolve. No site é igual: o AutoMigrator
 * roda antes do tema.
 */

/** Roda `bin/velk <comando>` num site de mentira cujo functions.php se anuncia. */
function cmt_velk(string $command): string
{
    $repo = dirname(__DIR__, 2);
    $root = sys_get_temp_dir() . '/velk-cmt-' . bin2hex(random_bytes(4));
    mkdir("{$root}/bin", 0777, true);
    mkdir("{$root}/config");
    mkdir("{$root}/theme");
    mkdir("{$root}/storage/cache", 0777, true);
    copy("{$repo}/bin/velk", "{$root}/bin/velk");
    copy("{$repo}/config/env.php", "{$root}/config/env.php");
    symlink("{$repo}/core", "{$root}/core");
    file_put_contents("{$root}/theme/site.json", '{"pages": {"home": {"title": "Home"}}}');
    file_put_contents("{$root}/theme/functions.php", '<?php echo "[tema carregado]\n";');

    // Um SQLite no lugar do MySQL basta para o boot chegar ao tema.
    $pdo = new PDO("sqlite:{$root}/host=x;port=1;dbname=x;charset=utf8mb4");
    $pdo->exec('CREATE TABLE migrations (name TEXT)');
    $pdo->exec('CREATE TABLE users (id INTEGER)');
    $pdo->exec("INSERT INTO migrations VALUES ('001_a.php')");
    $pdo->exec('INSERT INTO users VALUES (1)');
    $pdo = null;

    $process = proc_open(
        [PHP_BINARY, "{$root}/bin/velk", $command],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $root,
        ['PATH' => (string) getenv('PATH'), 'DB_DRIVER' => 'sqlite', 'DB_HOST' => 'x', 'DB_PORT' => '1', 'DB_DATABASE' => 'x', 'APP_DEBUG' => 'false']
    );
    $output = (string) stream_get_contents($pipes[1]);
    proc_close($process);
    exec('rm -rf ' . escapeshellarg($root));
    return $output;
}

test('bin/velk migrate e migrate:status não passam pelo functions.php do tema', function () {
    check(str_contains(cmt_velk('page:sync'), '[tema carregado]'), 'um comando comum carrega o tema: ' . cmt_velk('page:sync'));
    foreach (['migrate', 'migrate:status'] as $command) {
        check(!str_contains($output = cmt_velk($command), '[tema carregado]'), "{$command}: {$output}");
    }
});
