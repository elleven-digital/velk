<?php

declare(strict_types=1);

use Velk\Admin\Controllers\ApiTokenController;
use Velk\Admin\Controllers\TermController as AdminTermController;
use Velk\Api\ApiContext;
use Velk\Api\ApiInput;
use Velk\Api\ApiKernel;
use Velk\Api\ApiResponse;
use Velk\Api\ApiRouter;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Models\ApiToken;
use Velk\Models\Term;
use Velk\Request;
use Velk\RichtextSanitizer;
use Velk\Services\TermService;
use Velk\Session;

/**
 * Correções da revisão final do ramo da API REST: taxonomia que virou plana,
 * desempate da paginação, pai em tipo plano, aviso de slug nos termos, JSON
 * que não codifica, UTF-8 no alt do multipart, descrição do token, helpers
 * de id e data, manutenção com a API desligada, slug null no PATCH de página,
 * URLs absolutas da mídia, `rel` do richtext e revogar token inexistente.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

/** Liga ou desliga `hierarchical` de uma taxonomia do site montado. */
function afr_hierarchical(string $taxonomy, bool $on): void
{
    $config = App::instance()->config;
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($config);
    $site['taxonomies'][$taxonomy]['hierarchical'] = $on;
    $prop->setValue($config, $site);
}

/** Sessão de admin para as cascas do painel. */
function afr_panel(App $app): void
{
    $_SESSION = [];
    $app->db->query('CREATE TABLE users (
        id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
        role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
    )');
    $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
        VALUES (1, 'admin@teste.dev', '', 'Admin', 'admin', 0, 'pt', '2026-01-01 00:00:00')");
    $app->session = new Session();
    $app->auth = new Auth($app->db, $app->session);
    $app->session->put('user_id', 1);
}

function afr_media_table(App $app): void
{
    $app->db->query(
        'CREATE TABLE media (
            id INTEGER PRIMARY KEY AUTOINCREMENT, filename TEXT, original_name TEXT, mime TEXT, size INTEGER,
            width INTEGER NULL, height INTEGER NULL, alt TEXT NULL, alt_translations TEXT NULL,
            meta TEXT NULL, created_at TEXT
        )'
    );
}

/** Pagina `$path` com per_page=1 e devolve os ids na ordem. */
function afr_page_ids(string $path, string $token, int $count): array
{
    $ids = [];
    for ($page = 1; $page <= $count; $page++) {
        $body = api_json(api_call('GET', $path, $token, null, ['per_page' => '1', 'page' => (string) $page]));
        check_same($count, $body['meta']['total'], 'total');
        foreach ($body['data'] as $row) {
            $ids[] = $row['id'];
        }
    }
    return $ids;
}

// ─── 1. Taxonomia que virou plana ──────────────────────────────────────

test('taxonomia que virou plana: o painel grava parent_id null, como antes da extração', function () {
    $app = api_boot();
    $app->adminI18n = new Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
    afr_panel($app);
    $pai = sib_term('secao', 'pai');
    $filho = sib_term('secao', 'filho', [], $pai);
    afr_hierarchical('secao', false);

    $post = ['name' => 'Filho', 'slug' => 'filho', '_csrf' => $app->session->csrfToken()];
    $path = "/admin/taxonomies/secao/{$filho}";
    (new AdminTermController())->edit(new Request('POST', $path, [], $post, [], ['REQUEST_URI' => $path], []), ['taxonomy' => 'secao', 'id' => (string) $filho]);
    check_same(null, Term::find($filho)->parentId, 'pai zerado');
});

test('taxonomia que virou plana: o serviço zera o pai em qualquer gravação e refaz o slug entre as raízes', function () {
    api_boot();
    $pai = sib_term('secao', 'pai');
    sib_term('secao', 'x');
    $filho = sib_term('secao', 'x', [], $pai);
    afr_hierarchical('secao', false);

    $saved = TermService::save('secao', Term::find($filho), ['fields' => []])->term;
    check_same(null, $saved->parentId);
    check_same('x-2', $saved->slug, 'colidia com a raiz x');
});

test('taxonomia que virou plana: GET devolve parent_id null e o GET → PATCH volta 200', function () {
    api_boot();
    $t = api_token(['terms:secao' => ['read', 'write']]);
    $pai = sib_term('secao', 'pai');
    $filho = sib_term('secao', 'filho', [], $pai);
    afr_hierarchical('secao', false);

    $data = api_json(api_call('GET', "/terms/secao/{$filho}", $t))['data'];
    check_same(null, $data['parent_id']);
    $back = api_json(api_call('PATCH', "/terms/secao/{$filho}", $t, $data))['data'];
    check_same(null, $back['parent_id']);
    check_same(null, Term::find($filho)->parentId);
});

// ─── 2. Desempate da paginação ─────────────────────────────────────────

test('paginação: itens criados no mesmo segundo saem por id decrescente, sem repetir nem pular', function () {
    api_boot();
    $t = api_token(['items:post' => ['read']]);
    $ids = [sib_item('post', 'a'), sib_item('post', 'b'), sib_item('post', 'c'), sib_item('post', 'd')];
    check_same(array_reverse($ids), afr_page_ids('/items/post', $t, 4));
});

test('paginação: mídias do mesmo segundo saem por id decrescente, sem repetir nem pular', function () {
    $app = api_boot();
    afr_media_table($app);
    $t = api_token(['media' => ['read']]);
    $ids = [];
    foreach (['a', 'b', 'c', 'd'] as $name) {
        $ids[] = $app->db->insert('media', [
            'filename' => "{$name}.pdf", 'original_name' => "{$name}.pdf", 'mime' => 'application/pdf',
            'size' => 10, 'created_at' => '2026-01-01 00:00:00',
        ]);
    }
    check_same(array_reverse($ids), afr_page_ids('/media', $t, 4));
});

// ─── 4. Pai em tipo de item plano ──────────────────────────────────────

test('tipo plano: parent_id não nulo e diferente do gravado dá 422; null e o gravado passam', function () {
    api_boot();
    $t = api_token(['items:post' => ['read', 'write']]);
    $outro = sib_item('post', 'outro');

    $err = api_error(api_call('POST', '/items/post', $t, ['title' => 'A', 'parent_id' => $outro]), 422, 'validation_failed');
    check(isset($err['fields']['parent_id']), 'POST: ' . json_encode($err));
    check_same(1, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM items'), 'nada gravado');

    api_json(api_call('POST', '/items/post', $t, ['title' => 'B', 'parent_id' => null]), 201);

    // Pai que sobrou de quando o tipo era hierárquico: a ida e volta passa.
    $velho = sib_item('post', 'velho', [], $outro);
    $data = api_json(api_call('GET', "/items/post/{$velho}", $t))['data'];
    check_same($outro, $data['parent_id']);
    api_json(api_call('PATCH', "/items/post/{$velho}", $t, $data));
    $err = api_error(api_call('PATCH', "/items/post/{$velho}", $t, ['parent_id' => $velho]), 422, 'validation_failed');
    check(isset($err['fields']['parent_id']), 'PATCH: ' . json_encode($err));
});

// ─── 5. slug_adjusted nos termos ───────────────────────────────────────

test('termos: slug pedido que já existe ganha sufixo e devolve o aviso slug_adjusted', function () {
    api_boot();
    $t = api_token(['terms:categoria' => ['read', 'write']]);
    api_json(api_call('POST', '/terms/categoria', $t, ['name' => 'Foo']), 201);

    $body = api_json(api_call('POST', '/terms/categoria', $t, ['name' => 'Bar', 'slug' => 'foo']), 201);
    check_same('foo-2', $body['data']['slug']);
    $warning = $body['warnings'][0] ?? [];
    check_same('slug_adjusted', $warning['code'] ?? null, json_encode($body));
    check_same('slug', $warning['field']);
    check_same('foo', $warning['requested']);
    check_same('foo-2', $warning['slug']);

    // Nome repetido sem slug também avisa; slug livre não avisa.
    $body = api_json(api_call('POST', '/terms/categoria', $t, ['name' => 'Foo']), 201);
    check_same('foo-3', $body['warnings'][0]['slug'] ?? null);
    $body = api_json(api_call('POST', '/terms/categoria', $t, ['name' => 'Livre']), 201);
    check(!isset($body['warnings']), 'sem aviso');
});

// ─── 6. JSON que não codifica ─────────────────────────────────────────

test('ApiResponse: UTF-8 inválido é trocado por U+FFFD; outra falha de codificação vira 500 JSON', function () {
    api_boot();
    $r = ApiResponse::data(['t' => "a\xFFb"]);
    check_same(200, $r->getStatus());
    check_same(['data' => ['t' => "a\u{FFFD}b"]], json_decode($r->getBody(), true));

    $router = new ApiRouter();
    $router->add('GET', '/nan', fn(ApiContext $ctx, array $p) => ApiResponse::data(['n' => NAN]));
    $token = api_token([]);
    $kernel = new ApiKernel(new ApiTestThrottle(), static fn(): string => '2026-06-01 12:00:00', null, $router);
    $server = ['HTTP_HOST' => 'site.com', 'HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    $prev = ini_set('error_log', '/dev/null');
    try {
        $res = $kernel->handle(new Request('GET', '/api/v1/nan', [], [], [], $server, []), []);
    } finally {
        ini_set('error_log', (string) $prev);
    }
    api_error($res, 500, 'server_error');
});

// ─── 7. UTF-8 inválido no alt do multipart ────────────────────────────

test('API mídia: alt do multipart com UTF-8 inválido dá 422 em alt, antes de gravar', function () {
    $app = api_boot();
    afr_media_table($app);
    $tmp = tempnam(sys_get_temp_dir(), 'afr');
    file_put_contents($tmp, "%PDF-1.4\n%fake");
    $files = ['file' => ['name' => 'a.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]];
    try {
        $err = api_error(api_call('POST', '/media', api_token(['media' => ['write']]), null, [], $files, ['alt' => "caf\xE9"], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => '300']), 422, 'validation_failed');
        check(isset($err['fields']['alt']), json_encode($err));
        check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM media'));
    } finally {
        @unlink($tmp);
    }
});

// ─── 8 e 16. Tokens no painel ──────────────────────────────────────────

test('api-tokens: descrição acima de 2000 caracteres é erro do formulário; 2000 passa', function () {
    $app = api_boot();
    afr_panel($app);
    $call = function (array $post) use ($app) {
        $post['_csrf'] = $app->session->csrfToken();
        return (new ApiTokenController())->create(new Request('POST', '/admin/api-tokens/new', [], $post, [], [], []), []);
    };
    $res = $call(['name' => 'T', 'validity' => 'never', 'description' => str_repeat('á', 2001)]);
    check(str_contains($res->getBody(), e(__('api_tokens.error_description_too_long', ['max' => '2000']))), 'mostra o erro');
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens'), 'nada gravado');

    $res = $call(['name' => 'T', 'validity' => 'never', 'description' => str_repeat('á', 2000)]);
    check(preg_match('/velk_[0-9A-Za-z]{40}/', $res->getBody()) === 1, '2000 passam');
});

test('api-tokens: revogar um id que não existe avisa com erro, não com sucesso', function () {
    $app = api_boot();
    afr_panel($app);
    $keep = ApiToken::create('Fica', null, [], null)['token'];
    $post = ['_csrf' => $app->session->csrfToken()];
    $res = (new ApiTokenController())->delete(new Request('POST', '/admin/api-tokens/999/delete', [], $post, [], [], []), ['id' => '999']);
    check_same(302, $res->getStatus());
    check_same(null, $app->session->getFlash('success'));
    check_same(__('api_tokens.error_not_found'), $app->session->getFlash('error'));
    check(ApiToken::find($keep->id) !== null, 'o outro fica');
});

// ─── 9. Id e data num lugar só ─────────────────────────────────────────

test('ApiInput::isId e ApiInput::dateTime: sem quebra de linha no fim; anos de 1000 a 9999', function () {
    check(ApiInput::isId('17'), '17');
    check(ApiInput::isId(str_repeat('9', 18)), '18 dígitos');
    foreach (["17\n", '017', '0', '-1', '1.5', '', str_repeat('9', 19), 17, null] as $bad) {
        check(!ApiInput::isId($bad), json_encode($bad));
    }
    check_same('2026-01-02 00:00:00', ApiInput::dateTime('2026-01-02'));
    check_same('2026-01-02 03:04:05', ApiInput::dateTime('2026-01-02 03:04:05'));
    foreach (["2026-01-02\n", "2026-01-02\0", "\0", '2026-02-30', '0999-01-01', '10000-01-01', 20260102, null] as $bad) {
        check_same(null, ApiInput::dateTime($bad), json_encode($bad));
    }
    check(ApiInput::isDate('2026-01-02'), 'data do campo');
    foreach (["2026-01-02\0", "\0", '2026-02-30', '2026-01-02 10:00:00', '', null] as $bad) {
        check(!ApiInput::isDate($bad), 'data do campo ' . json_encode($bad));
    }
});

test('filtros da API: id com quebra de linha no fim dá 422', function () {
    api_boot();
    $t = api_token(['items:post' => ['read'], 'terms:secao' => ['read']]);
    api_error(api_call('GET', '/items/post', $t, null, ['parent' => "5\n"]), 422, 'validation_failed');
    api_error(api_call('GET', '/terms/secao', $t, null, ['parent' => "5\n"]), 422, 'validation_failed');
    api_error(api_call('GET', '/items/post', $t, null, ['term' => ['categoria' => "5\n"]]), 422, 'validation_failed');
});

// ─── 12. Manutenção com a API desligada ────────────────────────────────

test('ApiKernel::maintenanceResponse: com a API desligada, null (a página HTML do site); ligada, 503 JSON', function () {
    $prevUri = $_SERVER['REQUEST_URI'] ?? null;
    try {
        $_SERVER['REQUEST_URI'] = '/api/v1/schema';
        sib_boot();
        check_same(null, ApiKernel::maintenanceResponse('updating'), 'API desligada');
        api_boot();
        api_error(ApiKernel::maintenanceResponse('updating'), 503, 'maintenance');
    } finally {
        if ($prevUri === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $prevUri;
        }
    }
});

// ─── 13. slug null no PATCH de página ──────────────────────────────────

test('API páginas: slug null no PATCH deriva do título (o enviado ou o gravado), como no POST', function () {
    api_boot();
    $t = api_token(['pages' => ['read', 'write']]);
    $page = api_json(api_call('POST', '/pages', $t, ['title' => 'Grande Oferta', 'slug' => 'outro', 'template' => 'landing']), 201)['data'];
    check_same('outro', $page['slug']);

    $data = api_json(api_call('PATCH', "/pages/{$page['key']}", $t, ['slug' => null]))['data'];
    check_same('grande-oferta', $data['slug'], 'do título gravado');
    $data = api_json(api_call('PATCH', "/pages/{$page['key']}", $t, ['title' => 'Oferta Nova', 'slug' => null]))['data'];
    check_same('oferta-nova', $data['slug'], 'do título enviado');
    // Sem nada que vire slug: o erro do serviço, em slug.
    $err = api_error(api_call('PATCH', "/pages/{$page['key']}", $t, ['title' => '!!!', 'slug' => null]), 422, 'validation_failed');
    check(isset($err['fields']['slug']), json_encode($err));
});

// ─── 14. URL absoluta da mídia ─────────────────────────────────────────

test('API mídia: url e thumb_url são absolutas; o Media::toArray do painel continua relativo', function () {
    $app = api_boot();
    afr_media_table($app);
    $id = $app->db->insert('media', [
        'filename' => 'foto.jpg', 'original_name' => 'foto.jpg', 'mime' => 'image/jpeg',
        'size' => 10, 'created_at' => '2026-01-01 00:00:00',
    ]);
    $data = api_json(api_call('GET', "/media/{$id}", api_token(['media' => ['read']])))['data'];
    check_same('https://site.test/uploads/foto.jpg', $data['url']);
    check_same('https://site.test/uploads/foto.jpg', $data['thumb_url']);
    check_same('/uploads/foto.jpg', Velk\Models\Media::find($id)->toArray()['url']);

    $pdf = $app->db->insert('media', [
        'filename' => 'a.pdf', 'original_name' => 'a.pdf', 'mime' => 'application/pdf',
        'size' => 10, 'created_at' => '2026-01-01 00:00:00',
    ]);
    check_same(null, api_json(api_call('GET', "/media/{$pdf}", api_token(['media' => ['read']])))['data']['thumb_url']);
});

// ─── 15. rel do richtext ───────────────────────────────────────────────

test('RichtextSanitizer: rel só com noopener, noreferrer, nofollow, ugc e sponsored', function () {
    $html = '<p><a href="https://e.com" target="_blank" rel="noopener noreferrer">a</a></p>';
    check_same(['html' => $html, 'removed' => []], RichtextSanitizer::clean($html), 'o do editor passa igual');
    $html = '<p><a href="https://e.com" rel="nofollow ugc sponsored">a</a></p>';
    check_same(['html' => $html, 'removed' => []], RichtextSanitizer::clean($html));

    $r = RichtextSanitizer::clean('<p><a href="https://e.com" target="_blank" rel="opener">a</a></p>');
    check_same('<p><a href="https://e.com" target="_blank">a</a></p>', $r['html']);
    check(in_array('rel', $r['removed'], true), json_encode($r['removed']));

    $r = RichtextSanitizer::clean('<p><a href="https://e.com" target="_blank" rel="noopener opener nofollow">a</a></p>');
    check_same('<p><a href="https://e.com" target="_blank" rel="noopener nofollow">a</a></p>', $r['html']);
    check(in_array('rel', $r['removed'], true));
});
