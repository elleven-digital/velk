<?php

declare(strict_types=1);

/**
 * SQLite em memória que entende as datas do MySQL usadas pelo motor (NOW(),
 * DATE_SUB, DATE_ADD, TIMESTAMPDIFF em segundos), para testar os serviços que deixam a conta do tempo
 * com o banco.
 *
 * `$between` roda antes de um SQL ser preparado e recebe o texto original: é
 * como o teste encaixa "outra requisição" no meio da que está sendo testada.
 */
if (!class_exists('MysqlDatesPdo', false)) {
    class MysqlDatesPdo extends PDO
    {
        public ?Closure $between = null;

        public function __construct()
        {
            parent::__construct('sqlite::memory:');
            $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if ($this->between !== null) {
                ($this->between)($query);
            }
            $sql = preg_replace_callback(
                '/DATE_(SUB|ADD)\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\?|\d+)\s+(SECOND|MINUTE|HOUR|DAY)\s*\)/i',
                static fn(array $m): string => sprintf(
                    "datetime('now', '%s' || %s || ' %ss')",
                    strtoupper($m[1]) === 'SUB' ? '-' : '+',
                    $m[2],
                    strtolower($m[3])
                ),
                $query
            );
            $sql = preg_replace(
                '/TIMESTAMPDIFF\(SECOND,\s*(\w+),\s*NOW\(\)\)/i',
                "(strftime('%s', 'now') - strftime('%s', $1))",
                (string) $sql
            );
            return parent::prepare(str_ireplace('NOW()', "datetime('now')", (string) $sql), $options);
        }
    }
}
