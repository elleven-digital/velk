<?php

declare(strict_types=1);

use Velk\FieldRenderer;

// link_tag() é um helper global (não autoloadável) que usa e(); carregue-o.
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/** Coleta um único campo link e devolve o valor armazenado. */
if (!function_exists('link_collect')) {
    function link_collect(mixed $raw): mixed
    {
        $defs = [['name' => 'cta', 'type' => 'link']];
        $result = FieldRenderer::collect($defs, ['cta' => $raw]);
        return $result['cta'];
    }
}

test('link/collect: sub-array completo vira objeto sanitizado', function () {
    $out = link_collect(['url' => 'https://velk.com', 'title' => 'Site', 'new_tab' => '1']);
    check_same(['title' => 'Site', 'url' => 'https://velk.com', 'new_tab' => true], $out);
});

test('link/collect: url vazia vira null (title/new_tab ignorados)', function () {
    check_same(null, link_collect(['url' => '', 'title' => 'Ignorado', 'new_tab' => '1']));
});

test('link/collect: url só com espaços vira null', function () {
    check_same(null, link_collect(['url' => '   ', 'title' => 'x']));
});

test('link/collect: url é trimada', function () {
    $out = link_collect(['url' => '  https://x.com  ']);
    check_same('https://x.com', $out['url']);
});

test('link/collect: title só com espaços é trimado', function () {
    $out = link_collect(['url' => 'https://x.com', 'title' => '  Olá  ']);
    check_same('Olá', $out['title']);
});

test('link/collect: new_tab "0" é false', function () {
    $out = link_collect(['url' => 'https://x.com', 'new_tab' => '0']);
    check_same(false, $out['new_tab']);
});

test('link/collect: new_tab ausente é false', function () {
    $out = link_collect(['url' => 'https://x.com']);
    check_same(false, $out['new_tab']);
});

test('link/collect: raw não-array (string) vira null', function () {
    check_same(null, link_collect('oops'));
});

test('link/collect: url ausente (sem a chave) vira null', function () {
    check_same(null, link_collect(['title' => 'sem url']));
});

test('link_tag: link nulo/vazio retorna string vazia', function () {
    check_same('', link_tag(null));
    check_same('', link_tag(['url' => '']));
    check_same('', link_tag(['url' => '   ']));
});

test('link_tag: monta <a> com href escapado', function () {
    $html = link_tag(['url' => 'https://x.com', 'new_tab' => false], 'Clique');
    check_same('<a href="https://x.com">Clique</a>', $html);
});

test('link_tag: new_tab adiciona target e rel', function () {
    $html = link_tag(['url' => 'https://x.com', 'new_tab' => true]);
    check(strpos($html, 'target="_blank"') !== false, 'tem target=_blank');
    check(strpos($html, 'rel="noopener noreferrer"') !== false, 'tem rel');
});

test('link_tag: sem new_tab não adiciona target', function () {
    $html = link_tag(['url' => 'https://x.com', 'new_tab' => false]);
    check(strpos($html, 'target=') === false, 'sem target');
});

test('link_tag: texto cai pra title e depois pra url', function () {
    check(strpos(link_tag(['url' => 'https://x.com', 'title' => 'Meu site']), '>Meu site</a>') !== false, 'usa title');
    check(strpos(link_tag(['url' => 'https://x.com']), '>https://x.com</a>') !== false, 'cai pra url');
});

test('link_tag: attrs extras viram atributos escapados', function () {
    $html = link_tag(['url' => 'https://x.com'], 'Ir', ['class' => 'btn']);
    check(strpos($html, 'class="btn"') !== false, 'tem class');
});

test('link_tag: escapa url e texto (XSS)', function () {
    $html = link_tag(['url' => 'https://x.com"><script>', 'new_tab' => false], '<b>oi</b>');
    check(strpos($html, '<script>') === false, 'url não injeta <script>');
    check(strpos($html, '<b>oi</b>') === false, 'texto é escapado');
});

// ── O endereço que o painel aceita ──────────────────────────────────────────
//
// O campo era um `<input type="url">`: o navegador só aceita endereço
// completo nele, então uma página com um botão para `/contato` não salvava
// mais, com o conteúdo que a própria documentação dizia ser válido.

if (!function_exists('link_input')) {
    /** O `<input>` do endereço e o `pattern` dele. */
    function link_input(string $url = ''): array
    {
        // Os textos do campo passam por __(), que lê o adminI18n do App atual.
        $app = new \Velk\App(new \Velk\Config(dirname(__DIR__, 2)));
        $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'en', 'en');
        $html = FieldRenderer::render(['name' => 'cta', 'type' => 'link'], ['url' => $url]);
        check(preg_match('/<input[^>]*name="fields\[cta\]\[url\]"[^>]*>/', $html, $m) === 1, $html);
        preg_match('/ pattern="([^"]*)"/', $m[0], $p);
        return [$m[0], html_entity_decode($p[1] ?? '')];
    }

    /** O navegador aceita o valor? `pattern` vale para o valor inteiro. */
    function link_aceita(string $url): bool
    {
        [, $pattern] = link_input();
        return $pattern === '' || preg_match('~^(?:' . $pattern . ')$~u', $url) === 1;
    }
}

test('link/painel: endereço do próprio site, âncora, e-mail e telefone são aceitos', function () {
    [$input] = link_input('/contato');
    check(!str_contains($input, 'type="url"'), 'type="url" só aceita endereço completo: ' . $input);
    foreach (['/contato', '/', '#preco', '?pagina=2', '../sobre', './sobre', 'https://velkcms.com/x?y=1#z', 'HTTP://exemplo.com', 'mailto:oi@exemplo.com', 'tel:+551133334444', '//cdn.exemplo.com/x', '  /contato  '] as $url) {
        check(link_aceita($url), $url);
    }
});

test('link/painel: endereço sem https:// e esquema perigoso são recusados na tela', function () {
    // "exemplo.com" sem esquema viraria um endereço relativo quebrado, e um
    // `javascript:` sumiria no Salvar sem aviso (collectLink o descarta).
    foreach (['exemplo.com', 'www.exemplo.com.br/x', 'contato', 'javascript:alert(1)', 'data:text/html,x'] as $url) {
        check(!link_aceita($url), $url);
    }
    [$input] = link_input();
    check(preg_match('/ title="[^"]+"/', $input) === 1, 'o navegador mostra o title ao recusar: ' . $input);
});

test('link/API: mesma regra do painel', function () {
    foreach (['/contato' => true, '#x' => true, 'mailto:a@b.c' => true, 'https://x.com' => true, 'exemplo.com' => false, 'javascript:alert(1)' => false] as $url => $ok) {
        check_same($ok, FieldRenderer::isLinkAddress((string) $url), (string) $url);
    }
});
