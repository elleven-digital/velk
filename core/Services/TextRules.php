<?php

declare(strict_types=1);

namespace Velk\Services;

/**
 * Guardas de texto dos serviços de gravação. A API mapeia qualquer erro que
 * não seja ValidationException para 500, então entrada malformada (array no
 * lugar de texto, valor maior que a coluna) tem de virar 422 aqui.
 */
final class TextRules
{
    /** Tamanho das colunas VARCHAR(255): title, name, slug, template. */
    public const MAX = 255;

    /** Tamanho de uma coluna TEXT, que o MySQL conta em bytes, não em letras. */
    public const TEXT_BYTES = 65535;

    /**
     * O valor como texto aparado (null vale ''). Lança ValidationException
     * com a chave `$key` se não for texto ou passar de `$max` caracteres.
     */
    public static function text(string $key, mixed $value, ?int $max = self::MAX): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new ValidationException([$key => __('validation.not_text')]);
        }
        $value = trim($value);
        self::length($key, $value, $max);
        return $value;
    }

    /** Lança ValidationException se `$value` passar de `$max` caracteres. */
    public static function length(string $key, string $value, ?int $max = self::MAX): void
    {
        if ($max !== null && mb_strlen($value) > $max) {
            throw new ValidationException([$key => __('validation.too_long', ['max' => $max])]);
        }
    }

    /**
     * Atualizações por idioma: cada valor é null (remove o idioma) ou texto.
     * Chave do erro: `{$key}.{idioma}`. Sem limite de tamanho (vão num JSON).
     *
     * @param array<string,mixed> $updates
     * @return array<string,?string> valores aparados
     */
    public static function translations(string $key, array $updates): array
    {
        $out = [];
        foreach ($updates as $code => $value) {
            $out[$code] = $value === null ? null : self::text("{$key}.{$code}", $value, null);
        }
        return $out;
    }
}
