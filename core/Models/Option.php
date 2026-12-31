<?php

declare(strict_types=1);

namespace Velk\Models;

use Velk\ActiveTranslation;
use Velk\App;

/**
 * Wraps the `settings` table for site-wide "options pages" — admin forms
 * that hold global custom fields (contact info, footer texts, etc.) defined
 * by the theme in `site.json → options`.
 *
 * Storage layout: one row per options page, with key `options.{pageKey}`
 * and a JSON blob of all field values.
 */
final class Option
{
    private const PREFIX = 'options.';

    /** Cached JSON values per group key. */
    private static array $cache = [];

    public static function getGroup(string $key): array
    {
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        $row = App::instance()->db->fetch(
            'SELECT value FROM settings WHERE setting_key = ? LIMIT 1',
            [self::PREFIX . $key]
        );
        $values = [];
        if ($row !== null && is_string($row['value'])) {
            $decoded = json_decode($row['value'], true);
            if (is_array($decoded)) {
                $values = $decoded;
            }
        }
        return self::$cache[$key] = $values;
    }

    public static function setGroup(string $key, array $values): void
    {
        $db = App::instance()->db;
        $existing = $db->fetch('SELECT setting_key FROM settings WHERE setting_key = ? LIMIT 1', [self::PREFIX . $key]);
        $json = json_encode($values, JSON_UNESCAPED_UNICODE);
        if ($existing === null) {
            $db->insert('settings', ['setting_key' => self::PREFIX . $key, 'value' => $json]);
        } else {
            $db->update('settings', ['value' => $json], ['setting_key' => self::PREFIX . $key]);
        }
        self::$cache[$key] = $values;
    }

    /**
     * Read the full translations map for an option group. Shape:
     * `{"en": {...fields...}, "es": {...fields...}}`.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getTranslations(string $key): array
    {
        return self::translationMaps($key)['value_translations'];
    }

    /** @return array<string, bool> idioma => tradução ativa? (ActiveTranslation) */
    public static function getActiveTranslations(string $key): array
    {
        return self::translationMaps($key)['active_translations'];
    }

    /** @return array{value_translations: array<string, array<string, mixed>>, active_translations: array<string, bool>} */
    private static function translationMaps(string $key): array
    {
        $db = App::instance()->db;
        return $db->remember("option_translations:{$key}", static function () use ($db, $key): array {
            $row = $db->fetch(
                'SELECT value_translations, active_translations FROM settings WHERE setting_key = ? LIMIT 1',
                [self::PREFIX . $key]
            );
            $map = static fn(string $column): array => (array) (json_decode((string) ($row[$column] ?? ''), true) ?? []);
            return ['value_translations' => $map('value_translations'), 'active_translations' => $map('active_translations')];
        });
    }

    /** `$active` null mantém a marcação de cada idioma; [] a apaga. */
    public static function setTranslations(string $key, array $translations, ?array $active = null): void
    {
        $db = App::instance()->db;
        $existing = $db->fetch('SELECT setting_key FROM settings WHERE setting_key = ? LIMIT 1', [self::PREFIX . $key]);
        $json = static fn(array $map): ?string => $map === [] ? null : json_encode($map, JSON_UNESCAPED_UNICODE);
        $columns = ['value_translations' => $json($translations)]
            + ($active === null ? [] : ['active_translations' => $json($active)]);
        if ($existing === null) {
            $db->insert('settings', ['setting_key' => self::PREFIX . $key, 'value' => '{}'] + $columns);
        } else {
            $db->update('settings', $columns, ['setting_key' => self::PREFIX . $key]);
        }
    }

    /** O grupo está traduzido em $language: a tradução está ativa ou é o idioma padrão. Ver Item::hasTranslationIn. */
    public static function hasTranslationIn(string $key, string $language): bool
    {
        return $language === App::instance()->config->defaultLanguage() || self::isTranslatedIn($key, $language);
    }

    private static function isTranslatedIn(string $key, string $language): bool
    {
        return ActiveTranslation::isActive(self::getActiveTranslations($key), $language, self::getTranslations($key));
    }

    /**
     * O grupo inteiro em $language, a mesma regra de Item::fieldsIn: com a
     * tradução ativa, os campos dela — vazios incluídos — e os comuns a todos
     * os idiomas; senão, os do padrão. É o que `options()` e `option()` leem.
     */
    public static function getGroupIn(string $key, string $language): array
    {
        $values = self::getGroup($key);
        if (!self::isTranslatedIn($key, $language)) {
            return $values;
        }
        $common = App::instance()->config->commonFields('option', $key);
        return ActiveTranslation::fields($values, self::getTranslations($key)[$language] ?? [], $common);
    }

    /** getPath() no grupo em $language. */
    public static function getPathIn(string $path, string $language, mixed $default = null): mixed
    {
        return self::walk($path, static fn(string $key): array => self::getGroupIn($key, $language), $default);
    }

    /**
     * Read a value by dot path: `option('contact.email')` returns
     * `getGroup('contact')['email']`. Supports nested paths into repeaters
     * and groups: `option('contact.social.0.url')`.
     */
    public static function getPath(string $path, mixed $default = null): mixed
    {
        return self::walk($path, self::getGroup(...), $default);
    }

    /** @param \Closure(string): array $group lê o grupo pela chave */
    private static function walk(string $path, \Closure $group, mixed $default): mixed
    {
        $segments = explode('.', $path);
        $groupKey = array_shift($segments);
        if ($groupKey === '') return $default;

        $value = $group($groupKey);
        foreach ($segments as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];
            } else {
                return $default;
            }
        }
        return $value;
    }

    /** Reset the in-process cache (useful between tests). */
    public static function flushCache(): void
    {
        self::$cache = [];
    }
}
