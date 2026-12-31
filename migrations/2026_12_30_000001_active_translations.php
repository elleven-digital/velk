<?php

declare(strict_types=1);

use Velk\App;
use Velk\Database;
use Velk\FieldRenderer;
use Velk\Richtext;

/**
 * Tradução ativa por idioma (Velk\ActiveTranslation): a coluna
 * `active_translations` e a conversão do que já estava traduzido.
 *
 * Até a v3.11.0 um campo em branco numa tradução mostrava o do idioma padrão;
 * agora fica vazio. Para nenhuma página mudar na atualização, cada tradução
 * que já existe vira ativa e recebe, nos campos em branco, o que a página
 * mostrava: o valor do idioma padrão.
 *
 * Fica inativa a que só tem respostas de checkbox ou dropdown. O painel as
 * gravava sozinho, ao salvar o registro no idioma padrão com a aba em branco:
 * ninguém traduziu nada ali, e ativar congelaria uma cópia do conteúdo.
 *
 * Uma linha por vez, e só as que ainda não têm a marcação: se for
 * interrompida, a próxima execução continua de onde parou.
 */
return function (Database $db): void {
    $config = App::instance()->config;
    $map = static fn(mixed $json): array => (array) (json_decode((string) $json, true) ?? []);
    $json = static fn(array $map): ?string => $map === [] ? null : json_encode($map, JSON_UNESCAPED_UNICODE);

    // Em branco pela regra que valia até a v3.11.0.
    $written = static fn(mixed $value): bool => $value !== null && $value !== '' && !Richtext::isEmptyDocument($value);

    // tabela => [chave primária, coluna do título, coluna dos campos, de quem são os campos]
    $tables = [
        'items'    => ['id', 'title', 'fields', static fn(array $row): array => ['item', $row['type'], $row['template']]],
        'terms'    => ['id', 'name', 'fields', static fn(array $row): array => ['term', $row['taxonomy'], $row['template']]],
        'pages'    => ['id', 'title', 'fields', static fn(array $row): array => ['page', $row['page_key'], $row['template']]],
        'settings' => ['setting_key', null, 'value', static fn(array $row): array => ['option', preg_replace('/^options\./', '', $row['setting_key']), null]],
    ];

    foreach ($tables as $table => [$key, $title, $fields, $owner]) {
        $exists = (int) $db->fetchColumn(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = '{$table}' AND column_name = 'active_translations'"
        ) > 0;
        if (!$exists) {
            $db->query("ALTER TABLE {$table} ADD COLUMN active_translations JSON NULL");
        }

        $translated = ["{$fields}_translations", ...($title === null ? [] : ["{$title}_translations", 'slug_translations'])];
        $keys = array_column($db->fetchAll(
            "SELECT {$key} FROM {$table} WHERE active_translations IS NULL AND (" . implode(' IS NOT NULL OR ', $translated) . ' IS NOT NULL)'
        ), $key);

        foreach ($keys as $id) {
            $row = $db->fetch("SELECT * FROM {$table} WHERE {$key} = ?", [$id]);
            $default = $map($row[$fields]);
            $packs = $map($row["{$fields}_translations"]);
            $titles = $map($title === null ? null : $row["{$title}_translations"]);
            $slugs = $map($title === null ? null : $row['slug_translations']);
            $defs = array_map(
                static fn(array $field): string => (string) ($field['type'] ?? 'text'),
                FieldRenderer::leafFields($config->recordFields(...$owner($row)))
            );
            $common = array_flip($config->commonFields(...$owner($row)));

            $active = [];
            foreach (array_keys($packs + $titles + $slugs) as $language) {
                $named = ($titles[$language] ?? '') !== '' || ($slugs[$language] ?? '') !== '';
                $pack = (array) ($packs[$language] ?? []);
                if (!$named && $pack === []) {
                    continue;
                }
                $pack = array_filter($pack, $written);
                $text = array_filter($pack, static fn(mixed $value, string $name): bool => isset($defs[$name])
                    ? !in_array($defs[$name], ['boolean', 'select'], true)
                    : !is_bool($value), ARRAY_FILTER_USE_BOTH);
                $active[$language] = $named || $text !== [];
                if (!$active[$language]) {
                    continue;
                }
                $packs[$language] = $pack + array_diff_key($default, $common);
                if ($title !== null && ($titles[$language] ?? '') === '') {
                    $titles[$language] = $row[$title];
                }
            }
            if ($active === []) {
                continue;
            }

            $columns = ["{$fields}_translations" => $json($packs), 'active_translations' => $json($active)]
                + ($title === null ? [] : ["{$title}_translations" => $json($titles)]);
            // `updated_at` fica como está: o conteúdo não mudou, e a data vai
            // para o sitemap.
            $db->query(
                "UPDATE {$table} SET " . implode(' = ?, ', array_keys($columns)) . " = ?, updated_at = updated_at WHERE {$key} = ?",
                [...array_values($columns), $id]
            );
        }
    }
};
