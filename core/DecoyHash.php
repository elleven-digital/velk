<?php

declare(strict_types=1);

namespace Velk;

/**
 * O hash conferido quando não há conta (ou código) para conferir.
 *
 * Um login com e-mail desconhecido precisa demorar o mesmo que um com a senha
 * errada, senão o tempo da resposta diz quais e-mails têm conta. O que define
 * o tempo é o custo do bcrypt, e ele muda com a versão do PHP: o padrão era
 * 10 e passou a 12 no 8.4, quatro vezes mais lento. Um hash fixo no código
 * deixava de servir numa atualização do servidor.
 */
final class DecoyHash
{
    /** Um hash com o custo dos que estão gravados na tabela (users ou members). */
    public static function like(Database $db, string $table): string
    {
        $stored = $db->fetchColumn("SELECT password_hash FROM {$table} ORDER BY id DESC LIMIT 1");
        $isBcrypt = is_string($stored) && password_get_info($stored)['algoName'] === 'bcrypt';
        return $isBcrypt ? self::withCost((int) password_get_info($stored)['options']['cost']) : self::fresh();
    }

    /** Um hash com o custo que o password_hash() usa hoje. */
    public static function fresh(): string
    {
        return self::withCost(PASSWORD_BCRYPT_DEFAULT_COST);
    }

    private static function withCost(int $cost): string
    {
        return sprintf('$2y$%02d$%s', $cost, substr(str_repeat('invalid', 8), 0, 53));
    }
}
