<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/block_boot.php';
require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';

use Velk\FieldRenderer as FR;

/**
 * O que o navegador exige ao salvar uma tela do painel: número com vírgula
 * passa, campo obrigatório vazio é apontado, e nada trava em silêncio.
 */

/** A tag do controle `$name` (input, textarea ou select). */
function fpi_tag(string $html, string $name): string
{
    preg_match('/<(?:input|textarea|select)\b[^>]*name="' . preg_quote($name, '/') . '"[^>]*>/', $html, $m);
    return $m[0] ?? '';
}

test('número: aceita casas decimais, que o navegador recusava', function () {
    blkb_boot([]);
    $html = FR::renderFields([['name' => 'preco', 'type' => 'number'], ['name' => 'nome', 'type' => 'text']], ['preco' => 19.9]);
    check(str_contains(fpi_tag($html, 'fields[preco]'), 'value="19.9" step="any"'), fpi_tag($html, 'fields[preco]'));
    check(!str_contains(fpi_tag($html, 'fields[nome]'), 'step'), 'só no número');
});

test('número: um valor que não cabe em número nenhum fica vazio, em vez de derrubar o salvar', function () {
    $defs = [['name' => 'n', 'type' => 'number']];
    check_same([19.9, -3, null, null, null], array_map(
        static fn(string $raw) => FR::collect($defs, ['n' => $raw])['n'],
        ['19.9', '-3', '1e400', '-1e400', 'abc']
    ));
});

test('obrigatório: texto longo e lista de opções também são exigidos, como o * promete', function () {
    blkb_boot([]);
    $defs = [
        ['name' => 'texto', 'type' => 'textarea', 'required' => true],
        ['name' => 'tipo', 'type' => 'select', 'required' => true, 'placeholder' => 'Escolha', 'options' => ['a' => 'A']],
        ['name' => 'livre', 'type' => 'textarea'],
        ['name' => 'solta', 'type' => 'select', 'options' => ['a' => 'A']],
    ];
    $html = FR::renderFields($defs, []);
    foreach (['texto' => true, 'tipo' => true, 'livre' => false, 'solta' => false] as $name => $expected) {
        check_same($expected, str_contains(fpi_tag($html, "fields[{$name}]"), ' required'), $name);
    }
    $translation = FR::renderFields($defs, [], 'fields_translations[en]');
    check(!str_contains($translation, ' required'), 'tradução é opcional');
});

test('obrigatório e condicional: só o campo de um controle só passa a exigir ao aparecer', function () {
    $app = sib_boot();
    $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'en', 'en');
    // O painel põe `required` em todo controle do campo marcado: num
    // repetidor exigiria os opcionais, num sim/não exigiria o sim, e no
    // texto rico travaria o salvar num campo que ninguém vê.
    $condition = ['field' => 'liga', 'equals' => true];
    $marked = static function (string $type) use ($condition): bool {
        $html = FR::renderFields([
            ['name' => 'liga', 'type' => 'boolean'],
            ['name' => 'x', 'type' => $type, 'required' => true, 'show_if' => $condition, 'item_type' => 'post',
             'fields' => [['name' => 'y', 'type' => 'text']], 'layouts' => ['l' => ['label' => 'L', 'fields' => []]]],
        ], ['liga' => true]);
        return str_contains($html, 'data-required-when-visible="1"');
    };
    foreach (['text', 'email', 'url', 'tel', 'number', 'date', 'textarea', 'select'] as $type) {
        check($marked($type), $type);
    }
    foreach (['richtext', 'image', 'file', 'gallery', 'boolean', 'repeater', 'flexible', 'link', 'item'] as $type) {
        check(!$marked($type), $type);
    }
});

test('painel: os nomes param no tamanho da coluna, em vez de derrubar o salvar', function () {
    foreach ([
        ['users/edit.php', 'name', 255],
        ['members/edit.php', 'name', 255],
        ['languages/edit.php', 'label', 100],
        ['scripts/edit.php', 'label', 191],
        ['forms/show.php', 'name', 255],
    ] as [$view, $name, $max]) {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/core/Admin/views/' . $view);
        preg_match('/<input [^\n]*name="' . $name . '"[^\n]*/', $source, $m);
        check(str_contains($m[0] ?? '', "maxlength=\"{$max}\""), "{$view}: {$name}");
    }
});
