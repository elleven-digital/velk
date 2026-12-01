<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\App;
use Velk\FieldRenderer;
use Velk\Models\Language;

/**
 * O `translations` do JSON da API, convertido nas atualizações por idioma
 * que os serviços recebem (`title_translations`, `slug_translations`,
 * `fields_translations`): valor grava o idioma, null remove.
 *
 * Diferente do painel, que recalcula o pacote do idioma inteiro, a API mescla
 * campo a campo: só o idioma presente é tocado e, dentro dele, só o título,
 * o slug e os campos que vieram. Uma IA que traduz um campo por vez não apaga
 * os outros.
 */
final class ApiTranslations
{
    /**
     * Título e slug saem só como atualizações (os serviços os mesclam com o
     * gravado); os campos precisam do pacote gravado para a mescla campo a
     * campo.
     *
     * @param mixed                $incoming       o `translations` do JSON
     * @param array<string,mixed>  $existingFields idioma => pacote de campos gravado
     * @param array<int,mixed>     $defs           as mesmas defs do `fields`
     * @param array<string,mixed>  $defaultValues  os valores do idioma padrão (para o boolean)
     * @param string               $titleKey       `title`, ou `name` nos termos
     * @return array{title: array<string,?string>, slug: array<string,?string>, fields: array<string,?array>, errors: array<string,string>, warnings: list<array<string,mixed>>}
     */
    public static function updates(
        mixed $incoming,
        array $existingFields,
        array $defs,
        array $defaultValues,
        string $titleKey = 'title'
    ): array {
        $out = ['title' => [], 'slug' => [], 'fields' => [], 'errors' => [], 'warnings' => []];

        if (!ApiFieldInput::isObject($incoming)) {
            $out['errors']['translations'] = __raw('api.field.not_object');
            return $out;
        }
        if ($incoming === []) {
            return $out;
        }
        $config = App::instance()->config;
        if (!$config->isI18nEnabled()) {
            $out['errors']['translations'] = __raw('api.translations.disabled');
            return $out;
        }

        $languages = self::languages();

        foreach ($incoming as $code => $entry) {
            $code = (string) $code;
            $path = "translations.{$code}";
            if (!isset($languages[$code])) {
                $out['errors'][$path] = __raw('api.translations.unknown_language');
                continue;
            }
            if ($entry === null) {
                $out['title'][$code] = null;
                $out['slug'][$code] = null;
                $out['fields'][$code] = null;
                continue;
            }
            if (!ApiFieldInput::isObject($entry)) {
                $out['errors'][$path] = __raw('api.field.not_object');
                continue;
            }

            foreach ($entry as $key => $value) {
                $key = (string) $key;
                if ($key === $titleKey || $key === 'slug') {
                    if ($value !== null && !is_string($value)) {
                        $out['errors']["{$path}.{$key}"] = __raw('validation.not_text');
                        continue;
                    }
                    // Vazio volta ao idioma padrão, como no painel.
                    $text = $value === null ? '' : trim($value);
                    if ($key === 'slug' && $text !== '') {
                        $text = slugify($text);
                    }
                    $out[$key === 'slug' ? 'slug' : 'title'][$code] = $text !== '' ? $text : null;
                } elseif ($key === 'fields') {
                    $pack = is_array($existingFields[$code] ?? null) ? $existingFields[$code] : [];
                    $result = self::fields($value, $pack, $defs, $defaultValues, "{$path}.fields");
                    $out['errors'] += $result['errors'];
                    array_push($out['warnings'], ...$result['warnings']);
                    $out['fields'][$code] = $result['fields'];
                } else {
                    $out['errors']["{$path}.{$key}"] = __raw('api.field.unknown');
                }
            }
        }

        return $out;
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
     * Os campos de um idioma mesclados no pacote gravado dele: o que veio
     * substitui, `null` remove, o resto fica. O pacote é reduzido às
     * traduções de fato (FieldRenderer::translationOverrides); vazio vira null.
     *
     * @param array<string,mixed> $pack
     * @return array{fields: ?array<string,mixed>, errors: array<string,string>, warnings: list<array<string,mixed>>}
     */
    private static function fields(mixed $incoming, array $pack, array $defs, array $defaultValues, string $path): array
    {
        if (!ApiFieldInput::isObject($incoming)) {
            return ['fields' => null, 'errors' => [$path => __raw('api.field.not_object')], 'warnings' => []];
        }
        $leaves = ApiFieldInput::leaves($defs);
        $errors = [];
        $updates = [];
        foreach ($incoming as $name => $value) {
            $name = (string) $name;
            if ($value !== null) {
                $updates[$name] = $value;
            } elseif (!isset($leaves[$name])) {
                $errors["{$path}.{$name}"] = __raw('api.field.unknown');
            } else {
                unset($pack[$name]);
            }
        }

        // O painel não exige campo traduzido: vazio volta ao idioma padrão e
        // sai no translationOverrides().
        $result = ApiFieldInput::normalize($defs, $updates, $pack, false, $path, required: false);
        // collect() devolve todos os campos; o pacote só guarda os que já
        // estavam nele ou vieram agora — um boolean ausente não pode virar
        // `false` traduzido.
        $kept = array_intersect_key($result['values'], $pack + $updates);
        $reduced = FieldRenderer::translationOverrides($defs, $kept, $defaultValues);

        return [
            'fields' => $reduced === [] ? null : $reduced,
            'errors' => $errors + $result['errors'],
            'warnings' => $result['warnings'],
        ];
    }
}
