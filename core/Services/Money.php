<?php

declare(strict_types=1);

namespace Velk\Services;

/**
 * Conversão e formatação de dinheiro. Puro, sem dependências.
 *
 * O painel guarda o preço como o usuário digita (reais, ex. "29,90"). O
 * Stripe trabalha na menor unidade da moeda: centavos na maioria, o próprio
 * valor nas moedas sem centavos, milésimos em algumas. toCents() faz a ponte,
 * tolerante a formatos pt-BR e en-US; "cents" no nome é essa menor unidade.
 */
final class Money
{
    /** Sem centavos: 1500 ienes são 1500. https://docs.stripe.com/currencies#zero-decimal */
    private const NO_DECIMALS = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    private const THREE_DECIMALS = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    /** Já não têm centavos, mas o Stripe espera o valor com `00` no fim. */
    private const WHOLE_IN_CENTS = ['ISK', 'UGX'];

    /**
     * Converte um valor humano (reais) na menor unidade da moeda.
     * Aceita "29,90", "29.90", "1.234,56", "1,234.56", "R$ 59,90",
     * floats e ints. Retorna null para vazio/indecifrável.
     */
    public static function toCents(string|int|float|null $amount, string $currency = 'BRL'): ?int
    {
        $currency = self::code($currency);
        $decimals = self::decimals($currency);
        $value = is_string($amount) ? self::parse($amount, $decimals) : $amount;
        if ($value === null || !is_finite((float) $value) || abs($value) > 1e12) {
            return null;
        }
        // O menor passo cobrável: nada de fração de coroa, e o milésimo vai
        // sempre zero nas moedas de três casas, que é o que os cartões aceitam.
        $step = match (true) {
            in_array($currency, self::WHOLE_IN_CENTS, true) => 100,
            $decimals === 3 => 10,
            default => 1,
        };
        return (int) round($value * 10 ** $decimals / $step) * $step;
    }

    /** Formata a menor unidade para exibição. BRL usa pt-BR; o resto, genérico. */
    public static function format(int $cents, string $currency): string
    {
        $currency = self::code($currency);
        $decimals = self::decimals($currency);
        $value = $cents / 10 ** $decimals;
        if ($currency === 'BRL') {
            return 'R$ ' . number_format($value, 2, ',', '.');
        }
        $shown = in_array($currency, self::WHOLE_IN_CENTS, true) ? 0 : $decimals;
        return $currency . ' ' . number_format($value, $shown, '.', ',');
    }

    private static function code(string $currency): string
    {
        return strtoupper(trim($currency)) ?: 'BRL';
    }

    private static function decimals(string $currency): int
    {
        return match (true) {
            in_array($currency, self::NO_DECIMALS, true) => 0,
            in_array($currency, self::THREE_DECIMALS, true) => 3,
            default => 2,
        };
    }

    private static function parse(string $amount, int $decimals): ?float
    {
        // Mantém só dígitos, separadores e sinal de menos.
        $s = preg_replace('/[^0-9.,-]/', '', $amount) ?? '';
        $comma = strrpos($s, ',');
        $dot = strrpos($s, '.');

        if ($comma !== false && $dot !== false) {
            // O separador mais à direita é o decimal; o outro é milhar.
            [$thousands, $decimal] = $comma > $dot ? ['.', ','] : [',', '.'];
            $s = str_replace([$thousands, $decimal], ['', '.'], $s);
        } elseif ($comma !== false || $dot !== false) {
            // Um separador só, com grupos de três dígitos, é milhar: "1.500" e
            // "1,500" são mil e quinhentos, porque ninguém escreve preço com
            // exatamente três casas — a não ser na moeda que tem três casas,
            // onde só dois grupos ou mais tiram a dúvida.
            $separator = $comma !== false ? ',' : '.';
            $groups = '/^-?[1-9]\d{0,2}(\\' . $separator . '\d{3})' . ($decimals === 3 ? '{2,}' : '+') . '$/';
            $s = str_replace($separator, preg_match($groups, $s) === 1 ? '' : '.', $s);
        }
        return is_numeric($s) ? (float) $s : null;
    }
}
