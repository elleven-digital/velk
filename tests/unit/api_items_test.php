<?php

declare(strict_types=1);

use Velk\Api\ApiRequest;
use Velk\App;
use Velk\Models\Item;
use Velk\Request;

/**
 * Os endpoints de itens da API (`/items/{type}`): permissão por tipo, lista
 * com filtros, o formato do item (Presenter::item), POST/PATCH pelo
 * ApiFieldInput, ApiTranslations e ItemService, e DELETE. Tudo pelo
 * ApiKernel, com token e corpo injetados.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

/**
 * `post` com campos, taxonomias `categoria` e `secao` (hierárquica); `servico`
 * sem página; `pagina` com campos por template; a taxonomia `pais` não é do
 * `post`.
 */
function ait_boot(): App
{
    return api_boot(function (array $site): array {
        $site['item_types']['post']['taxonomies'] = ['categoria', 'secao'];
        $site['item_types']['post']['fields'] = [
            ['name' => 'subtitulo', 'type' => 'text'],
            ['name' => 'resumo', 'type' => 'textarea'],
            ['name' => 'conteudo', 'type' => 'richtext'],
            ['name' => 'destaque', 'type' => 'boolean'],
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
                'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => [['name' => 'x', 'type' => 'text']]],
                'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => [['name' => 'y', 'type' => 'text', 'required' => true]]],
            ],
        ];
        $site['taxonomies']['pais'] = ['label' => 'Países', 'slug' => 'pais'];
        return $site;
    });
}

/** Token com todas as ações em `items:post`. */
function ait_full(): string
{
    return api_token(['items:post' => ['read', 'write', 'delete']]);
}

/** POST /items/post e devolve o `data` (falha se não for 201). */
function ait_create(string $token, array $body, string $type = 'post'): array
{
    return api_json(api_call('POST', "/items/{$type}", $token, $body), 201)['data'];
}

/** A linha do item no banco (o que a ida e volta não pode mudar) e os termos. */
function ait_row(int $id): array
{
    $db = App::instance()->db;
    $row = $db->fetch(
        'SELECT title, slug, status, template, parent_id, fields, published_at,
                title_translations, slug_translations, fields_translations, sort_order
         FROM items WHERE id = ?',
        [$id]
    );
    $row['terms'] = array_map(
        static fn(array $r): int => (int) $r['term_id'],
        $db->fetchAll('SELECT term_id FROM item_term WHERE item_id = ? ORDER BY term_id', [$id])
    );
    return $row;
}

function ait_count(): int
{
    return (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM items');
}

// ─── Área e permissão ─────────────────────────────────────────────────────

test('API itens: tipo inexistente dá 404 antes da checagem de permissão', function () {
    ait_boot();
    $none = api_token([]);
    api_error(api_call('GET', '/items/nada', $none), 404, 'not_found');
    api_error(api_call('POST', '/items/nada', $none, ['title' => 'X']), 404, 'not_found');
    api_error(api_call('GET', '/items/nada/1', ait_full()), 404, 'not_found');
});

test('API itens: sem items:post dá 403; só com read, POST, PATCH e DELETE dão 403', function () {
    ait_boot();
    $other = api_token(['items:servico' => ['read', 'write', 'delete']]);
    api_error(api_call('GET', '/items/post', $other), 403, 'forbidden');

    $read = api_token(['items:post' => ['read']]);
    api_json(api_call('GET', '/items/post', $read));
    api_error(api_call('POST', '/items/post', $read, ['title' => 'X']), 403, 'forbidden');
    check_same(0, ait_count(), 'nada gravado');

    $id = sib_item('post', 'a');
    api_error(api_call('PATCH', "/items/post/{$id}", $read, ['title' => 'Y']), 403, 'forbidden');
    api_error(api_call('DELETE', "/items/post/{$id}", $read), 403, 'forbidden');
    check_same('A', Item::find($id)->title);
});

test('API itens: DELETE com delete dá 204 e apaga; item de outro tipo dá 404', function () {
    ait_boot();
    $token = ait_full();
    $id = sib_item('post', 'a');
    $other = sib_item('docs', 'b');

    api_error(api_call('DELETE', "/items/post/{$other}", $token), 404, 'not_found');
    check(Item::find($other) !== null, 'o item de outro tipo fica');

    $r = api_call('DELETE', "/items/post/{$id}", $token);
    check_same(204, $r->getStatus());
    check_same('no-store', $r->getHeader('Cache-Control'));
    check_same(null, Item::find($id));
    api_error(api_call('DELETE', "/items/post/{$id}", $token), 404, 'not_found');
});

// ─── Lista ─────────────────────────────────────────────────────────────────

test('API itens: lista paginada com meta.total, só do tipo', function () {
    ait_boot();
    foreach (['a', 'b', 'c'] as $slug) {
        sib_item('post', $slug);
    }
    sib_item('docs', 'outro');
    $token = ait_full();

    $body = api_json(api_call('GET', '/items/post', $token, null, ['page' => '2', 'per_page' => '2']));
    check_same(['page' => 2, 'per_page' => 2, 'total' => 3], $body['meta']);
    check_same(1, count($body['data']));
    check_same('post', $body['data'][0]['type']);

    $all = api_json(api_call('GET', '/items/post', $token));
    check_same(['page' => 1, 'per_page' => 20, 'total' => 3], $all['meta']);
});

test('API itens: filtro por termo, com os descendentes em taxonomia hierárquica', function () {
    ait_boot();
    $token = ait_full();
    $news = sib_term('categoria', 'noticias');
    $raiz = sib_term('secao', 'americas');
    $filho = sib_term('secao', 'brasil', [], $raiz);
    $a = ait_create($token, ['title' => 'A', 'terms' => ['categoria' => [$news]]]);
    $b = ait_create($token, ['title' => 'B', 'terms' => ['secao' => [$filho]]]);
    ait_create($token, ['title' => 'C']);

    $byCat = api_json(api_call('GET', '/items/post', $token, null, ['term' => ['categoria' => (string) $news]]));
    check_same([$a['id']], array_column($byCat['data'], 'id'));
    check_same(1, $byCat['meta']['total']);

    $bySection = api_json(api_call('GET', '/items/post', $token, null, ['term' => ['secao' => (string) $raiz]]));
    check_same([$b['id']], array_column($bySection['data'], 'id'), 'o pai traz quem está no filho');

    $err = api_error(api_call('GET', '/items/post', $token, null, ['term' => ['pais' => '1']]), 422, 'validation_failed');
    check(isset($err['fields']['term.pais']), 'taxonomia que não é do tipo');
    $err = api_error(api_call('GET', '/items/post', $token, null, ['term' => ['categoria' => 'abc']]), 422, 'validation_failed');
    check(isset($err['fields']['term.categoria']), 'id que não é número');
    $err = api_error(api_call('GET', '/items/post', $token, null, ['term' => 'x']), 422, 'validation_failed');
    check(isset($err['fields']['term']), 'term sem taxonomia');
});

test('API itens: updated_since aceita data e data com hora; formato inválido dá 422', function () {
    $app = ait_boot();
    $token = ait_full();
    $old = sib_item('post', 'velho');
    $new = sib_item('post', 'novo');
    $app->db->query('UPDATE items SET updated_at = ? WHERE id = ?', ['2026-03-01 08:00:00', $old]);
    $app->db->query('UPDATE items SET updated_at = ? WHERE id = ?', ['2026-03-10 15:30:00', $new]);

    $ids = fn(array $q) => array_column(api_json(api_call('GET', '/items/post', $token, null, $q))['data'], 'id');
    check_same([$new], $ids(['updated_since' => '2026-03-02']));
    check_same([$new], $ids(['updated_since' => '2026-03-10 15:30:00']), 'a hora exata entra');
    check_same([], $ids(['updated_since' => '2026-03-10 15:30:01']));
    check_same(2, count($ids(['updated_since' => '2026-03-01'])));

    foreach (['ontem', '2026-02-30', '2026-03-10T15:30:00', '10/03/2026', '2026-03-10 25:00:00'] as $bad) {
        $err = api_error(api_call('GET', '/items/post', $token, null, ['updated_since' => $bad]), 422, 'validation_failed');
        check(isset($err['fields']['updated_since']), "updated_since {$bad}");
    }
});

test('API itens: filtros status, search e parent; valor inválido dá 422', function () {
    ait_boot();
    $token = api_token(['items:post' => ['read'], 'items:docs' => ['read']]);
    sib_item('post', 'publicado');
    $draft = sib_item('post', 'rascunho', [], null, 'draft');
    $ids = fn(string $type, array $q) => array_column(api_json(api_call('GET', "/items/{$type}", $token, null, $q))['data'], 'id');

    check_same([$draft], $ids('post', ['status' => 'draft']));
    check_same([$draft], $ids('post', ['search' => 'rascu']));

    $guia = sib_item('docs', 'guia');
    $intro = sib_item('docs', 'intro', [], $guia);
    check_same([$guia], $ids('docs', ['parent' => 'root']));
    check_same([$intro], $ids('docs', ['parent' => (string) $guia]));

    foreach ([['status' => 'any'], ['parent' => 'raiz'], ['parent' => '-1'], ['search' => ['x']]] as $q) {
        $err = api_error(api_call('GET', '/items/post', $token, null, $q), 422, 'validation_failed');
        check(isset($err['fields'][array_key_first($q)]), 'filtro ' . json_encode($q));
    }
});

test('ApiRequest::page: tem teto, e página enorme na lista dá 200 vazio, não 500', function () {
    ait_boot();
    $page = fn(string $p) => (new ApiRequest(new Request('GET', '/', ['page' => $p], [], [], [], [])))->page();
    check_same(ApiRequest::MAX_PAGE, $page('99999999999999999999'));
    check_same(ApiRequest::MAX_PAGE, $page((string) PHP_INT_MAX));
    check_same(7, $page('7'));

    sib_item('post', 'a');
    $body = api_json(api_call('GET', '/items/post', ait_full(), null, ['page' => (string) PHP_INT_MAX, 'per_page' => '100']));
    check_same([], $body['data']);
    check_same(ApiRequest::MAX_PAGE, $body['meta']['page']);
});

// ─── Formato ───────────────────────────────────────────────────────────────

test('API itens: GET devolve o formato da spec (fields sem SEO, seo, terms, translations, url, sort_order)', function () {
    ait_boot();
    $token = ait_full();
    $cat = sib_term('categoria', 'noticias');
    $created = ait_create($token, [
        'title' => 'Olá',
        'status' => 'published',
        'fields' => ['subtitulo' => 'Sub', 'destaque' => true],
        'seo' => ['meta_title' => 'Meta'],
        'terms' => ['categoria' => [$cat]],
        'translations' => ['en' => ['title' => 'Hello', 'slug' => 'hello', 'fields' => ['subtitulo' => 'Sub EN']]],
    ]);

    $data = api_json(api_call('GET', "/items/post/{$created['id']}", $token))['data'];
    check_same($created, $data, 'o POST devolve o mesmo que o GET');
    check_same(['id', 'type', 'title', 'slug', 'status', 'published_at', 'template', 'parent_id', 'fields', 'seo', 'terms',
        'translations', 'url', 'sort_order', 'created_at', 'updated_at'], array_keys($data));
    check_same('post', $data['type']);
    check_same('ola', $data['slug']);
    check_same(null, $data['template']);
    check_same(null, $data['parent_id']);
    check_same(['subtitulo' => 'Sub', 'resumo' => null, 'conteudo' => null, 'destaque' => true], $data['fields']);
    check_same(['meta_title' => 'Meta', 'meta_description' => null, 'og_image' => null], $data['seo']);
    check_same(['categoria' => [$cat], 'secao' => []], $data['terms']);
    check_same(['en' => ['active' => true, 'title' => 'Hello', 'slug' => 'hello', 'fields' => ['subtitulo' => 'Sub EN']]], $data['translations']);
    check_same('https://site.test/post/ola', $data['url']);
    check_same(0, $data['sort_order']);
    check(is_string($data['published_at']) && $data['published_at'] !== '', 'published_at');
});

test('API itens: mapas vazios saem como objeto JSON ({}), não lista', function () {
    ait_boot();
    $token = ait_full();
    $id = sib_item('post', 'vazio');
    $raw = api_call('GET', "/items/post/{$id}", $token)->getBody();
    check(str_contains($raw, '"fields":{}'), 'fields: ' . $raw);
    check(str_contains($raw, '"translations":{}'), 'translations: ' . $raw);
});

test('API itens: tipo sem página não tem seo e a url é null', function () {
    ait_boot();
    $token = api_token(['items:servico' => ['read', 'write']]);
    $data = ait_create($token, ['title' => 'Consultoria', 'fields' => ['preco' => '100']], 'servico');
    check(!array_key_exists('seo', $data), 'sem seo');
    check_same(null, $data['url']);
    check_same(['preco' => '100'], $data['fields']);

    $err = api_error(api_call('POST', '/items/servico', $token, ['title' => 'X', 'seo' => ['meta_title' => 'x']]), 422, 'validation_failed');
    check(isset($err['fields']['seo']), 'seo em tipo sem página é chave desconhecida');
});

test('API itens: url num site em subpasta não repete o caminho base', function () {
    $app = ait_boot();
    $app->basePath = '/sub';
    $data = ait_create(ait_full(), ['title' => 'Olá']);
    check_same('https://site.test/sub/post/ola', $data['url']);
});

test('API itens: GET de item de outro tipo ou inexistente dá 404', function () {
    ait_boot();
    $token = api_token(['items:post' => ['read'], 'items:docs' => ['read']]);
    $doc = sib_item('docs', 'guia');
    api_error(api_call('GET', "/items/post/{$doc}", $token), 404, 'not_found');
    api_error(api_call('GET', '/items/post/999', $token), 404, 'not_found');
    check_same($doc, api_json(api_call('GET', "/items/docs/{$doc}", $token))['data']['id']);
});

// ─── POST ──────────────────────────────────────────────────────────────────

test('API itens: POST cria rascunho com slug derivado; published carimba published_at', function () {
    ait_boot();
    $token = ait_full();
    $r = api_call('POST', '/items/post', $token, ['title' => 'Meu Post']);
    $data = api_json($r, 201)['data'];
    check_same('meu-post', $data['slug']);
    check_same('draft', $data['status']);
    check_same(null, $data['published_at']);
    check(!array_key_exists('warnings', api_json($r, 201)), 'sem avisos');

    $pub = ait_create($token, ['title' => 'Publicado', 'status' => 'published']);
    check_same('published', $pub['status']);
    check(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $pub['published_at']) === 1, 'published_at carimbado');
});

test('API itens: published_at e as outras chaves só de leitura no corpo são ignorados', function () {
    ait_boot();
    $data = ait_create(ait_full(), [
        'title' => 'A',
        'status' => 'published',
        'published_at' => '2000-01-01 00:00:00',
        'id' => 999,
        'type' => 'docs',
        'url' => 'https://x.test',
        'created_at' => '2000-01-01 00:00:00',
        'updated_at' => '2000-01-01 00:00:00',
        'sort_order' => 50,
    ]);
    check($data['published_at'] !== '2000-01-01 00:00:00', 'published_at do corpo ignorado');
    check($data['id'] !== 999, 'id ignorado');
    check_same('post', $data['type']);
    check_same(0, $data['sort_order']);
});

test('API itens: termo de outra taxonomia dá 422 em terms.categoria e nada é gravado', function () {
    ait_boot();
    $pais = sib_term('pais', 'brasil');
    $err = api_error(api_call('POST', '/items/post', ait_full(), ['title' => 'A', 'terms' => ['categoria' => [$pais]]]), 422, 'validation_failed');
    check(isset($err['fields']['terms.categoria']), 'erro em terms.categoria: ' . json_encode($err));
    check_same(0, ait_count());
});

test('API itens: slug repetido devolve o aviso slug_adjusted', function () {
    ait_boot();
    $token = ait_full();
    ait_create($token, ['title' => 'A', 'slug' => 'igual']);
    $body = api_json(api_call('POST', '/items/post', $token, ['title' => 'B', 'slug' => 'Igual']), 201);
    check_same('igual-2', $body['data']['slug']);
    check_same(1, count($body['warnings'] ?? []));
    $w = $body['warnings'][0];
    check_same('slug_adjusted', $w['code']);
    check_same('slug', $w['field']);
    check_same('igual', $w['requested']);
    check_same('igual-2', $w['slug']);
    check($w['message'] !== '', 'mensagem');

    $derived = api_json(api_call('POST', '/items/post', $token, ['title' => 'Igual']), 201);
    check_same('igual-3', $derived['data']['slug']);
    check_same('slug_adjusted', $derived['warnings'][0]['code'] ?? null, 'slug derivado do título também avisa');
});

test('API itens: slug traduzido que disputa endereço devolve slug_conflict com a mensagem do painel', function () {
    ait_boot();
    sib_item('post', 'outro');
    $body = api_json(api_call('POST', '/items/post', ait_full(), [
        'title' => 'Novo',
        'translations' => ['en' => ['title' => 'New', 'slug' => 'outro']],
    ]), 201);
    $conflicts = array_values(array_filter($body['warnings'] ?? [], fn($w) => $w['code'] === 'slug_conflict'));
    check_same(1, count($conflicts), json_encode($body['warnings'] ?? null));
    check_same('en', $conflicts[0]['language']);
    check_same(true, $conflicts[0]['lost'], 'o rascunho perde o endereço para o publicado');
    check_same(['Outro'], $conflicts[0]['others']);
    check(str_contains($conflicts[0]['message'], 'Outro'), $conflicts[0]['message']);
    check_same('https://site.test/en/post/outro', $conflicts[0]['url']);
});

test('API itens: richtext com script grava limpo e avisa richtext_cleaned', function () {
    ait_boot();
    $body = api_json(api_call('POST', '/items/post', ait_full(), [
        'title' => 'A',
        'fields' => ['conteudo' => '<p>Oi</p><script>alert(1)</script>'],
    ]), 201);
    check_same('<p>Oi</p>', $body['data']['fields']['conteudo']);
    check_same('richtext_cleaned', $body['warnings'][0]['code'] ?? null);
    check_same('fields.conteudo', $body['warnings'][0]['field'] ?? null);
});

test('API itens: chave desconhecida e tipos errados no topo dão 422 por campo, sem 500 e sem gravar', function () {
    ait_boot();
    $token = ait_full();
    $cases = [
        'title' => ['title' => ['x']],
        'slug' => ['title' => 'A', 'slug' => 5],
        'status' => ['title' => 'A', 'status' => 1],
        'template' => ['title' => 'A', 'template' => ['a']],
        'parent_id' => ['title' => 'A', 'parent_id' => '3'],
        'terms' => ['title' => 'A', 'terms' => [1, 2]],
        'terms.categoria' => ['title' => 'A', 'terms' => ['categoria' => 'x']],
        'fields' => ['title' => 'A', 'fields' => 'texto'],
        'seo' => ['title' => 'A', 'seo' => [1]],
        'translations' => ['title' => 'A', 'translations' => 'en'],
        'autor' => ['title' => 'A', 'autor' => 'x'],
        'fields.inexistente' => ['title' => 'A', 'fields' => ['inexistente' => 'x']],
        'fields.destaque' => ['title' => 'A', 'fields' => ['destaque' => 'sim']],
    ];
    foreach ($cases as $key => $body) {
        $err = api_error(api_call('POST', '/items/post', $token, $body), 422, 'validation_failed');
        check(isset($err['fields'][$key]), "{$key}: " . json_encode($err));
    }
    $err = api_error(api_call('POST', '/items/post', $token, ['title' => 'A', 'terms' => ['categoria' => [1, 'x']]]), 422, 'validation_failed');
    check(isset($err['fields']['terms.categoria']), 'id de termo que não é inteiro');
    $err = api_error(api_call('POST', '/items/post', $token, ['status' => 'rascunho']), 422, 'validation_failed');
    check(isset($err['fields']['status']) && isset($err['fields']['title']), 'status inválido e título ausente juntos: ' . json_encode($err));
    check_same(0, ait_count());
});

test('API itens: erro de campo junta com erro de tradução e responde 422 antes do serviço', function () {
    ait_boot();
    $err = api_error(api_call('POST', '/items/post', ait_full(), [
        'title' => 'A',
        'fields' => ['destaque' => 'sim'],
        'translations' => ['fr' => ['title' => 'X']],
    ]), 422, 'validation_failed');
    check(isset($err['fields']['fields.destaque']), 'campo');
    check(isset($err['fields']['translations.fr']), 'idioma');
    check_same(0, ait_count());
});

test('API itens: modo list exige template válido; campos validados com as defs do template', function () {
    ait_boot();
    $token = api_token(['items:pagina' => ['read', 'write']]);
    $err = api_error(api_call('POST', '/items/pagina', $token, ['title' => 'A']), 422, 'validation_failed');
    check(isset($err['fields']['template']), 'sem template');
    $err = api_error(api_call('POST', '/items/pagina', $token, ['title' => 'A', 'template' => 'z']), 422, 'validation_failed');
    check(isset($err['fields']['template']), 'template inexistente');

    $err = api_error(api_call('POST', '/items/pagina', $token, ['title' => 'A', 'template' => 'b']), 422, 'validation_failed');
    check(isset($err['fields']['fields.y']), 'required do template b');
    $err = api_error(api_call('POST', '/items/pagina', $token, ['title' => 'A', 'template' => 'a', 'fields' => ['y' => 'v']]), 422, 'validation_failed');
    check(isset($err['fields']['fields.y']), 'y não é campo do template a');

    $data = ait_create($token, ['title' => 'A', 'template' => 'a', 'fields' => ['x' => 'v']], 'pagina');
    check_same('a', $data['template']);
    check_same(['x' => 'v'], $data['fields']);
});

test('API itens: PATCH que troca o template (per_template) troca os campos do template e mantém SEO e preço', function () {
    $app = ait_boot();
    $prop = new ReflectionProperty(Velk\Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types']['pagina']['sellable'] = true;
    $prop->setValue($app->config, $site);
    $token = api_token(['items:pagina' => ['read', 'write']]);
    $data = ait_create($token, [
        'title' => 'A',
        'template' => 'a',
        'fields' => ['x' => 'v', 'price' => '10'],
        'seo' => ['meta_title' => 'M'],
    ], 'pagina');

    $err = api_error(api_call('PATCH', "/items/pagina/{$data['id']}", $token, ['template' => 'b', 'fields' => ['x' => 'v', 'y' => 'w']]), 422, 'validation_failed');
    check(isset($err['fields']['fields.x']), 'x é do template antigo');
    check_same('a', Item::find($data['id'])->template, 'nada gravado');

    // Sem `fields`: o PATCH não é criação, o required do template novo não
    // é exigido, e o valor do template antigo não sobrevive.
    $ok = api_json(api_call('PATCH', "/items/pagina/{$data['id']}", $token, ['template' => 'b']))['data'];
    check_same('b', $ok['template']);
    check_same(['y' => null, 'price' => '10'], $ok['fields']);
    check_same('M', $ok['seo']['meta_title'], 'SEO fica na troca');
    check(!array_key_exists('x', Item::find($data['id'])->fields), 'o campo do template antigo sai');

    $back = api_json(api_call('PATCH', "/items/pagina/{$data['id']}", $token, ['template' => 'a', 'fields' => ['x' => 'z']]))['data'];
    check_same(['x' => 'z', 'price' => '10'], $back['fields']);
    check_same('M', $back['seo']['meta_title']);
    check_same(['x' => 'z', 'price' => '10', 'meta_title' => 'M', 'meta_description' => null, 'og_image' => null], Item::find($data['id'])->fields);
});

test('API itens: o preço da loja não tem tradução', function () {
    $app = ait_boot();
    $prop = new ReflectionProperty(Velk\Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types']['post']['sellable'] = true;
    $prop->setValue($app->config, $site);
    $token = ait_full();
    $price = ['translations' => ['en' => ['fields' => ['price' => '99']]]];
    $err = api_error(api_call('POST', '/items/post', $token, ['title' => 'A', 'fields' => ['price' => '219']] + $price), 422, 'validation_failed');
    check(isset($err['fields']['translations.en.fields.price']), json_encode($err));

    // O que uma versão antiga gravou não aparece, e a ida e volta o descarta.
    $id = ait_create($token, ['title' => 'A', 'fields' => ['price' => '219']])['id'];
    $app->db->query('UPDATE items SET fields_translations = ? WHERE id = ?', [json_encode(['en' => ['price' => '99', 'resumo' => 'Warm']]), $id]);
    $data = api_json(api_call('GET', "/items/post/{$id}", $token))['data'];
    check_same(['resumo' => 'Warm'], $data['translations']['en']['fields']);
    api_json(api_call('PATCH', "/items/post/{$id}", $token, $data));
    check_same(['en' => ['resumo' => 'Warm']], Item::find($id)->fieldsTranslations);
    check_same('219', Item::find($id)->fields['price']);
});

test('API itens: a url sai no idioma padrão mesmo com ?lang= de prévia', function () {
    ait_boot();
    $token = ait_full();
    $created = ait_create($token, ['title' => 'Olá', 'translations' => ['en' => ['title' => 'Hello', 'slug' => 'hello']]]);
    // O ?lang=en de prévia do site já resolvido para esta requisição.
    sib_i18n_current('en');
    $data = api_json(api_call('GET', "/items/post/{$created['id']}", $token, null, ['lang' => 'en']))['data'];
    check_same('https://site.test/post/ola', $data['url']);
    check_same('pt-BR', App::instance()->i18n->current());
});

// ─── PATCH ─────────────────────────────────────────────────────────────────

test('API itens: PATCH parcial mantém o resto; título muda e a resposta é 200', function () {
    ait_boot();
    $token = ait_full();
    $cat = sib_term('categoria', 'noticias');
    $data = ait_create($token, [
        'title' => 'A',
        'fields' => ['subtitulo' => 'Sub', 'resumo' => 'R'],
        'seo' => ['meta_title' => 'M'],
        'terms' => ['categoria' => [$cat]],
    ]);

    $patched = api_json(api_call('PATCH', "/items/post/{$data['id']}", $token, ['title' => 'B', 'fields' => ['resumo' => 'R2']]))['data'];
    check_same('B', $patched['title']);
    check_same('a', $patched['slug'], 'o slug fica');
    check_same('Sub', $patched['fields']['subtitulo']);
    check_same('R2', $patched['fields']['resumo']);
    check_same('M', $patched['seo']['meta_title'], 'seo fica');
    check_same([$cat], $patched['terms']['categoria'], 'termos ficam');

    $seo = api_json(api_call('PATCH', "/items/post/{$data['id']}", $token, ['seo' => ['meta_title' => 'M2']]))['data'];
    check_same('M2', $seo['seo']['meta_title']);
    check_same('R2', $seo['fields']['resumo'], 'só seo não mexe nos campos');
});

test('API itens (Foco 1): GET e PATCH com o data inteiro deixa o banco igual e responde 200', function () {
    ait_boot();
    $token = ait_full();
    $cat = sib_term('categoria', 'noticias');
    $sec = sib_term('secao', 'americas');
    $created = ait_create($token, [
        'title' => 'Olá',
        'status' => 'published',
        'fields' => ['subtitulo' => 'Sub', 'resumo' => "Linha 1\nLinha 2", 'conteudo' => '<p>Texto <strong>forte</strong></p>', 'destaque' => true],
        'seo' => ['meta_title' => 'Meta', 'meta_description' => 'Desc'],
        'terms' => ['categoria' => [$cat], 'secao' => [$sec]],
        'translations' => [
            'en' => ['title' => 'Hello', 'slug' => 'hello', 'fields' => ['subtitulo' => 'Sub EN', 'resumo' => 'Summary', 'meta_title' => 'Meta EN']],
            'es' => ['title' => 'Hola'],
        ],
    ]);
    $before = ait_row($created['id']);

    $get = api_json(api_call('GET', "/items/post/{$created['id']}", $token))['data'];
    $r = api_call('PATCH', "/items/post/{$created['id']}", $token, $get);
    $body = api_json($r, 200);
    check(!array_key_exists('warnings', $body), 'sem avisos: ' . json_encode($body['warnings'] ?? null));
    check_same($before, ait_row($created['id']));
    check_same($get, $body['data']);
});

test('API itens (Foco 1): item gravado fora da API (campo novo ausente, chave órfã) volta sem 422', function () {
    $app = ait_boot();
    $token = ait_full();
    $id = sib_item('post', 'antigo');
    $app->db->query('UPDATE items SET fields = ? WHERE id = ?', [json_encode(['subtitulo' => 'S', 'campo_removido' => 'x', 'meta_title' => 'M']), $id]);

    $get = api_json(api_call('GET', "/items/post/{$id}", $token))['data'];
    check_same(['subtitulo' => 'S'], $get['fields'], 'sem a chave órfã e sem o campo ausente');
    check_same(['meta_title' => 'M'], $get['seo']);
    $patched = api_json(api_call('PATCH', "/items/post/{$id}", $token, $get))['data'];
    check_same('S', $patched['fields']['subtitulo']);
    check_same('antigo', $patched['slug']);
});

test('API itens (Foco 2): PATCH de um campo traduzido mantém os outros em en, os do idioma padrão e os termos', function () {
    ait_boot();
    $token = ait_full();
    $cat = sib_term('categoria', 'noticias');
    $created = ait_create($token, [
        'title' => 'Olá',
        'fields' => ['subtitulo' => 'Sub', 'resumo' => 'Resumo'],
        'terms' => ['categoria' => [$cat]],
        'translations' => ['en' => ['title' => 'Hello', 'fields' => ['subtitulo' => 'Sub EN', 'resumo' => 'Summary']]],
    ]);
    $before = ait_row($created['id']);

    $data = api_json(api_call('PATCH', "/items/post/{$created['id']}", $token, ['translations' => ['en' => ['fields' => ['resumo' => 'x']]]]))['data'];
    check_same(['active' => true, 'title' => 'Hello', 'slug' => null, 'fields' => ['subtitulo' => 'Sub EN', 'resumo' => 'x']], $data['translations']['en']);

    $after = ait_row($created['id']);
    check_same($before['fields'], $after['fields'], 'campos do idioma padrão');
    check_same($before['terms'], $after['terms'], 'termos');
    check_same($before['title_translations'], $after['title_translations'], 'título traduzido');
    check_same(['subtitulo' => 'Sub EN', 'resumo' => 'x'], json_decode($after['fields_translations'], true)['en']);
});

test('API itens: gravar os campos apaga o que o site.json não declara mais, como o painel', function () {
    ait_boot();
    $token = ait_full();
    $id = ait_create($token, ['title' => 'Orfão', 'fields' => ['subtitulo' => 'S']])['id'];
    $db = App::instance()->db;
    $stored = json_decode((string) $db->fetchColumn('SELECT fields FROM items WHERE id = ?', [$id]), true);
    $stored['orfao'] = 'guarde';
    $db->query('UPDATE items SET fields = ? WHERE id = ?', [json_encode($stored), $id]);

    // Sem `fields` nem `seo` os campos não são regravados.
    api_json(api_call('PATCH', "/items/post/{$id}", $token, ['title' => 'Outro']));
    check(array_key_exists('orfao', json_decode(ait_row($id)['fields'], true)), 'só o título não regrava os campos');
    api_json(api_call('PATCH', "/items/post/{$id}", $token, ['seo' => ['meta_title' => 'M']]));
    $after = json_decode(ait_row($id)['fields'], true);
    check(!array_key_exists('orfao', $after), 'seo estreito já regrava o conjunto');
    check_same('M', $after['meta_title']);
    check_same('S', $after['subtitulo']);
});
