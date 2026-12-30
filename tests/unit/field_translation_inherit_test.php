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

const FTI_DEFS = [
    ['name' => 'destaque', 'type' => 'boolean'],
    ['name' => 'cor', 'type' => 'select', 'options' => ['azul' => 'Azul', 'verde' => 'Verde']],
];

test('sim/não na tradução: sem tradução gravada, vem "igual ao idioma padrão"', function () {
    fti_boot();
    $html = FieldRenderer::renderFields([FTI_DEFS[0]], [], 'fields_translations[en]');
    check(!str_contains($html, 'type="checkbox"'), 'caixa de marcar não tem o estado "igual ao padrão"');
    check_same(['' => ['Igual ao idioma padrão', false], 1 => ['Sim', false], 0 => ['Não', false]], fti_opcoes($html));
    check(str_contains($html, 'name="fields_translations[en][destaque]"'), $html);
});

test('sim/não na tradução: o que está gravado vem escolhido', function () {
    fti_boot();
    $sim = fti_opcoes(FieldRenderer::renderFields([FTI_DEFS[0]], ['destaque' => true], 'fields_translations[en]'));
    $nao = fti_opcoes(FieldRenderer::renderFields([FTI_DEFS[0]], ['destaque' => false], 'fields_translations[en]'));
    check_same([false, true, false], [$sim[''][1], $sim[1][1], $sim[0][1]], 'sim');
    check_same([false, false, true], [$nao[''][1], $nao[1][1], $nao[0][1]], 'não');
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
    check(!str_contains($html, 'Igual ao idioma padrão'), 'linha de repetidor não tem o que herdar');
});

test('sim/não na tradução: vale também dentro de grupo e aba', function () {
    fti_boot();
    $html = FieldRenderer::renderFields([
        ['type' => 'group', 'label' => 'G', 'fields' => [['type' => 'tabs', 'tabs' => [['label' => 'T', 'fields' => [FTI_DEFS[0]]]]]]],
    ], [], 'fields_translations[en]');
    check(str_contains($html, 'Igual ao idioma padrão'), $html);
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
