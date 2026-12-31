<?php

declare(strict_types=1);

use Velk\Admin\I18n as AdminI18n;
use Velk\FieldRenderer;

/**
 * A aba de um idioma no painel: os campos do tema, com o que a própria aba
 * responde. Em branco é em branco — nada do idioma padrão aparece ali.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('ttb_render')) {
    function ttb_render(array $defs, array $translated = [], array $default = []): string
    {
        $app = sib_boot();
        $app->adminI18n = new AdminI18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
        return FieldRenderer::renderTranslation($defs, $translated, 'en', $default);
    }

    /** A tag do controle `$name` na aba do inglês. */
    function ttb_tag(string $html, string $name): string
    {
        preg_match('/<(?:input|textarea|select)\b[^>]*name="' . preg_quote("fields_translations[en]{$name}", '/') . '"[^>]*>/', $html, $m);
        check($m !== [], "{$name}: {$html}");
        return $m[0];
    }

    /** As opções de um <select>: valor => [rótulo, escolhida]. */
    function ttb_options(string $html): array
    {
        preg_match_all('#<option value="([^"]*)"( selected)?>([^<]*)</option>#', $html, $m, PREG_SET_ORDER);
        return array_column(array_map(static fn(array $o): array => [$o[1], [html_entity_decode($o[3]), $o[2] !== '']], $m), 1, 0);
    }
}

const TTB_CAIXA = ['name' => 'destaque', 'type' => 'boolean', 'inline_label' => 'Ativo'];
const TTB_LISTA = ['name' => 'cor', 'type' => 'select', 'options' => ['azul' => 'Azul', 'verde' => 'Verde']];

test('checkbox: a mesma caixa do tema, com a resposta da própria aba', function () {
    $html = ttb_render([TTB_CAIXA], [], ['destaque' => true]);
    check(str_contains($html, '<span>Ativo</span>'), $html);
    check(!str_contains(ttb_tag($html, '[destaque]'), 'checked'), 'não acompanha o idioma padrão');
    $html = ttb_render([TTB_CAIXA], ['destaque' => true], ['destaque' => false]);
    check(str_contains(ttb_tag($html, '[destaque]'), ' checked'), $html);
});

test('dropdown: sem resposta, começa numa opção vazia em vez da primeira da lista', function () {
    check_same(
        ['' => ['— escolha —', false], 'azul' => ['Azul', false], 'verde' => ['Verde', false]],
        ttb_options(ttb_render([TTB_LISTA], [], ['cor' => 'verde']))
    );
    check_same(true, ttb_options(ttb_render([TTB_LISTA], ['cor' => 'verde']))['verde'][1]);

    // O texto do tema vale; e uma lista que já tem a opção vazia não ganha outra.
    check_same('Escolha a cor', ttb_options(ttb_render([['placeholder' => 'Escolha a cor'] + TTB_LISTA]))[''][0]);
    $html = ttb_render([['options' => ['' => 'Nenhuma', 'azul' => 'Azul']] + TTB_LISTA]);
    check_same(['' => ['Nenhuma', true], 'azul' => ['Azul', false]], ttb_options($html));

    // Fora da aba, e na linha de uma lista (que só existe se alguém a criou), nada muda.
    check_same(['azul', 'verde'], array_keys(ttb_options(FieldRenderer::renderFields([TTB_LISTA], []))));
    $html = ttb_render([['name' => 'cards', 'type' => 'repeater', 'fields' => [TTB_LISTA]]], ['cards' => [['cor' => 'verde']]]);
    check_same(['azul', 'verde'], array_keys(ttb_options($html)));
});

test('dropdown: um valor gravado que saiu da lista continua escolhido', function () {
    foreach ([ttb_render([TTB_LISTA], ['cor' => 'roxo']), FieldRenderer::renderFields([TTB_LISTA], ['cor' => 'roxo'])] as $html) {
        check_same(['roxo', true], ttb_options($html)['roxo']);
        check_same(false, ttb_options($html)['azul'][1]);
    }
});

test('campos iguais em todos os idiomas não aparecem na aba, nem o grupo que ficou vazio', function () {
    $html = ttb_render([
        ['name' => 'texto', 'type' => 'text'],
        ['type' => 'group', 'label' => 'Contato', 'fields' => [['name' => 'fone', 'type' => 'text', 'translatable' => false]]],
    ]);
    check(str_contains($html, '[texto]'), $html);
    check(!str_contains($html, 'fone') && !str_contains($html, 'Contato'), $html);
});

test('show_if na aba: vale a resposta da aba, ou a do idioma padrão se quem decide é um campo comum', function () {
    $hidden = static function (bool $common, array $translated, array $default): bool {
        $html = ttb_render([
            ['name' => 'tem_cta', 'type' => 'boolean', 'translatable' => !$common],
            ['type' => 'group', 'label' => 'CTA', 'fields' => [
                ['name' => 'cta', 'type' => 'text', 'show_if' => ['field' => 'tem_cta', 'equals' => true]],
            ]],
        ], $translated, $default);
        return preg_match('/data-field-name="cta"[^>]* hidden/', $html) === 1;
    };
    check_same([true, false], [$hidden(false, [], ['tem_cta' => true]), $hidden(false, ['tem_cta' => true], [])], 'traduzível');
    check_same([false, true], [$hidden(true, ['tem_cta' => false], ['tem_cta' => true]), $hidden(true, ['tem_cta' => true], [])], 'comum');
});

test('obrigatório na aba: leva a marca para o admin.js exigir só com a tradução ativa', function () {
    // Um `required` numa aba que a pessoa não vê trava o Salvar em silêncio:
    // o navegador tenta focar o campo, não consegue, e a página não envia.
    $texto = ['name' => 'texto', 'type' => 'text', 'label' => 'Texto', 'required' => true];
    $html = ttb_render([
        $texto,
        ['name' => 'livre', 'type' => 'text'],
        ['type' => 'group', 'label' => 'G', 'fields' => [['name' => 'area', 'type' => 'textarea'] + $texto]],
        ['type' => 'tabs', 'tabs' => [['label' => 'T', 'fields' => [['required' => true] + TTB_LISTA]]]],
        ['name' => 'cards', 'type' => 'repeater', 'fields' => [$texto]],
    ], ['cards' => [[]]]);
    foreach (['[texto]', '[area]', '[cor]', '[cards][0][texto]'] as $name) {
        check(preg_match('/ data-required[ >]/', ttb_tag($html, $name)) === 1, $name);
        check(!str_contains(ttb_tag($html, $name), ' required'), $name);
    }
    check(!str_contains(ttb_tag($html, '[livre]'), 'required'), 'opcional');
    check(str_contains($html, 'Texto <span class="field__required">*</span>'), 'o * aparece na aba também');

    $html = FieldRenderer::renderFields([$texto], []);
    check(str_contains($html, ' data-required required'), 'no idioma padrão o navegador já exige');
});

test('collectTranslation: a aba inteira, com o texto rico em branco vazio de verdade', function () {
    $defs = [TTB_CAIXA, TTB_LISTA, ['name' => 'texto', 'type' => 'text'], ['name' => 'corpo', 'type' => 'richtext'], ['name' => 'foto', 'type' => 'image']];
    $vazio = ['destaque' => false, 'cor' => '', 'texto' => '', 'corpo' => '', 'foto' => ''];
    $posted = ['cor' => '', 'texto' => '', 'corpo' => '<p></p>', 'foto' => ''];
    check_same($vazio, FieldRenderer::collectTranslation($defs, $posted));
    check_same('<p>Oi</p>', FieldRenderer::collectTranslation($defs, ['corpo' => '<p>Oi</p>'])['corpo']);
    check_same(null, FieldRenderer::collectTranslation($defs, null)['texto']);
});

test('isBlank: só o que alguém respondeu conta', function () {
    $defs = [TTB_CAIXA, TTB_LISTA, ['type' => 'group', 'label' => 'G', 'fields' => [['name' => 'n', 'type' => 'number']]], ['name' => 'foto', 'type' => 'image'], ['name' => 'cards', 'type' => 'repeater', 'fields' => []]];
    check(FieldRenderer::isBlank($defs, FieldRenderer::collect($defs, null)));
    check(FieldRenderer::isBlank($defs, ['destaque' => false, 'cor' => '', 'n' => null, 'foto' => '0', 'cards' => []]));
    foreach ([['destaque' => true], ['cor' => 'azul'], ['n' => 0], ['foto' => 3], ['cards' => [[]]]] as $values) {
        check(!FieldRenderer::isBlank($defs, $values), json_encode($values));
    }
});
