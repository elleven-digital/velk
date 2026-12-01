<?php

declare(strict_types=1);

use Velk\Database;

/**
 * Tokens da API REST.
 *
 * Só o hash SHA-256 do token fica no banco (`token_hash`, único); o token
 * puro aparece uma única vez, na criação. `token_hint` guarda o começo dele
 * para o painel identificar qual é qual. `permissions` é um JSON com o que o
 * token pode fazer.
 *
 * Puramente aditiva; `CREATE TABLE IF NOT EXISTS` a mantém idempotente.
 */
return function (Database $db): void {
    $db->query("
        CREATE TABLE IF NOT EXISTS api_tokens (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name          VARCHAR(100) NOT NULL,
            description   TEXT         NULL,
            token_hash    CHAR(64)     NOT NULL,
            token_hint    VARCHAR(20)  NOT NULL,
            permissions   JSON         NOT NULL,
            expires_at    DATETIME     NULL,
            last_used_at  DATETIME     NULL,
            created_at    DATETIME     NOT NULL,
            updated_at    DATETIME     NOT NULL,
            UNIQUE KEY uniq_api_tokens_hash (token_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
