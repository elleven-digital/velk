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
 *    nada na tela;
 *  - um e-mail pela metade num campo escondido pelo `show_if`, ou numa
 *    tradução desativada, travava o Salvar do mesmo jeito.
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
    check(str_contains($src, 'controllerIn(scope) || controllerIn(firstPanel)'), 'quem decide pode ser um campo comum, que só está na aba do idioma padrão');
});

test('controle escondido não é conferido pelo navegador', function () {
    $src = ajc_slice('const syncValidation = ', 'const initConditionalField = ');
    check(str_contains($src, "closest('[data-show-if][hidden], [data-translation-on][hidden]')"), 'as duas áreas que o painel esconde');
    check(str_contains($src, 'el.required = !hidden') && str_contains($src, 'el.readOnly = hidden'), 'obrigatório e formato');
    foreach (['const initConditionalField = ' => 'const initTranslationSwitch = ', 'const initTranslationSwitch = ' => 'const wireNewRow = ', 'const wireNewRow = ' => '// Checkbox que revela'] as $from => $to) {
        check(str_contains(ajc_slice($from, $to), 'syncValidation('), "{$from} não atualiza a validação");
    }
});

test('Tradução ativa: a caixa mostra e esconde a aba, também ao voltar no navegador', function () {
    $src = ajc_slice('const initTranslationSwitch = ', 'const wireNewRow = ');
    foreach (["closest('[data-lang-panel]')", "'[data-translation-on]'", "'[data-translation-off]'", "addEventListener('pageshow', sync)"] as $part) {
        check(str_contains($src, $part), $part);
    }
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/core/Admin/assets/js/admin.js');
    check(str_contains($js, "bootEach('[data-translation-switch]', initTranslationSwitch);"), 'ligada na abertura da tela');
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
