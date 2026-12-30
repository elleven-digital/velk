<?php

declare(strict_types=1);

use Velk\AutoMigrator;
use Velk\Database;
use Velk\Installer;
use Velk\Migrator;

/**
 * Todo acesso ao site passa pelo boot. Para saber se está instalado e se há
 * migration pendente ele fazia seis consultas, uma delas um CREATE TABLE;
 * agora é uma.
 */
if (!function_exists('bqt_db')) {
    // `CREATE TABLE ... ENGINE=InnoDB` não é SQL do SQLite: a tabela já existe
    // aqui, então o ensureTable() do Migrator só é anotado.
    class BqtPdo extends PDO
    {
        /** @var list<string> */
        public array $log = [];

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->log[] = $query;
            return parent::prepare(str_starts_with(ltrim($query), 'CREATE TABLE IF NOT EXISTS migrations') ? 'SELECT 1' : $query, $options);
        }
    }

    /** @param list<string>|null $applied null = sem as tabelas */
    function bqt_db(?array $applied, int $users = 1): array
    {
        $pdo = new BqtPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $define = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
        @$pdo->{$define}('GET_LOCK', static fn(): int => 1, 2);
        @$pdo->{$define}('RELEASE_LOCK', static fn(): int => 1, 1);
        if ($applied !== null) {
            $pdo->exec('CREATE TABLE migrations (id INTEGER PRIMARY KEY, name TEXT UNIQUE)');
            $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
            foreach ($applied as $name) {
                $pdo->exec("INSERT INTO migrations (name) VALUES ('{$name}')");
            }
            for ($i = 0; $i < $users; $i++) {
                $pdo->exec('INSERT INTO users DEFAULT VALUES');
            }
        }
        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);
        return [$db, $pdo];
    }

    /** Uma pasta com duas migrations, que só anotam que rodaram. */
    function bqt_dir(): string
    {
        $dir = sys_get_temp_dir() . '/velk-bqt-' . bin2hex(random_bytes(4));
        mkdir($dir . '/migrations', 0777, true);
        mkdir($dir . '/cache');
        mkdir($dir . '/logs');
        foreach (['001_a.php', '002_b.php'] as $name) {
            file_put_contents("{$dir}/migrations/{$name}", "<?php return static function (\$db): void { \$db->query(\"SELECT '{$name}'\"); };");
        }
        return $dir;
    }
}

test('boot: instalado e com quais migrations, numa consulta', function () {
    [$db, $pdo] = bqt_db(['001_a.php', '002_b.php']);
    check_same(['001_a.php', '002_b.php'], Installer::appliedMigrations($db));
    check_same(1, count($pdo->log));
});

test('boot: sem tabela, sem migration ou sem usuário não é instalado', function () {
    check_same(null, Installer::appliedMigrations(bqt_db(null)[0]), 'banco vazio');
    check_same(null, Installer::appliedMigrations(bqt_db([])[0]), 'nenhuma migration');
    check_same(null, Installer::appliedMigrations(bqt_db(['001_a.php'], 0)[0]), 'nenhum usuário');
});

test('boot: nada pendente não toca no banco', function () {
    $dir = bqt_dir();
    [$db, $pdo] = bqt_db(['001_a.php', '002_b.php']);
    $auto = new AutoMigrator($db, new Migrator($db, $dir . '/migrations'), $dir, true);
    $auto->run(['001_a.php', '002_b.php']);
    check_same([], $pdo->log);
});

test('boot: com uma pendente, aplica só ela', function () {
    $dir = bqt_dir();
    [$db, $pdo] = bqt_db(['001_a.php']);
    (new AutoMigrator($db, new Migrator($db, $dir . '/migrations'), $dir, true))->run(['001_a.php']);
    check_same(['001_a.php', '002_b.php'], array_column($db->fetchAll('SELECT name FROM migrations ORDER BY id'), 'name'));
    check(!in_array("SELECT '001_a.php'", $pdo->log, true) && in_array("SELECT '002_b.php'", $pdo->log, true));
});

test('boot: outra requisição aplicou antes da trava: lê de novo e não repete', function () {
    $dir = bqt_dir();
    // O boot leu "falta a 002"; enquanto isso a outra terminou.
    [$db, $pdo] = bqt_db(['001_a.php', '002_b.php']);
    (new AutoMigrator($db, new Migrator($db, $dir . '/migrations'), $dir, true))->run(['001_a.php']);
    check(!in_array("SELECT '002_b.php'", $pdo->log, true), 'não rodou duas vezes');
    check_same(2, (int) $db->fetchColumn('SELECT COUNT(*) FROM migrations'));
});

test('pending(): sem a lista, garante a tabela e lê do banco (bin/velk migrate)', function () {
    $dir = bqt_dir();
    [$db, $pdo] = bqt_db(['001_a.php']);
    $pending = (new Migrator($db, $dir . '/migrations'))->pending();
    check_same(['002_b.php'], array_map('basename', $pending));
    check(str_starts_with(ltrim($pdo->log[0]), 'CREATE TABLE IF NOT EXISTS migrations'));
});
