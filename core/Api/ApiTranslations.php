<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\ActiveTranslation;
use Velk\App;
use Velk\FieldRenderer;
use Velk\Models\Item;
use Velk\Models\Language;
use Velk\Models\Page;
use Velk\Models\Term;
use Velk\Services\Translations;

/**
 * O `translations` do JSON da API, convertido nas atualizações por idioma
 * que os serviços recebem (`title_translations`, `slug_translations`,
 * `fields_translations` e `active_translations`).
 *
 * Diferente do painel, que manda a aba inteira, a API mescla campo a campo: só
 * o idioma presente é tocado e, dentro dele, só o que veio. Uma IA que traduz
 * um campo por vez não apaga os outros.
 *
 * Um idioma novo nasce ativo; `active: false` guarda um rascunho. O que se
 * exige é o que o painel exige: numa tradução que passa a ativa, o título e
 * todos os obrigatórios; numa que já estava, só o que veio; numa inativa, nada.
 */
final class ApiTranslations
{
    /**
     * As traduções gravadas de um registro, no formato que updates() e o
     * Presenter recebem.
     *
     * @return array{title: array<string,string>, slug: array<string,string>, fields: array<string,mixed>, active: array<string,bool>}
     */
    public static function stored(Item|Term|Page|null $row): array
    {
        return [
            'title' => ($row instanceof Term ? $row->nameTranslations : $row?->titleTranslations) ?? [],
            'slug' => $row?->slugTranslations ?? [],
            'fields' => $row?->fieldsTranslations ?? [],
            'active' => $row?->activeTranslations ?? [],
        ];
    }

    /**
     * @param mixed                             $incoming o `translations` do JSON
     * @param array<string,array<string,mixed>> $stored   o que está gravado: ver stored()
     * @param array<int,mixed>                  $defs     todos os campos do registro
     * @param array<string,mixed>               $default  os valores do idioma padrão
     * @param ?string                           $titleKey `title`, `name` nos termos, null nas opções (sem título nem slug)
     * @return array{title: array<string,?string>, slug: array<string,?string>, fields: array<string,?array>, active: array<string,bool>, errors: array<string,string>, warnings: list<array<string,mixed>>}
     */
    public static function updates(mixed $incoming, array $stored, array $defs, array $default, ?string $titleKey = 'title'): array
    {
        $out = ['title' => [], 'slug' => [], 'fields' => [], 'active' => [], 'errors' => [], 'warnings' => []];

        if (!ApiFieldInput::isObject($incoming)) {
            $out['errors']['translations'] = __raw('api.field.not_object');
            return $out;
        }
        if ($incoming === []) {
            return $out;
        }
        if (!App::instance()->config->isI18nEnabled()) {
            $out['errors']['translations'] = __raw('api.translations.disabled');
            return $out;
        }

        $stored += ['title' => [], 'slug' => [], 'fields' => [], 'active' => []];
        $languages = self::languages();
        foreach ($incoming as $code => $entry) {
            $code = (string) $code;
            $path = "translations.{$code}";
            if (!isset($languages[$code])) {
                $out['errors'][$path] = __raw('api.translations.unknown_language');
            } elseif ($entry === null) {
                $out['title'][$code] = $out['slug'][$code] = $out['fields'][$code] = null;
            } elseif (!ApiFieldInput::isObject($entry)) {
                $out['errors'][$path] = __raw('api.field.not_object');
            } elseif ($entry !== []) {
                self::language($out, $code, $entry, $stored, $defs, $default, $titleKey);
            }
        }
        return $out;
    }

    /**
     * As atualizações de um idioma, acrescentadas a `$out`.
     *
     * @param array<string,mixed>               $out    o resultado de updates()
     * @param array<string,mixed>               $entry
     * @param array<string,array<string,mixed>> $stored
     */
    private static function language(array &$out, string $code, array $entry, array $stored, array $defs, array $default, ?string $titleKey): void
    {
        $path = "translations.{$code}";
        $texts = $titleKey === null ? [] : [$titleKey => 'title', 'slug' => 'slug'];
        foreach (array_keys(array_diff_key($entry, $texts, ['active' => 1, 'fields' => 1])) as $key) {
            $out['errors']["{$path}.{$key}"] = __raw('api.field.unknown');
        }

        $maps = [$stored['title'], $stored['slug'], $stored['fields']];
        $was = ActiveTranslation::isActive($stored['active'], $code, ...$maps);
        $isNew = !isset($stored['active'][$code]) && !$was;
        $active = $isNew || $was;
        if (array_key_exists('active', $entry)) {
            if (is_bool($entry['active'])) {
                $active = $out['active'][$code] = $entry['active'];
            } else {
                $out['errors']["{$path}.active"] = __raw('api.field.not_boolean');
                $active = false; // o resto é checado sem cobrar nada
            }
        }

        foreach ($texts as $key => $map) {
            if (!array_key_exists($key, $entry)) {
                continue;
            }
            if ($entry[$key] !== null && !is_string($entry[$key])) {
                $out['errors']["{$path}.{$key}"] = __raw('validation.not_text');
            } elseif ((string) $entry[$key] !== (string) ($stored[$map][$code] ?? '')) {
                $out[$map][$code] = $entry[$key];
            }
        }
        if ($titleKey !== null && $active && (!$was || array_key_exists($code, $out['title']))
            && trim((string) ($out['title'][$code] ?? $stored['title'][$code] ?? '')) === '') {
            $out['errors'] += ["{$path}.{$titleKey}" => Translations::titleRequired($titleKey, $code)];
        }

        if (array_key_exists('fields', $entry) || ($active && !$was)) {
            $pack = (array) ($stored['fields'][$code] ?? []);
            $result = self::fields(array_key_exists('fields', $entry) ? $entry['fields'] : [], $pack, $defs, $default, "{$path}.fields", $active, $active && !$was);
            $out['errors'] += $result['errors'];
            array_push($out['warnings'], ...$result['warnings']);
            $out['fields'][$code] = $result['fields'];
        }
    }

    /**
     * Os idiomas que a API aceita em `translations`: os ativos que não são o
     * padrão (código => true). Vazio com i18n desligado.
     *
     * @return array<string,true>
     */
    public static function languages(): array
    {
        $config = App::instance()->config;
        $languages = [];
        if (!$config->isI18nEnabled()) {
            return $languages;
        }
        $default = $config->defaultLanguage();
        foreach (Language::all(onlyEnabled: true) as $language) {
            if ($language->code !== $default) {
                $languages[$language->code] = true;
            }
        }
        return $languages;
    }

    /**
     * Os campos de um idioma: o que veio sobre o pacote gravado dele. O pacote
     * só guarda o que já tinha ou o que veio: um boolean ausente não pode
     * virar uma resposta que ninguém deu.
     *
     * @param array<string,mixed> $pack
     * @param bool                $required   cobra os obrigatórios que vieram
     * @param bool                $activating cobra todos, com o que já está no pacote
     * @return array{fields: ?array<string,mixed>, errors: array<string,string>, warnings: list<array<string,mixed>>}
     */
    private static function fields(mixed $incoming, array $pack, array $defs, array $default, string $path, bool $required, bool $activating): array
    {
        $common = array_flip(FieldRenderer::commonFields($defs));
        $defs = FieldRenderer::translatable($defs);
        $errors = [];
        if (ApiFieldInput::isObject($incoming)) {
            foreach (array_keys(array_intersect_key($incoming, $common)) as $name) {
                $errors["{$path}.{$name}"] = __raw('api.translations.common_field');
            }
            $incoming = array_diff_key($incoming, $common);
            if ($activating) {
                // Uma lista é checada inteira, então a que está guardada passa
                // pela checagem como se viesse: os obrigatórios das linhas.
                $lists = array_filter(ApiFieldInput::leaves($defs), static fn(array $field): bool => in_array($field['type'] ?? '', ['repeater', 'flexible'], true));
                $incoming += array_intersect_key($pack, $lists);
                $pack = array_diff_key($pack, $lists);
            }
        }

        $result = ApiFieldInput::normalize($defs, $incoming, $pack, $activating, $path, $required, array_intersect_key($default, $common));
        $fields = array_intersect_key(FieldRenderer::collectTranslation($defs, $result['values']), $pack + (array) $incoming);
        return [
            'fields' => $fields === [] ? null : $fields,
            'errors' => $errors + $result['errors'],
            'warnings' => $result['warnings'],
        ];
    }
}
