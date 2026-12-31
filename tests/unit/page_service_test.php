<?php

declare(strict_types=1);

use Velk\Admin\Controllers\PageController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Models\Page;
use Velk\Request;
use Velk\Response;
use Velk\Services\PageService;
use Velk\Services\ValidationException;

/**
 * A regra de gravação de página (painel hoje, API depois) mora no
 * PageService: slug único entre irmãos, prefixos de tipo/taxonomia na raiz,
 * `api` reservado com a API ligada, pai válido, traduções mescladas. Chave
 * ausente numa página existente mantém o valor: é disso que o PATCH parcial
 * da API depende. No fim, a casca do painel (PageController).
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Site do sib_boot() com campos na página `sobre` e no template `landing`,
 * um segundo template `simples` e, se `$api`, a API ligada.
 */
function pgs_boot(bool $api = false): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['pages']['sobre']['fields'] = [['name' => 'texto', 'type' => 'text'], ['name' => 'extra', 'type' => 'text']];
    $site['page_templates']['landing']['fields'] = [['name' => 'chamada', 'type' => 'text']];
    $site['page_templates']['simples'] = ['label' => 'Simples', 'file' => 'page-simples.php'];
    if ($api) {
        $site['api'] = ['enabled' => true];
    }
    $prop->setValue($app->config, $site);

    $root = dirname(__DIR__, 2);
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['core'] = $root . '/core';
    $env->setValue($app->config, $values);
    $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
    return $app;
}

/** Roda o callback e devolve a ValidationException (falha se não lançar). */
function pgs_invalid(callable $fn): ValidationException
{
    try {
        $fn();
    } catch (ValidationException $e) {
        return $e;
    }
    throw new RuntimeException('esperava ValidationException');
}

function pgs_create(string $slug, ?string $parent = null, string $title = 'Título'): Page
{
    return PageService::createCustom($title, $slug, 'landing', $parent);
}

test('PageService::sanitizeSlug: acentos viram ASCII e o resto vira hífen', function () {
    check_same('ola-mundo-2', PageService::sanitizeSlug('  Ola, MUNDO 2! '));
    check_same('', PageService::sanitizeSlug('!!!'));
});

test('PageService::createCustom: grava a página e o slug vazio deriva do título', function () {
    pgs_boot();
    $page = PageService::createCustom('Fale Conosco', '', 'landing', null);
    check_same('fale-conosco', $page->slug);
    check_same('Fale Conosco', $page->title);
    check_same('landing', $page->template);
    check_same(null, $page->parentKey);
    check_same('fale-conosco', $page->key);
});

test('PageService::createCustom: slug igual ao de um irmão lança com slug; sob outro pai vale', function () {
    pgs_boot();
    pgs_create('equipe');
    $e = pgs_invalid(fn() => pgs_create('equipe'));
    check_same(['slug'], array_keys($e->errors));
    check_same(__('pages.error_slug_sibling_exists', ['slug' => 'equipe']), $e->errors['slug']);
    check_same('equipe', pgs_create('equipe', 'sobre')->slug);
});

test('PageService::createCustom: slug igual ao prefixo de um tipo ou taxonomia na raiz lança', function () {
    pgs_boot();
    check_same(__('pages.error_slug_used_by_type', ['slug' => 'post', 'type' => 'post']), pgs_invalid(fn() => pgs_create('post'))->errors['slug']);
    check_same(__('pages.error_slug_used_by_taxonomy', ['slug' => 'categoria', 'tax' => 'categoria']), pgs_invalid(fn() => pgs_create('categoria'))->errors['slug']);
    // Sob um pai, o prefixo da raiz não vale.
    check_same('post', pgs_create('post', 'sobre')->slug);
});

test('PageService::createCustom: URL de página do site.json; slug inválido deriva do título', function () {
    pgs_boot();
    check_same(__('pages.error_url_used_by_json', ['url' => '/sobre']), pgs_invalid(fn() => pgs_create('sobre'))->errors['slug']);
    // O slug é sanitizado antes de validar: '!!!' deriva do título.
    check_same('titulo', PageService::createCustom('Titulo', '!!!', 'landing', null)->slug);
});

test('PageService::createCustom: junta os erros de title, slug, template e parent', function () {
    pgs_boot();
    $e = pgs_invalid(fn() => PageService::createCustom('', '', 'nenhum', 'inexistente'));
    check_same(['title', 'slug', 'template', 'parent'], array_keys($e->errors));
    check_same(__('pages.error_title_required'), $e->errors['title']);
    check_same(__('pages.error_slug_required_chars'), $e->errors['slug']);
    check_same(__('pages.error_choose_valid_template'), $e->errors['template']);
    check_same(__('pages.error_invalid_parent'), $e->errors['parent']);
    check_same(0, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM pages'));
});

test('PageService::createCustom: texto grande demais vira ValidationException, não erro do banco', function () {
    pgs_boot();
    $long = str_repeat('a', 300);
    $e = pgs_invalid(fn() => PageService::createCustom($long, $long, str_repeat('t', 101), str_repeat('p', 201)));
    check_same(['title', 'slug', 'template', 'parent'], array_keys($e->errors));
    check_same(__('validation.too_long', ['max' => 255]), $e->errors['title']);
    check_same(__('validation.too_long', ['max' => 200]), $e->errors['slug']);
    check_same(__('validation.too_long', ['max' => 100]), $e->errors['template']);
});

test('PageService::createCustom: slug longo cabe no page_key (VARCHAR 100) com o sufixo da colisão', function () {
    pgs_boot();
    $slug = str_repeat('a', 150);
    $a = pgs_create($slug, 'sobre');
    $b = pgs_create($slug, 'servicos');
    check_same($slug, $a->slug);
    check_same(true, strlen($a->key) <= 100 && strlen($b->key) <= 100);
    check_same(true, $a->key !== $b->key);
});

test('PageService: api na raiz é recusado com a API ligada e aceito com ela desligada', function () {
    pgs_boot(true);
    $e = pgs_invalid(fn() => pgs_create('api'));
    check_same(['slug'], array_keys($e->errors));
    check_same(__('pages.error_slug_reserved_api'), $e->errors['slug']);
    // Sob um pai o caminho não é /api.
    check_same('api', pgs_create('api', 'sobre')->slug);

    pgs_boot(false);
    check_same('api', pgs_create('api')->slug);
});

test('PageService::updateCustom: api na raiz também é recusado (renomear e mover para a raiz)', function () {
    pgs_boot(true);
    $a = pgs_create('quase');
    $e = pgs_invalid(fn() => PageService::updateCustom($a, ['slug' => 'api']));
    check_same(__('pages.error_slug_reserved_api'), $e->errors['slug']);
    $filha = pgs_create('api', 'sobre');
    $e = pgs_invalid(fn() => PageService::updateCustom($filha, ['parent' => '']));
    check_same(__('pages.error_slug_reserved_api'), $e->errors['slug']);
});

test('PageService::updateCustom: pai descendente, o próprio e inexistente lançam com parent', function () {
    pgs_boot();
    $pai = pgs_create('pai');
    $filho = pgs_create('filho', $pai->key);
    check_same(__('pages.error_parent_cycle'), pgs_invalid(fn() => PageService::updateCustom($pai, ['parent' => $filho->key]))->errors['parent']);
    check_same(__('pages.error_self_parent'), pgs_invalid(fn() => PageService::updateCustom($pai, ['parent' => $pai->key]))->errors['parent']);
    check_same(__('pages.error_invalid_parent'), pgs_invalid(fn() => PageService::updateCustom($pai, ['parent' => 'nada']))->errors['parent']);
    check_same(null, Page::findByKey($pai->key)->parentKey);
});

test('PageService::updateCustom: junta os erros de template, title e slug', function () {
    pgs_boot();
    $page = pgs_create('a');
    pgs_create('b');
    $e = pgs_invalid(fn() => PageService::updateCustom($page, ['template' => 'nenhum', 'title' => '', 'slug' => 'b']));
    check_same(['template', 'title', 'slug'], array_keys($e->errors));
    check_same(__('pages.error_invalid_template'), $e->errors['template']);
    check_same(__('pages.error_title_required'), $e->errors['title']);
    check_same(__('pages.error_slug_sibling_exists', ['slug' => 'b']), $e->errors['slug']);
    check_same(__('pages.error_slug_required'), pgs_invalid(fn() => PageService::updateCustom($page, ['slug' => '!!!']))->errors['slug']);
});

test('PageService::updateCustom: só fields mantém título, slug, template, pai e traduções', function () {
    pgs_boot();
    $page = pgs_create('minha', 'sobre', 'Minha');
    $page = PageService::updateCustom($page, ['title_translations' => ['en' => 'Mine'], 'slug_translations' => ['en' => 'mine']])->page;
    $saved = PageService::updateCustom($page, ['fields' => ['chamada' => 'Olá']])->page;
    check_same('Minha', $saved->title);
    check_same('minha', $saved->slug);
    check_same('landing', $saved->template);
    check_same('sobre', $saved->parentKey);
    check_same(['chamada' => 'Olá'], $saved->fields);
    check_same(['en' => 'Mine'], $saved->titleTranslations);
    check_same(['en' => 'mine'], $saved->slugTranslations);

    // E o contrário: sem `fields`, mantém os campos.
    $again = PageService::updateCustom($saved, ['title' => 'Nova'])->page;
    check_same('Nova', $again->title);
    check_same(['chamada' => 'Olá'], $again->fields);
});

test('PageService::updateCustom: regravar o próprio slug não colide e mudar o pai refaz a checagem', function () {
    pgs_boot();
    $a = pgs_create('igual');
    check_same('igual', PageService::updateCustom($a, ['slug' => 'igual', 'title' => 'T'])->page->slug);
    $b = pgs_create('igual', 'sobre');
    $e = pgs_invalid(fn() => PageService::updateCustom($b, ['parent' => '']));
    check_same(__('pages.error_slug_sibling_exists', ['slug' => 'igual']), $e->errors['slug']);
    check_same('sobre', Page::findByKey($b->key)->parentKey);
});

test('PageService::updateCustom: trocar de template e a raiz com parent vazio', function () {
    pgs_boot();
    $page = pgs_create('x', 'sobre');
    $saved = PageService::updateCustom($page, ['template' => 'simples', 'parent' => ''])->page;
    check_same('simples', $saved->template);
    check_same(null, $saved->parentKey);
});

test('PageService::updateCustom: traduções mesclam, null e vazio removem, slug é sanitizado', function () {
    pgs_boot();
    $page = pgs_create('p');
    $page = PageService::updateCustom($page, [
        'title_translations' => ['en' => 'Page', 'es' => 'Página'],
        'slug_translations' => ['en' => 'Minha Pagina', 'es' => 'pagina'],
        'fields_translations' => ['en' => ['chamada' => 'Hi'], 'es' => ['chamada' => 'Hola']],
    ])->page;
    check_same(['en' => 'minha-pagina', 'es' => 'pagina'], $page->slugTranslations);

    $page = PageService::updateCustom($page, [
        'title_translations' => ['en' => 'Hi'],
        'slug_translations' => ['es' => ''],
        'fields_translations' => ['en' => ['chamada' => 'Hello']],
    ])->page;
    check_same(['en' => 'Hi', 'es' => 'Página'], $page->titleTranslations);
    check_same(['en' => 'minha-pagina'], $page->slugTranslations);
    check_same(['en' => ['chamada' => 'Hello'], 'es' => ['chamada' => 'Hola']], $page->fieldsTranslations);
});

test('PageService: valor que não é texto vira ValidationException com a chave certa', function () {
    pgs_boot();
    $page = pgs_create('p');
    foreach (['title', 'slug', 'template', 'parent'] as $key) {
        $e = pgs_invalid(fn() => PageService::updateCustom($page, [$key => ['x']]));
        check_same([$key], array_keys($e->errors));
        check_same(__('validation.not_text'), $e->errors[$key]);
    }
    $e = pgs_invalid(fn() => PageService::updateCustom($page, ['title_translations' => ['en' => ['x']]]));
    check_same(['title_translations.en'], array_keys($e->errors));
    $e = pgs_invalid(fn() => PageService::updateJson('sobre', ['label' => 'Sobre'], ['slug_translations' => ['en' => 5]]));
    check_same(['slug_translations.en'], array_keys($e->errors));
    check_same(null, Page::findByKey('sobre'));
});

test('PageService::updateCustom: página do site.json não é personalizada', function () {
    pgs_boot();
    $json = Page::upsert('sobre', 'Sobre', []);
    try {
        PageService::updateCustom($json, ['title' => 'X']);
        throw new RuntimeException('esperava InvalidArgumentException');
    } catch (InvalidArgumentException) {
    }
});

test('PageService::updateJson: grava campos e traduções; o título continua o label do site.json', function () {
    pgs_boot();
    $config = App::instance()->config->page('sobre');
    $result = PageService::updateJson('sobre', $config, [
        'fields' => ['texto' => 'Quem somos'],
        'title_translations' => ['en' => 'About'],
        'slug_translations' => ['en' => 'About Us'],
    ]);
    $page = $result->page;
    check_same('Sobre', $page->title);
    check_same(['texto' => 'Quem somos'], $page->fields);
    check_same(['en' => 'About'], $page->titleTranslations);
    check_same(['en' => 'about-us'], $page->slugTranslations);
    check_same(null, $page->slug);
    check_same(null, $page->template);
    check_same([], $result->slugConflicts);
});

test('PageService::updateJson: ausente mantém os campos e as traduções', function () {
    pgs_boot();
    $config = App::instance()->config->page('sobre');
    PageService::updateJson('sobre', $config, ['fields' => ['texto' => 'A'], 'title_translations' => ['en' => 'About']]);
    $page = PageService::updateJson('sobre', $config, ['slug_translations' => ['en' => 'about']])->page;
    check_same(['texto' => 'A'], $page->fields);
    check_same(['en' => 'About'], $page->titleTranslations);
    check_same(['en' => 'about'], $page->slugTranslations);
});

test('PageService::updateJson: página personalizada com a mesma chave é recusada com key', function () {
    $app = pgs_boot();
    $custom = pgs_create('conflito');
    $config = ['label' => 'Conflito', 'url' => '/conflito', 'template' => 'page.php'];
    $e = pgs_invalid(fn() => PageService::updateJson($custom->key, $config, ['fields' => ['x' => 'y']]));
    check_same(['key'], array_keys($e->errors));
    check_same(__('pages.error_conflict_json', ['key' => $custom->key]), $e->errors['key']);
    check_same([], Page::findByKey($custom->key)->fields);
});

// ─── A casca do painel ─────────────────────────────────────────────────────

function pgs_panel(): App
{
    $app = pgs_boot();
    $app->db->query('CREATE TABLE users (
        id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
        role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
    )');
    $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
        VALUES (1, 'admin@teste.dev', '', 'Admin', 'admin', 0, NULL, '2026-01-01 00:00:00')");
    $app->session = new \Velk\Session();
    $app->auth = new Auth($app->db, $app->session);
    $app->session->put('user_id', 1);
    return $app;
}

function pgs_post(App $app, ?string $key, array $post): Response
{
    $post['_csrf'] = $app->session->csrfToken();
    $path = $key === null ? '/admin/pages/new' : "/admin/pages/{$key}";
    $request = new Request('POST', $path, [], $post, [], ['REQUEST_URI' => $path], []);
    $controller = new PageController();
    return $key === null ? $controller->create($request) : $controller->edit($request, ['key' => $key]);
}

test('painel: criar página grava e volta para a edição pelo page_key', function () {
    $app = pgs_panel();
    $res = pgs_post($app, null, ['title' => 'Fale Conosco', 'slug' => '', 'template' => 'landing', 'parent' => '']);
    check_same('/admin/pages/fale-conosco', $res->getHeader('Location'));
    check_same(__('pages.flash_created'), $app->session->getFlash('success'));
    check_same('Fale Conosco', Page::findByKey('fale-conosco')->title);
});

test('painel: editar página grava título, slug, campos e traduções e volta para a edição', function () {
    $app = pgs_panel();
    $page = pgs_create('p');
    $res = pgs_post($app, $page->key, [
        'title' => 'Nova', 'slug' => 'Novo Slug', 'template' => 'simples', 'parent' => 'sobre',
        'fields' => ['chamada' => 'ignorado: simples não tem campo'],
        'title_translations' => ['en' => 'New', 'es' => ''],
        'slug_translations' => ['en' => 'New Slug'],
        'active_translations' => ['en' => '1', 'es' => '0'],
    ]);
    check_same("/admin/pages/{$page->key}", $res->getHeader('Location'));
    check_same(__('pages.flash_updated'), $app->session->getFlash('success'));
    $saved = Page::findByKey($page->key);
    check_same('Nova', $saved->title);
    check_same('novo-slug', $saved->slug);
    check_same('simples', $saved->template);
    check_same('sobre', $saved->parentKey);
    check_same(false, array_key_exists('chamada', $saved->fields));
    check_same(['en' => 'New'], $saved->titleTranslations);
    check_same(['en' => 'new-slug'], $saved->slugTranslations);
});

test('painel: editar página JSON grava campos e traduções; chave personalizada conflitante volta à lista', function () {
    $app = pgs_panel();
    $res = pgs_post($app, 'sobre', ['fields' => ['texto' => 'Oi'], 'title_translations' => ['en' => 'About'], 'active_translations' => ['en' => '1']]);
    check_same('/admin/pages/sobre', $res->getHeader('Location'));
    $page = Page::findByKey('sobre');
    check_same('Oi', $page->fields['texto']);
    check_same(['en' => 'About'], $page->titleTranslations);

    $custom = pgs_create('so-custom');
    $site = new ReflectionProperty(Config::class, 'site');
    $def = $site->getValue($app->config);
    $def['pages'][$custom->key] = ['label' => 'Custom', 'url' => '/x', 'template' => 'page.php'];
    $site->setValue($app->config, $def);
    $res = pgs_post($app, $custom->key, ['fields' => ['x' => 'y']]);
    check_same('/admin/pages', $res->getHeader('Location'));
    check_same(__('pages.error_conflict_json', ['key' => $custom->key]), $app->session->getFlash('error'));
});

test('painel: erros da página personalizada aparecem por campo, sem flash, e não gravam', function () {
    $app = pgs_panel();
    $page = pgs_create('p');
    pgs_create('b');
    $res = pgs_post($app, $page->key, ['title' => '', 'slug' => 'b', 'template' => 'nenhum', 'parent' => 'nada']);
    check_same(200, $res->getStatus());
    $html = $res->getBody();
    foreach (['pages.error_title_required', 'pages.error_invalid_template', 'pages.error_invalid_parent'] as $key) {
        check_same(true, str_contains($html, htmlspecialchars(__($key), ENT_QUOTES)), $key);
    }
    check_same(null, $app->session->getFlash('error'));
    check_same('Título', Page::findByKey($page->key)->title);
});
