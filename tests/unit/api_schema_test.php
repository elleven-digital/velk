<?php

declare(strict_types=1);

use Velk\App;

/**
 * `GET /schema`: a estrutura do site que o token alcança — tipos, páginas,
 * mídia, taxonomias, opções e formulários, cada área com as ações
 * concedidas e os campos. Legível por qualquer token válido.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

function asc_boot(): App
{
    return api_boot(function (array $site): array {
        $site['field_groups'] = ['hero' => ['fields' => [['name' => 'chamada', 'type' => 'text']]]];
        $site['item_types']['post']['taxonomies'] = ['categoria'];
        $site['item_types']['post']['fields'] = [
            ['name' => 'subtitulo', 'type' => 'text', 'required' => true],
            ['group' => 'hero'],
        ];
        $site['item_types']['servico'] = [
            'label' => 'Serviços',
            'slug' => 'servicos',
            'has_page' => false,
            'fields' => [['name' => 'preco', 'type' => 'text']],
        ];
        $site['item_types']['pagina'] = [
            'label' => 'Páginas',
            'slug' => 'pagina',
            'templates' => [
                'a' => ['label' => 'Modelo A', 'file' => 'a.php', 'fields' => [['name' => 'x', 'type' => 'text']]],
                'b' => ['label' => 'Modelo B', 'file' => 'b.php', 'fields' => [['name' => 'y', 'type' => 'text']]],
            ],
        ];
        $site['item_types']['landing'] = [
            'label' => 'Landings',
            'slug' => 'landing',
            'fields' => [['name' => 'z', 'type' => 'text']],
            'templates' => ['um' => ['label' => 'Um', 'file' => 'um.php']],
        ];
        $site['taxonomies']['categoria']['fields'] = [['name' => 'cor', 'type' => 'text']];
        $site['pages']['sobre']['fields'] = [['name' => 'missao', 'type' => 'textarea']];
        $site['page_templates']['landing']['fields'] = [['name' => 'chamada', 'type' => 'text']];
        $site['options'] = ['contato' => ['label' => 'Contato', 'fields' => [['name' => 'telefone', 'type' => 'text']]]];
        $site['forms'] = [
            'contato' => ['label' => 'Fale conosco', 'fields' => [['name' => 'nome', 'type' => 'text']]],
            'lista' => [
                'label' => 'Lista',
                'fields' => [['name' => 'email', 'type' => 'email', 'required' => true]],
                'registration' => ['email_field' => 'email', 'page' => '/lista'],
            ],
        ];
        return $site;
    });
}

function asc_schema(string $token): array
{
    return api_json(api_call('GET', '/schema', $token))['data'];
}

test('API /schema: com items:post só, mostra o post e nada de servico, media nem forms', function () {
    asc_boot();
    $data = asc_schema(api_token(['items:post' => ['read', 'write']]));
    check_same(1, $data['api_version']);
    check_same(['post'], array_keys($data['item_types']));
    foreach (['media', 'forms', 'pages', 'taxonomies', 'options'] as $group) {
        check(!array_key_exists($group, $data), "sem {$group}");
    }

    $post = $data['item_types']['post'];
    check_same('Posts', $post['label']);
    check_same(['read', 'write'], $post['actions']);
    check_same(true, $post['has_page']);
    check_same(false, $post['hierarchical']);
    check_same(['categoria'], $post['taxonomies']);
    check_same([
        ['name' => 'subtitulo', 'type' => 'text', 'required' => true],
        ['name' => 'chamada', 'type' => 'text'],
    ], $post['fields'], 'resolveFields: o grupo incluído é expandido');
    check_same(['meta_title', 'meta_description', 'og_image'], array_column($post['seo'], 'name'));
    check(!array_key_exists('templates', $post), 'modo single sem templates');
});

test('API /schema: qualquer token válido lê; token sem área vê só a versão e o i18n', function () {
    asc_boot();
    $data = asc_schema(api_token([]));
    check_same(['api_version', 'i18n'], array_keys($data));
    check_same([
        'enabled' => true,
        'default' => 'pt-BR',
        'languages' => [
            ['code' => 'pt-BR', 'label' => 'Português'],
            ['code' => 'en', 'label' => 'English'],
            ['code' => 'es', 'label' => 'Español'],
        ],
    ], $data['i18n']);
    api_error(api_call('GET', '/schema', 'velk_' . str_repeat('x', 40)), 401, 'invalid_token');
});

test('API /schema: write sem read mostra a área com read implícito; tipo sem página não tem seo', function () {
    asc_boot();
    $data = asc_schema(api_token(['items:servico' => ['delete']]));
    $servico = $data['item_types']['servico'];
    check_same(['read', 'delete'], $servico['actions']);
    check_same(false, $servico['has_page']);
    check(!array_key_exists('seo', $servico), 'sem seo');
    check_same([['name' => 'preco', 'type' => 'text']], $servico['fields']);
});

test('API /schema: modo list traz templates com label e os campos de cada um', function () {
    asc_boot();
    $data = asc_schema(api_token(['items:pagina' => ['read'], 'items:landing' => ['read']]));
    $pagina = $data['item_types']['pagina'];
    check_same([], $pagina['fields'], 'per_template: os campos estão nos templates');
    check_same([
        'a' => ['label' => 'Modelo A', 'fields' => [['name' => 'x', 'type' => 'text']]],
        'b' => ['label' => 'Modelo B', 'fields' => [['name' => 'y', 'type' => 'text']]],
    ], $pagina['templates']);

    $landing = $data['item_types']['landing'];
    check_same([['name' => 'z', 'type' => 'text']], $landing['fields'], 'global: os campos são do tipo');
    check_same(['um' => ['label' => 'Um', 'fields' => []]], $landing['templates']);
});

test('API /schema: páginas, mídia, taxonomias, opções e formulários com as áreas do token', function () {
    asc_boot();
    $data = asc_schema(api_token([
        'pages' => ['read', 'write'],
        'media' => ['read'],
        'terms:categoria' => ['read', 'write'],
        'options:contato' => ['read'],
        'forms:lista' => ['read'],
    ]));

    $pages = $data['pages'];
    check_same(['read', 'write'], $pages['actions']);
    check_same(['home', 'sobre', 'servicos', 'consultoria'], array_keys($pages['pages']));
    check_same(['label' => 'Sobre', 'fields' => [['name' => 'missao', 'type' => 'textarea']]], $pages['pages']['sobre']);
    check_same([], $pages['pages']['home']['fields']);
    check_same(['landing' => ['label' => 'Landing', 'fields' => [['name' => 'chamada', 'type' => 'text']]]], $pages['page_templates']);
    check_same(['meta_title', 'meta_description', 'og_image'], array_column($pages['seo'], 'name'));

    check_same(['read'], $data['media']['actions']);
    check(is_string($data['media']['label']) && $data['media']['label'] !== '', 'label da mídia');

    $cat = $data['taxonomies']['categoria'];
    check_same(['label' => 'Categorias', 'actions' => ['read', 'write'], 'hierarchical' => false,
        'fields' => [['name' => 'cor', 'type' => 'text']]], $cat);

    check_same(['contato' => ['label' => 'Contato', 'actions' => ['read'], 'fields' => [['name' => 'telefone', 'type' => 'text']]]], $data['options']);

    check_same(['lista'], array_keys($data['forms']), 'só o formulário do token');
    check_same(true, $data['forms']['lista']['registration']);
    check_same(['read'], $data['forms']['lista']['actions']);
    check_same([['name' => 'email', 'type' => 'email', 'required' => true]], $data['forms']['lista']['fields']);

    $plain = asc_schema(api_token(['forms:contato' => ['read']]));
    check_same(false, $plain['forms']['contato']['registration']);
});

test('API /schema: mapas vazios saem como objeto JSON', function () {
    asc_boot();
    $raw = api_call('GET', '/schema', api_token(['pages' => ['read']]))->getBody();
    check(!str_contains($raw, '"item_types"'), 'sem tipos, sem o bloco');
    $site = new ReflectionProperty(Velk\Config::class, 'site');
    $values = $site->getValue(App::instance()->config);
    $values['page_templates'] = [];
    $site->setValue(App::instance()->config, $values);
    $raw = api_call('GET', '/schema', api_token(['pages' => ['read']]))->getBody();
    check(str_contains($raw, '"page_templates":{}'), $raw);
});
