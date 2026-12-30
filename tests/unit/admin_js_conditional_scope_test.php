<?php

declare(strict_types=1);

/**
 * Campo condicional (`show_if`) no admin.js: escopo, linha nova e aba de
 * idioma. E o campo inválido numa aba de idioma escondida.
 *
 * O JavaScript do painel não tem executor de testes; o comportamento foi
 * conferido no navegador:
 *  - num bloco flexível recém-adicionado, marcar o "Tem CTA" não mostrava o
 *    campo do CTA — só depois de salvar e reabrir;
 *  - com dois blocos iguais, o campo do segundo obedecia ao primeiro;
 *  - na aba de tradução, o campo obedecia ao idioma padrão mesmo com outra
 *    resposta na própria tradução;
 *  - um campo inválido na aba de um idioma escondido travava o Salvar sem
 *    nada na tela.
 */

if (!function_exists('ajc_slice')) {
    function ajc_slice(string $from, string $to): string
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/core/Admin/assets/js/admin.js');
        $start = strpos($js, $from);
        $end = $start === false ? false : strpos($js, $to, $start);
        check($start !== false && $end !== false, "trecho não encontrado no admin.js: {$from}");
        return substr($js, (int) $start, (int) $end - (int) $start);
    }
}

test('show_if: o escopo é a linha (repetidor ou flexível), a aba do idioma ou o formulário', function () {
    $src = ajc_slice('const initConditionalField = ', 'const wireNewRow = ');
    check(str_contains($src, "'[data-repeater-row], [data-flexible-row]'"), 'linha de bloco flexível também é escopo');
    check(str_contains($src, "closest('[data-lang-panel]')"), 'cada aba de idioma é um escopo');
    check(str_contains($src, 'readFieldValue(inherited)'), 'em branco na tradução vale a resposta do idioma padrão');
});

test('linha nova: repetidor e bloco flexível ligam as mesmas partes, com o campo condicional', function () {
    check(str_contains(ajc_slice('const wireNewRow = ', '// Checkbox que revela'), "'[data-show-if]').forEach(initConditionalField)"), 'wireNewRow sem o campo condicional');
    foreach (['const initRepeater = ' => 'const initSlugify = ', 'const initFlexibleField = ' => 'const initMediaUploader = '] as $from => $to) {
        check(str_contains(ajc_slice($from, $to), 'wireNewRow(newRow);'), "{$from} deveria ligar a linha nova pelo wireNewRow()");
    }
});

test('campo inválido numa aba de idioma escondida abre a aba', function () {
    $src = ajc_slice("document.addEventListener('invalid'", '// Field tabs (organizational containers');
    check(str_contains($src, "first && n.matches('[data-lang-panel]') && n.hidden"), 'só o primeiro inválido troca de aba: é nele que o navegador põe o foco');
    check(str_contains($src, "first && n.matches('[data-field-tab-panel]')"), 'mesma regra nas abas de campos');
});
