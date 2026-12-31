<?php

declare(strict_types=1);

namespace Velk;

/**
 * Tradução ativa: em cada item, termo, página ou grupo de opções, cada idioma
 * que não é o padrão tem um interruptor (coluna `active_translations`,
 * `{"en": true, "es": false}`).
 *
 * Ativa, o site naquele idioma usa a tradução inteira: um campo vazio fica
 * vazio. Inativa, usa tudo do idioma padrão, endereço incluído, e o que estava
 * traduzido fica guardado.
 *
 * Só três coisas de uma tradução ativa ainda vêm do idioma padrão: o slug e o
 * título em branco (uma página sempre tem os dois) e os campos comuns, que o
 * tema declara iguais em todos os idiomas (`"translatable": false`).
 */
final class ActiveTranslation
{
    /**
     * A tradução de `$language` está ativa? A marcação manda. Sem marcação,
     * vale ativa a que tem algo guardado: é o caso de um script ou SQL que
     * grava a tradução sem conhecer a coluna.
     *
     * @param array<string, bool>  $flags   `active_translations` do registro
     * @param array<string, mixed> ...$maps o que está traduzido, por idioma (título, slug, campos)
     */
    public static function isActive(array $flags, string $language, array ...$maps): bool
    {
        if (isset($flags[$language])) {
            return $flags[$language] === true;
        }
        foreach ($maps as $map) {
            if (!in_array($map[$language] ?? null, [null, '', []], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Os campos de uma tradução ativa: os dela, com os comuns do idioma padrão.
     *
     * @param array<string, mixed> $default
     * @param array<string, mixed> $own
     * @param list<string>         $common nomes dos campos iguais em todos os idiomas
     * @return array<string, mixed>
     */
    public static function fields(array $default, array $own, array $common): array
    {
        foreach ($common as $name) {
            unset($own[$name]);
            if (array_key_exists($name, $default)) {
                $own[$name] = $default[$name];
            }
        }
        return $own;
    }

    /**
     * Os slugs traduzidos em uso: sem os das traduções inativas. O mesmo que
     * TranslatedSlug::UNTRANSLATED diz em SQL.
     *
     * @param array<string, bool>   $flags
     * @param array<string, string> $slugs
     * @return array<string, string>
     */
    public static function slugs(array $flags, array $slugs): array
    {
        return array_filter(
            $slugs,
            static fn(string $language): bool => ($flags[$language] ?? true) === true,
            ARRAY_FILTER_USE_KEY
        );
    }
}
