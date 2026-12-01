<?php

declare(strict_types=1);

namespace Velk\Api;

/**
 * Pedaços do corpo JSON que os controllers de escrita (itens, páginas,
 * termos, opções) repetiam: chaves desconhecidas, tipo texto, o que fica na
 * troca de template e a conversão do resultado do ApiTranslations no `$data` dos
 * serviços.
 */
final class ApiInput
{
    /**
     * Anota "campo desconhecido" para cada chave de topo do corpo que não
     * está em `$allowed` (as de escrita e as só de leitura juntas).
     *
     * @param array<string,mixed>  $body
     * @param list<string>         $allowed
     * @param array<string,string> $errors
     */
    public static function rejectUnknown(array $body, array $allowed, array &$errors): void
    {
        foreach (array_keys($body) as $key) {
            $key = (string) $key;
            if (!in_array($key, $allowed, true)) {
                $errors[$key] = __raw('api.field.unknown');
            }
        }
    }

    /**
     * Id em texto (query string, multipart): inteiro positivo sem zero à
     * esquerda, até 18 dígitos. `\z`, não `$`: `"5\n"` não é id.
     */
    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,17}\z/', $value) === 1;
    }

    /** `AAAA-MM-DD` de uma data que existe: o que o `<input type="date">` do painel grava. */
    public static function isDate(mixed $raw): bool
    {
        if (!is_string($raw)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        return $date !== false && $date->format('Y-m-d') === $raw;
    }

    /**
     * E-mail pela regra do `<input type="email">` (a do HTML, que os
     * navegadores aplicam no painel): aceita `root@localhost`, recusa nome
     * com endereço e lista de endereços.
     */
    public static function isEmail(string $value): bool
    {
        return strlen($value) <= 254 && preg_match(
            '/^[a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\z/',
            $value
        ) === 1;
    }

    /**
     * URL absoluta, como o `<input type="url">` do painel exige: tem esquema
     * (`https:`, `mailto:`, `tel:`…) e, em http/https/ftp, um host. Relativa
     * (`/contato`) e sem esquema (`exemplo.com`) não valem. Não julga se o
     * esquema é seguro: como no painel, isso é do tema (`safe_url()`).
     */
    public static function isAbsoluteUrl(string $value): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):(.+)\z/s', $value, $m) !== 1) {
            return false;
        }
        if (in_array(strtolower($m[1]), ['http', 'https', 'ftp'], true)) {
            return preg_match('~^/{0,2}[^/?#]~', $m[2]) === 1;
        }
        return true;
    }

    /**
     * `Y-m-d` (meia-noite) ou `Y-m-d H:i:s` de uma data que existe, entre os
     * anos 1000 e 9999 (o DATETIME do MySQL), como `Y-m-d H:i:s`; senão null.
     */
    public static function dateTime(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $raw);
            if ($date !== false && $date->format($format) === $raw) {
                $year = (int) $date->format('Y');
                return $year >= 1000 && $year <= 9999 ? $date->format('Y-m-d H:i:s') : null;
            }
        }
        return null;
    }

    /**
     * O slug que o cliente pediu, já pelo slugify, para comparar com o
     * gravado (aviso `slug_adjusted`): o enviado; o título (ou nome), quando
     * o slug vem vazio ou o registro é novo sem slug; o atual, num PATCH sem
     * slug (o serviço o refaz se o pai muda). `$storedSlug` null = registro
     * novo.
     *
     * @param array<string,mixed> $data o `$data` do serviço
     */
    public static function requestedSlug(array $data, string $titleKey, ?string $storedTitle, ?string $storedSlug): string
    {
        $slug = array_key_exists('slug', $data) ? trim((string) $data['slug']) : null;
        if ($slug !== null && $slug !== '') {
            return slugify($slug);
        }
        if ($slug !== null || $storedSlug === null) {
            return slugify(trim((string) ($data[$titleKey] ?? $storedTitle ?? '')));
        }
        return $storedSlug;
    }

    /** Texto (ou null, quando `$nullable`): o que os serviços, de parâmetros string, aceitam. */
    public static function isText(mixed $value, bool $nullable = false): bool
    {
        return is_string($value) || ($nullable && $value === null);
    }

    /**
     * Os valores gravados que continuam valendo quando o template muda: o
     * campo com o mesmo nome e a mesma forma (tipo e subcampos) nos dois.
     * O que muda de tipo sai — um texto, que nunca foi limpo, não pode virar
     * richtext. `$oldDefs` null = o site.json não tem mais o template antigo:
     * fica o que passa pela validação e pela limpeza do campo novo, com aviso
     * do que foi limpo ou zerado.
     *
     * @param array<string,mixed> $existing
     * @param ?array<int,mixed>   $oldDefs
     * @param array<int,mixed>    $newDefs
     * @param list<array<string,mixed>> $warnings
     * @param mixed $incoming os `fields` do corpo, que valem no lugar dos gravados
     * @return array<string,mixed> só chaves que o template novo declara
     */
    public static function carryOver(array $existing, ?array $oldDefs, array $newDefs, array &$warnings = [], mixed $incoming = []): array
    {
        $old = $oldDefs !== null ? ApiFieldInput::leaves($oldDefs) : [];
        $kept = [];
        foreach (ApiFieldInput::leaves($newDefs) as $name => $field) {
            if (!array_key_exists($name, $existing)) {
                continue;
            }
            if ($oldDefs !== null) {
                if (isset($old[$name]) && self::shape($old[$name]) === self::shape($field)) {
                    $kept[$name] = $existing[$name];
                }
                continue;
            }
            if (is_array($incoming) && array_key_exists($name, $incoming)) {
                continue; // o valor do corpo substitui o gravado
            }
            $result = ApiFieldInput::normalize([$field], [$name => $existing[$name]], [], false, required: false);
            if ($result['errors'] === []) {
                $kept[$name] = $result['values'][$name] ?? null;
                array_push($warnings, ...$result['warnings']);
            } else {
                $warnings[] = ['code' => 'field_reset', 'field' => "fields.{$name}", 'message' => __raw('api.warning.field_reset')];
            }
        }
        return $kept;
    }

    /**
     * O mesmo para as traduções gravadas: idioma => pacote que fica.
     *
     * @param array<string,mixed> $packs
     * @param ?array<int,mixed>   $oldDefs
     * @param array<int,mixed>    $newDefs
     * @param array<int,mixed>    $keptDefs campos que não são do template (SEO, venda)
     * @return array<string,array<string,mixed>>
     */
    public static function carryOverPacks(array $packs, ?array $oldDefs, array $newDefs, array $keptDefs): array
    {
        $keep = array_diff_key(ApiFieldInput::leaves($keptDefs), ApiFieldInput::leaves($newDefs));
        $out = [];
        foreach ($packs as $code => $pack) {
            $pack = is_array($pack) ? $pack : [];
            $out[(string) $code] = array_intersect_key($pack, $keep) + self::carryOver($pack, $oldDefs, $newDefs);
        }
        return $out;
    }

    /**
     * As atualizações de `fields_translations` da troca de template: os
     * idiomas cujo pacote mudou (vazio = null), com as do corpo por cima.
     *
     * @param array<string,mixed>               $stored
     * @param array<string,array<string,mixed>> $carried
     * @param array<string,mixed>               $updates
     * @return array<string,mixed>
     */
    public static function packUpdates(array $stored, array $carried, array $updates): array
    {
        foreach ($carried as $code => $pack) {
            if ($pack !== ($stored[$code] ?? null) && !array_key_exists($code, $updates)) {
                $updates[$code] = $pack === [] ? null : $pack;
            }
        }
        return $updates;
    }

    /**
     * Tipo do campo e, em repeater e flexible, a forma dos subcampos.
     *
     * @param array<string,mixed> $field
     * @return array{0: string, 1: array<string,mixed>}
     */
    private static function shape(array $field): array
    {
        $sub = array_map(self::shape(...), ApiFieldInput::leaves((array) ($field['fields'] ?? [])));
        foreach ((array) ($field['layouts'] ?? []) as $key => $layout) {
            $fields = is_array($layout) ? (array) ($layout['fields'] ?? []) : [];
            $sub["layout:{$key}"] = array_map(self::shape(...), ApiFieldInput::leaves($fields));
        }
        ksort($sub);
        return [(string) ($field['type'] ?? 'text'), $sub];
    }

    /**
     * O resultado do ApiTranslations::updates() nas chaves `*_translations`
     * do `$data` do serviço (só as que têm atualização). `$titleKey` é
     * `title` ou, nos termos, `name`.
     *
     * @param array<string,mixed> $result
     * @return array<string,array<string,mixed>>
     */
    public static function translationData(array $result, string $titleKey = 'title'): array
    {
        $data = [];
        foreach (['title' => "{$titleKey}_translations", 'slug' => 'slug_translations', 'fields' => 'fields_translations'] as $from => $to) {
            if ($result[$from] !== []) {
                $data[$to] = $result[$from];
            }
        }
        return $data;
    }
}
