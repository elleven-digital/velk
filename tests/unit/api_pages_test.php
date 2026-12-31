<?php

declare(strict_types=1);

use Velk\App;

/**
 * Os endpoints de páginas da API (`/pages`): lista, formato (Presenter::page),
 * leitura sem gravar, POST/PATCH pelo ApiFieldInput, ApiTranslations e
 * PageService, e DELETE. Tudo pelo ApiKernel, com token e corpo injetados.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

/**
 * Páginas do site.json `home`, `sobre` (campos `missao` e `chamada`, esta
 * required), `servicos`, `consultoria` (filha de servicos) e `erro` (a 404);
 * templates `landing` (campo `chamada` required, mais `resumo`) e `simples`.
 */
function apg_boot(): App
{
    return api_boot(function (array $site): array {
        $site['pages']['sobre']['fields'] = [
            ['name' => 'missao', 'type' => 'textarea'],
            ['name' => 'tagline', 'type' => 'text'],
        ];
        $site['pages']['erro'] = ['label' => 'Erro', 'url' => '/erro', 'template' => 'page-erro.php'];
        $site['not_found_page'] = 'erro';
        $site['page_templates']['landing']['fields'] = [
            ['name' => 'chamada', 'type' => 'text', 'required' => true],
            ['name' => 'resumo', 'type' => 'textarea'],
        ];
        $site['page_templates']['simples'] = ['label' => 'Simples', 'file' => 'page-simples.php', 'fields' => [['name' => 'texto', 'type' => 'text']]];
        return $site;
    });
}

function apg_full(): string
{
    return api_token(['pages' => ['read', 'write', 'delete']]);
}

/** POST /pages e devolve o `data` (falha se não for 201). */
function apg_create(string $token, array $body): array
{
    return api_json(api_call('POST', '/pages', $token, $body), 201)['data'];
}

function apg_count(): int
{
    return (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM pages');
}

/** A linha de `pages` do banco, para conferir o que ida e volta não pode mudar. */
function apg_row(string $key): ?array
{
    return App::instance()->db->fetch('SELECT * FROM pages WHERE page_key = ?', [$key]);
}

// ─── Permissão ────────────────────────────────────────────────────────────

test('API páginas: token com pages:[read] lê, mas POST, PATCH e DELETE dão 403', function () {
    apg_boot();
    $read = api_token(['pages' => ['read']]);
    api_json(api_call('GET', '/pages', $read));
    api_json(api_call('GET', '/pages/sobre', $read));
    api_error(api_call('POST', '/pages', $read, ['title' => 'X', 'template' => 'simples']), 403, 'forbidden');
    api_error(api_call('PATCH', '/pages/sobre', $read, ['fields' => ['missao' => 'x']]), 403, 'forbidden');
    $key = apg_create(apg_full(), ['title' => 'Custom', 'template' => 'simples'])['key'];
    api_error(api_call('DELETE', "/pages/{$key}", $read), 403, 'forbidden');
    check(apg_row($key) !== null, 'a página fica');
    check_same(null, apg_row('sobre'), 'PATCH negado não criou a linha');

    api_error(api_call('GET', '/pages', api_token(['items:post' => ['read']])), 403, 'forbidden');
});

// ─── Leitura ──────────────────────────────────────────────────────────────

test('API páginas: GET de página do site.json sem linha mostra fields vazios e não grava', function () {
    apg_boot();
    $token = apg_full();
    check_same(0, apg_count(), 'sem linhas antes');

    $data = api_json(api_call('GET', '/pages/sobre', $token))['data'];
    check_same(0, apg_count(), 'o GET não criou a linha');
    check_same(['key', 'title', 'custom', 'template', 'slug', 'parent', 'fields', 'seo', 'translations', 'url', 'updated_at'], array_keys($data));
    check_same('sobre', $data['key']);
    check_same('Sobre', $data['title']);
    check_same(false, $data['custom']);
    check_same('page-sobre.php', $data['template']);
    check_same('sobre', $data['slug']);
    check_same(null, $data['parent']);
    check_same([], $data['fields']);
    check_same([], $data['seo']);
    check_same([], $data['translations']);
    check_same('https://site.test/sobre', $data['url']);
    check_same(null, $data['updated_at']);
    $raw = api_call('GET', '/pages/sobre', $token)->getBody();
    check(str_contains($raw, '"fields":{}') && str_contains($raw, '"seo":{}') && str_contains($raw, '"translations":{}'), 'objetos vazios: ' . $raw);

    $child = api_json(api_call('GET', '/pages/consultoria', $token))['data'];
    check_same('servicos', $child['parent']);
    check_same('https://site.test/servicos/consultoria', $child['url']);
    check_same(0, apg_count(), 'nenhum GET gravou');

    api_error(api_call('GET', '/pages/nada', $token), 404, 'not_found');
});

test('API páginas: GET de página personalizada mostra título, template, slug, pai e campos', function () {
    apg_boot();
    $token = apg_full();
    sib_page('promo', slug: 'promo', template: 'landing');
    App::instance()->db->query("UPDATE pages SET fields = ? WHERE page_key = 'promo'", [json_encode(['chamada' => 'Oi', 'resumo' => 'R', 'orfao' => 'x', 'meta_title' => 'T'])]);
    $data = api_json(api_call('GET', '/pages/promo', $token))['data'];
    check_same(true, $data['custom']);
    check_same('Promo', $data['title']);
    check_same('landing', $data['template']);
    check_same('promo', $data['slug']);
    check_same(['chamada' => 'Oi', 'resumo' => 'R'], $data['fields'], 'sem o campo órfão nem o SEO');
    check_same(['meta_title' => 'T'], $data['seo']);
    check_same('https://site.test/promo', $data['url']);

    // Linha de página personalizada não vira rota de página do JSON.
    api_error(api_call('GET', '/pages/inexistente', $token), 404, 'not_found');
});

test('API páginas: GET /pages lista as do site.json (sem a 404) e as personalizadas, sem fields, paginado', function () {
    apg_boot();
    $token = apg_full();
    apg_create($token, ['title' => 'Beta', 'template' => 'simples']);
    apg_create($token, ['title' => 'Alfa', 'template' => 'simples']);

    $list = api_json(api_call('GET', '/pages', $token));
    check_same(['home', 'sobre', 'servicos', 'consultoria', 'alfa', 'beta'], array_column($list['data'], 'key'));
    check_same(['page' => 1, 'per_page' => 20, 'total' => 6], $list['meta']);
    foreach ($list['data'] as $row) {
        check_same(['key', 'title', 'custom', 'template', 'slug', 'parent', 'url', 'updated_at'], array_keys($row));
    }
    check_same([false, false, false, false, true, true], array_column($list['data'], 'custom'));

    // A página 2 de 3 por página mistura o fim das do JSON e o começo das personalizadas.
    $p2 = api_json(api_call('GET', '/pages', $token, null, ['page' => '2', 'per_page' => '3']));
    check_same(['consultoria', 'alfa', 'beta'], array_column($p2['data'], 'key'));
    check_same(6, $p2['meta']['total']);
    $p3 = api_json(api_call('GET', '/pages', $token, null, ['page' => '3', 'per_page' => '3']));
    check_same([], $p3['data']);
    $p1 = api_json(api_call('GET', '/pages', $token, null, ['per_page' => '5']));
    check_same(['home', 'sobre', 'servicos', 'consultoria', 'alfa'], array_column($p1['data'], 'key'));
});

// ─── PATCH em página do site.json ─────────────────────────────────────────

test('API páginas: PATCH de página do site.json muda um campo e ignora title, slug, template e parent', function () {
    apg_boot();
    $token = apg_full();
    $data = api_json(api_call('PATCH', '/pages/sobre', $token, [
        'title' => 'Outro título', 'slug' => 'outro', 'template' => 'landing', 'parent' => 'home',
        'fields' => ['missao' => 'Nossa missão'],
    ]))['data'];
    check_same('Sobre', $data['title']);
    check_same('sobre', $data['slug']);
    check_same('page-sobre.php', $data['template']);
    check_same(null, $data['parent']);
    check_same(['missao' => 'Nossa missão', 'tagline' => null], $data['fields']);
    $row = apg_row('sobre');
    check_same('Nossa missão', json_decode($row['fields'], true)['missao']);
    check_same(null, $row['template'], 'continua página do JSON');
    check_same(null, $row['slug'], 'continua sem slug no banco');
    check_same('Sobre', $row['title']);

    // Chave ausente mantém: só o SEO muda, a missão fica.
    $data = api_json(api_call('PATCH', '/pages/sobre', $token, ['seo' => ['meta_title' => 'Sobre nós']]))['data'];
    check_same(['missao' => 'Nossa missão', 'tagline' => null], $data['fields']);
    check_same(['meta_title' => 'Sobre nós', 'meta_description' => null, 'og_image' => null], $data['seo']);
});

test('API páginas: ida e volta do GET de página do site.json não muda nada', function () {
    apg_boot();
    $token = apg_full();
    api_json(api_call('PATCH', '/pages/sobre', $token, [
        'fields' => ['missao' => 'M'], 'seo' => ['meta_title' => 'T'],
        'translations' => ['en' => ['title' => 'About', 'slug' => 'about', 'fields' => ['missao' => 'Mission']]],
    ]));
    $before = apg_row('sobre');
    $get = api_json(api_call('GET', '/pages/sobre', $token))['data'];
    $back = api_json(api_call('PATCH', '/pages/sobre', $token, $get))['data'];
    check_same($get, $back, 'a resposta é a mesma');
    $after = apg_row('sobre');
    foreach (['title', 'fields', 'title_translations', 'slug_translations', 'fields_translations'] as $col) {
        check_same($before[$col], $after[$col], $col);
    }
});

test('API páginas: PATCH de página do site.json confere campo desconhecido, tipo e traduções', function () {
    apg_boot();
    $token = apg_full();
    $err = api_error(api_call('PATCH', '/pages/sobre', $token, [
        'fields' => ['nada' => 'x', 'missao' => ['a']], 'inventado' => 1, 'translations' => ['fr' => ['title' => 'X']],
    ]), 422, 'validation_failed');
    check(isset($err['fields']['fields.nada']), 'campo desconhecido');
    check(isset($err['fields']['fields.missao']), 'tipo');
    check(isset($err['fields']['inventado']), 'chave desconhecida');
    check(isset($err['fields']['translations.fr']), 'idioma');
    check_same(0, apg_count(), 'nada gravado');
    api_error(api_call('PATCH', '/pages/sobre', $token, ['fields' => null]), 422, 'validation_failed');
    api_error(api_call('PATCH', '/pages/nada', $token, ['fields' => []]), 404, 'not_found');
});

test('API páginas: traduções da página do site.json mesclam campo a campo', function () {
    apg_boot();
    $token = apg_full();
    api_json(api_call('PATCH', '/pages/sobre', $token, [
        'fields' => ['missao' => 'M', 'tagline' => 'T'],
        'translations' => ['en' => ['title' => 'About', 'slug' => 'about', 'fields' => ['missao' => 'Mission', 'tagline' => 'Tag']]],
    ]));
    $data = api_json(api_call('PATCH', '/pages/sobre', $token, ['translations' => ['en' => ['fields' => ['tagline' => 'Tag2']]]]))['data'];
    check_same(['active' => true, 'title' => 'About', 'slug' => 'about', 'fields' => ['missao' => 'Mission', 'tagline' => 'Tag2']], $data['translations']['en']);
    check_same(['missao' => 'M', 'tagline' => 'T'], $data['fields']);
    check_same('https://site.test/sobre', $data['url'], 'a url é a do idioma padrão');

    $data = api_json(api_call('PATCH', '/pages/sobre', $token, ['translations' => ['en' => null]]))['data'];
    check_same([], $data['translations']);
});

// ─── POST ─────────────────────────────────────────────────────────────────

test('API páginas: POST cria a personalizada com campos, SEO e traduções e responde 201', function () {
    apg_boot();
    $token = apg_full();
    $data = apg_create($token, [
        'title' => 'Promoção', 'slug' => 'promo', 'template' => 'landing', 'parent' => 'servicos',
        'fields' => ['chamada' => 'Compre', 'resumo' => 'Barato'],
        'seo' => ['meta_title' => 'Promo'],
        'translations' => ['en' => ['title' => 'Promotion', 'slug' => 'promotion', 'fields' => ['chamada' => 'Buy']]],
    ]);
    check_same(true, $data['custom']);
    check_same('promo', $data['key']);
    check_same('Promoção', $data['title']);
    check_same('landing', $data['template']);
    check_same('promo', $data['slug']);
    check_same('servicos', $data['parent']);
    check_same(['chamada' => 'Compre', 'resumo' => 'Barato'], $data['fields']);
    check_same(['meta_title' => 'Promo', 'meta_description' => null, 'og_image' => null], $data['seo']);
    check_same(['en' => ['active' => true, 'title' => 'Promotion', 'slug' => 'promotion', 'fields' => ['chamada' => 'Buy']]], $data['translations']);
    check_same('https://site.test/servicos/promo', $data['url']);

    $row = apg_row('promo');
    check_same('landing', $row['template']);
    check_same('servicos', $row['parent_key']);
    check_same(1, apg_count());
    $back = api_json(api_call('GET', '/pages/promo', $token))['data'];
    check_same($data, $back, 'o GET devolve o mesmo');
});

test('API páginas: POST só com título e template; slug sai do título', function () {
    apg_boot();
    $data = apg_create(apg_full(), ['title' => 'Nossa Equipe', 'template' => 'simples']);
    check_same('nossa-equipe', $data['slug']);
    check_same('nossa-equipe', $data['key']);
    check_same(null, $data['parent']);
    check_same([], $data['fields']);
});

test('API páginas: POST com slug de irmão dá 422 em slug e não grava', function () {
    apg_boot();
    $token = apg_full();
    apg_create($token, ['title' => 'Promo', 'slug' => 'promo', 'template' => 'simples']);
    $err = api_error(api_call('POST', '/pages', $token, ['title' => 'Outra', 'slug' => 'promo', 'template' => 'simples']), 422, 'validation_failed');
    check(isset($err['fields']['slug']), 'slug: ' . json_encode($err));
    check_same(1, apg_count());

    // O mesmo slug sob outro pai não colide.
    apg_create($token, ['title' => 'Promo', 'slug' => 'promo', 'template' => 'simples', 'parent' => 'servicos']);
    check_same(2, apg_count());
});

test('API páginas: POST confere obrigatórios, tipos, template, pai e campos antes de gravar', function () {
    apg_boot();
    $token = apg_full();
    $err = api_error(api_call('POST', '/pages', $token, '{}'), 422, 'validation_failed');
    check(isset($err['fields']['title']) && isset($err['fields']['template']), 'obrigatórios: ' . json_encode($err));

    // Tipo errado nunca vira TypeError/500.
    $err = api_error(api_call('POST', '/pages', $token, ['title' => 5, 'slug' => ['a'], 'template' => true, 'parent' => 7]), 422, 'validation_failed');
    foreach (['title', 'slug', 'template', 'parent'] as $key) {
        check(isset($err['fields'][$key]), "tipo de {$key}: " . json_encode($err));
    }
    $err = api_error(api_call('POST', '/pages', $token, ['title' => null, 'template' => null]), 422, 'validation_failed');
    check(isset($err['fields']['title']) && isset($err['fields']['template']), 'null: ' . json_encode($err));

    $err = api_error(api_call('POST', '/pages', $token, ['title' => 'X', 'template' => 'nada']), 422, 'validation_failed');
    check(isset($err['fields']['template']), 'template inexistente');
    $err = api_error(api_call('POST', '/pages', $token, ['title' => 'X', 'template' => 'simples', 'parent' => 'nada']), 422, 'validation_failed');
    check(isset($err['fields']['parent']), 'pai inexistente');

    // Campo required do template vem no POST; erro de campo e de traduções juntos.
    $err = api_error(api_call('POST', '/pages', $token, [
        'title' => 'X', 'template' => 'landing', 'fields' => ['resumo' => ['a'], 'nada' => 1], 'translations' => ['fr' => []],
        'inventado' => 1,
    ]), 422, 'validation_failed');
    foreach (['fields.chamada', 'fields.resumo', 'fields.nada', 'translations.fr', 'inventado'] as $key) {
        check(isset($err['fields'][$key]), "{$key}: " . json_encode($err));
    }
    api_error(api_call('POST', '/pages', $token, ['title' => 'X', 'template' => 'landing']), 422, 'validation_failed');
    check_same(0, apg_count(), 'nada gravado');
    api_error(api_call('POST', '/pages', $token, '[]'), 422, 'invalid_json');
});

test('API páginas: POST ignora as chaves só de leitura', function () {
    apg_boot();
    $data = apg_create(apg_full(), ['title' => 'A', 'template' => 'simples', 'key' => 'zzz', 'custom' => false, 'url' => 'x', 'updated_at' => 'y']);
    check_same('a', $data['key']);
    check_same(true, $data['custom']);
});

// ─── PATCH em página personalizada ────────────────────────────────────────

test('API páginas: PATCH de personalizada muda título, slug, pai e campos; o resto fica', function () {
    apg_boot();
    $token = apg_full();
    apg_create($token, ['title' => 'Promo', 'slug' => 'promo', 'template' => 'landing', 'fields' => ['chamada' => 'Oi', 'resumo' => 'R']]);

    $data = api_json(api_call('PATCH', '/pages/promo', $token, ['title' => 'Promoção', 'slug' => 'promocao', 'parent' => 'servicos', 'fields' => ['resumo' => 'Novo']]))['data'];
    check_same('promo', $data['key'], 'a chave não muda com o slug');
    check_same('Promoção', $data['title']);
    check_same('promocao', $data['slug']);
    check_same('servicos', $data['parent']);
    check_same(['chamada' => 'Oi', 'resumo' => 'Novo'], $data['fields'], 'o outro campo fica');
    check_same('https://site.test/servicos/promocao', $data['url']);

    $data = api_json(api_call('PATCH', '/pages/promo', $token, ['parent' => null]))['data'];
    check_same(null, $data['parent'], 'null volta à raiz');
    check_same('Promoção', $data['title']);

    // required: não pode ser esvaziado.
    $err = api_error(api_call('PATCH', '/pages/promo', $token, ['fields' => ['chamada' => '']]), 422, 'validation_failed');
    check(isset($err['fields']['fields.chamada']), 'required');
    // slug null deriva do título (ver api_final_review_test); 5 não é texto.
    $err = api_error(api_call('PATCH', '/pages/promo', $token, ['title' => 5, 'slug' => 5, 'template' => []]), 422, 'validation_failed');
    foreach (['title', 'slug', 'template'] as $key) {
        check(isset($err['fields'][$key]), "tipo de {$key}");
    }
});

test('API páginas: PATCH com slug de irmão dá 422; mudar de pai checa o slug atual', function () {
    apg_boot();
    $token = apg_full();
    apg_create($token, ['title' => 'Promo', 'slug' => 'promo', 'template' => 'simples']);
    apg_create($token, ['title' => 'Outra', 'slug' => 'outra', 'template' => 'simples']);
    $err = api_error(api_call('PATCH', '/pages/outra', $token, ['slug' => 'promo']), 422, 'validation_failed');
    check(isset($err['fields']['slug']), 'slug de irmão');
    check_same('outra', apg_row('outra')['slug']);

    apg_create($token, ['title' => 'Promo', 'slug' => 'promo', 'template' => 'simples', 'parent' => 'servicos']);
    $err = api_error(api_call('PATCH', '/pages/promo-2', $token, ['parent' => null]), 422, 'validation_failed');
    check(isset($err['fields']['slug']), 'o slug atual colide na raiz');
    $err = api_error(api_call('PATCH', '/pages/promo', $token, ['parent' => 'promo']), 422, 'validation_failed');
    check(isset($err['fields']['parent']), 'pai de si mesma');
});

test('API páginas: ida e volta do GET de personalizada não muda nada', function () {
    apg_boot();
    $token = apg_full();
    apg_create($token, [
        'title' => 'Promo', 'slug' => 'promo', 'template' => 'landing', 'parent' => 'servicos',
        'fields' => ['chamada' => 'Oi'], 'seo' => ['meta_title' => 'T'],
        'translations' => ['en' => ['title' => 'Promo EN', 'slug' => 'promo-en', 'fields' => ['chamada' => 'Hi']]],
    ]);
    $before = apg_row('promo');
    $get = api_json(api_call('GET', '/pages/promo', $token))['data'];
    $back = api_json(api_call('PATCH', '/pages/promo', $token, $get))['data'];
    check_same($get, $back, 'a resposta é a mesma');
    $after = apg_row('promo');
    foreach (['title', 'slug', 'template', 'parent_key', 'fields', 'title_translations', 'slug_translations', 'fields_translations'] as $col) {
        check_same($before[$col], $after[$col], $col);
    }
});

test('API páginas: PATCH estreito de tradução não apaga os outros campos nem os do idioma padrão', function () {
    apg_boot();
    $token = apg_full();
    apg_create($token, [
        'title' => 'Promo', 'template' => 'landing', 'fields' => ['chamada' => 'Oi', 'resumo' => 'R'],
        'translations' => ['en' => ['title' => 'Promo EN', 'fields' => ['chamada' => 'Hi', 'resumo' => 'S']]],
    ]);
    $data = api_json(api_call('PATCH', '/pages/promo', $token, ['translations' => ['en' => ['fields' => ['resumo' => 'S2']]]]))['data'];
    check_same(['active' => true, 'title' => 'Promo EN', 'slug' => null, 'fields' => ['chamada' => 'Hi', 'resumo' => 'S2']], $data['translations']['en']);
    check_same(['chamada' => 'Oi', 'resumo' => 'R'], $data['fields']);
});

test('API páginas: trocar de template valida os campos com as defs do novo e troca os campos', function () {
    apg_boot();
    $token = apg_full();
    apg_create($token, ['title' => 'Promo', 'template' => 'landing', 'fields' => ['chamada' => 'Oi', 'resumo' => 'R'], 'seo' => ['meta_title' => 'T']]);

    // O campo do template novo é conferido (texto, não lista); `chamada` não existe lá.
    $err = api_error(api_call('PATCH', '/pages/promo', $token, ['template' => 'simples', 'fields' => ['texto' => ['a'], 'chamada' => 'x']]), 422, 'validation_failed');
    check(isset($err['fields']['fields.texto']) && isset($err['fields']['fields.chamada']), json_encode($err));
    check_same('landing', apg_row('promo')['template']);

    $err = api_error(api_call('PATCH', '/pages/promo', $token, ['template' => 'nada']), 422, 'validation_failed');
    check(isset($err['fields']['template']), 'template inexistente');

    $data = api_json(api_call('PATCH', '/pages/promo', $token, ['template' => 'simples', 'fields' => ['texto' => 'Novo']]))['data'];
    check_same('simples', $data['template']);
    check_same(['texto' => 'Novo'], $data['fields']);
    check_same(['meta_title' => 'T', 'meta_description' => null, 'og_image' => null], $data['seo'], 'o SEO fica');
    check_same(['texto' => 'Novo', 'meta_title' => 'T', 'meta_description' => null, 'og_image' => null], json_decode(apg_row('promo')['fields'], true));

    // Sem `fields` no corpo, os campos do template antigo não sobrevivem.
    api_json(api_call('PATCH', '/pages/promo', $token, ['template' => 'landing', 'fields' => ['chamada' => 'Oi']]));
    $data = api_json(api_call('PATCH', '/pages/promo', $token, ['template' => 'simples']))['data'];
    check_same(['texto' => null], $data['fields']);
});

// ─── DELETE ───────────────────────────────────────────────────────────────

test('API páginas: DELETE de página do site.json dá 422 not_deletable; a personalizada dá 204', function () {
    apg_boot();
    $token = apg_full();
    api_json(api_call('PATCH', '/pages/sobre', $token, ['fields' => ['missao' => 'M']]));
    $err = api_error(api_call('DELETE', '/pages/sobre', $token), 422, 'not_deletable');
    check($err['message'] !== '', 'mensagem');
    check(apg_row('sobre') !== null, 'a linha fica');
    api_error(api_call('DELETE', '/pages/home', $token), 422, 'not_deletable');
    check_same(null, apg_row('home'), 'DELETE de página do JSON sem linha não cria linha');

    $key = apg_create($token, ['title' => 'Promo', 'template' => 'simples'])['key'];
    $r = api_call('DELETE', "/pages/{$key}", $token);
    check_same(204, $r->getStatus());
    check_same('no-store', $r->getHeader('Cache-Control'));
    check_same(null, apg_row($key), 'apagada');
    api_error(api_call('DELETE', "/pages/{$key}", $token), 404, 'not_found');
});

// ─── Presenter ────────────────────────────────────────────────────────────

test('API páginas: os idiomas ativos são lidos de novo a cada requisição', function () {
    apg_boot();
    $token = apg_full();
    api_json(api_call('PATCH', '/pages/sobre', $token, ['translations' => ['en' => ['title' => 'About'], 'es' => ['title' => 'Acerca']]]));
    $data = api_json(api_call('GET', '/pages/sobre', $token))['data'];
    check_same(['en', 'es'], array_keys($data['translations']));

    // Mudar os idiomas no meio do mesmo App: o próximo pedido vê o novo conjunto.
    App::instance()->db->query("UPDATE languages SET enabled = 0 WHERE code = 'es'");
    $data = api_json(api_call('GET', '/pages/sobre', $token))['data'];
    check_same(['en'], array_keys($data['translations']), 'es desligado');
    api_error(api_call('PATCH', '/pages/sobre', $token, ['translations' => ['es' => ['title' => 'X']]]), 422, 'validation_failed');

    App::instance()->db->query("UPDATE languages SET enabled = 1 WHERE code = 'es'");
    $data = api_json(api_call('GET', '/pages/sobre', $token))['data'];
    check_same(['en', 'es'], array_keys($data['translations']), 'es ligado de novo');

});

// ─── Chaves órfãs, ordem estável, chave canônica, template com espaços ─────

test('API páginas: gravar os campos apaga o que o site.json não declara mais, como o painel', function () {
    apg_boot();
    $token = apg_full();
    $db = App::instance()->db;
    sib_page('promo', slug: 'promo', template: 'simples');
    $db->query("UPDATE pages SET fields = ? WHERE page_key = 'promo'", [json_encode(['texto' => 'T', 'orfao' => 'guarde'])]);
    $db->insert('pages', ['page_key' => 'sobre', 'title' => 'Sobre', 'fields' => json_encode(['missao' => 'M', 'orfao' => 'guarde'])]);

    foreach (['promo', 'sobre'] as $key) {
        $get = api_json(api_call('GET', "/pages/{$key}", $token))['data'];
        api_json(api_call('PATCH', "/pages/{$key}", $token, $get));
        $stored = json_decode(apg_row($key)['fields'], true);
        check(!array_key_exists('orfao', $stored), "ida e volta de {$key}");
        api_json(api_call('PATCH', "/pages/{$key}", $token, ['seo' => ['meta_title' => 'S']]));
        $stored = json_decode(apg_row($key)['fields'], true);
        check_same('S', $stored['meta_title']);
        check_same($key === 'promo' ? 'T' : 'M', $stored[$key === 'promo' ? 'texto' : 'missao'], 'o declarado fica');
    }
});

test('API páginas: GET /pages não embaralha títulos iguais entre páginas da lista', function () {
    apg_boot();
    $token = apg_full();
    foreach (['c', 'a', 'd', 'b'] as $slug) {
        sib_page("igual-{$slug}", slug: "igual-{$slug}", template: 'simples');
        App::instance()->db->query('UPDATE pages SET title = ? WHERE page_key = ?', ['Mesmo', "igual-{$slug}"]);
    }
    $keys = [];
    foreach ([1, 2, 3] as $page) {
        $keys = array_merge($keys, array_column(api_json(api_call('GET', '/pages', $token, null, ['page' => (string) $page, 'per_page' => '3']))['data'], 'key'));
    }
    check_same(['home', 'sobre', 'servicos', 'consultoria', 'igual-a', 'igual-b', 'igual-c', 'igual-d'], array_values(array_diff($keys, ['erro'])));
});

test('API páginas: a chave devolvida é a gravada e template com espaços vale no PATCH', function () {
    apg_boot();
    $token = apg_full();
    $key = apg_create($token, ['title' => 'Promo', 'template' => 'simples'])['key'];
    check_same($key, api_json(api_call('GET', "/pages/{$key}", $token))['data']['key']);
    $data = api_json(api_call('PATCH', "/pages/{$key}", $token, ['template' => ' landing ', 'fields' => ['chamada' => 'Oi']]))['data'];
    check_same('landing', $data['template']);
});
