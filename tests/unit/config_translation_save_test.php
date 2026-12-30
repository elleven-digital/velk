<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Admin\Controllers\ConfigTranslationController;
use Velk\Models\ConfigTranslation;
use Velk\Request;

/**
 * Tela "Traduzir endereço do tipo": com um idioma inválido, a tela mostrava
 * erro mas gravava os outros, e o que a pessoa tinha digitado sumia do campo.
 */
test('endereço traduzido do tipo: um idioma inválido não grava nenhum, e o digitado continua na tela', function () {
    $app = sib_boot();
    $root = dirname(__DIR__, 2);
    $env = new ReflectionProperty(\Velk\Config::class, 'env');
    $env->setValue($app->config, ['paths' => ['core' => $root . '/core'], 'admin' => ['prefix' => '/admin']] + $env->getValue($app->config));
    $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
    $app->db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT, role TEXT,
        two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT)');
    foreach (['form_submissions (form_id TEXT, blocked_by TEXT, pending_step INTEGER)', 'settings (setting_key TEXT, value TEXT, value_translations TEXT)'] as $table) {
        $app->db->query("CREATE TABLE {$table}");
    }
    $app->db->insert('users', ['id' => 1, 'email' => 'a@velk.test', 'password_hash' => '', 'name' => 'A', 'role' => 'admin', 'created_at' => '2026-01-01']);
    $_SESSION = [];
    $app->session = new \Velk\Session();
    $app->auth = new \Velk\Auth($app->db, $app->session);
    $app->session->put('user_id', 1);

    $save = static function (array $slugs) use ($app): \Velk\Response {
        $request = new Request('POST', '/admin/items/post/config-translations', [],
            ['_csrf' => $app->session->csrfToken(), 'slug' => $slugs], [], [], []);
        return (new ConfigTranslationController())->itemType($request, ['type' => 'post']);
    };

    $response = $save(['en' => 'article', 'es' => 'Não Vale']);
    check_same(200, $response->getStatus());
    check_same(null, ConfigTranslation::read('item_type', 'post', 'slug', 'en'), 'o idioma válido também espera');
    foreach (['value="article"', 'value="Não Vale"'] as $typed) {
        check(str_contains($response->getBody(), $typed), $typed);
    }

    check_same(302, $save(['en' => 'article', 'es' => ''])->getStatus());
    check_same('article', ConfigTranslation::read('item_type', 'post', 'slug', 'en'));
    check_same(302, $save(['en' => '', 'es' => 'articulo'])->getStatus());
    check_same([null, 'articulo'], [ConfigTranslation::read('item_type', 'post', 'slug', 'en'), ConfigTranslation::read('item_type', 'post', 'slug', 'es')]);
});
