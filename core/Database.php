<?php

declare(strict_types=1);

namespace Velk;

use PDO;
use PDOStatement;

final class Database
{
    private PDO $pdo;

    /** @var array<string, mixed> o que remember() guardou desde a última escrita */
    private array $remembered = [];

    /** Alguém pegou o PDO: as escritas dele não passam por query(). */
    private bool $rawAccess = false;

    public function __construct(array $config)
    {
        $dsn = sprintf(
            '%s:host=%s;port=%d;dbname=%s;charset=%s',
            $config['driver'] ?? 'mysql',
            $config['host'] ?? 'localhost',
            $config['port'] ?? 3306,
            $config['database'],
            $config['charset'] ?? 'utf8mb4',
        );

        $this->pdo = self::retry(fn(): PDO => new PDO(
            $dsn,
            $config['username'],
            $config['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        ));

        if (($config['driver'] ?? 'mysql') === 'mysql') {
            $version = (string) $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            foreach (array_unique([self::sessionSql($version), self::clockSql()]) as $sql) {
                try {
                    $this->pdo->exec($sql);
                    break;
                } catch (\PDOException) {
                    // Um servidor que não deixa mudar a ordenação ainda acerta
                    // o relógio. E ele só falha nos fusos além de +13:00, no
                    // MySQL 5.7 e no MariaDB: fica o do servidor.
                }
            }
        }
    }

    /** Quanto o MySQL 8 pode usar para ordenar uma lista, em bytes. */
    private const SORT_BUFFER = 4 * 1024 * 1024;

    /**
     * O relógio e, do MySQL 8.0.20 em diante, o espaço de ordenação. Ele passou
     * a carregar a linha inteira para ordenar, e uma só página com mais
     * conteúdo que o padrão (256 KB; 17 KB até a 8.0.27) derruba o ORDER BY
     * com "Out of sort memory": some a lista toda, no site e no painel. O
     * espaço é reservado conforme o uso, então o teto maior não custa nada às
     * listas pequenas. O MySQL 5.7 e o MariaDB ordenam sem carregar a linha, e
     * reservam o espaço inteiro a cada ordenação: ficam como estão.
     */
    public static function sessionSql(string $serverVersion): string
    {
        $wholeRows = !str_contains($serverVersion, 'MariaDB')
            && preg_match('/^\d+\.\d+\.\d+/', $serverVersion, $m) === 1
            && version_compare($m[0], '8.0.20', '>=');
        return self::clockSql() . ($wholeRows ? ', sort_buffer_size = ' . self::SORT_BUFFER : '');
    }

    /**
     * Acerta o relógio da conexão pelo do site (APP_TIMEZONE, que o Bootstrap
     * já pôs no PHP). As colunas que o banco preenche (`created_at`,
     * `updated_at`) saíam na hora do servidor MySQL, quase sempre UTC, e o
     * painel mostrava o contato das 20h30 como das 23h30. O deslocamento, e
     * não o nome do fuso, porque os nomes dependem de tabelas que a
     * hospedagem raramente carrega.
     */
    public static function clockSql(): string
    {
        return "SET time_zone = '" . date('P') . "'";
    }

    /**
     * Esperas antes de cada nova tentativa, em ms [mínimo, máximo]. O sorteio
     * espalha as requisições recusadas juntas, que senão voltariam juntas; a
     * soma passa de 1 s, a janela do limite da Hostinger, e não de 2 s.
     */
    private const RETRY_WAITS = [[150, 400], [350, 700], [550, 900]];

    /**
     * Conecta, insistindo só quando a recusa é por excesso de conexões. Os
     * outros erros (senha, host, banco que não existe) não mudam esperando.
     *
     * @param callable(): PDO $connect
     * @param null|callable(int): void $sleep recebe ms; só os testes passam
     */
    public static function retry(callable $connect, ?callable $sleep = null): PDO
    {
        $sleep ??= static fn(int $ms) => usleep($ms * 1000);
        foreach (self::RETRY_WAITS as [$min, $max]) {
            try {
                return $connect();
            } catch (\PDOException $e) {
                if (!self::isConnectionLimit($e)) {
                    throw $e;
                }
                $sleep(random_int($min, $max));
            }
        }
        return $connect();
    }

    /** A conexão foi recusada por excesso de conexões (e não por configuração)? */
    public static function isConnectionLimit(\PDOException $e): bool
    {
        $code = (int) ($e->errorInfo[1] ?? $e->getCode());
        $message = $e->getMessage();
        return match ($code) {
            // Too many connections; max_user_connections (global e da conta).
            1040, 1203 => true,
            // 1226 também cobre cotas por HORA, que não valem a espera.
            1226 => str_contains($message, 'max_user_connections'),
            // O limite por segundo da Hostinger corta no sistema, antes do MySQL.
            2002 => str_contains($message, 'Operation not permitted'),
            default => false,
        };
    }

    public function pdo(): PDO
    {
        $this->remembered = [];
        $this->rawAccess = true;
        return $this->pdo;
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * O resultado de $read, lido uma vez por requisição: uma página pede o
     * mesmo idioma a cada link, a mesma foto no topo e no rodapé. Vale até a
     * próxima escrita em qualquer tabela, e nunca dentro de uma transação.
     * $key diz o que foi lido, com os parâmetros. Para a leitura que se
     * repete, não para uma lista grande: o limite é de entradas, não de bytes.
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    public function remember(string $key, \Closure $read): mixed
    {
        if (!$this->remembers()) {
            return $read();
        }
        if (array_key_exists($key, $this->remembered)) {
            return $this->remembered[$key];
        }
        $value = $read();
        if (count($this->remembered) >= self::REMEMBER_LIMIT) {
            $this->remembered = [];
        }
        return $this->remembered[$key] = $value;
    }

    /** remember() está guardando? Fora de transação e sem ninguém no PDO direto. */
    public function remembers(): bool
    {
        return !$this->rawAccess && !$this->pdo->inTransaction();
    }

    private const REMEMBER_LIMIT = 1000;

    public function query(string $sql, array $params = []): PDOStatement
    {
        // Escrita, ou uma trava: depois de esperar por ela, o que foi lido
        // antes pode ter mudado noutra requisição.
        if (preg_match('/^\s*(?:select|show)\b(?!.*(?:get_lock|for update))/is', $sql) !== 1) {
            $this->remembered = [];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    public function fetchColumn(string $sql, array $params = []): mixed
    {
        $value = $this->query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    public function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $placeholders = array_map(fn($c) => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $columns),
            implode(', ', $placeholders)
        );

        $this->query($sql, $data);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, array $where): int
    {
        $set = [];
        $params = [];
        foreach ($data as $col => $val) {
            $set[] = "`{$col}` = :set_{$col}";
            $params["set_{$col}"] = $val;
        }
        $whereSql = [];
        foreach ($where as $col => $val) {
            $whereSql[] = "`{$col}` = :where_{$col}";
            $params["where_{$col}"] = $val;
        }

        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE %s',
            $table,
            implode(', ', $set),
            implode(' AND ', $whereSql)
        );

        return $this->query($sql, $params)->rowCount();
    }

    public function delete(string $table, array $where): int
    {
        $whereSql = [];
        $params = [];
        foreach ($where as $col => $val) {
            $whereSql[] = "`{$col}` = :{$col}";
            $params[$col] = $val;
        }

        $sql = sprintf(
            'DELETE FROM `%s` WHERE %s',
            $table,
            implode(' AND ', $whereSql)
        );

        return $this->query($sql, $params)->rowCount();
    }

    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $callback($this);
            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->remembered = [];
            throw $e;
        }
    }

    public function tableExists(string $table): bool
    {
        $row = $this->fetch(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
        return $row !== null;
    }
}
