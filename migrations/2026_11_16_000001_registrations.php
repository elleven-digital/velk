<?php

declare(strict_types=1);

use Velk\Database;

/**
 * Inscrições em eventos: `registrations` e `registration_settings`. Duas
 * tabelas novas, nenhuma coluna nova em `form_submissions` — puramente
 * aditiva.
 *
 * ─── Por que uma tabela própria, e não um anexo de `form_submissions` ───
 *
 * Um formulário com `registration` grava SÓ aqui: a inscrição guarda as
 * respostas (`data`), o rastreamento (`ip`, `user_agent`, `referer`,
 * `params`) e a situação, numa linha. Não há envio irmão em
 * `form_submissions`, nem coluna apontando de uma tabela para a outra — duas
 * linhas da mesma pessoa que precisassem andar juntas (apagar, limpar,
 * marcar spam) eram o lugar onde as duas acabavam divergindo. O que as duas
 * tabelas de lead têm em comum mora no CÓDIGO (`Lead` e `LeadFields`), e é
 * por isso que as colunas comuns têm o MESMO nome e sentido nas duas:
 * `form_id`, `blocked_by`, `data`, `ip`, `user_agent`, `referer`, `params`,
 * `email_status`/`email_error`/`sent_to` (o aviso À EQUIPE) e `created_at`.
 *
 * O e-mail À PESSOA inscrita tem colunas próprias, `person_email_*`, para não
 * dividir nome com o aviso à equipe: `person_email_at` é também a janela de
 * reenvio (um e-mail a cada 5 minutos).
 *
 * ─── Por que `active` é NULL na inscrição cancelada (e na bloqueada) ────
 *
 * O índice único `(form_id, identity_key, active)` precisa valer só para
 * inscrições ATIVAS: a mesma pessoa pode se inscrever de novo depois de
 * cancelar, mas nunca duas vezes ao mesmo tempo. `active` é 1 em
 * pendente/confirmada e NULL em cancelada — e em BLOQUEADA (`blocked_by`
 * preenchido: o antispam, ou "marcar como spam" no painel). Índice único
 * aceita quantos NULL quiser no MySQL e no SQLite, então as canceladas
 * antigas e o spam guardado não colidem com nada — nem com a inscrição de
 * verdade da mesma pessoa, nem uns com os outros (spam sem e-mail grava
 * `identity_key` vazia). Mesmo truque do `step_token`.
 *
 * ─── Por que sem chave estrangeira ──────────────────────────────────────
 *
 * Os formulários vivem no `site.json`, não numa tabela, então `form_id` não
 * tem para onde apontar (como `form_settings` e `form_submissions`).
 *
 * `registration_settings` guarda a OPERAÇÃO de um formulário de inscrição
 * (vagas, abertura, encerramento, pausa), uma linha por `form_id`, e é a
 * linha travada na transação do envio.
 *
 * `CREATE TABLE IF NOT EXISTS` mantém a migration idempotente, como as
 * vizinhas.
 */
return function (Database $db): void {
    $db->query("
        CREATE TABLE IF NOT EXISTS registrations (
            id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            form_id              VARCHAR(191) NOT NULL,
            blocked_by           VARCHAR(20)  NULL,
            data                 JSON         NOT NULL,
            email                VARCHAR(255) NOT NULL,
            identity_key         VARCHAR(255) NOT NULL,
            member_id            INT UNSIGNED NULL,
            status               VARCHAR(20)  NOT NULL,
            active               TINYINT      NULL,
            seats                SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            token_hash           CHAR(64)     NOT NULL,
            locale               VARCHAR(20)  NULL,
            hold_until           DATETIME     NULL,
            confirmed_at         DATETIME     NULL,
            cancelled_at         DATETIME     NULL,
            cancelled_by         VARCHAR(10)  NULL,
            person_email_at      DATETIME     NULL,
            person_email_status  VARCHAR(20)  NULL,
            person_email_error   TEXT         NULL,
            email_status         VARCHAR(20)  NULL,
            email_error          TEXT         NULL,
            sent_to              TEXT         NULL,
            ip                   VARCHAR(64)  NULL,
            user_agent           VARCHAR(500) NULL,
            referer              VARCHAR(500) NULL,
            params               JSON         NULL,
            created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_registration_identity (form_id, identity_key, active),
            UNIQUE KEY uniq_registration_token (token_hash),
            KEY idx_registration_status (form_id, status),
            KEY idx_registration_created (form_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->query("
        CREATE TABLE IF NOT EXISTS registration_settings (
            form_id     VARCHAR(191) NOT NULL PRIMARY KEY,
            capacity    INT UNSIGNED NULL,
            opens_at    DATETIME     NULL,
            closes_at   DATETIME     NULL,
            closed      TINYINT      NOT NULL DEFAULT 0,
            updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
