<?php

declare(strict_types=1);

use Velk\Admin\Controllers\LanguageController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Models\Language;
use Velk\Request;
use Velk\Services\PageService;
use Velk\Services\ValidationException;

/**
 * O primeiro segmento do endereço é dividido entre o motor, as pastas do
 * projeto, as rotas, os conteúdos e os prefixos de idioma.
 *
 * O painel aceitava "/blog" (ou "/admin") como prefixo de um idioma, e todos
 * os posts passavam a dar 404; e aceitava uma página com o slug "docs", que
 * no Apache cai na pasta docs/ do projeto e nunca abre.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('rta_boot')) {
    function rta_boot(array $site = []): App
    {
        $app = sib_boot();
        $prop = new ReflectionProperty(Config::class, 'site');
        $prop->setValue($app->config, $site + $prop->getValue($app->config));
        $root = dirname(__DIR__, 2);
        $env = new ReflectionProperty(Config::class, 'env');
        $env->setValue($app->config, ['paths' => ['core' => $root . '/core'], 'admin' => ['prefix' => '/painel']] + $env->getValue($app->config));
        $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
        $pdo = (new ReflectionProperty(\Velk\Database::class, 'pdo'))->getValue($app->db);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT, role TEXT,
                    two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT)');
        $pdo->exec("INSERT INTO users (id, email, password_hash, name, role, created_at) VALUES (1, 'a@t.dev', '', 'A', 'admin', '2026-01-01')");
        $_SESSION = [];
        $app->session = new \Velk\Session();
        $app->auth = new Auth($app->db, $app->session);
        $app->session->put('user_id', 1);
        return $app;
    }

    /** Salva um idioma pelo painel; devolve se foi aceito. */
    function rta_language(App $app, string $prefix, ?string $code = null): bool
    {
        $request = new Request('POST', '/painel/languages/new', [], [
            '_csrf' => $app->session->csrfToken(), 'code' => $code ?? 'fr', 'label' => 'Français', 'url_prefix' => $prefix, 'enabled' => '1',
        ], [], [], []);
        $controller = new LanguageController();
        // Recusado, a tela é desenhada de novo; aqui só interessa o que gravou.
        try {
            $response = $code === null ? $controller->create($request) : $controller->edit($request, ['code' => $code]);
        } catch (\Throwable) {
            return false;
        }
        return $response->getStatus() === 302;
    }

    function rta_page_error(string $slug, string $parent = ''): ?string
    {
        try {
            PageService::createCustom('Página', $slug, 'landing', $parent);
        } catch (ValidationException $e) {
            return $e->errors['slug'] ?? null;
        }
        return null;
    }
}

test('idioma: prefixo que já é endereço de outra parte do site é recusado', function () {
    foreach (['/painel', '/theme', '/uploads', '/api', '/core', '/docs', '/post', '/categoria', '/sobre'] as $prefix) {
        $app = rta_boot();
        check(!rta_language($app, $prefix), $prefix);
        check_same(null, Language::find('fr'), $prefix);
    }
    $app = rta_boot();
    PageService::createCustom('Página', 'campanha', 'landing', '');
    check(!rta_language($app, '/campanha'), 'página criada no painel');
    $app = rta_boot(['members' => ['enabled' => true, 'routes' => ['login' => '/entrar']]]);
    check(!rta_language($app, '/entrar'), 'rota de membros');
});

test('idioma: prefixo livre é aceito, inclusive igual ao de um filho de outra página', function () {
    foreach (['/fr', '/admin', '/consultoria'] as $prefix) {
        $app = rta_boot();
        check(rta_language($app, $prefix), $prefix);
        check_same($prefix, Language::find('fr')?->urlPrefix);
    }
});

test('idioma: um prefixo já gravado não impede de salvar o resto', function () {
    $app = rta_boot();
    $app->db->insert('languages', ['code' => 'fr', 'label' => 'F', 'url_prefix' => '/docs', 'sort_order' => 3, 'enabled' => 1, 'created_at' => '2026-01-01']);
    check(rta_language($app, '/docs', 'fr'));
    check_same('Français', Language::find('fr')?->label);
});

test('página na raiz: slug do sistema ou prefixo de idioma é recusado', function () {
    rta_boot(['item_types' => [], 'taxonomies' => []]);
    foreach (['painel', 'theme', 'uploads', 'docs', 'core', 'storage'] as $slug) {
        check_same(__('pages.error_slug_reserved', ['slug' => $slug]), rta_page_error($slug), $slug);
        check_same(null, rta_page_error($slug, 'sobre'), "{$slug} dentro de outra página");
    }
    check_same(__('pages.error_slug_used_by_language', ['slug' => 'en', 'lang' => 'English']), rta_page_error('en'));
    check_same(null, rta_page_error('campanha'));
});
