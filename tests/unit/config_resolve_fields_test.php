<?php

declare(strict_types=1);

use Velk\Config;
use Velk\FieldRenderer;

/**
 * `Config::resolveFields()` troca cada `{"group": "x"}` pelos campos do grupo
 * reutilizável, em QUALQUER nível: solto na lista, num grupo ou aba, num
 * repetidor, num layout de flexível e dentro de outro grupo reutilizável.
 *
 * Um nível esquecido não dá erro: o painel não desenha os campos do grupo e,
 * no Salvar, o que estava gravado neles some.
 */

if (!function_exists('crf_cfg')) {
    function crf_cfg(array $groups): Config
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, []);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, ['field_groups' => $groups]);
        return $config;
    }

    /** Os nomes dos campos, na ordem. */
    function crf_nomes(array $fields): array
    {
        return array_map(static fn(array $f): string => (string) ($f['name'] ?? '?'), $fields);
    }
}

const CRF_CTA = ['cta' => ['label' => 'Chamada', 'fields' => [
    ['name' => 'cta_titulo', 'type' => 'text'],
    ['name' => 'cta_link', 'type' => 'link'],
]]];

test('resolveFields: grupo reutilizável dentro de um repetidor', function () {
    $out = crf_cfg(CRF_CTA)->resolveFields([
        ['name' => 'cards', 'type' => 'repeater', 'fields' => [['name' => 'titulo', 'type' => 'text'], ['group' => 'cta']]],
    ]);
    check_same(['titulo', 'cta_titulo', 'cta_link'], crf_nomes($out[0]['fields']));
});

test('resolveFields: grupo reutilizável dentro de um layout de flexível', function () {
    $out = crf_cfg(CRF_CTA)->resolveFields([
        ['name' => 'secoes', 'type' => 'flexible', 'layouts' => [
            'texto' => ['label' => 'Texto', 'fields' => [['name' => 'corpo', 'type' => 'richtext']]],
            'chamada' => ['label' => 'Chamada', 'fields' => [['group' => 'cta']]],
        ]],
    ]);
    check_same(['corpo'], crf_nomes($out[0]['layouts']['texto']['fields']));
    check_same(['cta_titulo', 'cta_link'], crf_nomes($out[0]['layouts']['chamada']['fields']));
    check_same('Chamada', $out[0]['layouts']['chamada']['label'], 'o resto do layout fica como está');
});

test('resolveFields: um grupo reutilizável que usa outro', function () {
    $out = crf_cfg(CRF_CTA + ['hero' => ['fields' => [
        ['name' => 'imagem', 'type' => 'image'],
        ['type' => 'group', 'label' => 'Botão', 'fields' => [['group' => 'cta']]],
        ['name' => 'numeros', 'type' => 'repeater', 'fields' => [['group' => 'cta']]],
    ]]])->resolveFields([['group' => 'hero']]);
    check_same('imagem', $out[0]['name']);
    check_same(['cta_titulo', 'cta_link'], crf_nomes($out[1]['fields']));
    check_same(['cta_titulo', 'cta_link'], crf_nomes($out[2]['fields']));
});

test('resolveFields: grupos que se incluem em círculo não travam', function () {
    $c = crf_cfg([
        'a' => ['fields' => [['name' => 'x', 'type' => 'text'], ['group' => 'b']]],
        'b' => ['fields' => [['name' => 'y', 'type' => 'text'], ['group' => 'a']]],
    ]);
    check_same(['x', 'y'], crf_nomes($c->resolveFields([['group' => 'a']])));
    // O mesmo grupo duas vezes na lista, sem círculo, vale as duas.
    check_same(2, count(crf_cfg(CRF_CTA)->resolveFields([
        ['name' => 'r1', 'type' => 'repeater', 'fields' => [['group' => 'cta']]],
        ['name' => 'r2', 'type' => 'repeater', 'fields' => [['group' => 'cta']]],
    ])[1]['fields']));
});

test('grupo dentro de flexível: salvar a tela mantém o que estava gravado', function () {
    $defs = crf_cfg(CRF_CTA)->resolveFields([
        ['name' => 'secoes', 'type' => 'flexible', 'layouts' => ['chamada' => ['fields' => [['group' => 'cta']]]]],
    ]);
    $post = ['secoes' => [['_layout' => 'chamada', 'cta_titulo' => 'Fale com a gente']]];
    check_same('Fale com a gente', FieldRenderer::collect($defs, $post)['secoes'][0]['cta_titulo'] ?? null);
});

test('brokenGroupRefs: acha a referência errada em qualquer nível, uma vez cada', function () {
    $c = crf_cfg(CRF_CTA + ['hero' => ['fields' => [['group' => 'sumiu_no_grupo']]]]);
    check_same([], $c->brokenGroupRefs([['group' => 'cta'], ['name' => 'a', 'type' => 'text']]));
    check_same(['nada'], $c->brokenGroupRefs([['group' => 'nada'], ['group' => 'nada']]));
    check_same(['no_repetidor', 'no_layout', 'na_aba', 'na_caixa', 'sumiu_no_grupo'], $c->brokenGroupRefs([
        ['name' => 'r', 'type' => 'repeater', 'fields' => [['group' => 'no_repetidor']]],
        ['name' => 'f', 'type' => 'flexible', 'layouts' => ['l' => ['fields' => [['group' => 'no_layout']]]]],
        ['type' => 'tabs', 'tabs' => [['label' => 'T', 'fields' => [['group' => 'na_aba']]]]],
        ['type' => 'group', 'label' => 'G', 'fields' => [['group' => 'na_caixa']]],
        ['group' => 'hero'],
    ]));
});
