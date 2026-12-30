<?php

declare(strict_types=1);

use Velk\Admin\I18n as AdminI18n;
use Velk\App;
use Velk\FieldRenderer;

/**
 * Aba de tradução: sim/não e opções precisam de um jeito de dizer "igual ao
 * idioma padrão".
 *
 * A caixa de marcar não tem estado vazio. Sem tradução gravada ela aparecia
 * desmarcada, e o Salvar gravava "não" no outro idioma mesmo quando o idioma
 * padrão dizia "sim" — bastava abrir a tela e salvar. O `select` sem
 * `placeholder` fazia o mesmo com a primeira opção da lista.
 *
 * A caixa agora mostra a resposta do idioma padrão e a acompanha até alguém
 * mudar neste idioma; quem vai no envio é um campo oculto, vazio enquanto ela
 * acompanha. O `select` ganhou a opção "Igual ao idioma padrão".
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('fti_boot')) {
    function fti_boot(): App
    {
        $app = sib_boot();
        $app->adminI18n = new AdminI18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
        return $app;
    }

    /** As opções de um <select> do HTML: valor => [rótulo, marcada]. */
    function fti_opcoes(string $html): array
    {
        preg_match_all('#<option value="([^"]*)"( selected)?>([^<]*)</option>#', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $o) {
            $out[$o[1]] = [html_entity_decode($o[3]), $o[2] !== ''];
        }
        return $out;
    }
}

if (!function_exists('fti_caixa')) {
    /** A caixa de marcar de uma tradução: o que aparece e o que vai no envio. */
    function fti_caixa(string $html): array
    {
        check(preg_match('#<input type="checkbox"([^>]*)> <span>([^<]*)</span>#', $html, $caixa) === 1, $html);
        check(preg_match('#<input type="hidden" name="([^"]*)" value="([^"]*)">#', $html, $oculto) === 1, $html);
        check(preg_match('#data-same="[^"]*"[^>]*>([^<]*)<#', $html, $estado) === 1, $html);
        // Com nome, a caixa iria no envio junto com o campo oculto.
        check(!str_contains($caixa[1], 'name='), $caixa[0]);
        return [str_contains($caixa[1], ' checked'), $caixa[2], $oculto[1], $oculto[2], $estado[1]];
    }
}

const FTI_DEFS = [
    ['name' => 'destaque', 'type' => 'boolean'],
    ['name' => 'cor', 'type' => 'select', 'options' => ['azul' => 'Azul', 'verde' => 'Verde']],
];

test('sim/não na tradução: sem resposta própria, a caixa mostra a do idioma padrão', function () {
    fti_boot();
    $nome = 'fields_translations[en][destaque]';
    foreach ([[['destaque' => true], true], [['destaque' => false], false], [[], false]] as [$padrao, $marcada]) {
        $html = FieldRenderer::renderFields([FTI_DEFS[0]], [], 'fields_translations[en]', $padrao);
        check_same([$marcada, 'Sim', $nome, '', 'Igual ao idioma padrão'], fti_caixa($html));
    }
});

test('sim/não na tradução: a caixa leva o rótulo do campo', function () {
    fti_boot();
    $html = FieldRenderer::renderFields(
        [['name' => 'destaque', 'type' => 'boolean', 'inline_label' => 'Ativo']],
        [],
        'fields_translations[en]',
        ['destaque' => true]
    );
    check_same('Ativo', fti_caixa($html)[1]);
    check(!str_contains($html, '<select'), $html);
});

test('sim/não na tradução: a resposta deste idioma aparece e diz que é diferente', function () {
    fti_boot();
    $nao = fti_caixa(FieldRenderer::renderFields([FTI_DEFS[0]], ['destaque' => false], 'fields_translations[en]', ['destaque' => true]));
    $sim = fti_caixa(FieldRenderer::renderFields([FTI_DEFS[0]], ['destaque' => true], 'fields_translations[en]', ['destaque' => false]));
    check_same([false, '0', 'Diferente do idioma padrão'], [$nao[0], $nao[3], $nao[4]], 'não');
    check_same([true, '1', 'Diferente do idioma padrão'], [$sim[0], $sim[3], $sim[4]], 'sim');
});

test('sim/não na tradução: uma resposta gravada igual à do idioma padrão volta a acompanhar', function () {
    // Gravada por uma versão antiga ou por SQL: a tela diz "igual", então tem
    // de se comportar como igual quando o idioma padrão mudar.
    fti_boot();
    foreach ([true, false] as $v) {
        $caixa = fti_caixa(FieldRenderer::renderFields([FTI_DEFS[0]], ['destaque' => $v], 'fields_translations[en]', ['destaque' => $v]));
        check_same([$v, '', 'Igual ao idioma padrão'], [$caixa[0], $caixa[3], $caixa[4]]);
    }
});

test('sim/não: no idioma padrão e dentro de uma linha de repetidor continua caixa de marcar', function () {
    fti_boot();
    check(str_contains(FieldRenderer::renderFields([FTI_DEFS[0]], [], 'fields'), 'type="checkbox"'), 'idioma padrão');
    // A lista traduzida substitui a lista inteira: a linha não herda campo a campo.
    $html = FieldRenderer::renderFields(
        [['name' => 'cards', 'type' => 'repeater', 'fields' => FTI_DEFS]],
        ['cards' => [['destaque' => true, 'cor' => 'verde']]],
        'fields_translations[en]'
    );
    check(str_contains($html, 'type="checkbox" name="fields_translations[en][cards][0][destaque]"'), 'linha de repetidor');
    check(!str_contains($html, 'idioma padrão'), 'linha de repetidor não tem o que herdar');
});

test('sim/não na tradução: vale também dentro de grupo e aba', function () {
    fti_boot();
    $html = FieldRenderer::renderFields([
        ['type' => 'group', 'label' => 'G', 'fields' => [['type' => 'tabs', 'tabs' => [['label' => 'T', 'fields' => [FTI_DEFS[0]]]]]]],
    ], [], 'fields_translations[en]', ['destaque' => true]);
    check_same([true, 'Sim', 'fields_translations[en][destaque]', '', 'Igual ao idioma padrão'], fti_caixa($html));
});

test('opções na tradução: a primeira é "igual ao idioma padrão", com ou sem placeholder', function () {
    fti_boot();
    $html = FieldRenderer::renderFields([FTI_DEFS[1]], [], 'fields_translations[en]');
    check_same(['', 'azul', 'verde'], array_keys(fti_opcoes($html)));
    check_same('Igual ao idioma padrão', fti_opcoes($html)[''][0]);

    $comVazio = [['name' => 'cor', 'type' => 'select', 'placeholder' => 'Escolha', 'options' => ['' => 'Nenhuma', 'azul' => 'Azul']]];
    $html = FieldRenderer::renderFields($comVazio, ['cor' => 'azul'], 'fields_translations[en]');
    check_same(1, substr_count($html, 'value=""'), 'uma opção vazia só');
    check_same(true, fti_opcoes($html)['azul'][1]);
    // No idioma padrão nada muda.
    check(!str_contains(FieldRenderer::renderFields([FTI_DEFS[1]], [], 'fields'), 'Igual ao idioma padrão'), 'idioma padrão');
});

test('opções: um valor gravado que saiu da lista continua escolhido em vez de virar a primeira opção', function () {
    fti_boot();
    foreach (['fields', 'fields_translations[en]'] as $prefix) {
        $op = fti_opcoes(FieldRenderer::renderFields([FTI_DEFS[1]], ['cor' => 'roxo'], $prefix));
        check_same(['roxo', true], $op['roxo'] ?? null, $prefix);
        check_same(false, $op['azul'][1], $prefix);
    }
});

test('collectTranslation: abrir e salvar sem mexer não grava tradução nenhuma', function () {
    $padrao = ['destaque' => true, 'cor' => 'verde'];
    check_same([], FieldRenderer::collectTranslation(FTI_DEFS, ['destaque' => '', 'cor' => ''], $padrao));
    // Um sim/não que nem veio no envio também não vira "não".
    check_same([], FieldRenderer::collectTranslation(FTI_DEFS, [], $padrao));
    check_same([], FieldRenderer::collectTranslation(FTI_DEFS, null, $padrao));
});

test('collectTranslation: o que foi escolhido na tradução é gravado', function () {
    check_same(['destaque' => false, 'cor' => 'azul'], FieldRenderer::collectTranslation(FTI_DEFS, ['destaque' => '0', 'cor' => 'azul'], ['destaque' => true, 'cor' => 'verde']));
    check_same(['destaque' => true], FieldRenderer::collectTranslation(FTI_DEFS, ['destaque' => '1'], ['destaque' => false]));
    // Igual ao idioma padrão não precisa ser gravado (regra do translationOverrides).
    check_same([], FieldRenderer::collectTranslation(FTI_DEFS, ['destaque' => '1'], ['destaque' => true]));
});

test('collectTranslation: sim/não dentro de grupo e aba segue a mesma regra', function () {
    $defs = [['type' => 'group', 'label' => 'G', 'fields' => [FTI_DEFS[0]]]];
    check_same([], FieldRenderer::collectTranslation($defs, ['destaque' => ''], ['destaque' => true]));
    check_same(['destaque' => false], FieldRenderer::collectTranslation($defs, ['destaque' => '0'], ['destaque' => true]));
});

// ── Campo condicional na aba de tradução ────────────────────────────────────

/** Se o campo `texto_cta` saiu escondido no HTML. */
if (!function_exists('fti_escondido')) {
    function fti_escondido(array $values, array $padrao): bool
    {
        $html = FieldRenderer::renderFields([
            ['name' => 'tem_cta', 'type' => 'boolean'],
            ['type' => 'group', 'label' => 'G', 'fields' => [
                ['name' => 'texto_cta', 'type' => 'text', 'show_if' => ['field' => 'tem_cta', 'equals' => true]],
            ]],
        ], $values, 'fields_translations[en]', $padrao);
        check(preg_match('/<div class="field field--text"[^>]*>/', $html, $m) === 1, $html);
        return str_contains($m[0], ' hidden');
    }
}

test('show_if na tradução: sem resposta própria, vale a do idioma padrão', function () {
    fti_boot();
    check_same(false, fti_escondido([], ['tem_cta' => true]), 'padrão sim');
    check_same(true, fti_escondido([], ['tem_cta' => false]), 'padrão não');
});

test('show_if na tradução: a resposta da própria tradução ganha', function () {
    fti_boot();
    check_same(true, fti_escondido(['tem_cta' => false], ['tem_cta' => true]), 'tradução não');
    check_same(false, fti_escondido(['tem_cta' => true], ['tem_cta' => false]), 'tradução sim');
});
