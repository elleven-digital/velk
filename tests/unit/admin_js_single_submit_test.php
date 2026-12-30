<?php

declare(strict_types=1);

/**
 * Clique duplo em "Criar": o navegador manda o formulário duas vezes, e o
 * painel gravava dois itens (o segundo com "-2" no endereço). O segundo envio
 * é ignorado; quem já foi cancelado por outra regra (a pergunta de
 * confirmação) não conta como enviado, e voltar no navegador libera a tela.
 */
test('admin.js: o segundo envio seguido do mesmo formulário é ignorado', function () {
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/core/Admin/assets/js/admin.js');
    check(preg_match('/const initSingleSubmit = \(\) => \{(.*?)\n\};/s', $js, $m) === 1, 'initSingleSubmit');
    $body = $m[1];
    $listener = strpos($body, "document.addEventListener('submit'");
    check($listener !== false, 'escuta no documento, depois das regras de cada formulário');
    $cancelled = strpos($body, 'e.defaultPrevented');
    $mark = strpos($body, 'form.dataset.sent = ');
    check($cancelled !== false && $mark !== false && $cancelled < $mark, 'envio cancelado não marca');
    check(str_contains($body, 'e.preventDefault()'), 'o segundo é cancelado');
    check(str_contains($body, "'pageshow'"), 'voltar libera');
});
