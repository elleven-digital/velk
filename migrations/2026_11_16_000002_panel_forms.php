<?php

declare(strict_types=1);

use Velk\Database;

/**
 * Formulários criados no painel a partir de `form_templates` do site.json.
 *
 * A linha é mínima: id, template e nome. Campos, mensagens e inscrição vêm
 * do template; o `Config::mergePanelForms()` junta tudo no boot, e o resto do
 * sistema enxerga o formulário como se fosse do site.json.
 *
 * `id` é `VARCHAR(100)`, o mesmo tamanho de `form_submissions.form_id` e
 * `form_recipients.form_id`: um id maior não caberia nos envios. Ele nasce
 * do nome e nunca muda (`PanelForm::generateId()`).
 *
 * Puramente aditiva; `CREATE TABLE IF NOT EXISTS` a mantém idempotente.
 */
return function (Database $db): void {
    $db->query("
        CREATE TABLE IF NOT EXISTS forms (
            id          VARCHAR(100) NOT NULL PRIMARY KEY,
            template    VARCHAR(191) NOT NULL,
            label       VARCHAR(255) NOT NULL,
            created_at  DATETIME     NOT NULL,
            updated_at  DATETIME     NOT NULL,
            KEY idx_forms_template (template)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
