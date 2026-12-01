<?php

declare(strict_types=1);

namespace Velk;

/**
 * Limpa o HTML de um campo richtext que chega por fora do editor (a API).
 *
 * Deixa passar só o que o editor do painel gera: StarterKit, Link, Figure, o
 * bloco do tema (`<div data-velk-block>`) e Table. O que sai é listado em
 * `removed`. Quando nada sai, o HTML volta byte a byte — só se reserializa
 * quando algo foi removido, e é isso que garante que o que o editor produz
 * passa igual.
 */
final class RichtextSanitizer
{
    private const ALLOWED_TAGS = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote',
        'pre', 'code', 'hr', 'br', 'strong', 'b', 'em', 'i', 's', 'strike', 'a',
        'figure', 'figcaption', 'img', 'table', 'colgroup', 'col', 'thead',
        'tbody', 'tr', 'th', 'td', 'div',
    ];

    /**
     * Saem com o conteúdo; as demais tags fora da lista são desembrulhadas.
     * `xmp`, `plaintext`, `noembed` e `noframes` são texto cru: no libxml
     * 2.14+ o conteúdo deles é uma seção CDATA, que o serializador escreve
     * sem escapar — desembrulhados, um `<script>` de dentro sairia ativo.
     * `title`, como `textarea`, engole o resto do HTML quando não é fechado.
     */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript',
        'svg', 'math', 'form', 'input', 'button', 'textarea', 'select', 'link',
        'meta', 'base', 'xmp', 'plaintext', 'noembed', 'noframes', 'title',
    ];

    private const ATTRS = [
        'a' => ['href', 'target', 'rel'],
        // OrderedList e CodeBlock do StarterKit: a lista que começa em outro
        // número (ou usa letras) e a linguagem do bloco de código.
        'ol' => ['start', 'type'],
        'code' => ['class'],
        'img' => ['src', 'alt'],
        'th' => ['colspan', 'rowspan', 'colwidth'],
        'td' => ['colspan', 'rowspan', 'colwidth'],
        'table' => ['style'],
        'col' => ['style'],
        'div' => ['data-velk-block', 'data-velk-data', 'data-velk-inner'],
    ];

    /** O mapa do mb_encode_numericentity: tudo de U+0080 para cima. */
    private const NON_ASCII = [0x80, 0x10FFFF, 0, 0x1FFFFF];

    private const STYLE_DECL = '/^\s*(min-)?width:\s*\d+(\.\d+)?px\s*$/i';

    /**
     * Os únicos valores de `rel` que passam. `opener` (com `target=_blank`)
     * devolveria à página aberta o acesso à aba de origem (tabnabbing).
     */
    private const REL_TOKENS = ['noopener', 'noreferrer', 'nofollow', 'ugc', 'sponsored'];

    /** Os valores de `<ol type>` que o HTML define. */
    private const OL_TYPES = ['1', 'a', 'A', 'i', 'I'];

    /** `<code class="language-php">`: a única classe que o editor grava. */
    private const CODE_CLASS = '/^language-[A-Za-z0-9_+#.\-]{1,40}\z/';

    /**
     * @param ?\Closure $blockFields fn(string $key): array — os campos declarados
     *        do bloco do tema; sem ele, o dado de um bloco com `<` não passa.
     * @return array{html: string, removed: list<string>}
     */
    public static function clean(string $html, ?\Closure $blockFields = null): array
    {
        if (trim($html) === '') {
            return ['html' => $html, 'removed' => []];
        }

        // Um `<` que não abre tag (`preço < 100`) é texto para o navegador; o
        // libxml engoliria o resto. Vira `&lt;`, que os dois leem igual.
        $raw = $html;
        $validUtf8 = mb_check_encoding($html, 'UTF-8');
        if (!$validUtf8) {
            $html = mb_scrub($html, 'UTF-8');
        }
        $html = (string) preg_replace('~<(?![A-Za-z/!?])~', '&lt;', $html);

        // O libxml só recebe ASCII: tudo acima vai como referência numérica,
        // que toda versão dele decodifica igual. Assim a análise não depende
        // de como cada versão descobre a codificação (o truque do
        // `<?xml encoding="UTF-8">` muda de uma para outra) nem de um nó
        // nosso no documento.
        $source = mb_encode_numericentity($html, self::NON_ASCII, 'UTF-8');

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadHTML(
            '<div id="__velk_root">' . $source . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $loaded ? $dom->getElementById('__velk_root') : null;
        if ($root === null) {
            // Não deu para analisar: nada de HTML passa.
            return ['html' => htmlspecialchars(strip_tags($raw), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'removed' => ['unparseable']];
        }

        // Um `</div>` solto no HTML fecha o root e o resto vai para o nível do
        // documento: limpamos tudo o que está no documento, não só o root.
        // Um DOCTYPE não é conteúdo (e o libxml pode pôr o dele): sai sem aviso.
        foreach (iterator_to_array($dom->childNodes) as $top) {
            if ($top instanceof \DOMDocumentType) {
                $dom->removeChild($top);
            }
        }
        $removed = [];
        $markers = self::markers($dom);
        self::walk($dom, $removed, $blockFields, $root);

        if ($removed === []) {
            // O libxml não viu nada de errado, mas ele não lê HTML como o
            // navegador (`<img/onerror=…>`, NUL, profundidade, entidades). Só
            // passa igual o que é provadamente a forma canônica do editor.
            if (!$validUtf8 || !self::isCanonical($html, $markers)) {
                $removed[] = 'malformed';
            } elseif (self::markers($dom) === $markers) {
                return ['html' => $html, 'removed' => []];
            }
            // Canônico, mas o richtext de um bloco foi reescrito sem perder
            // nada (um `<` solto): serializa, sem aviso.
        }

        // O libxml deixa `&` solto em atributo quando parece uma entidade
        // (`&quot;` literal sairia como `&quot;`, e o renderer leria `"`).
        // O dado do bloco vai por token e é escapado aqui, para o renderer
        // ler exatamente o JSON validado.
        $tokens = [];
        $nonce = bin2hex(random_bytes(6));
        foreach ($dom->getElementsByTagName('div') as $div) {
            if ($div->hasAttribute('data-velk-block') && $div->hasAttribute('data-velk-data')) {
                $token = 'velk_data_' . $nonce . '_' . count($tokens);
                $tokens['data-velk-data="' . $token . '"'] = 'data-velk-data="'
                    . htmlspecialchars($div->getAttribute('data-velk-data'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                $div->setAttribute('data-velk-data', $token);
            }
        }

        $out = '';
        foreach ($dom->childNodes as $top) {
            foreach ($top === $root ? $root->childNodes : [$top] as $child) {
                $out .= $dom->saveHTML($child);
            }
        }
        // Se alguma versão do libxml devolver o não-ASCII como referência
        // numérica, ele volta a ser texto (acima de U+007F não há marcação).
        $out = mb_decode_numericentity(strtr($out, $tokens), self::NON_ASCII, 'UTF-8');
        return ['html' => $out, 'removed' => self::labels($removed)];
    }

    /**
     * Os rótulos do aviso: nomes de tag e de atributo vêm do HTML enviado (no
     * libxml 2.14+ um nome de tag vai até o `>`), então saem só com letras,
     * dígitos e `:_.#-`, com no máximo 40 caracteres.
     *
     * @param list<string> $removed
     * @return list<string>
     */
    private static function labels(array $removed): array
    {
        $labels = [];
        foreach ($removed as $label) {
            $label = mb_decode_numericentity($label, self::NON_ASCII, 'UTF-8');
            $label = (string) preg_replace('/[^\p{L}\p{N}:_.#-]/u', '', mb_scrub($label, 'UTF-8'));
            $labels[] = $label === '' ? 'node' : mb_substr($label, 0, 40, 'UTF-8');
        }
        return array_values(array_unique($labels));
    }

    /** @param list<string> $removed */
    private static function walk(\DOMNode $parent, array &$removed, ?\Closure $blockFields, ?\DOMElement $wrapper = null): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof \DOMElement) {
                if ($node === $wrapper) {
                    self::walk($node, $removed, $blockFields);
                    continue;
                }
                $tag = strtolower($node->localName ?? $node->nodeName);

                if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                    $removed[] = $tag;
                    $parent->removeChild($node);
                    continue;
                }

                self::walk($node, $removed, $blockFields);

                $marker = $tag === 'div' && $node->hasAttribute('data-velk-block');
                if (!in_array($tag, self::ALLOWED_TAGS, true) || ($tag === 'div' && !$marker)) {
                    $removed[] = $tag;
                    while ($node->firstChild !== null) {
                        $parent->insertBefore($node->firstChild, $node);
                    }
                    $parent->removeChild($node);
                    continue;
                }

                self::cleanAttributes($node, $tag, $removed, $blockFields);
            } elseif ($node instanceof \DOMText && !$node instanceof \DOMCdataSection) {
                continue;
            } else {
                // Comentário, instrução de processamento, CDATA... A seção
                // CDATA é um DOMText, mas o serializador a escreve crua.
                $removed[] = $node instanceof \DOMComment ? 'comment' : 'node';
                $parent->removeChild($node);
            }
        }
    }

    /** @param list<string> $removed */
    private static function cleanAttributes(\DOMElement $el, string $tag, array &$removed, ?\Closure $blockFields): void
    {
        $allowed = self::ATTRS[$tag] ?? [];
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            $value = $attr->nodeValue ?? '';
            $reason = null;

            if (!in_array($name, $allowed, true)) {
                $reason = $name;
            } elseif ($name === 'href' && !is_safe_url(self::decode($value))) {
                $reason = 'href:' . self::scheme($value);
            } elseif ($name === 'src' && (!is_safe_url(self::decode($value)) || self::scheme($value) === 'data')) {
                $reason = 'src:' . self::scheme($value);
            } elseif ($name === 'data-velk-data' && ($new = self::cleanBlockData($el, $value, $blockFields, $removed)) !== $value) {
                if ($new === null) {
                    $reason = 'data-velk-data';
                } else {
                    $el->setAttribute('data-velk-data', $new);
                }
            } elseif ($name === 'target' && $value !== '_blank') {
                $reason = 'target';
            } elseif ($name === 'start' && preg_match('/^-?\d{1,9}\z/', $value) !== 1) {
                $reason = 'start';
            } elseif ($name === 'type' && !in_array($value, self::OL_TYPES, true)) {
                $reason = 'type';
            } elseif ($name === 'class' && preg_match(self::CODE_CLASS, $value) !== 1) {
                $reason = 'class';
            } elseif ($name === 'rel' && ($rel = self::cleanRel($value)) !== $value) {
                // Fica só o que a lista aceita; sem nada, o atributo sai.
                if ($rel === '') {
                    $reason = 'rel';
                } else {
                    $el->setAttribute('rel', $rel);
                    $removed[] = 'rel';
                }
            } elseif ($name === 'style' && !self::safeStyle($value)) {
                $reason = 'style';
            }

            if ($reason !== null) {
                $el->removeAttributeNode($attr);
                $removed[] = $reason;
            }
        }
    }

    /**
     * O `rel` só com os valores de REL_TOKENS, na ordem em que vieram. Igual
     * ao recebido quando todos valem (o HTML do editor passa sem reescrever).
     */
    private static function cleanRel(string $value): string
    {
        $tokens = preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($value, "\x09\x0A\x0C\x0D\x20"), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = array_values(array_filter($tokens, static fn(string $t): bool => in_array(strtolower($t), self::REL_TOKENS, true)));
        return count($kept) === count($tokens) ? $value : implode(' ', $kept);
    }

    /** O navegador decodifica entidades HTML5 que o libxml não conhece (`&colon;`, `&Tab;`). */
    private static function decode(string $v): string
    {
        return html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Limpa o richtext dentro do JSON de um bloco do tema. Devolve o JSON novo,
     * o mesmo se nada mudou, ou null quando o atributo deve sair. Entra em
     * `$removed` só quando algo se perdeu (um `<` solto vira `&lt;` e não conta).
     *
     * @param list<string> $removed
     */
    private static function cleanBlockData(\DOMElement $el, string $json, ?\Closure $blockFields, array &$removed): ?string
    {
        // Vale o invariante: o JSON validado é o que o renderer lê. Aqui é o
        // valor como o libxml o guarda; a passagem sem reescrever só vale se o
        // texto cru decodificado como RichtextBlocks bate com ele (isCanonical).
        $data = json_decode($json, true);
        $defs = $blockFields !== null ? $blockFields((string) $el->getAttribute('data-velk-block')) : [];
        if (!is_array($data) || array_is_list($data) || !is_array($defs) || $defs === []) {
            // Sem as declarações do bloco (ou sem um objeto) não dá para saber
            // quais campos são richtext: dado com `<` não passa.
            return self::hasMarkup($json) ? null : $json;
        }
        $changed = false;
        $lost = false;
        $data = self::cleanLevel($defs, $data, $blockFields, $changed, $lost);
        if (!$changed) {
            return $json;
        }
        if ($lost) {
            $removed[] = 'data-velk-data';
        }
        $out = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $out === false ? null : $out;
    }

    /**
     * O JSON tem `<` depois de decodificado, em chave ou valor, em qualquer
     * profundidade? Olhar o texto não basta: `\u003c` é `<` para o renderer.
     * O que não decodifica não chega ao renderer como dado; vale o texto.
     */
    private static function hasMarkup(string $json): bool
    {
        $data = json_decode($json, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return str_contains($json, '<');
        }
        return self::markupIn($data);
    }

    /** Algum `<` em chave ou valor de um dado já decodificado? */
    private static function markupIn(mixed $data): bool
    {
        $text = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $text === false || str_contains($text, '<');
    }

    /**
     * Um nível do dado de um bloco: os campos declarados são limpos pelo tipo
     * (cleanData) e uma chave não declarada com `<` sai. O renderer não a
     * entrega ao partial (FieldRenderer::collect só pega o declarado), mas
     * ela ficaria guardada até o tema declarar a chave como richtext.
     *
     * @param array<int,mixed>   $defs
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function cleanLevel(array $defs, array $data, \Closure $blockFields, bool &$changed, bool &$lost): array
    {
        $data = self::cleanData($defs, $data, $blockFields, $changed, $lost);
        $declared = self::declaredNames($defs);
        foreach ($data as $key => $value) {
            if (!isset($declared[(string) $key]) && (str_contains((string) $key, '<') || self::markupIn($value))) {
                unset($data[$key]);
                $changed = $lost = true;
            }
        }
        return $data;
    }

    /**
     * Os nomes dos campos de um nível, com group e tabs achatados, como no
     * FieldRenderer::collect.
     *
     * @param array<int,mixed> $defs
     * @return array<string,true>
     */
    private static function declaredNames(array $defs): array
    {
        $names = [];
        foreach ($defs as $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = (string) ($field['type'] ?? 'text');
            if ($type === 'group') {
                $names += self::declaredNames((array) ($field['fields'] ?? []));
            } elseif ($type === 'tabs') {
                foreach ((array) ($field['tabs'] ?? []) as $tab) {
                    if (is_array($tab)) {
                        $names += self::declaredNames((array) ($tab['fields'] ?? []));
                    }
                }
            } elseif (is_scalar($field['name'] ?? null)) {
                $names[(string) $field['name']] = true;
            }
        }
        return $names;
    }

    /**
     * Mesma travessia do FieldRenderer::collect: group e tabs ficam no mesmo
     * nível, repeater e flexible descem por linha.
     *
     * @param array<int,mixed>   $defs
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function cleanData(array $defs, array $data, \Closure $blockFields, bool &$changed, bool &$lost): array
    {
        foreach ($defs as $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = (string) ($field['type'] ?? 'text');
            if ($type === 'group') {
                $data = self::cleanData((array) ($field['fields'] ?? []), $data, $blockFields, $changed, $lost);
                continue;
            }
            if ($type === 'tabs') {
                foreach ((array) ($field['tabs'] ?? []) as $tab) {
                    if (is_array($tab)) {
                        $data = self::cleanData((array) ($tab['fields'] ?? []), $data, $blockFields, $changed, $lost);
                    }
                }
                continue;
            }
            $name = $field['name'] ?? null;
            if (!is_scalar($name) || !array_key_exists((string) $name, $data)) {
                continue;
            }
            $name = (string) $name;
            $value = $data[$name];
            if ($type === 'richtext' && is_string($value)) {
                $r = self::clean($value, $blockFields);
                if ($r['html'] !== $value) {
                    $data[$name] = $r['html'];
                    $changed = true;
                }
                $lost = $lost || $r['removed'] !== [];
            } elseif (($type === 'repeater' || $type === 'flexible') && is_array($value)) {
                foreach ($value as $i => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $sub = (array) ($field['fields'] ?? []);
                    if ($type === 'flexible') {
                        // `_layout` desconhecido: o renderer descarta a linha;
                        // sem campos declarados, só sai o que tem `<`.
                        $layout = ((array) ($field['layouts'] ?? []))[(string) ($row['_layout'] ?? '')] ?? null;
                        $sub = is_array($layout) ? (array) ($layout['fields'] ?? []) : [];
                    }
                    $data[$name][$i] = self::cleanLevel($sub, $row, $blockFields, $changed, $lost);
                }
            }
        }
        return $data;
    }

    /**
     * A forma canônica que o editor grava: tags minúsculas da lista, atributos
     * permitidos com aspas duplas e um espaço entre eles, sem comentário, sem
     * byte de controle, aninhamento raso e tudo fechado. É o que o libxml e o
     * navegador leem igual. Os marcadores de bloco, lidos do texto cru como o
     * RichtextBlocks lê, têm de dar exatamente o que o libxml enxergou.
     *
     * @param list<array{string, string}> $expected
     */
    private static function isCanonical(string $html, array $expected): bool
    {
        $found = [];
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $html)) {
            return false;
        }
        $len = strlen($html);
        $pos = 0;
        $stack = [];
        $void = ['br', 'hr', 'img', 'col'];
        while ($pos < $len) {
            $lt = strpos($html, '<', $pos);
            if ($lt === false) {
                break;
            }
            if (!preg_match('/\G<(\/?)([a-z][a-z0-9]*)((?: [a-z][a-z-]*="[^"<]*")*) ?\/?>/', $html, $m, 0, $lt)) {
                return false;
            }
            $closing = $m[1] === '/';
            $tag = $m[2];
            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                return false;
            }
            $attrs = $m[3];
            if ($closing) {
                if ($attrs !== '' || array_pop($stack) !== $tag) {
                    return false;
                }
            } else {
                if ($tag === 'div' && preg_match_all('/ ([a-z][a-z-]*)="([^"]*)"/', $attrs, $am, PREG_SET_ORDER)) {
                    $raw = [];
                    foreach ($am as $pair) {
                        $raw[$pair[1]] = self::decode($pair[2]);
                    }
                    if (isset($raw['data-velk-block'])) {
                        $found[] = [$raw['data-velk-block'], $raw['data-velk-data'] ?? ''];
                    }
                }
                $seen = [];
                if ($attrs !== '' && preg_match_all('/ ([a-z][a-z-]*)="/', $attrs, $an)) {
                    foreach ($an[1] as $a) {
                        if (isset($seen[$a]) || !in_array($a, self::ATTRS[$tag] ?? [], true)) {
                            return false;
                        }
                        $seen[$a] = true;
                    }
                }
                if (!in_array($tag, $void, true)) {
                    $stack[] = $tag;
                    if (count($stack) >= 200) {
                        return false;
                    }
                }
            }
            $pos = $lt + strlen($m[0]);
        }
        return $stack === [] && $found === $expected;
    }

    /** @return list<array{string, string}> tipo e dado de cada marcador, como o libxml os tem */
    private static function markers(\DOMDocument $dom): array
    {
        $out = [];
        foreach ($dom->getElementsByTagName('div') as $div) {
            if ($div->hasAttribute('data-velk-block')) {
                $out[] = [$div->getAttribute('data-velk-block'), $div->getAttribute('data-velk-data')];
            }
        }
        return $out;
    }

    private static function scheme(string $url): string
    {
        $url = self::decode($url);
        $u = ltrim(str_replace(["\t", "\n", "\r"], '', $url), " \x00..\x20");
        return preg_match('#^([a-z][a-z0-9+.\-]*):#i', $u, $m) ? strtolower($m[1]) : 'unsafe';
    }

    /** Só `width`/`min-width` em px, o que o Table redimensionável grava. */
    private static function safeStyle(string $style): bool
    {
        $any = false;
        foreach (explode(';', $style) as $decl) {
            if (trim($decl) === '') {
                continue;
            }
            if (!preg_match(self::STYLE_DECL, $decl)) {
                return false;
            }
            $any = true;
        }
        return $any;
    }
}
