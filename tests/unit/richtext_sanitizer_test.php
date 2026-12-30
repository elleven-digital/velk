<?php

declare(strict_types=1);

use Velk\RichtextSanitizer;

require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Limpeza do richtext que chega pela API. O que o editor produz passa igual.
 */

test('RichtextSanitizer: HTML do editor passa byte a byte', function () {
    $html = '<p>Texto <strong>forte</strong> e <em>itálico</em></p><h2>Título</h2>'
        . '<ul><li><p>um</p></li><li><p>dois</p></li></ul>'
        // O que o StarterKit do editor também grava: lista que começa em outro
        // número (ou com letras) e bloco de código com linguagem.
        . '<ol start="3"><li><p>três</p></li></ol><ol type="a"><li><p>a</p></li></ol><ol start="-2" type="I"><li><p>x</p></li></ol>'
        . '<pre><code class="language-php">echo 1;</code></pre><pre><code class="language-c++">x</code></pre>'
        . '<blockquote><p>citação</p></blockquote>'
        . '<pre><code>$x = 1;</code></pre><hr>'
        . '<p><a href="https://example.com" target="_blank" rel="noopener noreferrer">link</a></p>'
        . '<figure><img src="/media/a.jpg" alt="foto"><figcaption>legenda</figcaption></figure>'
        . '<table style="min-width: 120px"><colgroup><col style="width: 120px"><col></colgroup>'
        . '<tbody><tr><th colspan="2" colwidth="120,80"><p>h</p></th></tr><tr><td><p>c</p></td><td><p>d</p></td></tr></tbody></table>'
        . '<div data-velk-block="cta" data-velk-data="{&quot;t&quot;:1}"></div>';
    $r = RichtextSanitizer::clean($html);
    check_same($html, $r['html']);
    check_same([], $r['removed']);
});

test('RichtextSanitizer: script sai com o conteúdo', function () {
    $r = RichtextSanitizer::clean('<p>a<script>alert(1)</script></p>');
    check_same('<p>a</p>', $r['html']);
    check(in_array('script', $r['removed'], true));
});

test('RichtextSanitizer: atributo on* sai', function () {
    $r = RichtextSanitizer::clean('<p onclick="x">a</p>');
    check_same('<p>a</p>', $r['html']);
    check(in_array('onclick', $r['removed'], true));
});

test('RichtextSanitizer: href javascript: perde o href', function () {
    $r = RichtextSanitizer::clean('<a href="javascript:alert(1)">a</a>');
    check_same('<a>a</a>', $r['html']);
    check(in_array('href:javascript', $r['removed'], true));
});

test('RichtextSanitizer: href com tab escondido também cai', function () {
    $r = RichtextSanitizer::clean("<a href=\"java\tscript:alert(1)\">a</a>");
    check_same('<a>a</a>', $r['html']);
});

test('RichtextSanitizer: src data: perde o src', function () {
    $r = RichtextSanitizer::clean('<img src="data:image/png;base64,AA">');
    check_same('<img>', $r['html']);
    check(in_array('src:data', $r['removed'], true));
});

test('RichtextSanitizer: iframe some', function () {
    $r = RichtextSanitizer::clean('<p>a</p><iframe src="https://youtube.com"></iframe>');
    check_same('<p>a</p>', $r['html']);
    check(in_array('iframe', $r['removed'], true));
});

test('RichtextSanitizer: style e class saem; table só com width em px', function () {
    check_same('<p>a</p>', RichtextSanitizer::clean('<p style="color:red" class="x" id="y">a</p>')['html']);
    check_same('<table></table>', RichtextSanitizer::clean('<table style="width: 10px; color: red"></table>')['html']);
    check_same([], RichtextSanitizer::clean('<table style="width: 10px; min-width: 5.5px"></table>')['removed']);
});

test('RichtextSanitizer: tag desconhecida é desembrulhada', function () {
    $r = RichtextSanitizer::clean('<p><span>texto</span></p>');
    check_same('<p>texto</p>', $r['html']);
    check_same(['span'], $r['removed']);
});

test('RichtextSanitizer: div sem marcador é desembrulhada, com marcador fica', function () {
    check_same('<p>a</p>', RichtextSanitizer::clean('<div><p>a</p></div>')['html']);
    $r = RichtextSanitizer::clean('<div data-velk-block="x" onclick="1"></div>');
    check_same('<div data-velk-block="x"></div>', $r['html']);
});

test('RichtextSanitizer: target só _blank, comentário sai', function () {
    check_same('<a href="/x">a</a>', RichtextSanitizer::clean('<a href="/x" target="_self">a</a>')['html']);
    $r = RichtextSanitizer::clean('<p>a</p><!-- c -->');
    check_same('<p>a</p>', $r['html']);
    check_same(['comment'], $r['removed']);
});

test('RichtextSanitizer: Foco 5, documento inteiro, acento, emoji e nbsp em UTF-8', function () {
    $r = RichtextSanitizer::clean('<html><body><p>Olá — ação 🎉&nbsp;fim</p></body></html>');
    check(
        in_array($r['html'], ['<p>Olá — ação 🎉&nbsp;fim</p>', "<p>Olá — ação 🎉\u{00A0}fim</p>"], true),
        $r['html']
    );
    check(!str_contains($r['html'], '&atilde;') && !str_contains($r['html'], '&#127881;'));
    $r = RichtextSanitizer::clean('Só texto');
    check_same('Só texto', $r['html']);
    check_same([], $r['removed']);
});

test('RichtextSanitizer: acento preservado ao reserializar', function () {
    $r = RichtextSanitizer::clean('<p onclick="x">ação 🎉 — Olá</p>');
    check_same('<p>ação 🎉 — Olá</p>', $r['html']);
});

test('RichtextSanitizer: não escapa do root com </div> solto', function () {
    $r = RichtextSanitizer::clean('</div><script>alert(1)</script><p>a</p>');
    check(!str_contains($r['html'], 'script'), $r['html']);
});

test('RichtextSanitizer: span solto vira só o texto', function () {
    $r = RichtextSanitizer::clean('<span>texto</span>');
    check_same('texto', $r['html']);
});

test('RichtextSanitizer: payloads em que o libxml e o navegador divergem não passam', function () {
    $deep = str_repeat('<b>', 300) . '<img src=x onerror=alert(1)>';
    $payloads = [
        '<img/onerror=alert(1) src=x>',
        '<img src=x /onerror=alert(1)>',
        "<img\fsrc=x\fonerror=alert(1)>",
        "<p>a</p>\0<img src=x onerror=alert(1)>",
        $deep,
        '<a href="javascript&colon;alert(1)">a</a>',
        '<a href="java&Tab;script:alert(1)">a</a>',
        '<a href="java&NewLine;script:alert(1)">a</a>',
        '<p/onclick=alert(1)>a</p>',
        '<html onmouseover=alert(1)><body><p>a</p></body></html>',
        '<p>a</p><a href="/x',
        '<p>a</p><!-- <img src=x onerror=alert(1)>',
        '<p>a</p></p onclick=alert(1)>',
        '<img src="&#x6A;avascript:alert(1)">',
    ];
    foreach ($payloads as $i => $p) {
        $r = RichtextSanitizer::clean($p);
        check(!preg_match('/onerror|onclick|onmouseover|javascript|java&|colon;/i', $r['html']), "#$i: " . $r['html']);
        check($r['removed'] !== [], "#$i removed vazio");
        check(!str_contains($r['html'], "\0") && !str_contains($r['html'], "\f"), "#$i controle");
    }
});

test('RichtextSanitizer: dado de bloco com richtext é limpo; sem declaração, com < perde o atributo', function () {
    $fields = static fn(string $k): array => $k === 'cta' ? [
        ['name' => 'titulo', 'type' => 'text'],
        ['name' => 'texto', 'type' => 'richtext'],
        ['name' => 'itens', 'type' => 'repeater', 'fields' => [['name' => 'corpo', 'type' => 'richtext']]],
        ['type' => 'group', 'fields' => [['name' => 'extra', 'type' => 'richtext']]],
    ] : [];
    $data = json_encode([
        'titulo' => 'a<b', 'texto' => '<p>ok</p><img src=x onerror=alert(1)>',
        'itens' => [['corpo' => '<p onclick="x">i</p>']], 'extra' => '<script>1</script>x',
    ]);
    $html = '<div data-velk-block="cta" data-velk-data="' . htmlspecialchars($data, ENT_QUOTES) . '"></div>';
    $r = RichtextSanitizer::clean($html, $fields);
    check(in_array('data-velk-data', $r['removed'], true));
    check(!preg_match('/onerror|onclick|script/', $r['html']), $r['html']);
    preg_match('/data-velk-data=(["\'])(.*?)\1/', $r['html'], $m);
    $out = json_decode(html_entity_decode($m[2], ENT_QUOTES), true);
    check_same('a<b', $out['titulo']);
    check_same('<p>ok</p><img src="x">', $out['texto']);
    check_same('<p>i</p>', $out['itens'][0]['corpo']);
    check_same('x', $out['extra']);

    $r = RichtextSanitizer::clean($html);
    check_same('<div data-velk-block="cta"></div>', $r['html']);
    check(in_array('data-velk-data', $r['removed'], true));

    $clean = '<div data-velk-block="cta" data-velk-data="{&quot;texto&quot;:&quot;&lt;p&gt;ok&lt;/p&gt;&quot;}"></div>';
    check_same($clean, RichtextSanitizer::clean($clean, $fields)['html']);
});

if (!function_exists('rts_read_blocks')) {
    /** O que o renderer (RichtextBlocks) lê de cada marcador: lista de [tipo, dado]. */
    function rts_read_blocks(string $html): array
    {
        $out = [];
        \Velk\RichtextBlocks::replace($html, static function (string $type, ?array $data) use (&$out): string {
            $out[] = [$type, $data];
            return '';
        });
        return $out;
    }
}

test('RichtextSanitizer: dado de bloco com entidades HTML5 (&LT; &lbrace;) não vira markup no renderer', function () {
    $fields = static fn(string $k): array => [['name' => 'texto', 'type' => 'richtext']];
    $payloads = [
        '<div data-velk-block="cta" data-velk-data="{&quot;texto&quot;:&quot;&LT;img src=x onerror=alert(1)&GT;&quot;}"></div>',
        '<div data-velk-block="cta" data-velk-data="&lbrace;&quot;texto&quot;:&quot;&lt;script&gt;1&lt;/script&gt;&quot;&rbrace;"></div>',
    ];
    foreach ($payloads as $i => $p) {
        foreach ([$fields, null] as $j => $closure) {
            $r = RichtextSanitizer::clean($p, $closure);
            check($r['removed'] !== [], "#$i/$j removed vazio");
            foreach (rts_read_blocks($r['html']) as [$type, $data]) {
                $texto = (string) ($data['texto'] ?? '');
                check(!preg_match('/<script|<img[^>]*onerror/i', $texto), "#$i/$j: " . $r['html']);
            }
        }
    }
});

test('RichtextSanitizer: &amp;quot; não muda o formato do JSON entre sanitizador e renderer', function () {
    $fields = static fn(string $k): array => [
        ['name' => 'titulo', 'type' => 'text'],
        ['name' => 'texto', 'type' => 'richtext'],
    ];
    $payloads = [
        // campo richtext
        '<div data-velk-block="cta" data-velk-data="{&quot;texto&quot;:&quot;&amp;quot;,&amp;quot;zz&amp;quot;:&amp;quot;&lt;img src=x onerror=alert(1)&gt;&quot;}"></div>',
        // campo de texto declarado
        '<div data-velk-block="cta" data-velk-data="{&quot;titulo&quot;:&quot;&amp;quot;,&amp;quot;texto&amp;quot;:&amp;quot;&lt;img src=x onerror=alert(1)&gt;&quot;}"></div>',
        // chave duplicada
        '<div data-velk-block="cta" data-velk-data="{&quot;texto&quot;:&quot;a&amp;quot;,&amp;quot;texto&amp;quot;:&amp;quot;&lt;img src=x onerror=alert(1)&gt;&quot;}"></div>',
    ];
    foreach ($payloads as $i => $p) {
        foreach ([$fields, null] as $j => $closure) {
            $r = RichtextSanitizer::clean($p, $closure);
            // Com o campo de texto declarado o `<` fica num texto que sai escapado:
            // passar igual é certo, desde que o renderer leia o mesmo JSON.
            check($r['removed'] !== [] || ($i === 1 && $j === 0), "#$i/$j passou igual");
            $read = rts_read_blocks($r['html']);
            check_same(1, count($read), "#$i/$j");
            $data = $read[0][1] ?? [];
            check(!array_key_exists('zz', (array) $data), "#$i/$j chave zz");
            // O richtext sai limpo; o campo de texto é escapado na saída.
            check(!preg_match('/onerror/i', (string) ($data['texto'] ?? '')), "#$i/$j: " . $r['html']);
            check_same(['titulo', 'texto'] === array_keys((array) $data) ? false : true, true, "#$i/$j chaves");
        }
    }
    // O que o renderer lê é exatamente o dado validado e limpo.
    $r = RichtextSanitizer::clean($payloads[0], $fields);
    check_same(
        ['texto' => '","zz":"<img src="x">'],
        rts_read_blocks($r['html'])[0][1]
    );
    // Reescrever o HTML em volta não muda o dado: `&quot;` literal continua literal.
    $r = RichtextSanitizer::clean('<span>x</span><div data-velk-block="cta" data-velk-data="{&quot;titulo&quot;:&quot;&amp;quot;&amp;amp;&quot;}"></div>', $fields);
    check(in_array('span', $r['removed'], true));
    check_same(['titulo' => '&quot;&amp;'], rts_read_blocks($r['html'])[0][1]);
});

test('RichtextSanitizer: marcador canônico só passa igual se o renderer lê o mesmo que o libxml', function () {
    $ok = '<div data-velk-block="cta" data-velk-data="{&quot;a&quot;:1}"></div>';
    check_same($ok, RichtextSanitizer::clean($ok)['html']);
    check_same(['a' => 1], rts_read_blocks($ok)[0][1]);
});

test('RichtextSanitizer: bloco não declarado com < no dado perde o dado, mesmo com closure', function () {
    $none = static fn(string $k): array => [];
    $p = '<div data-velk-block="nope" data-velk-data="{&quot;texto&quot;:&quot;&lt;img src=x onerror=1&gt;&quot;}"></div>';
    $r = RichtextSanitizer::clean($p, $none);
    check_same('<div data-velk-block="nope"></div>', $r['html']);
    check(in_array('data-velk-data', $r['removed'], true));
});

test('RichtextSanitizer: escape JSON de < e > no dado de bloco sem declaração não vira markup no renderer', function () {
    $bs = chr(92); // a barra invertida literal do escape JSON
    $img = $bs . 'u003cimg src=x onerror=alert(1)' . $bs . 'u003e';
    $up = $bs . 'u003Cimg src=x onerror=alert(1)' . $bs . 'u003E';
    $fields = static fn(string $k): array => $k === 'cta' ? [['name' => 'texto', 'type' => 'richtext']] : [];
    $payloads = [
        // valor
        '<div data-velk-block="cta" data-velk-data="{&quot;texto&quot;:&quot;' . $img . '&quot;}"></div>',
        '<div data-velk-block="cta" data-velk-data="{&quot;texto&quot;:&quot;' . $up . '&quot;}"></div>',
        // chave
        '<div data-velk-block="cta" data-velk-data="{&quot;' . $img . '&quot;:1}"></div>',
        // fundo
        '<div data-velk-block="cta" data-velk-data="{&quot;a&quot;:{&quot;b&quot;:[&quot;' . $img . '&quot;]}}"></div>',
        // não é objeto
        '<div data-velk-block="cta" data-velk-data="[&quot;' . $img . '&quot;]"></div>',
    ];
    foreach ($payloads as $i => $p) {
        // sem closure; com closure e bloco não declarado
        foreach ([[null, $p], [$fields, str_replace('"cta"', '"zzz"', $p)]] as $j => [$closure, $in]) {
            $r = RichtextSanitizer::clean($in, $closure);
            check(in_array('data-velk-data', $r['removed'], true), "#$i/$j passou: " . $r['html']);
            foreach (rts_read_blocks($r['html']) as [, $data]) {
                check(!str_contains((string) json_encode($data, JSON_UNESCAPED_SLASHES), '<img'), "#$i/$j: " . $r['html']);
            }
        }
    }
    // Com o bloco declarado, o richtext com escape JSON é limpo.
    $r = RichtextSanitizer::clean($payloads[0], $fields);
    check(in_array('data-velk-data', $r['removed'], true));
    check_same(['texto' => '<img src="x">'], rts_read_blocks($r['html'])[0][1]);
    // Escape sem `<` continua passando igual.
    $ok = '<div data-velk-block="cta" data-velk-data="{&quot;texto&quot;:&quot;' . $bs . 'u00e1&quot;}"></div>';
    check_same(['html' => $ok, 'removed' => []], RichtextSanitizer::clean($ok));
});

test('RichtextSanitizer: chave não declarada com < no dado de bloco declarado sai', function () {
    $bs = chr(92);
    $fields = static fn(string $k): array => $k === 'cta' ? [
        ['name' => 'titulo', 'type' => 'text'],
        ['name' => 'itens', 'type' => 'repeater', 'fields' => [['name' => 'corpo', 'type' => 'richtext']]],
    ] : [];
    $data = '{&quot;titulo&quot;:&quot;a&lt;b&quot;,&quot;outro&quot;:&quot;ok&quot;,'
        . '&quot;texto&quot;:&quot;' . $bs . 'u003cimg src=x onerror=1' . $bs . 'u003e&quot;,'
        . '&quot;cru&quot;:&quot;&lt;img src=x onerror=1&gt;&quot;,'
        . '&quot;itens&quot;:[{&quot;corpo&quot;:&quot;i&quot;,&quot;solto&quot;:&quot;&lt;img src=x onerror=1&gt;&quot;}]}';
    $r = RichtextSanitizer::clean('<div data-velk-block="cta" data-velk-data="' . $data . '"></div>', $fields);
    check(in_array('data-velk-data', $r['removed'], true), $r['html']);
    // O campo de texto declarado fica (sai escapado no tema); o não declarado
    // sem `<` fica; o não declarado com `<` sai, em qualquer nível.
    check_same(
        ['titulo' => 'a<b', 'outro' => 'ok', 'itens' => [['corpo' => 'i']]],
        rts_read_blocks($r['html'])[0][1]
    );
    // Chave não declarada sem `<`: passa igual.
    $ok = '<div data-velk-block="cta" data-velk-data="{&quot;titulo&quot;:&quot;t&quot;,&quot;outro&quot;:&quot;ok&quot;}"></div>';
    check_same(['html' => $ok, 'removed' => []], RichtextSanitizer::clean($ok, $fields));
});

test('RichtextSanitizer: `<` solto é texto, como no navegador: nada se perde e não há aviso', function () {
    foreach ([
        'preço < 100 reais' => 'preço &lt; 100 reais',
        '<p>2 < 3 e 5 > 4</p>' => '<p>2 &lt; 3 e 5 > 4</p>',
        '<p>a <3 b</p><p>x <- y</p>' => '<p>a &lt;3 b</p><p>x &lt;- y</p>',
        '<p>fim <</p>' => '<p>fim &lt;</p>',
        '<p>a <é b</p>' => '<p>a &lt;é b</p>',
        '<p>a << b</p>' => '<p>a &lt;&lt; b</p>',
    ] as $in => $out) {
        $r = RichtextSanitizer::clean($in);
        check_same($out, $r['html']);
        check_same([], $r['removed'], $in);
        check_same(['html' => $out, 'removed' => []], RichtextSanitizer::clean($out), 'estável');
    }
    // Junto de algo perigoso, o texto fica e o perigoso sai.
    $r = RichtextSanitizer::clean('<p>1 < 2<script>x</script><img src=x onerror=alert(1)></p>');
    check_same('<p>1 &lt; 2<img src="x"></p>', $r['html']);
    $r = RichtextSanitizer::clean('<<img src=x onerror=alert(1)>');
    check(!str_contains($r['html'], 'onerror'), $r['html']);
    check(str_contains($r['html'], '&lt;'), $r['html']);
});

test('RichtextSanitizer: `<` solto no richtext de um bloco também vira texto, sem aviso, e não abre tag na página', function () {
    $fields = fn(string $k): array => [
        ['name' => 'a', 'type' => 'richtext'],
        ['name' => 'b', 'type' => 'text'],
        ['name' => 'rows', 'type' => 'repeater', 'fields' => [['name' => 'r', 'type' => 'richtext']]],
    ];
    $block = fn(array $data): string => '<p>x</p><div data-velk-block="cta" data-velk-data="'
        . htmlspecialchars(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') . '"></div>';
    $data = ['a' => 'x <', 'b' => 'img src=x onerror=alert(1) ', 'rows' => [['r' => '<p>a < b</p>'], ['r' => 'y <']]];
    $r = RichtextSanitizer::clean($block($data), $fields);
    check_same([], $r['removed'], 'nada se perdeu');
    $read = rts_read_blocks($r['html']);
    check_same('x &lt;', $read[0][1]['a']);
    check_same('img src=x onerror=alert(1) ', $read[0][1]['b']);
    check_same([['r' => '<p>a &lt; b</p>'], ['r' => 'y &lt;']], $read[0][1]['rows']);
    check_same(['html' => $r['html'], 'removed' => []], RichtextSanitizer::clean($r['html'], $fields), 'estável');

    // Com algo perdido, o aviso sai.
    $r = RichtextSanitizer::clean($block(['a' => '1 < 2<script>x</script>']), $fields);
    check_same(['data-velk-data'], $r['removed']);
    check_same('1 &lt; 2', rts_read_blocks($r['html'])[0][1]['a']);

    // O HTML em volta fora da forma canônica continua acusado.
    $r = RichtextSanitizer::clean('<P>z</P>' . $block(['a' => 'x <']), $fields);
    check_same(['malformed'], $r['removed']);
    check_same('x &lt;', rts_read_blocks($r['html'])[0][1]['a']);
});

test('RichtextSanitizer: start/type de <ol> e a classe de linguagem do <code> só passam com valor válido e na tag certa', function () {
    foreach ([
        '<ol start="x"><li><p>a</p></li></ol>' => ['<ol><li><p>a</p></li></ol>', 'start'],
        '<ol start="3 onload=x"><li><p>a</p></li></ol>' => ['<ol><li><p>a</p></li></ol>', 'start'],
        '<ol type="disc"><li><p>a</p></li></ol>' => ['<ol><li><p>a</p></li></ol>', 'type'],
        '<ul start="3"><li><p>a</p></li></ul>' => ['<ul><li><p>a</p></li></ul>', 'start'],
        '<pre><code class="destaque">x</code></pre>' => ['<pre><code>x</code></pre>', 'class'],
        '<pre><code class="language-php outra">x</code></pre>' => ['<pre><code>x</code></pre>', 'class'],
        '<p class="language-php">x</p>' => ['<p>x</p>', 'class'],
        '<pre class="language-php"><code>x</code></pre>' => ['<pre><code>x</code></pre>', 'class'],
    ] as $in => [$out, $what]) {
        $r = RichtextSanitizer::clean($in);
        check_same($out, $r['html'], $in);
        check(in_array($what, $r['removed'], true), $in . ' => ' . json_encode($r['removed']));
    }
});

test('RichtextSanitizer: não depende de truque de codificação do libxml — nenhum nó injetado, UTF-8 intacto na reescrita', function () {
    // HTML fora da forma do editor (aspas simples): é reescrito pelo libxml.
    $r = RichtextSanitizer::clean("<p title='x'>Olá — ação, coração 🎉 “aspas” ñ 日本語</p><p>fim\u{00A0}aqui</p>");
    check_same(['title'], $r['removed'], 'só o atributo sai; nada de "comment" ou "node" de um nó nosso');
    check(str_contains($r['html'], '<p>Olá — ação, coração 🎉 “aspas” ñ 日本語</p>'), $r['html']);
    check(!preg_match('/&(#\d+|#x[0-9a-f]+|[a-z]+tilde|ccedil|aacute|mdash);/i', $r['html']), 'acento não vira entidade: ' . $r['html']);
    check(preg_match('/fim(\x{00A0}|&nbsp;)aqui/u', $r['html']) === 1, $r['html']);
    check(!str_contains($r['html'], 'xml') && !str_contains($r['html'], '__velk_root'), $r['html']);

    // Acento em valor de atributo e entidade numérica escrita pelo cliente.
    $r = RichtextSanitizer::clean("<p><img src='/uploads/a.png' alt='ação &#233; &amp;#233;'></p>");
    check_same('<p><img src="/uploads/a.png" alt="ação é &amp;#233;"></p>', $r['html']);

    // Uma instrução de processamento do cliente no nível do documento sai, com aviso.
    $r = RichtextSanitizer::clean('<p>a</p></div><?php echo 1; ?><p>b</p>');
    check(!str_contains($r['html'], '<?') && !str_contains($r['html'], 'php'), $r['html']);
    check($r['removed'] !== [], 'avisa');

    // UTF-8 inválido não passa igual nem quebra a análise.
    $r = RichtextSanitizer::clean("<p>a\xC3(b</p>");
    check($r['removed'] !== [], 'UTF-8 inválido não é a forma do editor');
    check(mb_check_encoding($r['html'], 'UTF-8'), 'a saída é UTF-8 válido');
    check(str_contains($r['html'], '<p>a') && str_contains($r['html'], 'b</p>'), $r['html']);
});

test('RichtextSanitizer: elementos de texto cru (xmp, plaintext, noembed, noframes, title, textarea) saem com o conteúdo', function () {
    // No libxml 2.14+ o conteúdo deles vira uma seção CDATA, que o
    // serializador escreve SEM escapar: desembrulhados, o `<script>` de
    // dentro sairia ativo. Saem inteiros, em qualquer versão.
    $payload = '<img src=x onerror=alert(1)><script>alert(2)</script><a href="javascript:alert(3)">k</a>';
    foreach (['xmp', 'plaintext', 'noembed', 'noframes', 'title', 'textarea'] as $tag) {
        $r = RichtextSanitizer::clean("<p>antes</p><{$tag}>{$payload}</{$tag}>");
        check_same('<p>antes</p>', $r['html'], "{$tag} fechado");
        check_same(true, in_array($tag, $r['removed'], true), "{$tag} no aviso");

        // Sem fechar: engole o resto (inclusive o nosso invólucro).
        $r = RichtextSanitizer::clean("<p>antes</p><{$tag}>{$payload}");
        check_same('<p>antes</p>', $r['html'], "{$tag} aberto");

        $r = RichtextSanitizer::clean("<blockquote><p>a<{$tag}>{$payload}</{$tag}>b</p></blockquote>");
        check_same(false, str_contains($r['html'], 'alert'), "{$tag} aninhado não deixa nada do conteúdo");
        check_same(false, str_contains($r['html'], '</div>'), "{$tag} aninhado não vaza o invólucro");
    }
});

test('RichtextSanitizer: uma seção CDATA no DOM nunca sobrevive (o serializador a escreveria crua)', function () {
    $dom = new \DOMDocument();
    $root = $dom->appendChild($dom->createElement('div'));
    $p = $root->appendChild($dom->createElement('p'));
    $p->appendChild($dom->createTextNode('texto '));
    $p->appendChild($dom->createCDATASection('<script>alert(1)</script>'));

    $removed = [];
    $walk = new \ReflectionMethod(RichtextSanitizer::class, 'walk');
    $walk->invokeArgs(null, [$root, &$removed, null]);

    check_same('<p>texto </p>', $dom->saveHTML($p));
    check_same(['node'], $removed);
});

test('RichtextSanitizer: os rótulos do aviso são nomes curtos — sem marcação, sem entidade', function () {
    // No libxml 2.14+ o nome de uma tag vai até o `>`: sem isto, o aviso
    // devolveria um pedaço arbitrário do HTML enviado.
    $inputs = [
        '<pé onclick="x()">oi</pé>',
        "<a\u{00A0}href=\"javascript:alert(1)\">x</a>",
        '<p é="1" ção>x</p>',
        '<' . str_repeat('a', 300) . '>x',
        '<x"y\'z<w onload=1>x',
    ];
    foreach ($inputs as $in) {
        $r = RichtextSanitizer::clean($in);
        check_same(true, $r['removed'] !== [], "algo foi removido de {$in}");
        foreach ($r['removed'] as $label) {
            check_same(1, preg_match('/^[\p{L}\p{N}:_.#-]{1,40}\z/u', $label), "rótulo {$label}");
        }
        check_same(false, str_contains($r['html'], 'javascript:'), 'sem javascript:');
        check_same(0, preg_match('/\son[a-z]+\s*=/i', $r['html']), 'sem on*=');
    }
});

test('RichtextSanitizer: a saída, relida por um parser HTML5, só tem o que é permitido', function () {
    // Dom\HTMLDocument (PHP 8.4+) lê HTML como o navegador. Onde ele não
    // existe, o teste não tem o que comparar.
    if (!class_exists(\Dom\HTMLDocument::class)) {
        return;
    }
    $allowed = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'hr', 'br',
        'strong', 'b', 'em', 'i', 's', 'strike', 'a', 'figure', 'figcaption', 'img', 'table', 'colgroup', 'col',
        'thead', 'tbody', 'tr', 'th', 'td', 'div'];
    $payload = '<img src=x onerror=alert(1)><script>alert(2)</script><a href="javascript:alert(3)">k</a>';
    $inputs = [
        '<![CDATA[' . $payload . ']]>', '<!--' . $payload . '-->', '<!-->' . $payload . '-->', '<?xml ' . $payload . ' ?>',
        '<svg><style>' . $payload . '</style></svg>', '<math><mtext><table><mglyph><style>' . $payload . '</style>',
        '<noscript><p title="</noscript>' . $payload . '">', '<p title="</p>' . $payload . '">x</p>',
        '<select><option>' . $payload . '</option></select>', '<table><td>' . $payload . '</td><xmp>' . $payload . '</table>',
        '<div data-velk-block="cta" data-velk-data="{}">' . $payload . '</div>', "<p>a\u{00A0}<x\u{00A0}y>" . $payload . '</p>',
        '<a href="https://a.com" target="_blank" rel="noopener" onclick="x()">ok</a><ol start="3" type="a" onload="x()"><li>1</li></ol>',
    ];
    foreach (['xmp', 'plaintext', 'noembed', 'noframes', 'listing', 'title', 'textarea', 'noscript', 'iframe', 'style',
        'script', 'template', 'pre', 'code', 'comment', 'nobr', 'frameset', 'head', 'body', 'html', 'option', 'object',
        'embed', 'applet', 'marquee', 'details', 'video', 'audio', 'form', 'button', 'base', 'link', 'meta'] as $tag) {
        $inputs[] = "<{$tag}>{$payload}</{$tag}>";
        $inputs[] = "<p>a</p><{$tag}>{$payload}";
        $inputs[] = "<p><{$tag}><{$tag}>{$payload}</{$tag}></p>";
    }
    foreach ($inputs as $in) {
        $out = RichtextSanitizer::clean($in)['html'];
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $out . '</body></html>', LIBXML_NOERROR);
        foreach ($doc->body->getElementsByTagName('*') as $el) {
            $tag = strtolower($el->localName);
            check_same(true, in_array($tag, $allowed, true), "tag <{$tag}> na saída de {$in}");
            foreach ($el->attributes as $attr) {
                check_same(0, preg_match('/^on/i', $attr->name), "atributo {$attr->name} na saída de {$in}");
                if (in_array($attr->name, ['href', 'src'], true)) {
                    check_same(0, preg_match('/^\s*(javascript|data|vbscript):/i', $attr->value), "{$attr->name} na saída de {$in}");
                }
            }
        }
    }
});
