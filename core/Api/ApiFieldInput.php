<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\App;
use Velk\FieldRenderer;
use Velk\Models\Item;
use Velk\Models\Media;
use Velk\RichtextBlocks;
use Velk\RichtextSanitizer;

/**
 * Os `fields` que chegam no JSON da API, validados por tipo de campo e
 * mesclados sobre os valores gravados.
 *
 * O resultado é o array que o FieldRenderer::collect() entrega ao painel, com
 * todos os campos: o serviço grava igual, venha do painel ou da API.
 *
 * A estrutura e o tipo de cada valor são checados aqui, e o erro sai no
 * caminho do campo (`fields.itens.1.titulo`). Nada de JSON torto pode chegar
 * ao collect() e virar aviso do PHP, "Array" ou TypeError.
 */
final class ApiFieldInput
{
    /**
     * @param array<int,mixed>    $defs     as definições resolvidas (group e tabs são transparentes)
     * @param mixed               $incoming o objeto `fields` do JSON
     * @param array<string,mixed> $existing os valores gravados ([] ao criar)
     * @param bool                $creating todo `required` visível tem de vir, ou já estar em
     *                                      `$existing` (o rascunho de uma tradução que fica ativa)
     * @param bool                $required false numa tradução inativa: nada é exigido
     * @param array<string,mixed> $common   numa tradução, os valores dos campos iguais em todos
     *                                      os idiomas: um `show_if` pode depender de um deles
     * @return array{values: array<string,mixed>, errors: array<string,string>, warnings: list<array<string,mixed>>}
     */
    public static function normalize(array $defs, mixed $incoming, array $existing, bool $creating, string $path = 'fields', bool $required = true, array $common = []): array
    {
        if (!self::isObject($incoming)) {
            return [
                'values' => FieldRenderer::collect($defs, $existing),
                'errors' => [$path => __raw('api.field.not_object')],
                'warnings' => [],
            ];
        }

        $leaves = self::leaves($defs);
        $errors = [];
        $warnings = [];
        $merged = $existing;
        $unchanged = [];

        foreach ($incoming as $name => $value) {
            $name = (string) $name;
            $key = "{$path}.{$name}";
            $field = $leaves[$name] ?? null;
            if ($field === null) {
                $errors[$key] = __raw('api.field.unknown');
                continue;
            }
            // O que já está gravado volta sem checagem: o GET devolve o valor
            // como o painel o gravou (a imagem como texto, uma referência que
            // ficou órfã), e mandar o item de volta não pode dar 422.
            if (array_key_exists($name, $existing) && $value === $existing[$name]) {
                $unchanged[$name] = true;
                continue;
            }
            $before = count($errors);
            $normalized = self::value($field, $value, $key, $errors, $warnings, $required);
            // Com erro, o valor torto não chega ao collect().
            if (count($errors) === $before) {
                $merged[$name] = $normalized;
            }
        }

        $values = FieldRenderer::collect($defs, $merged);

        foreach ($required ? $leaves : [] as $name => $field) {
            $key = "{$path}.{$name}";
            if (empty($field['required']) || isset($errors[$key]) || !FieldRenderer::matchesShowIf($field, $common + $values)) {
                continue;
            }
            // Ao editar, só o que veio e mudou é checado.
            if (!$creating && (!array_key_exists($name, $incoming) || isset($unchanged[$name]))) {
                continue;
            }
            $type = (string) ($field['type'] ?? 'text');
            if (!array_key_exists($name, $merged) || FieldRenderer::isEmptyValue($type, $values[$name] ?? null)) {
                $errors[$key] = __raw('api.field.required');
            }
        }

        return ['values' => $values, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Quantos ids uma galeria aceita: o findMany() faz um placeholder por id,
     * e o SQL tem limite de placeholders.
     */
    public const MAX_GALLERY = 500;

    /**
     * Os campos que guardam valor, por nome, com group e tabs achatados como
     * no FieldRenderer::collect().
     *
     * @param array<int,mixed> $defs
     * @return array<string,array<string,mixed>>
     */
    public static function leaves(array $defs): array
    {
        $out = [];
        foreach ($defs as $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = (string) ($field['type'] ?? 'text');
            if ($type === 'group') {
                $out = array_merge($out, self::leaves((array) ($field['fields'] ?? [])));
                continue;
            }
            if ($type === 'tabs') {
                foreach ((array) ($field['tabs'] ?? []) as $tab) {
                    if (is_array($tab)) {
                        $out = array_merge($out, self::leaves((array) ($tab['fields'] ?? [])));
                    }
                }
                continue;
            }
            $name = FieldRenderer::nameOf($field);
            if ($name !== '') {
                $out[$name] = $field;
            }
        }
        return $out;
    }

    /** Um objeto do JSON: array associativo, ou `{}` (que decodifica para []). */
    public static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * O valor de um campo, checado pelo tipo. `null` limpa o campo em todos os
     * tipos. Em erro, anota em `$errors` e o retorno não é usado.
     *
     * @param array<string,string>       $errors
     * @param list<array<string,mixed>>  $warnings
     */
    private static function value(array $field, mixed $value, string $key, array &$errors, array &$warnings, bool $required): mixed
    {
        $type = (string) ($field['type'] ?? 'text');
        $value = self::panelForm($type, $value);
        if ($value === null) {
            return null;
        }

        switch ($type) {
            case 'boolean':
                if (!is_bool($value)) {
                    $errors[$key] = __raw('api.field.not_boolean');
                }
                return $value;

            case 'number':
                // 1e400 decodifica para INF, que o json_encode() não grava.
                if (!is_int($value) && !(is_float($value) && is_finite($value))) {
                    $errors[$key] = __raw('api.field.not_number');
                }
                return $value;

            case 'select':
                $options = is_array($field['options'] ?? null) ? array_map('strval', array_keys($field['options'])) : [];
                if (!is_string($value) || !in_array($value, $options, true)) {
                    $errors[$key] = __raw('api.field.not_option');
                }
                return $value;

            case 'richtext':
                return self::richtext($value, $key, $errors, $warnings);

            // date, email e url: só o que o input do painel consegue mostrar
            // e gravar. Uma data fora de AAAA-MM-DD apareceria vazia lá e
            // sumiria no próximo salvar; um e-mail ou uma URL que o navegador
            // recusa travaria o formulário. `''` é o campo vazio, como o
            // painel grava.
            case 'date':
                if ($value !== '' && !ApiInput::isDate($value)) {
                    $errors[$key] = __raw('api.field.not_date');
                }
                return $value;

            case 'email':
            case 'url':
                if (!is_string($value)) {
                    $errors[$key] = __raw('validation.not_text');
                    return $value;
                }
                // O input do painel apara as pontas antes de validar.
                $value = trim($value);
                $valid = $type === 'email' ? ApiInput::isEmail($value) : ApiInput::isAbsoluteUrl($value);
                if ($value !== '' && !$valid) {
                    $errors[$key] = __raw($type === 'email' ? 'api.field.not_email' : 'api.field.not_url');
                }
                return $value;

            case 'image':
            case 'file':
                self::media($value, $type === 'image', $key, $errors);
                return $value;

            case 'gallery':
                if (!is_array($value) || !array_is_list($value)) {
                    $errors[$key] = __raw('api.field.not_list');
                    return $value;
                }
                if (count($value) > self::MAX_GALLERY) {
                    $errors[$key] = __raw('api.field.too_many', ['max' => self::MAX_GALLERY]);
                    return $value;
                }
                $value = array_map(static fn($id): mixed => self::reference($id), $value);
                $found = Media::findMany(array_values(array_filter($value, static fn($id): bool => is_int($id) && $id > 0)));
                foreach ($value as $i => $id) {
                    self::media($id, true, "{$key}.{$i}", $errors, $found);
                }
                return $value;

            case 'item':
                $item = is_int($value) && $value > 0 ? Item::find($value) : null;
                $itemType = $field['item_type'] ?? null;
                if ($item === null || (is_string($itemType) && $itemType !== '' && $item->type !== $itemType)) {
                    $errors[$key] = __raw('api.field.item_not_found');
                }
                return $value;

            case 'form':
                $config = App::instance()->config;
                $template = is_string($value) ? $config->panelFormTemplate($value) : null;
                $wanted = $field['form_template'] ?? null;
                if ($template === null || (is_string($wanted) && $wanted !== '' && $template !== $wanted)) {
                    $errors[$key] = __raw('api.field.form_not_found');
                }
                return $value;

            case 'link':
                return self::link($value, $key, $errors);

            case 'repeater':
                return self::rows($value, $key, $errors, $warnings, $required, static fn(array $row): array => (array) ($field['fields'] ?? []));

            case 'flexible':
                $layouts = is_array($field['layouts'] ?? null) ? $field['layouts'] : [];
                return self::rows($value, $key, $errors, $warnings, $required, static fn(array $row): ?array => (
                    is_string($row['_layout'] ?? null) && is_array($layouts[$row['_layout']] ?? null)
                        ? (array) ($layouts[$row['_layout']]['fields'] ?? [])
                        : null
                ), flexible: true);

            default:
                // text, textarea e tipos sem input próprio (o painel os
                // mostra como texto).
                if (!is_string($value)) {
                    $errors[$key] = __raw('validation.not_text');
                }
                return $value;
        }
    }

    /**
     * As formas que o painel grava, trazidas ao formato da API antes da
     * checagem de tipo. O GET devolve o valor gravado e o cliente o manda de
     * volta: numa linha de repeater que ele não mexeu, ou num campo copiado de
     * outro item, isso não pode virar 422.
     *
     * - image e file: o painel grava o texto do POST (`"17"`), e `""` ou
     *   `"0"` sem mídia;
     * - item: id em texto vira int, `""`/`"0"` vira null;
     * - select: `""` é a opção vazia (o placeholder).
     *
     * `form` não entra: o collect() do painel já grava null no lugar de `""`.
     */
    private static function panelForm(string $type, mixed $value): mixed
    {
        return match ($type) {
            'image', 'file', 'item' => $value === '' || $value === '0' ? null : self::reference($value),
            'select' => $value === '' ? null : $value,
            default => $value,
        };
    }

    /** Id em texto (`"17"`) vira int; o resto passa como veio para a checagem. */
    private static function reference(mixed $value): mixed
    {
        return ApiInput::isId($value) ? (int) $value : $value;
    }

    /**
     * Richtext: marcador de bloco quebrado é erro; o resto passa pela limpeza,
     * com os campos dos blocos do tema para o richtext dentro deles também
     * ser limpo. O que saiu vira o aviso `richtext_cleaned`.
     *
     * @param array<string,string>      $errors
     * @param list<array<string,mixed>> $warnings
     */
    private static function richtext(mixed $value, string $key, array &$errors, array &$warnings): mixed
    {
        if (!is_string($value)) {
            $errors[$key] = __raw('validation.not_text');
            return $value;
        }
        $problems = RichtextBlocks::markerProblems($value);
        if ($problems !== []) {
            $errors[$key] = __raw('api.field.block_marker', ['problem' => $problems[0]]);
            return $value;
        }
        $config = App::instance()->config;
        $clean = RichtextSanitizer::clean($value, fn(string $k): array => $config->richtextBlockFields($k));
        if ($clean['removed'] !== []) {
            $warnings[] = [
                'code' => 'richtext_cleaned',
                'field' => $key,
                'message' => __raw('api.warning.richtext_cleaned'),
                'removed' => $clean['removed'],
            ];
        }
        return $clean['html'];
    }

    /**
     * Id de mídia existente (int maior que 0); `$image` exige uma imagem.
     *
     * @param array<string,string>  $errors
     * @param array<int,Media>|null $found  mídias já buscadas (galeria)
     */
    private static function media(mixed $id, bool $image, string $key, array &$errors, ?array $found = null): void
    {
        $media = null;
        if (is_int($id) && $id > 0) {
            $media = $found !== null ? ($found[$id] ?? null) : Media::find($id);
        }
        if ($media === null) {
            $errors[$key] = __raw('api.field.media_not_found');
        } elseif ($image && !$media->isImage()) {
            $errors[$key] = __raw('api.field.not_image');
        }
    }

    /**
     * Link: objeto com `url` (obrigatória e segura), `title` e `new_tab`
     * opcionais. O collect() apara e põe na ordem de sempre.
     *
     * @param array<string,string> $errors
     */
    private static function link(mixed $value, string $key, array &$errors): mixed
    {
        if (!self::isObject($value)) {
            $errors[$key] = __raw('api.field.not_object');
            return $value;
        }
        foreach ($value as $sub => $v) {
            $sub = (string) $sub;
            if (!in_array($sub, ['url', 'title', 'new_tab'], true)) {
                $errors["{$key}.{$sub}"] = __raw('api.field.unknown');
            }
        }
        $url = $value['url'] ?? null;
        if (!is_string($url) || !FieldRenderer::isLinkAddress($url)) {
            $errors["{$key}.url"] = __raw('api.field.link_url');
        }
        if (isset($value['title']) && !is_string($value['title'])) {
            $errors["{$key}.title"] = __raw('validation.not_text');
        }
        if (isset($value['new_tab']) && !is_bool($value['new_tab'])) {
            $errors["{$key}.new_tab"] = __raw('api.field.not_boolean');
        }
        return $value;
    }

    /**
     * Repeater e flexible: lista de objetos, cada um validado com os seus
     * campos. A lista vem inteira, então cada linha é checada como nova (os
     * `required` dela têm de vir).
     *
     * @param array<string,string>      $errors
     * @param list<array<string,mixed>> $warnings
     * @param \Closure(array): ?array   $subFields os campos da linha; null = `_layout` inexistente
     * @return list<array<string,mixed>>|mixed
     */
    private static function rows(mixed $value, string $key, array &$errors, array &$warnings, bool $required, \Closure $subFields, bool $flexible = false): mixed
    {
        if (!is_array($value) || !array_is_list($value)) {
            $errors[$key] = __raw('api.field.not_list');
            return $value;
        }
        $rows = [];
        foreach ($value as $i => $row) {
            $rowKey = "{$key}.{$i}";
            if (!self::isObject($row)) {
                $errors[$rowKey] = __raw('api.field.not_object');
                continue;
            }
            $defs = $subFields($row);
            if ($defs === null) {
                $errors["{$rowKey}._layout"] = __raw('api.field.unknown_layout');
                continue;
            }
            $layout = null;
            if ($flexible) {
                $layout = $row['_layout'];
                unset($row['_layout']);
            }
            $r = self::normalize($defs, $row, [], true, $rowKey, $required);
            $errors += $r['errors'];
            array_push($warnings, ...$r['warnings']);
            $rows[] = $flexible ? ['_layout' => $layout] + $r['values'] : $r['values'];
        }
        return $rows;
    }
}
