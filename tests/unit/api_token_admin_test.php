<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

use Velk\Admin\Controllers\ApiTokenController;
use Velk\App;
use Velk\Auth;
use Velk\Models\ApiToken;
use Velk\Request;
use Velk\Response;
use Velk\Session;

/**
 * As telas de tokens da API no painel. O controller roda de verdade (App,
 * Auth, i18n do painel e SQLite reais, views renderizadas), como em
 * registration_admin_test.php: o que importa é "o clique fez a coisa e disse
 * a verdade", e isso é resposta + sessão + banco depois.
 */

function atk_boot(string $role = 'admin', bool $apiOn = true): App
{
    $_SESSION = [];
    $app = api_boot(function (array $site) use ($apiOn) {
        $site['api'] = ['enabled' => $apiOn];
        $site['options'] = ['contato' => ['label' => 'Contato', 'fields' => []]];
        return $site;
    });
    $app->db->query('CREATE TABLE users (
        id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
        role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
    )');
    $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
        VALUES (1, 'u@teste.dev', '', 'Usuário', ?, 0, 'pt', '2026-01-01 00:00:00')", [$role]);
    $app->session = new Session();
    $app->auth = new Auth($app->db, $app->session);
    $app->session->put('user_id', 1);
    return $app;
}

/** Uma ação do `ApiTokenController`, como o router chamaria (CSRF válido nos POST). */
function atk_call(App $app, string $action, string $method = 'GET', array $params = [], array $post = []): Response
{
    if ($method === 'POST') {
        $post['_csrf'] = $app->session->csrfToken();
    }
    $request = new Request($method, '/admin/api-tokens', [], $post, [], [], []);
    return (new ApiTokenController())->{$action}($request, $params);
}

function atk_plain(Response $res): string
{
    preg_match('/velk_[0-9A-Za-z]{40}/', $res->getBody(), $m);
    return $m[0] ?? '';
}

test('api-tokens: editor é barrado em todas as telas, com o erro de admin', function () {
    foreach ([['index', 'GET', []], ['create', 'GET', []], ['edit', 'GET', ['id' => '1']], ['delete', 'POST', ['id' => '1']]] as [$action, $method, $params]) {
        $app = atk_boot('editor');
        $res = atk_call($app, $action, $method, $params);
        check_same(302, $res->getStatus(), "$action: redirect");
        check_same(admin_url(''), $res->getHeader('Location'), "$action: volta ao painel");
        check_same(__('users.error_admin_only'), $app->session->getFlash('error'), "$action: flash de admin");
    }
});

test('api-tokens: com a API desligada, toda tela dá 404', function () {
    foreach ([['index', 'GET', []], ['create', 'GET', []], ['create', 'POST', []], ['edit', 'GET', ['id' => '1']], ['delete', 'POST', ['id' => '1']]] as [$action, $method, $params]) {
        $app = atk_boot('admin', false);
        $res = atk_call($app, $action, $method, $params, ['name' => 'X']);
        check_same(404, $res->getStatus(), "$action $method: 404");
    }
    check_same(0, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM api_tokens'), 'nada gravado');
});

test('api-tokens: criar grava o hash, mostra o token uma vez e não o põe na sessão', function () {
    $app = atk_boot();
    $res = atk_call($app, 'create', 'POST', [], [
        'name' => 'Integração',
        'description' => "Zapier\nsegunda linha",
        'validity' => 'never',
        'permissions' => ['items:post' => ['write']],
    ]);
    check_same(200, $res->getStatus(), 'renderiza na mesma resposta, sem redirect');
    $plain = atk_plain($res);
    check(str_starts_with($plain, 'velk_') && strlen($plain) === 45, 'o corpo traz o token');
    check_same('no-store', $res->getHeader('Cache-Control'), 'Cache-Control: no-store');
    check(str_contains($res->getBody(), 'readonly'), 'token num input readonly');
    check(str_contains($res->getBody(), 'curl -H'), 'exemplo de curl');
    check(str_contains($res->getBody(), 'Authorization: Bearer ' . $plain), 'curl com o token');
    check(str_contains($res->getBody(), 'https://site.test/api/v1/schema'), 'curl com a URL absoluta');

    $row = $app->db->fetch('SELECT * FROM api_tokens');
    check_same(hash('sha256', $plain), $row['token_hash'], 'grava o hash');
    check(!str_contains((string) json_encode($row), $plain), 'o token puro não está em nenhuma coluna');
    check_same(['items:post' => ['read', 'write']], json_decode($row['permissions'], true), 'read entra com write');
    check_same(null, $row['expires_at'], 'nunca expira');

    check(!str_contains((string) json_encode($_SESSION), substr($plain, 5)), 'o token não está na sessão');
    check_same(null, $app->session->getFlash('success'), 'sem flash com o token');
});

test('api-tokens: nome obrigatório e de até 100 caracteres; nada é gravado com erro', function () {
    $app = atk_boot();
    $res = atk_call($app, 'create', 'POST', [], ['name' => '  ', 'validity' => 'never']);
    check_same(200, $res->getStatus());
    check(str_contains($res->getBody(), __('api_tokens.error_name_required')), 'pede o nome');
    $res = atk_call($app, 'create', 'POST', [], ['name' => str_repeat('a', 101), 'validity' => 'never']);
    check(str_contains($res->getBody(), __('api_tokens.error_name_too_long', ['max' => '100'])), 'nome longo');
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens'), 'nada gravado');
    $res = atk_call($app, 'create', 'POST', [], ['name' => str_repeat('á', 100), 'validity' => 'never']);
    check(atk_plain($res) !== '', '100 caracteres (multibyte) passam');
});

test('api-tokens: validade — 30/90/365 dias, data, data no passado e data inválida', function () {
    $app = atk_boot();
    foreach ([30, 90, 365] as $days) {
        atk_call($app, 'create', 'POST', [], ['name' => "v$days", 'validity' => (string) $days]);
        check_same(
            date('Y-m-d 23:59:59', strtotime("+$days days")),
            $app->db->fetchColumn('SELECT expires_at FROM api_tokens WHERE name = ?', ["v$days"]),
            "$days dias"
        );
    }

    $future = date('Y-m-d', strtotime('+10 days'));
    atk_call($app, 'create', 'POST', [], ['name' => 'data', 'validity' => 'date', 'expires_on' => $future]);
    check_same($future . ' 23:59:59', $app->db->fetchColumn('SELECT expires_at FROM api_tokens WHERE name = ?', ['data']), 'data → 23:59:59');

    $before = (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens');
    $res = atk_call($app, 'create', 'POST', [], ['name' => 'velho', 'validity' => 'date', 'expires_on' => '2020-01-01']);
    check(str_contains($res->getBody(), __('api_tokens.error_expires_past')), 'data passada dá erro');
    $res = atk_call($app, 'create', 'POST', [], ['name' => 'nulo', 'validity' => 'date', 'expires_on' => $future . "\0x"]);
    check(str_contains($res->getBody(), __('api_tokens.error_expires_invalid')), 'byte nulo é data inválida, não página de erro');
    $res = atk_call($app, 'create', 'POST', [], ['name' => 'lixo', 'validity' => 'date', 'expires_on' => 'amanhã']);
    check(str_contains($res->getBody(), __('api_tokens.error_expires_invalid')), 'data inválida dá erro');
    $res = atk_call($app, 'create', 'POST', [], ['name' => 'vazia', 'validity' => 'date', 'expires_on' => '']);
    check(str_contains($res->getBody(), __('api_tokens.error_expires_invalid')), 'data vazia dá erro');
    check_same($before, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens'), 'nada gravado nos erros');
});

test('api-tokens: permissões — lixo some, token sem permissão é aceito', function () {
    $app = atk_boot();
    atk_call($app, 'create', 'POST', [], [
        'name' => 'misto', 'validity' => 'never',
        'permissions' => [
            'items:post' => ['delete', 'bogus'],
            'forms:contato' => ['write'],
            'terms:categoria' => ['read', 'write'],
            'items:nao_existe' => ['read'],
        ],
    ]);
    $perms = json_decode((string) $app->db->fetchColumn('SELECT permissions FROM api_tokens WHERE name = ?', ['misto']), true);
    check_same(['items:post' => ['read', 'delete'], 'terms:categoria' => ['read', 'write']], $perms);

    $res = atk_call($app, 'create', 'POST', [], ['name' => 'vazio', 'validity' => 'never']);
    check(atk_plain($res) !== '', 'sem permissão nenhuma é aceito');
    check_same([], json_decode((string) $app->db->fetchColumn('SELECT permissions FROM api_tokens WHERE name = ?', ['vazio']), true));
});

test('api-tokens: a lista mostra nome, dica, resumo das permissões, validade e último uso', function () {
    $app = atk_boot();
    $one = ApiToken::create('Zapier', "Liga o CRM\nsegunda linha", ['items:post' => ['read', 'write'], 'media' => ['read']], null);
    ApiToken::create('Velho', null, [], '2030-05-17 23:59:59');
    $res = atk_call($app, 'index');
    check_same(200, $res->getStatus());
    $html = $res->getBody();
    check(str_contains($html, 'Zapier'), 'nome');
    check(str_contains($html, 'Liga o CRM') && !str_contains($html, 'segunda linha'), 'só a primeira linha da descrição');
    check(str_contains($html, e($one['token']->tokenHint)), 'dica do token');
    check(!str_contains($html, $one['plain']), 'nunca o token inteiro');
    check(str_contains($html, 'Posts: ler, editar · Mídia: ler'), 'resumo das permissões');
    check(str_contains($html, '17/05/2030'), 'validade em data');
    check(str_contains($html, __('api_tokens.never')), '"Nunca" para validade e último uso');
});

test('api-tokens: editar troca nome, permissões e validade, e a opção Manter preserva a validade', function () {
    $app = atk_boot();
    $made = ApiToken::create('Antigo', 'd', ['items:post' => ['read']], '2030-05-17 23:59:59');
    $t = $made['token'];

    $res = atk_call($app, 'edit', 'GET', ['id' => (string) $t->id]);
    check_same(200, $res->getStatus());
    check(str_contains($res->getBody(), 'value="Antigo"'), 'form preenchido');
    check(!str_contains($res->getBody(), $made['plain']), 'sem token na edição');
    check(!str_contains($res->getBody(), substr($made['plain'], 5)), 'nem um pedaço dele');

    atk_call($app, 'edit', 'POST', ['id' => (string) $t->id], [
        'name' => 'Novo', 'description' => '', 'validity' => 'keep',
        'permissions' => ['pages' => ['delete']],
    ]);
    $row = $app->db->fetch('SELECT * FROM api_tokens WHERE id = ?', [$t->id]);
    check_same('Novo', $row['name']);
    check_same('2030-05-17 23:59:59', $row['expires_at'], 'Manter preserva');
    check_same(['pages' => ['read', 'delete']], json_decode($row['permissions'], true));
    check(in_array($row['description'], [null, ''], true), 'descrição vazia');

    atk_call($app, 'edit', 'POST', ['id' => (string) $t->id], ['name' => 'Novo', 'validity' => 'never']);
    check_same(null, $app->db->fetchColumn('SELECT expires_at FROM api_tokens WHERE id = ?', [$t->id]), 'Nunca limpa a validade');

    check_same(404, atk_call($app, 'edit', 'GET', ['id' => '999'])->getStatus(), 'id inexistente');
});

test('api-tokens: editar avisa das áreas órfãs, que somem ao salvar', function () {
    $app = atk_boot();
    $t = ApiToken::create('Órfão', null, ['items:servico' => ['read'], 'items:post' => ['read']], null)['token'];
    $html = atk_call($app, 'edit', 'GET', ['id' => (string) $t->id])->getBody();
    check(str_contains($html, 'items:servico'), 'cita a área órfã');
    check(!str_contains($html, 'name="permissions[items:servico][]"'), 'sem checkbox para a órfã');

    atk_call($app, 'edit', 'POST', ['id' => (string) $t->id], [
        'name' => 'Órfão', 'validity' => 'keep', 'permissions' => ['items:post' => ['read']],
    ]);
    $perms = json_decode((string) $app->db->fetchColumn('SELECT permissions FROM api_tokens WHERE id = ?', [$t->id]), true);
    check_same(['items:post' => ['read']], $perms, 'a órfã sumiu');
});

test('api-tokens: a grade tem permissions[área][] só onde a ação existe', function () {
    $app = atk_boot();
    $html = atk_call($app, 'create')->getBody();
    check(str_contains($html, 'name="permissions[items:post][]" value="read"'), 'ler');
    check(str_contains($html, 'name="permissions[items:post][]" value="write"'), 'criar e editar');
    check(str_contains($html, 'name="permissions[items:post][]" value="delete"'), 'excluir');
    check(str_contains($html, 'name="permissions[terms:categoria][]" value="write"'), 'termo: write');
    check(!str_contains($html, 'name="permissions[terms:categoria][]" value="delete"'), 'termo: sem delete');
    check(str_contains($html, 'name="permissions[options:contato][]" value="write"'), 'opções: write');
    check(!str_contains($html, 'name="permissions[options:contato][]" value="delete"'), 'opções: sem delete');
    check(str_contains($html, 'data-check-all'), 'marcar tudo por coluna');
});

test('api-tokens: excluir remove a linha, avisa e exige CSRF', function () {
    $app = atk_boot();
    $t = ApiToken::create('Sai', null, [], null)['token'];
    $other = ApiToken::create('Fica', null, [], null)['token'];

    (new ApiTokenController())->delete(
        new Request('POST', '/admin/api-tokens/' . $t->id . '/delete', [], ['_csrf' => 'errado'], [], [], []),
        ['id' => (string) $t->id]
    );
    check_same(1, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens WHERE id = ?', [$t->id]), 'CSRF inválido não apaga');

    $res = atk_call($app, 'delete', 'POST', ['id' => (string) $t->id]);
    check_same(302, $res->getStatus());
    check_same(admin_url('api-tokens'), $res->getHeader('Location'));
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens WHERE id = ?', [$t->id]), 'linha removida');
    check_same(1, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens WHERE id = ?', [$other->id]), 'só ela');
    check_same(__('api_tokens.flash_revoked'), $app->session->getFlash('success'));
});

test('api-tokens: valores que não são texto não geram "Array" nem aviso', function () {
    $app = atk_boot();
    $warnings = [];
    set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
        $warnings[] = $msg;
        return true;
    });
    try {
        $res = atk_call($app, 'create', 'POST', [], ['name' => ['x'], 'description' => ['d'], 'expires_on' => ['2030-01-01'], 'validity' => ['date']]);
        check(str_contains($res->getBody(), __('api_tokens.error_name_required')), 'nome em array pede o nome');
        check(str_contains($res->getBody(), __('api_tokens.error_validity_invalid')), 'validade em array é erro');
        check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens'), 'nada gravado');

        $res = atk_call($app, 'create', 'POST', [], ['name' => 'ok', 'description' => ['d'], 'validity' => 'date', 'expires_on' => ['2030-01-01']]);
        check(str_contains($res->getBody(), __('api_tokens.error_expires_invalid')), 'data em array é inválida');
        $res = atk_call($app, 'create', 'POST', [], ['name' => 'ok', 'description' => ['d'], 'validity' => 'never']);
        check(atk_plain($res) !== '', 'descrição em array vira vazia');
        check_same('', (string) $app->db->fetchColumn('SELECT description FROM api_tokens'), 'descrição vazia');
        check_same('ok', $app->db->fetchColumn('SELECT name FROM api_tokens'), 'nome certo');
    } finally {
        restore_error_handler();
    }
    check_same([], $warnings, 'nenhum aviso do PHP');
});

test('api-tokens: validade desconhecida é erro e não tira a validade na edição', function () {
    $app = atk_boot();
    $t = ApiToken::create('V', null, [], '2030-05-17 23:59:59')['token'];
    foreach (['bogus', '', 'keep-it'] as $bad) {
        $res = atk_call($app, 'edit', 'POST', ['id' => (string) $t->id], ['name' => 'Outro', 'validity' => $bad]);
        check(str_contains($res->getBody(), __('api_tokens.error_validity_invalid')), "'$bad' dá erro");
    }
    $row = $app->db->fetch('SELECT * FROM api_tokens WHERE id = ?', [$t->id]);
    check_same('2030-05-17 23:59:59', $row['expires_at'], 'validade intacta');
    check_same('V', $row['name'], 'nada mudou');
    $before = (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens');
    $res = atk_call($app, 'create', 'POST', [], ['name' => 'N', 'validity' => 'bogus']);
    check(str_contains($res->getBody(), __('api_tokens.error_validity_invalid')), 'criar também');
    check_same($before, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens'), 'nada criado');
});

test('api-tokens: CSRF inválido em criar e editar não cria nem muda nada', function () {
    $app = atk_boot();
    $t = ApiToken::create('Fixo', null, [], null)['token'];
    $app->session->csrfToken();
    $bad = static fn(string $path, array $post) => new Request('POST', $path, [], $post + ['_csrf' => 'errado'], [], [], []);
    $res = (new ApiTokenController())->create($bad('/admin/api-tokens/new', ['name' => 'Novo', 'validity' => 'never']));
    check(!str_contains($res->getBody(), 'velk_'), 'sem token na resposta');
    check_same(1, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM api_tokens'), 'nada criado');
    (new ApiTokenController())->edit($bad('/admin/api-tokens/' . $t->id, ['name' => 'Mudou', 'validity' => 'never']), ['id' => (string) $t->id]);
    check_same('Fixo', $app->db->fetchColumn('SELECT name FROM api_tokens WHERE id = ?', [$t->id]), 'nada mudou');
});

test('api-tokens: nome e descrição com HTML saem escapados na lista e na edição', function () {
    $app = atk_boot();
    $t = ApiToken::create('<script>alert(1)</script>', '<img src=x onerror=alert(2)>', [], null)['token'];
    foreach ([atk_call($app, 'index')->getBody(), atk_call($app, 'edit', 'GET', ['id' => (string) $t->id])->getBody()] as $html) {
        check(!str_contains($html, '<script>alert(1)'), 'script escapado');
        check(!str_contains($html, '<img src=x'), 'img escapada');
        check(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'nome visível como texto');
    }
});

test('api-tokens: o resumo usa "excluir" em minúscula', function () {
    $app = atk_boot();
    ApiToken::create('S', null, ['items:post' => ['read', 'write', 'delete']], null);
    check(str_contains(atk_call($app, 'index')->getBody(), 'Posts: ler, editar, excluir'), 'minúscula');
});

test('menu: "Tokens da API" para admin com a API ligada, e só nesse caso', function () {
    foreach ([['admin', true, true], ['editor', true, false], ['admin', false, false]] as [$role, $apiOn, $expected]) {
        $app = atk_boot($role, $apiOn);
        // Qualquer tela do painel renderiza o menu.
        $html = (new \Velk\Admin\Controllers\UserController())->edit(
            new Request('GET', '/admin/users/1', [], [], [], [], []),
            ['id' => '1']
        )->getBody();
        check_same($expected, str_contains($html, 'Tokens da API'), "menu para $role, API " . ($apiOn ? 'ligada' : 'desligada'));
        if ($expected) {
            check(str_contains($html, 'href="' . admin_url('api-tokens') . '"'), 'link para a lista');
        }
    }
});

test('requireAdmin mora no Controller base e saiu do UserController', function () {
    $root = dirname(__DIR__, 2) . '/core/Admin/Controllers/';
    check(str_contains((string) file_get_contents($root . 'Controller.php'), 'protected function requireAdmin('), 'protected no base');
    check(!str_contains((string) file_get_contents($root . 'UserController.php'), 'function requireAdmin('), 'fora do UserController');
});

test('as rotas de tokens estão no AdminRouter e o admin.js trata o botão de copiar', function () {
    $root = dirname(__DIR__, 2) . '/core/Admin/';
    $router = (string) file_get_contents($root . 'AdminRouter.php');
    foreach (["'/api-tokens'", "'/api-tokens/new'", "'/api-tokens/{id:\\d+}'", "'/api-tokens/{id:\\d+}/delete'"] as $route) {
        check(str_contains($router, $route), "rota $route");
    }
    check(str_contains((string) file_get_contents($root . 'assets/js/admin.js'), '[data-copy-value]'), 'admin.js copia o valor');
    foreach (['index', 'edit', 'created'] as $view) {
        $src = (string) file_get_contents($root . "views/api-tokens/$view.php");
        check(!preg_match('/<script|\son[a-z]+=/i', $src), "$view: sem JS inline (CSP)");
    }
});

test('api-tokens: com APP_URL vazio o curl de exemplo ainda leva o endereço do site', function () {
    $app = atk_boot();
    $env = new ReflectionProperty(\Velk\Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['app']['url'] = '';
    $env->setValue($app->config, $values);
    $host = $_SERVER['HTTP_HOST'] ?? null;
    $_SERVER['HTTP_HOST'] = 'local.test:8091';
    try {
        $res = atk_call($app, 'create', 'POST', [], ['name' => 'X', 'validity' => 'never']);
        check(str_contains($res->getBody(), 'http://local.test:8091/api/v1/schema'), 'curl sem endereço');
    } finally {
        if ($host === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $host;
        }
    }
});
