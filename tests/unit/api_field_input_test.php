<?php

declare(strict_types=1);

use Velk\Api\ApiFieldInput;
use Velk\Api\ApiTranslations;
use Velk\App;
use Velk\Config;

/**
 * A entrada de campos pela API: o JSON de `fields` é validado por tipo de
 * campo, mesclado sobre os valores existentes e devolvido no formato que o
 * FieldRenderer::collect() entrega ao painel. As traduções mesclam campo a
 * campo dentro do idioma. Tipo errado vira erro no caminho do campo, nunca
 * aviso do PHP.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/** Site do sib_boot() com mídia, formulários do painel e o catálogo do painel em inglês. */
function afi_boot(bool $i18n = true): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['i18n']['enabled'] = $i18n;
    $site['forms'] = [
        'orcamento' => ['label' => 'Orçamento', '_template' => 'contato', 'fields' => []],
        'estatico' => ['label' => 'Do site.json', 'fields' => []],
    ];
    $prop->setValue($app->config, $site);

    $root = dirname(__DIR__, 2);
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['core'] = $root . '/core';
    $env->setValue($app->config, $values);
    $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');

    $app->db->query('CREATE TABLE media (
        id INTEGER PRIMARY KEY, filename TEXT, original_name TEXT, mime TEXT, size INTEGER,
        width INTEGER NULL, height INTEGER NULL, alt TEXT NULL, alt_translations TEXT NULL,
        meta TEXT NULL, created_at TEXT
    )');
    foreach ([[1, 'foto.jpg', 'image/jpeg'], [2, 'doc.pdf', 'application/pdf'], [3, 'outra.png', 'image/png']] as [$id, $file, $mime]) {
        $app->db->query(
            'INSERT INTO media (id, filename, original_name, mime, size, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $file, $file, $mime, 100, '2026-01-01']
        );
    }
    $app->db->query("INSERT INTO languages VALUES ('fr', 'Français', '/fr', 3, 0, '2026-01-01')");
    return $app;
}

function afi_defs(): array
{
    return [
        ['name' => 'titulo', 'type' => 'text', 'required' => true],
        ['name' => 'destaque', 'type' => 'boolean'],
        ['name' => 'nota', 'type' => 'number'],
        ['name' => 'capa', 'type' => 'image'],
        ['name' => 'anexo', 'type' => 'file'],
        ['name' => 'fotos', 'type' => 'gallery'],
        ['name' => 'cor', 'type' => 'select', 'options' => ['azul' => 'Azul', 'verde' => 'Verde']],
        ['name' => 'botao', 'type' => 'link'],
        ['name' => 'conteudo', 'type' => 'richtext'],
        ['name' => 'itens', 'type' => 'repeater', 'fields' => [
            ['name' => 'titulo', 'type' => 'text'],
            ['name' => 'qtd', 'type' => 'number'],
        ]],
        ['name' => 'blocos', 'type' => 'flexible', 'layouts' => [
            'hero' => ['label' => 'Hero', 'fields' => [['name' => 'chamada', 'type' => 'text']]],
        ]],
        ['type' => 'tabs', 'tabs' => [
            ['label' => 'Vídeo', 'fields' => [
                ['name' => 'tem_video', 'type' => 'boolean'],
                ['name' => 'video', 'type' => 'url', 'required' => true, 'show_if' => ['field' => 'tem_video', 'equals' => true]],
            ]],
        ]],
        ['name' => 'relacionado', 'type' => 'item', 'item_type' => 'post'],
        ['name' => 'dia', 'type' => 'date'],
        ['name' => 'contato', 'type' => 'email'],
        ['name' => 'site', 'type' => 'url'],
        ['name' => 'agenda', 'type' => 'repeater', 'fields' => [['name' => 'quando', 'type' => 'date'], ['name' => 'link', 'type' => 'url']]],
        ['name' => 'formulario', 'type' => 'form'],
    ];
}

/** normalize() no modo edição, sem valores existentes. */
function afi_edit(array $incoming, array $existing = ['titulo' => 'T']): array
{
    return ApiFieldInput::normalize(afi_defs(), $incoming, $existing, false);
}

// ─── Tipos ─────────────────────────────────────────────────────────

test('ApiFieldInput: boolean com "sim" dá erro em fields.destaque', function () {
    afi_boot();
    $r = afi_edit(['destaque' => 'sim']);
    check(isset($r['errors']['fields.destaque']), 'erro em fields.destaque: ' . json_encode($r['errors']));
});

test('ApiFieldInput: valores certos de cada tipo passam e saem no formato do collect', function () {
    afi_boot();
    $post = sib_item('post', 'post');
    $r = afi_edit([
        'destaque' => true,
        'nota' => 4.5,
        'capa' => 1,
        'anexo' => 2,
        'fotos' => [3, 1],
        'cor' => 'verde',
        'botao' => ['url' => 'https://x.test', 'title' => 'Ver', 'new_tab' => true],
        'conteudo' => '<p>Olá</p>',
        'itens' => [['titulo' => 'A', 'qtd' => 2]],
        'blocos' => [['_layout' => 'hero', 'chamada' => 'Oi']],
        'relacionado' => $post,
        'formulario' => 'orcamento',
    ]);
    check_same([], $r['errors']);
    check_same([], $r['warnings']);
    $v = $r['values'];
    check_same('T', $v['titulo']);
    check_same(true, $v['destaque']);
    check_same(4.5, $v['nota']);
    check_same(1, $v['capa']);
    check_same([3, 1], $v['fotos']);
    check_same('verde', $v['cor']);
    check_same(['title' => 'Ver', 'url' => 'https://x.test', 'new_tab' => true], $v['botao']);
    check_same([['titulo' => 'A', 'qtd' => 2]], $v['itens']);
    check_same([['_layout' => 'hero', 'chamada' => 'Oi']], $v['blocos']);
    check_same($post, $v['relacionado']);
    check_same('orcamento', $v['formulario']);
    check(array_key_exists('video', $v) && $v['video'] === null, 'todos os campos, inclusive os de abas');
});

test('ApiFieldInput: number com texto, text com número, link sem url dão erro', function () {
    afi_boot();
    $r = afi_edit(['nota' => '12', 'titulo' => 5, 'botao' => ['title' => 'x']]);
    check(isset($r['errors']['fields.nota']), 'nota');
    check(isset($r['errors']['fields.titulo']), 'titulo');
    check(isset($r['errors']['fields.botao.url']), 'botao.url: ' . json_encode($r['errors']));
});

test('ApiFieldInput: image com id de PDF dá erro; file aceita o PDF', function () {
    afi_boot();
    $r = afi_edit(['capa' => 2, 'anexo' => 2]);
    check(isset($r['errors']['fields.capa']), 'capa');
    check(!isset($r['errors']['fields.anexo']), 'anexo');
});

test('ApiFieldInput: image com id inexistente, zero ou texto dá erro', function () {
    afi_boot();
    foreach ([99, 0, -1, 'abc', 1.5, [1]] as $bad) {
        $r = afi_edit(['capa' => $bad]);
        check(isset($r['errors']['fields.capa']), 'capa = ' . json_encode($bad));
    }
});

test('ApiFieldInput: gallery com id inexistente dá erro no índice', function () {
    afi_boot();
    $r = afi_edit(['fotos' => [1, 99]]);
    check(isset($r['errors']['fields.fotos.1']), json_encode($r['errors']));
    $r = afi_edit(['fotos' => [2]]);
    check(isset($r['errors']['fields.fotos.0']), 'PDF na galeria');
    $r = afi_edit(['fotos' => 1]);
    check(isset($r['errors']['fields.fotos']), 'galeria que não é lista');
});

test('ApiFieldInput: select fora das opções dá erro', function () {
    afi_boot();
    $r = afi_edit(['cor' => 'roxo']);
    check(isset($r['errors']['fields.cor']), 'roxo');
    $r = afi_edit(['cor' => ['azul']]);
    check(isset($r['errors']['fields.cor']), 'lista');
});

test('ApiFieldInput: link com javascript: dá erro', function () {
    afi_boot();
    $r = afi_edit(['botao' => ['url' => 'javascript:alert(1)']]);
    check(isset($r['errors']['fields.botao.url']), json_encode($r['errors']));
    $r = afi_edit(['botao' => 'https://x.test']);
    check(isset($r['errors']['fields.botao']), 'link que não é objeto');
    $r = afi_edit(['botao' => ['url' => '/x', 'new_tab' => 'sim', 'title' => 3]]);
    check(isset($r['errors']['fields.botao.new_tab']) && isset($r['errors']['fields.botao.title']), json_encode($r['errors']));
});

test('ApiFieldInput: item de outro tipo ou inexistente dá erro; form só do painel', function () {
    afi_boot();
    $doc = sib_item('docs', 'doc');
    check(isset(afi_edit(['relacionado' => $doc])['errors']['fields.relacionado']), 'outro tipo');
    check(isset(afi_edit(['relacionado' => 999])['errors']['fields.relacionado']), 'inexistente');
    check(isset(afi_edit(['formulario' => 'nada'])['errors']['fields.formulario']), 'form inexistente');
    check(isset(afi_edit(['formulario' => 'estatico'])['errors']['fields.formulario']), 'form do site.json');
    check(isset(afi_edit(['formulario' => 3])['errors']['fields.formulario']), 'form que não é texto');
});

test('ApiFieldInput: repeater com subcampo errado dá erro em fields.itens.1.titulo', function () {
    afi_boot();
    $r = afi_edit(['itens' => [['titulo' => 'ok'], ['titulo' => ['x']]]]);
    check(isset($r['errors']['fields.itens.1.titulo']), json_encode($r['errors']));
    $r = afi_edit(['itens' => [['titulo' => 'ok'], 'linha']]);
    check(isset($r['errors']['fields.itens.1']), 'linha que não é objeto');
    $r = afi_edit(['itens' => [['zzz' => 'x']]]);
    check(isset($r['errors']['fields.itens.0.zzz']), 'subcampo desconhecido');
    $r = afi_edit(['itens' => ['a' => ['titulo' => 'x']]]);
    check(isset($r['errors']['fields.itens']), 'objeto no lugar da lista');
});

test('ApiFieldInput: flexible com _layout inexistente dá erro', function () {
    afi_boot();
    $r = afi_edit(['blocos' => [['_layout' => 'nada', 'chamada' => 'x']]]);
    check(isset($r['errors']['fields.blocos.0._layout']), json_encode($r['errors']));
    $r = afi_edit(['blocos' => [['chamada' => 'x']]]);
    check(isset($r['errors']['fields.blocos.0._layout']), 'sem _layout');
    $r = afi_edit(['blocos' => [['_layout' => 'hero', 'chamada' => 5]]]);
    check(isset($r['errors']['fields.blocos.0.chamada']), 'subcampo do layout');
});

test('ApiFieldInput: campo desconhecido dá erro', function () {
    afi_boot();
    $r = afi_edit(['nao_existe' => 'x']);
    check(isset($r['errors']['fields.nao_existe']), json_encode($r['errors']));
});

test('ApiFieldInput: fields que não é objeto dá erro no caminho', function () {
    afi_boot();
    foreach (['x', 5, [1, 2]] as $bad) {
        $r = ApiFieldInput::normalize(afi_defs(), $bad, [], false);
        check(isset($r['errors']['fields']), json_encode($bad));
    }
});

test('ApiFieldInput: null limpa o campo em qualquer tipo', function () {
    afi_boot();
    $existing = ['titulo' => 'T', 'capa' => 1, 'fotos' => [1], 'botao' => ['title' => '', 'url' => '/x', 'new_tab' => false], 'destaque' => true, 'itens' => [['titulo' => 'a', 'qtd' => null]]];
    $r = afi_edit(['capa' => null, 'fotos' => null, 'botao' => null, 'destaque' => null, 'itens' => null], $existing);
    check_same([], $r['errors']);
    check_same(null, $r['values']['capa']);
    check_same([], $r['values']['fotos']);
    check_same(null, $r['values']['botao']);
    check_same(false, $r['values']['destaque']);
    check_same([], $r['values']['itens']);
});

// ─── required ──────────────────────────────────────────────────────

test('ApiFieldInput: required ausente ao criar dá erro; ao editar sem o campo passa; "" dá erro', function () {
    afi_boot();
    $r = ApiFieldInput::normalize(afi_defs(), ['nota' => 1], [], true);
    check_same(__raw('api.field.required'), $r['errors']['fields.titulo'] ?? null);

    $r = ApiFieldInput::normalize(afi_defs(), ['nota' => 1], ['titulo' => 'T'], false);
    check_same([], $r['errors']);

    $r = ApiFieldInput::normalize(afi_defs(), ['titulo' => ''], ['titulo' => 'T'], false);
    check(isset($r['errors']['fields.titulo']), '"" no required');
    $r = ApiFieldInput::normalize(afi_defs(), ['titulo' => null], ['titulo' => 'T'], false);
    check(isset($r['errors']['fields.titulo']), 'null no required');
});

test('ApiFieldInput: required escondido por show_if não é exigido', function () {
    afi_boot();
    $r = ApiFieldInput::normalize(afi_defs(), ['titulo' => 'T', 'tem_video' => false], [], true);
    check_same([], $r['errors']);
    $r = ApiFieldInput::normalize(afi_defs(), ['titulo' => 'T', 'tem_video' => true], [], true);
    check(isset($r['errors']['fields.video']), 'visível e ausente');
    $r = ApiFieldInput::normalize(afi_defs(), ['titulo' => 'T', 'tem_video' => true, 'video' => 'https://v.test'], [], true);
    check_same([], $r['errors']);
});

// ─── richtext ──────────────────────────────────────────────────────

test('ApiFieldInput: richtext com <script> grava limpo e devolve o aviso', function () {
    afi_boot();
    $r = afi_edit(['conteudo' => '<p>Oi</p><script>alert(1)</script>']);
    check_same([], $r['errors']);
    check_same('<p>Oi</p>', $r['values']['conteudo']);
    check_same(1, count($r['warnings']));
    $w = $r['warnings'][0];
    check_same('richtext_cleaned', $w['code']);
    check_same('fields.conteudo', $w['field']);
    check_same(__raw('api.warning.richtext_cleaned'), $w['message']);
    check(in_array('script', $w['removed'], true), json_encode($w['removed']));
});

test('ApiFieldInput: richtext dentro de repeater também é limpo, com o caminho da linha', function () {
    afi_boot();
    $defs = [['name' => 'linhas', 'type' => 'repeater', 'fields' => [['name' => 'texto', 'type' => 'richtext']]]];
    $r = ApiFieldInput::normalize($defs, ['linhas' => [['texto' => '<p onclick="x()">a</p>']]], [], false);
    check_same('<p>a</p>', $r['values']['linhas'][0]['texto']);
    check_same('fields.linhas.0.texto', $r['warnings'][0]['field'] ?? null);
});

test('ApiFieldInput: richtext com marcador de bloco quebrado dá erro', function () {
    afi_boot();
    $r = afi_edit(['conteudo' => '<p>a</p><div data-velk-block="cta" data-velk-data="nao json"></div>']);
    check(isset($r['errors']['fields.conteudo']), json_encode($r['errors']));
    $r = afi_edit(['conteudo' => 5]);
    check(isset($r['errors']['fields.conteudo']), 'richtext que não é texto');
});

test('ApiFieldInput: richtext de bloco do tema limpa o richtext do dado do bloco', function () {
    $app = afi_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['richtext_blocks'] = ['cta' => ['label' => 'CTA', 'partial' => 'cta', 'fields' => [['name' => 'corpo', 'type' => 'richtext']]]];
    $prop->setValue($app->config, $site);
    $data = htmlspecialchars(json_encode(['corpo' => '<p>x</p><script>y</script>']), ENT_QUOTES);
    $r = afi_edit(['conteudo' => '<div data-velk-block="cta" data-velk-data="' . $data . '"></div>']);
    check_same([], $r['errors']);
    check(!str_contains($r['values']['conteudo'], 'script'), $r['values']['conteudo']);
    check(str_contains($r['values']['conteudo'], 'data-velk-block="cta"'), 'o bloco fica');
});

// ─── mescla e ida e volta ─────────────────────────────────────────

test('ApiFieldInput: mescla existing {a:1, b:2} com incoming {b:3} dá a=1, b=3', function () {
    afi_boot();
    $defs = [['name' => 'a', 'type' => 'number'], ['name' => 'b', 'type' => 'number']];
    $r = ApiFieldInput::normalize($defs, ['b' => 3], ['a' => 1, 'b' => 2], false);
    check_same([], $r['errors']);
    check_same(['a' => 1, 'b' => 3], $r['values']);
});

test('ApiFieldInput: valor igual ao gravado passa, mesmo no formato que o painel grava', function () {
    afi_boot();
    // O painel grava a imagem como o texto do POST, e "" no select vazio.
    $existing = ['titulo' => 'T', 'capa' => '1', 'cor' => '', 'relacionado' => 999];
    $r = afi_edit($existing, $existing);
    check_same([], $r['errors']);
    check_same('1', $r['values']['capa']);
    check_same(999, $r['values']['relacionado']);
});

// ─── traduções ─────────────────────────────────────────────────────

function afi_tdefs(): array
{
    return [
        ['name' => 'a', 'type' => 'text'],
        ['name' => 'b', 'type' => 'text'],
        ['name' => 'ligado', 'type' => 'boolean'],
        ['name' => 'fone', 'type' => 'text', 'translatable' => false],
    ];
}

/** @param array $stored o que está gravado: `title`, `slug`, `fields` e `active`, por idioma */
function afi_updates(mixed $incoming, array $stored = [], ?string $titleKey = 'title', ?array $defs = null): array
{
    return ApiTranslations::updates($incoming, $stored, $defs ?? afi_tdefs(), ['a' => 'pa', 'b' => 'pb', 'ligado' => true, 'fone' => '11'], $titleKey);
}

const AFI_HI = ['title' => ['en' => 'Hi']];

test('ApiTranslations: fields do idioma mescla campo a campo sobre o pacote gravado', function () {
    afi_boot();
    $r = afi_updates(['en' => ['fields' => ['b' => 'x']]], AFI_HI + ['fields' => ['en' => ['a' => 'y'], 'es' => ['a' => 'z']]]);
    check_same(['title' => [], 'slug' => [], 'fields' => ['en' => ['a' => 'y', 'b' => 'x']], 'active' => [], 'errors' => [], 'warnings' => []], $r);
});

test('ApiTranslations: em branco fica em branco, e null vale como no fields do idioma padrão', function () {
    afi_boot();
    $r = afi_updates(['en' => ['fields' => ['a' => null, 'b' => '']]], AFI_HI + ['fields' => ['en' => ['a' => 'y', 'b' => 'x']]]);
    check_same([], $r['errors']);
    check_same(['en' => ['a' => null, 'b' => '']], $r['fields']);
    $corpo = [['name' => 'corpo', 'type' => 'richtext']];
    check_same(['en' => ['corpo' => '']], afi_updates(['en' => ['fields' => ['corpo' => '<p></p>']]], AFI_HI, defs: $corpo)['fields'], 'o vazio do editor');
});

test('ApiTranslations: "en": null remove o idioma, e {} não muda nada', function () {
    afi_boot();
    $stored = AFI_HI + ['fields' => ['en' => ['a' => 'y']], 'active' => ['en' => true]];
    check_same(['title' => ['en' => null], 'slug' => ['en' => null], 'fields' => ['en' => null], 'active' => [], 'errors' => [], 'warnings' => []], afi_updates(['en' => null], $stored));
    foreach ([$stored, []] as $s) {
        check_same(['title' => [], 'slug' => [], 'fields' => [], 'active' => [], 'errors' => [], 'warnings' => []], afi_updates(['en' => []], $s));
    }
});

test('ApiTranslations: title e slug viram atualização, e o igual ao gravado não', function () {
    afi_boot();
    $r = afi_updates(['en' => ['title' => 'Hello', 'slug' => 'hello']], AFI_HI + ['slug' => ['en' => 'hello']]);
    check_same([[], ['en' => 'Hello'], []], [$r['errors'], $r['title'], $r['slug']]);
    check_same(['en' => null], afi_updates(['en' => ['slug' => null]], AFI_HI + ['slug' => ['en' => 'hello']])['slug']);
    check_same(['en' => 'Tag'], afi_updates(['en' => ['name' => 'Tag']], [], 'name')['title']);
    $r = afi_updates(['en' => ['title' => 5, 'slug' => ['x']]]);
    check_same(['translations.en.title' => __raw('validation.not_text'), 'translations.en.slug' => __raw('validation.not_text')], $r['errors']);
});

test('ApiTranslations: um boolean que não veio não vira resposta; o enviado fica, mesmo igual ao padrão', function () {
    afi_boot();
    check_same(['en' => ['a' => 'x']], afi_updates(['en' => ['fields' => ['a' => 'x']]], AFI_HI)['fields']);
    check_same(['en' => ['ligado' => true]], afi_updates(['en' => ['fields' => ['ligado' => true]]], AFI_HI)['fields']);
});

test('ApiTranslations: campo errado, desconhecido ou igual em todos os idiomas dá erro no caminho do idioma', function () {
    afi_boot();
    $r = afi_updates(['en' => ['fields' => ['a' => 5, 'zzz' => null, 'fone' => '22']]], AFI_HI);
    check_same([
        'translations.en.fields.fone' => __raw('api.translations.common_field'),
        'translations.en.fields.a' => __raw('validation.not_text'),
        'translations.en.fields.zzz' => __raw('api.field.unknown'),
    ], $r['errors']);
});

const AFI_REQUIRED = [
    ['name' => 'titulo', 'type' => 'text', 'required' => true],
    ['name' => 'corpo', 'type' => 'richtext', 'required' => true],
    ['name' => 'livre', 'type' => 'text'],
    ['name' => 'tipo', 'type' => 'text', 'translatable' => false],
    ['name' => 'local', 'type' => 'text', 'required' => true, 'show_if' => ['field' => 'tipo', 'equals' => 'presencial']],
];

test('ApiTranslations: idioma novo nasce ativo, e o que falta sai todo de uma vez', function () {
    afi_boot();
    $r = afi_updates(['en' => ['fields' => ['titulo' => '', 'livre' => 'x']]], defs: AFI_REQUIRED);
    check_same([
        'translations.en.title' => __raw('translation.error_title_required', ['lang' => 'English']),
        'translations.en.fields.titulo' => __raw('api.field.required'),
        'translations.en.fields.corpo' => __raw('api.field.required'),
    ], $r['errors']);
    $r = afi_updates(['en' => ['name' => ' ']], titleKey: 'name');
    check_same(['translations.en.name' => __raw('translation.error_name_required', ['lang' => 'English'])], $r['errors']);
    // Quem decide se o campo aparece pode ser um campo comum.
    $entry = ['title' => 'Hi', 'fields' => ['titulo' => 'x', 'corpo' => '<p>x</p>']];
    check_same([], ApiTranslations::updates(['en' => $entry], [], AFI_REQUIRED, ['tipo' => 'online'])['errors']);
    check_same(['translations.en.fields.local'], array_keys(ApiTranslations::updates(['en' => $entry], [], AFI_REQUIRED, ['tipo' => 'presencial'])['errors']));
});

test('ApiTranslations: active false guarda um rascunho sem cobrar nada', function () {
    afi_boot();
    $r = afi_updates(['en' => ['active' => false, 'fields' => ['titulo' => '', 'livre' => 'x']]], defs: AFI_REQUIRED);
    check_same([[], ['en' => false], ['en' => ['titulo' => '', 'livre' => 'x']]], [$r['errors'], $r['active'], $r['fields']]);
    // E um rascunho continua rascunho até alguém o ativar.
    $r = afi_updates(['en' => ['fields' => ['livre' => 'y']]], ['fields' => ['en' => ['livre' => 'x']], 'active' => ['en' => false]], defs: AFI_REQUIRED);
    check_same([[], [], ['en' => ['livre' => 'y']]], [$r['errors'], $r['active'], $r['fields']]);
});

test('ApiTranslations: ativar um rascunho cobra o que falta no que está guardado', function () {
    afi_boot();
    $draft = ['fields' => ['en' => ['titulo' => 'x', 'corpo' => '']], 'active' => ['en' => false]];
    $r = afi_updates(['en' => ['active' => true]], $draft, defs: AFI_REQUIRED);
    check_same(['translations.en.title', 'translations.en.fields.corpo'], array_keys($r['errors']));
    $r = afi_updates(['en' => ['active' => true, 'title' => 'Hi', 'fields' => ['corpo' => '<p>x</p>']]], $draft, defs: AFI_REQUIRED);
    check_same([[], ['en' => true], ['en' => ['titulo' => 'x', 'corpo' => '<p>x</p>']]], [$r['errors'], $r['active'], $r['fields']]);
});

test('ApiTranslations: já ativa, só o que veio é cobrado, e o igual ao gravado passa', function () {
    afi_boot();
    // Um script gravou a tradução sem título e com um obrigatório em branco.
    $stored = ['fields' => ['en' => ['titulo' => '', 'livre' => 'x']]];
    check_same([], afi_updates(['en' => ['fields' => ['livre' => 'y']]], $stored, defs: AFI_REQUIRED)['errors']);
    check_same([], afi_updates(['en' => ['active' => true, 'title' => null, 'slug' => null, 'fields' => ['titulo' => '', 'livre' => 'x']]], $stored, defs: AFI_REQUIRED)['errors'], 'a ida e volta do GET');
    $stored = AFI_HI + ['fields' => ['en' => ['titulo' => 'x']]];
    $r = afi_updates(['en' => ['title' => '', 'fields' => ['titulo' => '']]], $stored, defs: AFI_REQUIRED);
    check_same(['translations.en.title', 'translations.en.fields.titulo'], array_keys($r['errors']));
});

test('ApiTranslations: active é true ou false', function () {
    afi_boot();
    foreach (['1', 1, null, []] as $value) {
        check_same(['translations.en.active' => __raw('api.field.not_boolean')], afi_updates(['en' => ['active' => $value]], AFI_HI)['errors']);
    }
});

test('ApiTranslations: nas opções não há título nem slug', function () {
    afi_boot();
    $r = afi_updates(['en' => ['active' => true, 'title' => 'x', 'slug' => 'x']], titleKey: null);
    check_same(['translations.en.title' => __raw('api.field.unknown'), 'translations.en.slug' => __raw('api.field.unknown')], $r['errors']);
    check_same([[], ['en' => true]], [afi_updates(['en' => ['active' => true]], titleKey: null)['errors'], $r['active']]);
});

test('ApiTranslations: idioma desligado, desconhecido ou padrão dá erro', function () {
    afi_boot();
    foreach (['fr', 'de', 'pt-BR'] as $code) {
        $r = afi_updates([$code => ['title' => 'x']]);
        check(isset($r['errors']["translations.{$code}"]), $code . ': ' . json_encode($r['errors']));
        check_same([], $r['title']);
    }
});

test('ApiTranslations: i18n desligado com translations presente dá erro', function () {
    afi_boot(i18n: false);
    $r = afi_updates(['en' => ['title' => 'x']]);
    check(isset($r['errors']['translations']), json_encode($r['errors']));
    check_same([], $r['title']);
    // Objeto vazio (o GET de um site sem i18n) não tem o que gravar.
    check_same([], afi_updates([])['errors']);
});

test('ApiTranslations: formatos malformados viram erro, não aviso do PHP', function () {
    afi_boot();
    check(isset(afi_updates('x')['errors']['translations']), 'translations texto');
    check(isset(afi_updates([1, 2])['errors']['translations']), 'translations lista');
    check(isset(afi_updates(['en' => 5])['errors']['translations.en']), 'idioma número');
    check(isset(afi_updates(['en' => ['fields' => 'x']])['errors']['translations.en.fields']), 'fields texto');
    check(isset(afi_updates(['en' => ['fields' => [1]]])['errors']['translations.en.fields']), 'fields lista');
    check(isset(afi_updates(['en' => ['outra' => 'x']])['errors']['translations.en.outra']), 'chave desconhecida');
});

test('ApiTranslations: richtext traduzido também é limpo e avisa no caminho do idioma', function () {
    afi_boot();
    $defs = [['name' => 'corpo', 'type' => 'richtext']];
    $r = afi_updates(['en' => ['fields' => ['corpo' => '<p>a</p><script>b</script>']]], AFI_HI, defs: $defs);
    check_same(['en' => ['corpo' => '<p>a</p>']], $r['fields']);
    check_same('translations.en.fields.corpo', $r['warnings'][0]['field'] ?? null);
});

// ─── revisão: formas do painel, INF, required nas traduções, galeria ─

test('ApiFieldInput: number 1e400 (INF no json_decode) dá erro', function () {
    afi_boot();
    $r = afi_edit(json_decode('{"nota": 1e400}', true));
    check(isset($r['errors']['fields.nota']), json_encode($r['errors']));
    check(json_encode($r['values']) !== false, 'values sempre codificável');
    $r = afi_edit(json_decode('{"nota": -1e400}', true));
    check(isset($r['errors']['fields.nota']), '-INF');
});

test('ApiFieldInput: linha de repeater no formato do painel passa ao editar outra linha', function () {
    afi_boot();
    $defs = [['name' => 'equipe', 'type' => 'repeater', 'fields' => [
        ['name' => 'nome', 'type' => 'text'],
        ['name' => 'foto', 'type' => 'image'],
        ['name' => 'cor', 'type' => 'select', 'options' => ['a' => 'A']],
    ]]];
    $existing = ['equipe' => [['nome' => 'Ana', 'foto' => '1', 'cor' => ''], ['nome' => 'Bia', 'foto' => '0', 'cor' => 'a']]];
    $incoming = ['equipe' => [['nome' => 'Ana B.', 'foto' => '1', 'cor' => ''], ['nome' => 'Bia', 'foto' => '0', 'cor' => 'a']]];
    $r = ApiFieldInput::normalize($defs, $incoming, $existing, false);
    check_same([], $r['errors']);
    check_same([
        ['nome' => 'Ana B.', 'foto' => 1, 'cor' => null],
        ['nome' => 'Bia', 'foto' => null, 'cor' => 'a'],
    ], $r['values']['equipe']);
});

test('ApiFieldInput: formas do painel — id em texto, "" e "0" sem mídia, select ""', function () {
    afi_boot();
    $post = sib_item('post', 'post');
    $r = ApiFieldInput::normalize(afi_defs(), [
        'titulo' => 'T', 'capa' => '1', 'anexo' => '', 'cor' => '', 'fotos' => ['1', 3], 'relacionado' => (string) $post,
    ], [], true);
    check_same([], $r['errors']);
    check_same(1, $r['values']['capa']);
    check_same(null, $r['values']['anexo']);
    check_same(null, $r['values']['cor']);
    check_same([1, 3], $r['values']['fotos']);
    check_same($post, $r['values']['relacionado']);
    // Texto que não é id continua errado.
    check(isset(afi_edit(['capa' => 'abc'])['errors']['fields.capa']), 'abc');
    check(isset(afi_edit(['capa' => '01'])['errors']['fields.capa']), '01');
    check(isset(afi_edit(['fotos' => ['x']])['errors']['fields.fotos.0']), 'x na galeria');
    check(isset(afi_edit(['capa' => '99'])['errors']['fields.capa']), 'id em texto inexistente');
});

test('ApiFieldInput: galeria com mais de MAX_GALLERY ids dá erro no campo', function () {
    afi_boot();
    $r = afi_edit(['fotos' => array_fill(0, ApiFieldInput::MAX_GALLERY + 1, 1)]);
    check_same(__raw('api.field.too_many', ['max' => ApiFieldInput::MAX_GALLERY]), $r['errors']['fields.fotos'] ?? null);
    check_same([], afi_edit(['fotos' => array_fill(0, ApiFieldInput::MAX_GALLERY, 1)])['errors']);
});

// ─── date, email e url: só o que os inputs do painel aceitam ─────────────

test('ApiFieldInput: date só aceita AAAA-MM-DD de uma data que existe; vazio e null limpam', function () {
    afi_boot();
    foreach (['2026-11-24', '1999-01-01', ''] as $ok) {
        $r = afi_edit(['dia' => $ok]);
        check_same([], $r['errors'], $ok);
        check_same($ok, $r['values']['dia']);
    }
    check_same(null, afi_edit(['dia' => null], ['titulo' => 'T', 'dia' => '2026-01-01'])['values']['dia']);
    foreach (['24/11/2026', 'banana', '2026-02-30', '2026-11-24T10:00:00', '2026-11-24 10:00:00', '2026-1-5', ' 2026-11-24', "2026-11-24\n", 20261124, true] as $bad) {
        $r = afi_edit(['dia' => $bad]);
        check(isset($r['errors']['fields.dia']), 'data recusada: ' . json_encode($bad));
        check_same(null, $r['values']['dia'] ?? null, 'valor torto não chega ao collect');
    }
});

test('ApiFieldInput: email segue a regra do input do painel e é aparado', function () {
    afi_boot();
    foreach (['a@b.co' => 'a@b.co', '  Ana.Souza+x@exemplo.com.br ' => 'Ana.Souza+x@exemplo.com.br', 'root@localhost' => 'root@localhost', '' => ''] as $in => $out) {
        $r = afi_edit(['contato' => $in]);
        check_same([], $r['errors'], $in);
        check_same($out, $r['values']['contato']);
    }
    foreach (['ana', 'ana@', '@b.co', 'a b@c.co', 'a@b..co', 'a@-b.co', 'Ana <a@b.co>', 'a@b.co, c@d.co', 5] as $bad) {
        check(isset(afi_edit(['contato' => $bad])['errors']['fields.contato']), 'e-mail recusado: ' . json_encode($bad));
    }
});

test('ApiFieldInput: url tem de ser absoluta (com esquema), como no input do painel, e é aparada', function () {
    afi_boot();
    foreach (['https://exemplo.com/página?a=1#b' => 'https://exemplo.com/página?a=1#b', ' http://x.test ' => 'http://x.test', 'mailto:a@b.co' => 'mailto:a@b.co', 'tel:+5511999990000' => 'tel:+5511999990000', '' => ''] as $in => $out) {
        $r = afi_edit(['site' => $in]);
        check_same([], $r['errors'], $in);
        check_same($out, $r['values']['site']);
    }
    foreach (['exemplo.com', 'www.exemplo.com/x', '/contato', '//exemplo.com', 'http://', 'https:', "https://a.com\nb", 'ht tp://a.com', 7] as $bad) {
        check(isset(afi_edit(['site' => $bad])['errors']['fields.site']), 'url recusada: ' . json_encode($bad));
    }
});

test('ApiFieldInput: date e url numa linha de repeater têm a mesma regra, com o caminho da linha', function () {
    afi_boot();
    $r = afi_edit(['agenda' => [['quando' => '2026-12-01', 'link' => 'https://a.test'], ['quando' => '01/12/2026', 'link' => 'a.test']]]);
    check_same(['fields.agenda.1.quando', 'fields.agenda.1.link'], array_keys($r['errors']));
    // O que o painel grava num campo vazio (texto vazio) segue aceito na linha.
    check_same([], afi_edit(['agenda' => [['quando' => '', 'link' => '']]])['errors']);
});

test('ApiFieldInput: um valor igual ao gravado continua passando sem checagem (ida e volta), mesmo fora do formato', function () {
    afi_boot();
    $existing = ['titulo' => 'T', 'dia' => '24/11/2026', 'site' => 'exemplo.com', 'contato' => 'ana'];
    $r = afi_edit(['dia' => '24/11/2026', 'site' => 'exemplo.com', 'contato' => 'ana'], $existing);
    check_same([], $r['errors']);
    check_same(['24/11/2026', 'exemplo.com', 'ana'], [$r['values']['dia'], $r['values']['site'], $r['values']['contato']]);
});
