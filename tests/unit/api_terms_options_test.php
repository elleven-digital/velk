<?php

declare(strict_types=1);

use Velk\App;

/**
 * Os endpoints de termos (`/terms/{taxonomia}`) e de opções
 * (`/options/{grupo}`) da API: permissão por área, lista e filtro `parent`,
 * o formato (Presenter::term e Presenter::option), POST/PATCH pelo
 * ApiFieldInput, ApiTranslations e TermService/OptionService. Tudo pelo
 * ApiKernel, com token e corpo injetados.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

/**
 * `categoria` (plana, com campos), `secao` (hierárquica), `pais` (modo list,
 * campos por template), `selo` (sem página); grupos `contato` (com campos) e
 * `rodape` (`translatable: false`).
 */
function atm_boot(): App
{
    $app = api_boot(function (array $site): array {
        $site['taxonomies']['categoria']['fields'] = [
            ['name' => 'cor', 'type' => 'text'],
            ['name' => 'resumo', 'type' => 'textarea'],
            ['name' => 'destaque', 'type' => 'boolean'],
        ];
        $site['taxonomies']['pais'] = [
            'label' => 'Países',
            'slug' => 'pais',
            'templates' => [
                'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => [['name' => 'x', 'type' => 'text']]],
                'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => [['name' => 'y', 'type' => 'text', 'required' => true]]],
            ],
        ];
        $site['taxonomies']['selo'] = ['label' => 'Selos', 'slug' => 'selo', 'has_page' => false];
        $site['options'] = [
            'contato' => ['label' => 'Contato', 'fields' => [
                ['name' => 'email', 'type' => 'text'],
                ['name' => 'fone', 'type' => 'text'],
                ['name' => 'aviso', 'type' => 'textarea'],
                ['name' => 'ativo', 'type' => 'boolean'],
            ]],
            'rodape' => ['label' => 'Rodapé', 'translatable' => false, 'fields' => [['name' => 'texto', 'type' => 'text']]],
        ];
        return $site;
    });
    $app->db->query('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT, active_translations TEXT NULL, updated_at TEXT)');
    \Velk\Models\Option::flushCache();
    return $app;
}

function atm_full(): string
{
    return api_token([
        'terms:categoria' => ['read', 'write'], 'terms:secao' => ['read', 'write'],
        'terms:pais' => ['read', 'write'], 'terms:selo' => ['read', 'write'],
        'options:contato' => ['read', 'write'], 'options:rodape' => ['read', 'write'],
    ]);
}

/** POST /terms/{taxonomia} e devolve o `data` (falha se não for 201). */
function atm_create(string $token, array $body, string $taxonomy = 'categoria'): array
{
    return api_json(api_call('POST', "/terms/{$taxonomy}", $token, $body), 201)['data'];
}

/** Os campos de `categoria` completos: o que não veio sai null (booleano, false), como no painel. */
function atm_cat(array $fields): array
{
    return $fields + ['cor' => null, 'resumo' => null, 'destaque' => false];
}

/** Ordena as chaves em todos os níveis, para comparar mapas sem depender da ordem. */
function atm_ks(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    $value = array_map('atm_ks', $value);
    if (!array_is_list($value)) {
        ksort($value);
    }
    return $value;
}

/** A linha do termo no banco, para conferir o que a ida e volta não pode mudar. */
function atm_row(int $id): ?array
{
    return App::instance()->db->fetch('SELECT * FROM terms WHERE id = ?', [$id]);
}

function atm_setting(string $group): ?array
{
    return App::instance()->db->fetch('SELECT * FROM settings WHERE setting_key = ?', ["options.{$group}"]);
}

// ─── Termos: permissão e rotas ────────────────────────────────────────────

test('API termos: taxonomia inexistente dá 404 antes da permissão; sem a área ou só com read dá 403', function () {
    atm_boot();
    api_error(api_call('GET', '/terms/nada', api_token([])), 404, 'not_found');
    api_error(api_call('GET', '/terms/categoria', api_token(['terms:secao' => ['read']])), 403, 'forbidden');

    $id = atm_create(atm_full(), ['name' => 'Notícias'])['id'];
    $read = api_token(['terms:categoria' => ['read']]);
    api_json(api_call('GET', '/terms/categoria', $read));
    api_json(api_call('GET', "/terms/categoria/{$id}", $read));
    api_error(api_call('POST', '/terms/categoria', $read, ['name' => 'X']), 403, 'forbidden');
    api_error(api_call('PATCH', "/terms/categoria/{$id}", $read, ['name' => 'X']), 403, 'forbidden');
    check_same('Notícias', atm_row($id)['name'], 'nada mudou');
});

test('API termos: DELETE dá 405 com Allow, mesmo para quem tem todas as ações', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, ['name' => 'Notícias'])['id'];

    $r = api_call('DELETE', "/terms/categoria/{$id}", $token);
    api_error($r, 405, 'method_not_allowed');
    check_same('GET, PATCH', $r->getHeader('Allow'), 'Allow');
    api_error(api_call('DELETE', '/terms/categoria', $token), 405, 'method_not_allowed');
    check(atm_row($id) !== null, 'o termo fica');
});

test('API termos: GET de termo de outra taxonomia ou inexistente dá 404', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, ['name' => 'Notícias'])['id'];
    api_error(api_call('GET', "/terms/secao/{$id}", $token), 404, 'not_found');
    api_error(api_call('PATCH', "/terms/secao/{$id}", $token, ['name' => 'X']), 404, 'not_found');
    api_error(api_call('GET', '/terms/categoria/9999', $token), 404, 'not_found');
    check_same('Notícias', atm_row($id)['name']);
});

// ─── Termos: leitura ──────────────────────────────────────────────────────

test('API termos: GET devolve o formato da spec', function () {
    atm_boot();
    $token = atm_full();
    $created = atm_create($token, [
        'name' => 'Notícias',
        'fields' => ['cor' => 'azul', 'destaque' => true],
        'translations' => ['en' => ['name' => 'News', 'slug' => 'news', 'fields' => ['cor' => 'blue']]],
    ]);
    $data = api_json(api_call('GET', "/terms/categoria/{$created['id']}", $token))['data'];
    check_same(['id', 'taxonomy', 'name', 'slug', 'template', 'parent_id', 'fields', 'translations', 'url', 'sort_order'], array_keys($data));
    check_same('categoria', $data['taxonomy']);
    check_same('Notícias', $data['name']);
    check_same('noticias', $data['slug']);
    check_same(null, $data['template']);
    check_same(null, $data['parent_id']);
    check_same(atm_ks(atm_cat(['cor' => 'azul', 'destaque' => true])), atm_ks($data['fields']));
    check_same(['en' => ['active' => true, 'name' => 'News', 'slug' => 'news', 'fields' => ['cor' => 'blue']]], $data['translations']);
    check_same('https://site.test/categoria/noticias', $data['url']);
    check_same(0, $data['sort_order']);

    $empty = atm_create($token, ['name' => 'Vazio']);
    $raw = api_call('GET', "/terms/categoria/{$empty['id']}", $token)->getBody();
    check(str_contains($raw, '"translations":{}'), 'translations: ' . $raw);
});

test('API termos: taxonomia sem página tem url null', function () {
    atm_boot();
    $data = atm_create(atm_full(), ['name' => 'Novo'], 'selo');
    check_same(null, $data['url']);
});

test('API termos: lista paginada com meta.total, só da taxonomia', function () {
    atm_boot();
    $token = atm_full();
    foreach (['Beta', 'Alfa', 'Gama'] as $name) {
        atm_create($token, ['name' => $name]);
    }
    atm_create($token, ['name' => 'Outra'], 'secao');

    $list = api_json(api_call('GET', '/terms/categoria', $token));
    check_same(['Alfa', 'Beta', 'Gama'], array_column($list['data'], 'name'));
    check_same(['page' => 1, 'per_page' => 20, 'total' => 3], $list['meta']);

    $page = api_json(api_call('GET', '/terms/categoria', $token, null, ['per_page' => '2', 'page' => '2']));
    check_same(['Gama'], array_column($page['data'], 'name'));
    check_same(3, $page['meta']['total']);
});

test('API termos: filtro parent aceita id e root; valor inválido dá 422', function () {
    atm_boot();
    $token = atm_full();
    $a = atm_create($token, ['name' => 'A'], 'secao')['id'];
    $b = atm_create($token, ['name' => 'B', 'parent_id' => $a], 'secao')['id'];
    atm_create($token, ['name' => 'C', 'parent_id' => $a], 'secao');
    atm_create($token, ['name' => 'D', 'parent_id' => $b], 'secao');

    $names = static fn(array $query): array => array_column(api_json(api_call('GET', '/terms/secao', $token, null, $query))['data'], 'name');
    check_same(['A'], $names(['parent' => 'root']));
    check_same(['B', 'C'], $names(['parent' => (string) $a]));
    check_same(['D'], $names(['parent' => (string) $b]));
    check_same(1, api_json(api_call('GET', '/terms/secao', $token, null, ['parent' => 'root']))['meta']['total']);

    foreach (['abc', '0', '-1', '01', '1.5', '1e3', ' 1', ''] as $bad) {
        $err = api_error(api_call('GET', '/terms/secao', $token, null, ['parent' => $bad]), 422, 'validation_failed');
        check(isset($err['fields']['parent']), "parent={$bad}");
    }
    $err = api_error(api_call('GET', '/terms/secao', $token, null, ['parent' => ['1']]), 422, 'validation_failed');
    check(isset($err['fields']['parent']), 'parent[]');
});

// ─── Termos: escrita ──────────────────────────────────────────────────────

test('API termos: POST cria com slug derivado e a resposta é 201', function () {
    atm_boot();
    $data = atm_create(atm_full(), ['name' => 'Notícias do Dia', 'fields' => ['cor' => 'azul']]);
    check_same('noticias-do-dia', $data['slug']);
    check_same(atm_cat(['cor' => 'azul']), $data['fields']);
    check_same('Notícias do Dia', atm_row($data['id'])['name']);

    $err = api_error(api_call('POST', '/terms/categoria', atm_full(), ['fields' => []]), 422, 'validation_failed');
    check(isset($err['fields']['name']), 'name obrigatório');
});

test('API termos: pai de outra taxonomia dá 422 em parent_id e nada é gravado', function () {
    atm_boot();
    $token = atm_full();
    $outro = atm_create($token, ['name' => 'Categoria'])['id'];
    $count = (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM terms');

    $err = api_error(api_call('POST', '/terms/secao', $token, ['name' => 'Filho', 'parent_id' => $outro]), 422, 'validation_failed');
    check(isset($err['fields']['parent_id']), 'parent_id: ' . json_encode($err));
    check_same($count, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM terms'), 'nada gravado');

    $err = api_error(api_call('POST', '/terms/secao', $token, ['name' => 'Filho', 'parent_id' => 9999]), 422, 'validation_failed');
    check(isset($err['fields']['parent_id']), 'pai inexistente');
    foreach (['1', 0, -3, 1.5, true] as $bad) {
        $err = api_error(api_call('POST', '/terms/secao', $token, ['name' => 'Filho', 'parent_id' => $bad]), 422, 'validation_failed');
        check(isset($err['fields']['parent_id']), 'parent_id ' . json_encode($bad));
    }
});

test('API termos: ciclo de pais dá 422; pai em taxonomia plana também', function () {
    atm_boot();
    $token = atm_full();
    $a = atm_create($token, ['name' => 'A'], 'secao')['id'];
    $b = atm_create($token, ['name' => 'B', 'parent_id' => $a], 'secao')['id'];

    $err = api_error(api_call('PATCH', "/terms/secao/{$a}", $token, ['parent_id' => $b]), 422, 'validation_failed');
    check(isset($err['fields']['parent_id']), 'ciclo');
    $err = api_error(api_call('PATCH', "/terms/secao/{$a}", $token, ['parent_id' => $a]), 422, 'validation_failed');
    check(isset($err['fields']['parent_id']), 'o próprio');
    check_same(null, atm_row($a)['parent_id']);

    $flat = atm_create($token, ['name' => 'Plana'])['id'];
    $err = api_error(api_call('POST', '/terms/categoria', $token, ['name' => 'X', 'parent_id' => $flat]), 422, 'validation_failed');
    check(isset($err['fields']['parent_id']), 'taxonomia plana');
    // O null que o GET devolve é aceito.
    api_json(api_call('PATCH', "/terms/categoria/{$flat}", $token, ['parent_id' => null]));
});

test('API termos: chave desconhecida, tipos errados e campo inválido dão 422 por campo, sem gravar', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, ['name' => 'Notícias'])['id'];
    $before = atm_row($id);

    $err = api_error(api_call('PATCH', "/terms/categoria/{$id}", $token, [
        'nome' => 'x',
        'name' => 5,
        'slug' => [],
        'fields' => ['cor' => ['a'], 'inexistente' => 'x'],
        'translations' => ['name' => 'A', 'translations' => 'en'],
    ]), 422, 'validation_failed');
    foreach (['nome', 'name', 'slug', 'fields.cor', 'fields.inexistente', 'translations.name'] as $path) {
        check(isset($err['fields'][$path]), "{$path}: " . json_encode($err['fields']));
    }
    check_same($before, atm_row($id), 'banco igual');

    $err = api_error(api_call('PATCH', "/terms/categoria/{$id}", $token, ['template' => 3]), 422, 'validation_failed');
    check(isset($err['fields']['template']), 'template não texto');

    foreach (['[]', '"x"', '', '{'] as $raw) {
        api_error(api_call('PATCH', "/terms/categoria/{$id}", $token, $raw), 422, 'invalid_json');
    }
    check_same($before, atm_row($id));
});

test('API termos: as chaves só de leitura no corpo são ignoradas', function () {
    atm_boot();
    $token = atm_full();
    $data = atm_create($token, ['name' => 'Notícias', 'id' => 99, 'taxonomy' => 'secao', 'url' => 'x', 'sort_order' => 7]);
    check($data['id'] !== 99, 'id');
    check_same('categoria', $data['taxonomy']);
    check_same(0, $data['sort_order']);
});

test('API termos: slug repetido entre irmãos ganha sufixo', function () {
    atm_boot();
    $token = atm_full();
    atm_create($token, ['name' => 'Notícias']);
    $second = atm_create($token, ['name' => 'Notícias']);
    check_same('noticias-2', $second['slug']);
});

test('API termos: modo list exige template válido; campos validados com as defs do template', function () {
    atm_boot();
    $token = atm_full();
    $err = api_error(api_call('POST', '/terms/pais', $token, ['name' => 'Brasil']), 422, 'validation_failed');
    check(isset($err['fields']['template']), 'template obrigatório');
    $err = api_error(api_call('POST', '/terms/pais', $token, ['name' => 'Brasil', 'template' => 'zzz']), 422, 'validation_failed');
    check(isset($err['fields']['template']), 'template inexistente');

    $err = api_error(api_call('POST', '/terms/pais', $token, ['name' => 'Brasil', 'template' => 'b', 'fields' => ['x' => '1']]), 422, 'validation_failed');
    check(isset($err['fields']['fields.x']) && isset($err['fields']['fields.y']), 'defs do template b: ' . json_encode($err['fields']));

    $ok = atm_create($token, ['name' => 'Brasil', 'template' => 'a', 'fields' => ['x' => 'um']], 'pais');
    check_same('a', $ok['template']);
    check_same(['x' => 'um'], $ok['fields']);
});

test('API termos: PATCH que troca o template troca os campos do template, mesmo sem fields no corpo', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, ['name' => 'Brasil', 'template' => 'a', 'fields' => ['x' => 'um']], 'pais')['id'];

    // O PATCH não é criação: o required do template novo não é exigido, e o
    // valor do template antigo não sobrevive, nem sem `fields` no corpo.
    $data = api_json(api_call('PATCH', "/terms/pais/{$id}", $token, ['template' => 'b']))['data'];
    check_same('b', $data['template']);
    check_same(['y' => null], $data['fields']);
    check_same(['y' => null], json_decode(atm_row($id)['fields'], true), 'x do template antigo caiu');

    // Campos do template antigo mandados junto são desconhecidos no novo.
    $err = api_error(api_call('PATCH', "/terms/pais/{$id}", $token, ['template' => 'a', 'fields' => ['y' => 'z']]), 422, 'validation_failed');
    check(isset($err['fields']['fields.y']), 'y é do template antigo');
    check_same('b', atm_row($id)['template'], 'nada gravado');

    $data = api_json(api_call('PATCH', "/terms/pais/{$id}", $token, ['template' => 'a', 'fields' => ['x' => 'dois']]))['data'];
    check_same(['x' => 'dois'], $data['fields']);
});

test('API termos: PATCH parcial mantém o resto; o slug não muda se o nome muda', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, [
        'name' => 'Notícias',
        'fields' => ['cor' => 'azul', 'resumo' => 'R'],
        'translations' => ['en' => ['name' => 'News', 'fields' => ['cor' => 'blue']]],
    ])['id'];

    $data = api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, ['name' => 'Novidades']))['data'];
    check_same('Novidades', $data['name']);
    check_same('noticias', $data['slug']);
    check_same(atm_cat(['cor' => 'azul', 'resumo' => 'R']), $data['fields']);
    check_same('News', $data['translations']['en']['name']);

    $data = api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, ['fields' => ['cor' => 'verde']]))['data'];
    check_same(atm_cat(['cor' => 'verde', 'resumo' => 'R']), $data['fields'], 'resumo fica');
});

test('API termos: PATCH de um campo traduzido mantém os outros em en e os do idioma padrão', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, [
        'name' => 'Notícias',
        'fields' => ['cor' => 'azul', 'resumo' => 'Resumo'],
        'translations' => ['en' => ['name' => 'News', 'slug' => 'news', 'fields' => ['cor' => 'blue', 'resumo' => 'Summary']]],
    ])['id'];

    $data = api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, ['translations' => ['en' => ['fields' => ['resumo' => 'Short']]]]))['data'];
    check_same(['active' => true, 'fields' => ['cor' => 'blue', 'resumo' => 'Short'], 'name' => 'News', 'slug' => 'news'], atm_ks($data['translations']['en']));
    check_same(atm_cat(['cor' => 'azul', 'resumo' => 'Resumo']), $data['fields']);

    $data = api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, ['translations' => ['en' => null]]))['data'];
    check_same([], $data['translations'], 'null remove o idioma');
    check_same('Notícias', $data['name']);

    $err = api_error(api_call('PATCH', "/terms/categoria/{$id}", $token, ['translations' => ['fr' => ['name' => 'X']]]), 422, 'validation_failed');
    check(isset($err['fields']['translations.fr']), 'idioma desconhecido');
});

test('API termos: slug traduzido que disputa endereço devolve slug_conflict', function () {
    atm_boot();
    $token = atm_full();
    atm_create($token, ['name' => 'Um', 'translations' => ['en' => ['name' => 'One', 'slug' => 'same']]]);
    $r = api_json(api_call('POST', '/terms/categoria', $token, ['name' => 'Dois', 'translations' => ['en' => ['name' => 'Two', 'slug' => 'same']]]), 201);
    $codes = array_column($r['warnings'] ?? [], 'code');
    check(in_array('slug_conflict', $codes, true), 'avisos: ' . json_encode($r['warnings'] ?? null));
});

test('API termos: GET e PATCH com o data inteiro deixa o banco igual e responde 200', function () {
    atm_boot();
    $token = atm_full();
    $parent = atm_create($token, ['name' => 'Pai'], 'secao')['id'];
    $id = atm_create($token, [
        'name' => 'Notícias',
        'fields' => ['cor' => 'azul', 'resumo' => 'R', 'destaque' => true],
        'translations' => ['en' => ['name' => 'News', 'slug' => 'news', 'fields' => ['cor' => 'blue']]],
    ])['id'];
    $child = atm_create($token, ['name' => 'Filho', 'parent_id' => $parent], 'secao')['id'];
    $pais = atm_create($token, ['name' => 'Brasil', 'template' => 'a', 'fields' => ['x' => 'um']], 'pais')['id'];

    foreach ([['categoria', $id], ['secao', $child], ['pais', $pais]] as [$tax, $termId]) {
        $before = atm_row($termId);
        $data = api_json(api_call('GET', "/terms/{$tax}/{$termId}", $token))['data'];
        api_json(api_call('PATCH', "/terms/{$tax}/{$termId}", $token, $data));
        check_same($before, atm_row($termId), "ida e volta de {$tax}");
    }
});

test('API termos: termo gravado fora da API (chave órfã) volta sem 422 e gravar os campos a apaga', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, ['name' => 'Notícias', 'fields' => ['cor' => 'azul']])['id'];
    App::instance()->db->query('UPDATE terms SET fields = ? WHERE id = ?', [json_encode(['cor' => 'azul', 'orfao' => 'guarde']), $id]);

    $data = api_json(api_call('GET', "/terms/categoria/{$id}", $token))['data'];
    check(!array_key_exists('orfao', $data['fields']), 'órfã não sai no GET');
    api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, $data));
    api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, ['fields' => ['cor' => 'verde']]));
    $stored = json_decode(atm_row($id)['fields'], true);
    check(!array_key_exists('orfao', $stored), 'órfã sai');
    check_same('verde', $stored['cor']);
});

// ─── Opções ───────────────────────────────────────────────────────────────

test('API opções: grupo fora do site.json dá 404, e nada é gravado', function () {
    atm_boot();
    $token = atm_full();
    api_error(api_call('GET', '/options/nada', $token), 404, 'not_found');
    api_error(api_call('PATCH', '/options/nada', $token, ['fields' => ['x' => '1']]), 404, 'not_found');
    check_same(null, atm_setting('nada'), 'sem linha');
});

test('API opções: /options/subscriptions dá 404 mesmo com a área gravada à mão no token', function () {
    atm_boot();
    // O ApiToken::create() limparia a área desconhecida; grava-se no banco, à mão.
    $token = api_token(['options:contato' => ['read']]);
    App::instance()->db->query('UPDATE api_tokens SET permissions = ?', [json_encode(['options:subscriptions' => ['read', 'write']])]);
    api_error(api_call('GET', '/options/subscriptions', $token), 404, 'not_found');
    api_error(api_call('PATCH', '/options/subscriptions', $token, ['fields' => []]), 404, 'not_found');
    check_same(null, atm_setting('subscriptions'));
});

test('API opções: sem a área dá 403; só com read, PATCH dá 403', function () {
    atm_boot();
    api_error(api_call('GET', '/options/contato', api_token(['options:rodape' => ['read']])), 403, 'forbidden');
    $read = api_token(['options:contato' => ['read']]);
    api_json(api_call('GET', '/options/contato', $read));
    api_error(api_call('PATCH', '/options/contato', $read, ['fields' => ['email' => 'a@b.c']]), 403, 'forbidden');
    check_same(null, atm_setting('contato'), 'nada gravado');
    // Opções não têm POST nem DELETE.
    api_error(api_call('DELETE', '/options/contato', atm_full()), 405, 'method_not_allowed');
    api_error(api_call('POST', '/options/contato', atm_full(), []), 405, 'method_not_allowed');
});

test('API opções: GET devolve group, label, fields e translations; grupo nunca gravado sai vazio sem gravar', function () {
    atm_boot();
    $token = atm_full();
    $data = api_json(api_call('GET', '/options/contato', $token))['data'];
    check_same(['group', 'label', 'fields', 'translations'], array_keys($data));
    check_same('contato', $data['group']);
    check_same('Contato', $data['label']);
    check_same([], $data['fields']);
    $raw = api_call('GET', '/options/contato', $token)->getBody();
    check(str_contains($raw, '"fields":{}') && str_contains($raw, '"translations":{}'), 'objetos vazios: ' . $raw);
    check_same(null, atm_setting('contato'), 'o GET não grava');

    $semRotulo = api_json(api_call('GET', '/options/rodape', $token))['data'];
    check_same('Rodapé', $semRotulo['label']);
});

test('API opções: PATCH de um campo mantém os outros', function () {
    atm_boot();
    $token = atm_full();
    api_json(api_call('PATCH', '/options/contato', $token, ['fields' => ['email' => 'a@b.c', 'fone' => '123', 'aviso' => 'Oi']]));

    $data = api_json(api_call('PATCH', '/options/contato', $token, ['fields' => ['fone' => '999']]))['data'];
    check_same('a@b.c', $data['fields']['email']);
    check_same('999', $data['fields']['fone']);
    check_same('Oi', $data['fields']['aviso']);
    $stored = json_decode(atm_setting('contato')['value'], true);
    check_same(['a@b.c', '999', 'Oi'], [$stored['email'], $stored['fone'], $stored['aviso']]);

    // Sem `fields` nem `translations`, nada muda.
    $before = atm_setting('contato');
    api_json(api_call('PATCH', '/options/contato', $token, new stdClass()));
    check_same($before, atm_setting('contato'));
});

test('API opções: chave desconhecida, campo inválido e tipos errados dão 422 por campo, sem gravar', function () {
    atm_boot();
    $token = atm_full();
    api_json(api_call('PATCH', '/options/contato', $token, ['fields' => ['email' => 'a@b.c']]));
    $before = atm_setting('contato');

    $err = api_error(api_call('PATCH', '/options/contato', $token, [
        'nome' => 'x',
        'fields' => ['fone' => ['a'], 'inexistente' => 'x'],
        'translations' => ['en' => ['name' => 'N', 'slug' => 's', 'fields' => ['aviso' => ['a']]]],
    ]), 422, 'validation_failed');
    foreach (['nome', 'fields.fone', 'fields.inexistente', 'translations.en.name', 'translations.en.slug', 'translations.en.fields.aviso'] as $path) {
        check(isset($err['fields'][$path]), "{$path}: " . json_encode($err['fields']));
    }
    check_same($before, atm_setting('contato'), 'banco igual');

    $err = api_error(api_call('PATCH', '/options/contato', $token, ['fields' => 'x']), 422, 'validation_failed');
    check(isset($err['fields']['fields']), 'fields não objeto');
    $err = api_error(api_call('PATCH', '/options/contato', $token, ['translations' => ['en' => 'x']]), 422, 'validation_failed');
    check(isset($err['fields']['translations.en']), 'idioma não objeto');
    api_error(api_call('PATCH', '/options/contato', $token, '[1]'), 422, 'invalid_json');
});

test('API opções: traduções por idioma, campo a campo; null remove o idioma', function () {
    atm_boot();
    $token = atm_full();
    api_json(api_call('PATCH', '/options/contato', $token, ['fields' => ['aviso' => 'Oi', 'fone' => '1']]));

    $data = api_json(api_call('PATCH', '/options/contato', $token, ['translations' => ['en' => ['fields' => ['aviso' => 'Hi', 'fone' => '2']]]]))['data'];
    check_same(['en' => ['active' => true, 'fields' => ['aviso' => 'Hi', 'fone' => '2']]], atm_ks($data['translations']));

    $data = api_json(api_call('PATCH', '/options/contato', $token, ['translations' => ['en' => ['fields' => ['aviso' => 'Hello']]]]))['data'];
    check_same(['en' => ['active' => true, 'fields' => ['aviso' => 'Hello', 'fone' => '2']]], atm_ks($data['translations']), 'fone fica');
    check_same('Oi', $data['fields']['aviso'], 'idioma padrão intacto');

    $data = api_json(api_call('PATCH', '/options/contato', $token, ['translations' => ['en' => ['fields' => ['aviso' => null]]]]))['data'];
    check_same(['en' => ['active' => true, 'fields' => ['aviso' => null, 'fone' => '2']]], atm_ks($data['translations']), 'null deixa o campo em branco');

    $data = api_json(api_call('PATCH', '/options/contato', $token, ['translations' => ['en' => null]]))['data'];
    check_same([], $data['translations'], 'null remove o idioma');
    check_same('Oi', $data['fields']['aviso']);

    $err = api_error(api_call('PATCH', '/options/contato', $token, ['translations' => ['fr' => ['fields' => ['aviso' => 'x']]]]), 422, 'validation_failed');
    check(isset($err['fields']['translations.fr']), 'idioma desconhecido');
});

test('API opções: translations num grupo translatable:false dá 422; {} passa e nada é gravado', function () {
    atm_boot();
    $token = atm_full();
    api_json(api_call('PATCH', '/options/rodape', $token, ['fields' => ['texto' => 'T']]));
    $before = atm_setting('rodape');

    $err = api_error(api_call('PATCH', '/options/rodape', $token, ['translations' => ['en' => ['fields' => ['texto' => 'X']]]]), 422, 'validation_failed');
    check(isset($err['fields']['translations']), 'translations: ' . json_encode($err['fields']));
    $err = api_error(api_call('PATCH', '/options/rodape', $token, ['translations' => 'x']), 422, 'validation_failed');
    check(isset($err['fields']['translations']), 'não objeto');
    check_same($before, atm_setting('rodape'), 'banco igual');

    $data = api_json(api_call('PATCH', '/options/rodape', $token, ['translations' => new stdClass(), 'fields' => ['texto' => 'Novo']]))['data'];
    check_same('Novo', $data['fields']['texto']);
    check_same([], $data['translations']);
});

test('API opções: GET e PATCH com o data inteiro deixa o banco igual e responde 200', function () {
    atm_boot();
    $token = atm_full();
    api_json(api_call('PATCH', '/options/contato', $token, [
        'fields' => ['email' => 'a@b.c', 'fone' => '1', 'aviso' => 'Oi', 'ativo' => true],
        'translations' => ['en' => ['fields' => ['aviso' => 'Hi']]],
    ]));
    $before = atm_setting('contato');

    $data = api_json(api_call('GET', '/options/contato', $token))['data'];
    api_json(api_call('PATCH', '/options/contato', $token, $data));
    check_same($before, atm_setting('contato'), 'ida e volta');
});

test('API opções: chave órfã gravada fora da API não sai no GET e gravar os campos a apaga', function () {
    atm_boot();
    $token = atm_full();
    api_json(api_call('PATCH', '/options/contato', $token, ['fields' => ['email' => 'a@b.c']]));
    App::instance()->db->query(
        'UPDATE settings SET value = ? WHERE setting_key = ?',
        [json_encode(['email' => 'a@b.c', 'orfao' => 'guarde']), 'options.contato']
    );
    \Velk\Models\Option::flushCache();

    $data = api_json(api_call('GET', '/options/contato', $token))['data'];
    check(!array_key_exists('orfao', $data['fields']), 'órfã não sai');
    api_json(api_call('PATCH', '/options/contato', $token, $data));
    api_json(api_call('PATCH', '/options/contato', $token, ['fields' => ['fone' => '9']]));
    $stored = json_decode(atm_setting('contato')['value'], true);
    check(!array_key_exists('orfao', $stored), 'órfã sai');
    check_same(['a@b.c', '9'], [$stored['email'], $stored['fone']], 'os declarados ficam');
});

test('API termos: chave órfã no pacote traduzido sai no PATCH de outro campo; en:null remove o idioma inteiro', function () {
    atm_boot();
    $token = atm_full();
    $id = atm_create($token, ['name' => 'Notícias', 'translations' => ['en' => ['name' => 'News', 'fields' => ['cor' => 'blue']]]])['id'];
    App::instance()->db->query('UPDATE terms SET fields_translations = ? WHERE id = ?', [json_encode(['en' => ['cor' => 'blue', 'orfao' => 'o']]), $id]);

    api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, ['translations' => ['en' => ['fields' => ['resumo' => 'R']]]]));
    check_same(['cor' => 'blue', 'resumo' => 'R'], atm_ks(json_decode(atm_row($id)['fields_translations'], true)['en']));

    // O GET mandado de volta não muda o banco.
    $before = atm_row($id);
    $data = api_json(api_call('GET', "/terms/categoria/{$id}", $token))['data'];
    api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, $data));
    check_same($before, atm_row($id), 'ida e volta');

    api_json(api_call('PATCH', "/terms/categoria/{$id}", $token, ['translations' => ['en' => null]]));
    check_same(null, atm_row($id)['fields_translations'], 'null remove o idioma');
});

test('API opções: chave órfã no pacote traduzido sai no PATCH de outro campo', function () {
    atm_boot();
    $token = atm_full();
    api_json(api_call('PATCH', '/options/contato', $token, ['fields' => ['aviso' => 'Oi'], 'translations' => ['en' => ['fields' => ['aviso' => 'Hi']]]]));
    App::instance()->db->query(
        'UPDATE settings SET value_translations = ? WHERE setting_key = ?',
        [json_encode(['en' => ['aviso' => 'Hi', 'orfao' => 'o']]), 'options.contato']
    );

    api_json(api_call('PATCH', '/options/contato', $token, ['translations' => ['en' => ['fields' => ['fone' => '2']]]]));
    check_same(['aviso' => 'Hi', 'fone' => '2'], atm_ks(json_decode(atm_setting('contato')['value_translations'], true)['en']));

    api_json(api_call('PATCH', '/options/contato', $token, ['translations' => ['en' => null]]));
    check_same(null, atm_setting('contato')['value_translations'], 'null remove o idioma');
});
