<?php

declare(strict_types=1);

use Velk\Services\MediaService;

require_once dirname(__DIR__, 2) . '/core/helpers.php';

/** Helper: sanitiza e devolve string (falha o teste se virar null). */
if (!function_exists('sanitize_svg')) {
    function sanitize_svg(string $svg): string
    {
        $out = MediaService::sanitizeSvgMarkup($svg);
        return $out ?? '__NULL__';
    }
}

test('svg: <script> minúsculo é removido (comportamento base)', function () {
    $out = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    check(!str_contains($out, 'alert(1)'), 'script minúsculo removido');
    check(stripos($out, '<script') === false, 'sem tag script');
});

test('svg: <SCRIPT> MAIÚSCULO/misto é removido (o bug corrigido)', function () {
    $up = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><SCRIPT>alert(1)</SCRIPT></svg>');
    check(stripos($up, 'script') === false, 'SCRIPT maiúsculo removido');
    check(!str_contains($up, 'alert(1)'), 'payload some');

    $mixed = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><ScRiPt>alert(1)</ScRiPt></svg>');
    check(stripos($mixed, 'script') === false, 'ScRiPt misto removido');
});

test('svg: <FOREIGNOBJECT> maiúsculo é removido', function () {
    $out = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><FOREIGNOBJECT><body>x</body></FOREIGNOBJECT></svg>');
    check(stripos($out, 'foreignobject') === false, 'foreignObject removido em qualquer caso');
});

test('svg: <style> perigoso é removido; <style> com CSS legítimo é preservado', function () {
    // Conteúdo perigoso (javascript: no CSS) → elemento removido inteiro.
    $bad = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><style>*{x:url("javascript:alert(1)")}</style><rect/></svg>');
    check(stripos($bad, '<style') === false, 'style com javascript: removido');
    check(!str_contains($bad, 'javascript:alert(1)'), 'CSS malicioso some');
    // @import (fetch externo) e expression() (mesmo maiúsculo) também derrubam o <style>.
    check(stripos(sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><style>@import url(//evil/x.css);</style></svg>'), '<style') === false, '@import removido');
    check(stripos(sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><STYLE>a{width:expression(alert(1))}</STYLE></svg>'), 'style') === false, 'expression() maiúsculo removido');
    // CSS legítimo (fill/stroke — caso Figma/Illustrator) é PRESERVADO.
    $ok = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><style>.cls-1{fill:#f00;stroke:#00f}</style><rect class="cls-1"/></svg>');
    check(stripos($ok, '<style') !== false, 'style com CSS legítimo preservado');
    check(str_contains($ok, 'fill:#f00'), 'declarações de cor preservadas');
});

test('svg: atributos on* e href javascript: continuam stripados; SVG limpo sobrevive', function () {
    $out = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><rect onload="alert(1)"/><a href="javascript:alert(1)">x</a></svg>');
    check(stripos($out, 'onload') === false, 'onload stripado');
    check(!str_contains($out, 'javascript:alert(1)'), 'href javascript: stripado');

    $clean = MediaService::sanitizeSvgMarkup('<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10" fill="#f00"/></svg>');
    check($clean !== null, 'SVG limpo não é rejeitado');
    check(str_contains($clean, '<rect'), 'conteúdo legítimo preservado');
    check(str_contains($clean, 'fill="#f00"') || str_contains($clean, "fill=\"#f00\""), 'atributos legítimos preservados');
});

test('svg: markup não-parseável vira null (upload rejeitado)', function () {
    check_same(null, MediaService::sanitizeSvgMarkup('isto não é xml <<<'));
    check_same(null, MediaService::sanitizeSvgMarkup(''));
});

test('svg: esquema de URL disfarçado com tab ou quebra de linha também cai', function () {
    foreach (["java&#9;script:alert(1)", "java&#10;script:alert(1)", " &#13;javascript:alert(1)", "vb&#9;script:x", "da&#9;ta:text/html,x"] as $url) {
        $out = sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><a href="' . $url . '" xlink:href="' . $url . '"><rect/></a></svg>');
        check(!str_contains($out, 'href='), $url . ' → ' . $out);
    }
});

test('svg: animação que troca o href é removida; a que muda a aparência fica', function () {
    $svg = static fn(string $anim): string => sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><a><rect/>' . $anim . '</a></svg>');
    foreach (['<animate attributeName="href" values="javascript:alert(1)"/>', '<animate attributeName="xlink:href" to="javascript:alert(1)"/>',
              '<ANIMATE attributeName=" HREF " from="javascript:alert(1)"/>', '<animateTransform attributeName="href" to="x"/>'] as $anim) {
        check(stripos($svg($anim), 'animate') === false, $anim);
    }
    check(str_contains($svg('<animate attributeName="opacity" from="0" to="1" dur="1s"/>'), 'attributeName="opacity"'));
    check(str_contains($svg('<animateTransform attributeName="transform" type="rotate" to="360" dur="1s"/>'), 'attributeName="transform"'));
});

test('svg: foto embutida em <image> continua; outro data: não', function () {
    $svg = static fn(string $tag): string => sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">' . $tag . '</svg>');
    foreach (['png', 'jpeg', 'jpg', 'gif', 'webp'] as $type) {
        $data = "data:image/{$type};base64,AAAA";
        check(str_contains($svg('<image href="' . $data . '"/>'), $data), $type);
        check(str_contains($svg('<image xlink:href="' . $data . '"/>'), $data), "xlink {$type}");
    }
    foreach (['<image href="data:image/svg+xml;base64,AAAA"/>', '<image href="data:text/html,x"/>', '<a href="data:image/png;base64,AAAA"><rect/></a>', '<use href="data:image/png;base64,AAAA#a"/>'] as $tag) {
        check(!str_contains($svg($tag), 'data:'), $tag);
    }
});

test('svg: links e referências normais ficam', function () {
    foreach (['#recorte', 'https://site.com/x', '/contato', 'mailto:a@b.co'] as $url) {
        check(str_contains(sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><a href="' . $url . '"><rect/></a></svg>'), 'href="' . $url . '"'), $url);
    }
});

test('svg: folha de estilo por instrução de processamento é removida', function () {
    $out = sanitize_svg('<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="data:text/xml,x"?><svg xmlns="http://www.w3.org/2000/svg"><?php echo 1 ?><rect/></svg>');
    check(!str_contains($out, 'xml-stylesheet') && !str_contains($out, '<?php'), $out);
    check(str_contains($out, '<rect'));
});

test('svg: CSS com o nome escrito em códigos também é reconhecido', function () {
    foreach (['@\\69mport url(//evil/x.css);', '@\\000069 mport url(//evil/x.css);', 'a{x:url(java\\73 cript:alert(1))}'] as $css) {
        check(stripos(sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><style>' . $css . '</style><rect/></svg>'), '<style') === false, $css);
        check(stripos(sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><rect style="' . $css . '"/></svg>'), 'style=') === false || str_starts_with($css, '@'), $css);
    }
});
