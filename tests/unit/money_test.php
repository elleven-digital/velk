<?php

declare(strict_types=1);

use Velk\Services\Money;

test('toCents: vírgula decimal (pt-BR)', function () {
    check_same(2990, Money::toCents('29,90'));
});

test('toCents: ponto decimal', function () {
    check_same(2990, Money::toCents('29.90'));
});

test('toCents: milhar com ponto, decimal com vírgula', function () {
    check_same(123456, Money::toCents('1.234,56'));
});

test('toCents: milhar com vírgula, decimal com ponto', function () {
    check_same(123456, Money::toCents('1,234.56'));
});

test('toCents: inteiro sem separador = reais', function () {
    check_same(299000, Money::toCents('2990'));
});

test('toCents: float', function () {
    check_same(2990, Money::toCents(29.9));
});

test('toCents: int', function () {
    check_same(3000, Money::toCents(30));
});

test('toCents: símbolo de moeda é ignorado', function () {
    check_same(5990, Money::toCents('R$ 59,90'));
});

test('toCents: vazio e null viram null', function () {
    check_same(null, Money::toCents(''));
    check_same(null, Money::toCents(null));
});

// Correctness I9: ponto solitário (sem vírgula) em notação de milhar pt-BR
// não pode ser confundido com separador decimal — "1.500" é mil e
// quinhentos reais, não um real e meio.
test('toCents: ponto solitário como milhar pt-BR (1.500 = mil e quinhentos)', function () {
    check_same(150000, Money::toCents('1.500'));
});

test('toCents: múltiplos pontos de milhar (1.234.567)', function () {
    check_same(123456700, Money::toCents('1.234.567'));
});

test('toCents: ponto com 1 casa continua decimal (1.5)', function () {
    check_same(150, Money::toCents('1.5'));
});

test('toCents: ponto com 2 casas continua decimal (1.50)', function () {
    check_same(150, Money::toCents('1.50'));
});

test('toCents: ponto decimal en-US com 2 casas continua inalterado (29.90)', function () {
    check_same(2990, Money::toCents('29.90'));
});

test('toCents: milhar com ponto + decimal com vírgula continua inalterado (1.500,00)', function () {
    check_same(150000, Money::toCents('1.500,00'));
});

test('toCents: vírgula decimal pt-BR continua inalterada (49,90)', function () {
    check_same(4990, Money::toCents('49,90'));
});

test('format: BRL', function () {
    check_same('R$ 29,90', Money::format(2990, 'BRL'));
    check_same('R$ 1.234,56', Money::format(123456, 'BRL'));
});

test('format: moeda genérica', function () {
    check_same('USD 59.90', Money::format(5990, 'USD'));
});

// ─── Milhar com vírgula ───────────────────────────────────────
// "1,500" é mil e quinhentos para quem digita à americana, pelo mesmo motivo
// do "1.500": ninguém escreve preço com exatamente três casas. Antes virava
// 1,50 — o cliente pagaria mil vezes menos.

test('toCents: vírgula solitária como milhar en-US (1,500 e 1,234,567)', function () {
    check_same(150000, Money::toCents('1,500'));
    check_same(123456700, Money::toCents('1,234,567'));
    check_same(150000, Money::toCents('$1,500', 'USD'));
});

test('toCents: zero à esquerda é centavo, não milhar (0.500)', function () {
    check_same(50, Money::toCents('0.500'));
    check_same(50, Money::toCents('0,500'));
});

test('toCents: número que não cabe não vira preço', function () {
    check_same(null, Money::toCents(str_repeat('9', 30)));
    check_same(null, Money::toCents(INF));
});

test('toCents: separador fora de lugar não vira preço', function () {
    check_same(null, Money::toCents('1,23,4'));
    check_same(null, Money::toCents('1.23.4'));
});

// ─── A menor unidade de cada moeda ────────────────────────────
// O Stripe recebe o valor na menor unidade. Iene e peso chileno não têm
// centavos: 1500 ienes são 1500, não 150000 (cem vezes mais caro).

test('toCents: moeda sem centavos vai como foi digitada', function () {
    check_same(1500, Money::toCents('1500', 'JPY'));
    check_same(1500, Money::toCents('1.500', 'CLP'));
    check_same(1500, Money::toCents('1,500', 'jpy'));
    check_same(1500, Money::toCents('1500,00', 'JPY'));
    check_same(1500, Money::toCents(1500, 'KRW'));
    check_same(1500, Money::toCents(1499.6, 'KRW'));
});

test('toCents: moeda de três casas usa milésimos, com o último dígito zero', function () {
    check_same(1500, Money::toCents('1.500', 'KWD'));
    check_same(1500, Money::toCents('1,5', 'KWD'));
    check_same(5130, Money::toCents('5.125', 'KWD'));
    check_same(1234500, Money::toCents('1,234.500', 'BHD'));
    check_same(1234567000, Money::toCents('1,234,567', 'BHD'));
});

test('toCents: coroa islandesa e xelim ugandês vão em centavos, sempre redondos', function () {
    check_same(50000, Money::toCents('500', 'ISK'));
    check_same(50100, Money::toCents('500,60', 'UGX'));
});

test('toCents: real, dólar e euro continuam em centavos', function () {
    foreach (['BRL', 'USD', 'EUR', 'HUF', ''] as $currency) {
        check_same(2990, Money::toCents('29,90', $currency), $currency);
    }
});

test('format: casas de cada moeda', function () {
    check_same('JPY 1,500', Money::format(1500, 'JPY'));
    check_same('CLP 150,000', Money::format(150000, 'clp'));
    check_same('KWD 1.500', Money::format(1500, 'KWD'));
    check_same('ISK 500', Money::format(50000, 'ISK'));
    check_same('EUR 1,234.56', Money::format(123456, 'EUR'));
});
