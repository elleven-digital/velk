<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\ActiveTranslation;
use Velk\Models\Item;
use Velk\Models\Language;
use Velk\Models\Page;
use Velk\Models\Term;

/**
 * A regra única de gravar traduções (item, termo, página e opções; painel e
 * API). O título, o slug, os campos e a marcação de tradução ativa de um
 * idioma andam juntos: ver ActiveTranslation para o que o site faz com eles.
 */
final class Translations
{
    /**
     * As colunas de tradução a gravar num item, termo ou página, ou [] se
     * `$data` não toca em nenhuma. Cada chave de `$data` é um mapa de
     * atualizações por idioma, e só os idiomas presentes mudam:
     * - `{título}_translations` e `slug_translations`: texto; '' e null removem;
     * - `fields_translations`: os campos daquele idioma, inteiros; null remove;
     * - `active_translations`: true ou false.
     *
     * Uma tradução ativa tem título: cobrado quando ela passa a ativa ou
     * quando o título vem na gravação. Uma que já estava sem ele no banco (um
     * script a gravou) não trava a edição do resto.
     *
     * @param Item|Term|Page|null $row null ao criar
     * @param string $titleKey `title` ou `name`
     * @return array<string, array<string, mixed>>
     * @throws ValidationException com as chaves `{coluna}.{idioma}`
     */
    public static function apply(?object $row, array $data, string $titleKey): array
    {
        $title = "{$titleKey}_translations";
        $current = $updates = [];
        foreach ([$title => "{$titleKey}Translations", 'slug_translations' => 'slugTranslations', 'fields_translations' => 'fieldsTranslations', 'active_translations' => 'activeTranslations'] as $column => $property) {
            $current[$column] = $row?->{$property} ?? [];
            $updates[$column] = (array) ($data[$column] ?? []);
        }
        if (array_filter($updates) === []) {
            return [];
        }

        $updates['slug_translations'] = array_map(
            static fn(?string $slug): ?string => $slug === null ? null : _velk_slug($slug),
            TextRules::translations('slug_translations', $updates['slug_translations'])
        );
        $updates[$title] = TextRules::translations($title, $updates[$title]);
        foreach ([$title, 'slug_translations'] as $column) {
            $updates[$column] = array_map(static fn(?string $text): ?string => $text === '' ? null : $text, $updates[$column]);
        }

        $maps = self::merged($current, $updates);
        $errors = [];
        foreach ($maps['active_translations'] as $language => $active) {
            $flags = $current['active_translations'];
            $wasActive = ActiveTranslation::isActive($flags, $language, ...array_values(array_diff_key($current, ['active_translations' => 1])));
            if ($active && ($maps[$title][$language] ?? '') === '' && (!$wasActive || array_key_exists($language, $updates[$title]))) {
                $errors["{$title}.{$language}"] = self::titleRequired($titleKey, (string) $language);
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $maps;
    }

    /** O erro de uma tradução que ficaria ativa sem título, ou sem nome. Quem o mostra escapa. */
    public static function titleRequired(string $titleKey, string $language): string
    {
        $lang = ['lang' => Language::find($language)?->label ?? $language];
        return $titleKey === 'name'
            ? __raw('translation.error_name_required', $lang)
            : __raw('translation.error_title_required', $lang);
    }

    /**
     * As atualizações por idioma sobre os mapas atuais: valor grava, null
     * remove. Um idioma que fica sem nada guardado sai de todos os mapas, a
     * não ser que esta gravação o ative; um que fica leva a marcação escrita.
     *
     * @param array<string, array<string, mixed>> $current coluna => mapa por idioma, com `active_translations`
     * @param array<string, array<string, mixed>> $updates coluna => atualizações por idioma
     * @return array<string, array<string, mixed>> as mesmas colunas de `$current`
     */
    public static function merged(array $current, array $updates): array
    {
        foreach ($current as $column => $map) {
            $current[$column] = array_filter(
                array_replace($map, $updates[$column] ?? []),
                static fn(mixed $value): bool => $value !== null
            );
        }
        foreach (array_keys(array_replace([], ...array_values($updates))) as $language) {
            $content = array_values(array_diff_key($current, ['active_translations' => 1]));
            if (ActiveTranslation::isActive([], $language, ...$content) || ($updates['active_translations'][$language] ?? false)) {
                $current['active_translations'][$language] = (bool) ($current['active_translations'][$language] ?? true);
                continue;
            }
            foreach ($current as $column => $map) {
                unset($current[$column][$language]);
            }
        }
        return $current;
    }
}
