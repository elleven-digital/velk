<?php

declare(strict_types=1);

use Velk\Admin\Controllers\FormController;
use Velk\Admin\Controllers\LanguageController;
use Velk\Admin\Controllers\MemberController;
use Velk\Admin\Controllers\ThemeStringController;
use Velk\Admin\Controllers\TrackingScriptController;
use Velk\Admin\Controllers\UserController;
use Velk\App;
use Velk\Config;
use Velk\Request;

require_once dirname(__DIR__) . '/fixtures/block_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Um texto maior que a coluna é aviso no campo. O MySQL recusa a gravação, e a
 * pessoa caía numa página de erro, sem o que tinha digitado. (O SQLite destes
 * testes aceita qualquer tamanho: o que se confere é a recusa do painel.)
 */
if (!function_exists('ptl_boot')) {
    function ptl_boot(): App
    {
        $app = blkb_boot([]);
        (new ReflectionProperty(Config::class, 'site'))->setValue($app->config, [
            'members' => ['enabled' => true],
            'i18n' => ['enabled' => true, 'default' => 'pt-BR'],
            'forms' => ['contato' => ['label' => 'Contato', 'fields' => [['name' => 'nome', 'type' => 'text']]]],
        ]);
        $pdo = (new ReflectionProperty($app->db, 'pdo'))->getValue($app->db);
        foreach ([
            'members (id INTEGER PRIMARY KEY, email TEXT, name TEXT, type TEXT, password_hash TEXT, fields TEXT,
                two_factor_enabled INTEGER, email_verified_at TEXT, last_login_at TEXT, stripe_customer_id TEXT, created_at TEXT, updated_at TEXT)',
            'languages (code TEXT PRIMARY KEY, label TEXT, url_prefix TEXT, sort_order INTEGER, enabled INTEGER, created_at TEXT)',
            'tracking_scripts (id INTEGER PRIMARY KEY, label TEXT, code TEXT, location TEXT, category TEXT, enabled INTEGER,
                sort_order INTEGER, created_at TEXT, updated_at TEXT)',
            'theme_strings (id INTEGER PRIMARY KEY, key_hash TEXT, original TEXT, context TEXT, translations TEXT, created_at TEXT, updated_at TEXT)',
            'pages (id INTEGER PRIMARY KEY, page_key TEXT, title TEXT, slug TEXT, template TEXT, parent_key TEXT, fields TEXT,
                title_translations TEXT, slug_translations TEXT, fields_translations TEXT, source TEXT, created_at TEXT, updated_at TEXT)',
            'form_submissions (id INTEGER PRIMARY KEY, form_id TEXT, blocked_by TEXT, pending_step INTEGER, created_at TEXT)',
            'form_recipients (id INTEGER PRIMARY KEY, form_id TEXT, email TEXT, name TEXT, created_at TEXT)',
            'form_settings (form_id TEXT PRIMARY KEY, user_data_fields TEXT, conversion_snippet TEXT, updated_at TEXT)',
        ] as $table) {
            $pdo->exec("CREATE TABLE {$table}");
        }
        $app->i18n = new \Velk\I18n($app->config, $app->db, new Request('GET', '/admin', [], [], [], [], []));
        return $app;
    }

    /** Envia o formulário e diz [status, corpo ou aviso da próxima tela, linhas gravadas]. */
    function ptl_send(string $controller, string $action, array $params, array $post, string $table): array
    {
        $app = ptl_boot();
        $before = (int) $app->db->fetchColumn("SELECT COUNT(*) FROM {$table}");
        $request = new Request('POST', '/admin/x', [], $post + ['_csrf' => $app->session->csrfToken()], [], [], []);
        $response = (new $controller())->{$action}($request, ...($params === [] ? [] : [$params]));
        return [
            $response->getStatus(),
            $response->getBody() . $app->session->getFlash('error'),
            (int) $app->db->fetchColumn("SELECT COUNT(*) FROM {$table}") - $before,
        ];
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: array, 4: string, 5: string, 6: int, 7: callable}> */
    function ptl_cases(): array
    {
        $x = static fn(int $n): string => str_repeat('x', $n);
        $user = ['email' => 'c@teste.dev', 'password' => 'senha-de-teste', 'role' => 'editor'];
        $lang = ['code' => 'fr', 'label' => 'Français', 'url_prefix' => '/fr', 'enabled' => '1'];
        $script = ['label' => 'GTM', 'code' => '<b></b>', 'location' => 'head'];
        $form = ['id' => 'contato'];
        return [
            ['nome do usuário', UserController::class, 'create', [], 'users', 255, fn($n) => ['name' => $x($n)] + $user],
            ['nome do membro', MemberController::class, 'create', [], 'members', 255, fn($n) => ['name' => $x($n)] + $user],
            ['nome do idioma', LanguageController::class, 'create', [], 'languages', 100, fn($n) => ['label' => $x($n)] + $lang],
            ['prefixo do idioma', LanguageController::class, 'create', [], 'languages', 20, fn($n) => ['url_prefix' => '/' . $x($n - 1)] + $lang],
            ['nome do script', TrackingScriptController::class, 'create', [], 'tracking_scripts', 191, fn($n) => ['label' => $x($n)] + $script],
            ['código do script', TrackingScriptController::class, 'create', [], 'tracking_scripts', 65535, fn($n) => ['code' => $x($n)] + $script],
            ['texto do tema', ThemeStringController::class, 'create', [], 'theme_strings', 65535, fn($n) => ['original' => $x($n)]],
            ['contexto do texto', ThemeStringController::class, 'create', [], 'theme_strings', 255, fn($n) => ['original' => 'Olá', 'context' => $x($n)]],
            ['nome do destinatário', FormController::class, 'addRecipient', $form, 'form_recipients', 255, fn($n) => ['email' => 'a@teste.dev', 'name' => $x($n)]],
            ['código de conversão', FormController::class, 'saveConversion', $form, 'form_settings', 65535, fn($n) => ['conversion_snippet' => $x($n)]],
        ];
    }
}

test('painel: texto maior que a coluna é recusado com o limite, sem gravar', function () {
    foreach (ptl_cases() as [$what, $controller, $action, $params, $table, $max, $post]) {
        [, $shown, $rows] = ptl_send($controller, $action, $params, $post($max + 1), $table);
        check_same(0, $rows, "{$what}: não grava");
        check(str_contains($shown, __('validation.too_long', ['max' => $max])), "{$what}: diz o limite");
    }
});

test('painel: texto do tamanho exato da coluna é gravado', function () {
    foreach (ptl_cases() as [$what, $controller, $action, $params, $table, $max, $post]) {
        [$status, , $rows] = ptl_send($controller, $action, $params, $post($max), $table);
        check_same([302, 1], [$status, $rows], $what);
    }
});

test('painel: coluna TEXT conta bytes, e um texto com acentos ocupa mais', function () {
    [, $shown, $rows] = ptl_send(TrackingScriptController::class, 'create', [], [
        'label' => 'GTM', 'code' => str_repeat('á', 40000), 'location' => 'head',
    ], 'tracking_scripts');
    check_same(0, $rows, 'não grava');
    check(str_contains($shown, __('validation.too_long', ['max' => 65535])), 'diz o limite');
});

test('painel: ordem do idioma fora do alcance da coluna fica no limite dela', function () {
    foreach (['99999999999999999999' => 2147483647, '-99999999999' => -2147483648, '3' => 3] as $typed => $saved) {
        $app = ptl_boot();
        $request = new Request('POST', '/admin/languages/new', [], [
            '_csrf' => $app->session->csrfToken(), 'code' => 'fr', 'label' => 'Français', 'url_prefix' => '/fr', 'sort_order' => (string) $typed,
        ], [], [], []);
        (new LanguageController())->create($request);
        check_same($saved, (int) $app->db->fetchColumn('SELECT sort_order FROM languages'), (string) $typed);
    }
});
