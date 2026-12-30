<?php

declare(strict_types=1);

use Velk\App;
use Velk\Admin\Controllers\FormController;
use Velk\Auth;
use Velk\Config;
use Velk\Models\PanelForm;
use Velk\Request;
use Velk\Response;
use Velk\Services\PanelFormService;

/**
 * Painel dos formulários criados a partir de `form_templates` (spec
 * 2026-11-16): criar só com o nome, renomear sem mudar o id, apagar tudo com
 * confirmação, e a aba/o menu de um tipo aparecendo quando só há template.
 */

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

if (!function_exists('pfa_templates')) {
    function pfa_templates(): array
    {
        $fields = [
            ['name' => 'nome', 'type' => 'text', 'required' => true],
            ['name' => 'email', 'type' => 'email', 'required' => true],
        ];
        return [
            'evento' => ['label' => 'Evento', 'partial' => 'forms/evento', 'success_message' => 'Ok.', 'fields' => $fields,
                'registration' => ['email_field' => 'email']],
            'contato' => ['label' => 'Contato', 'partial' => 'forms/contato', 'success_message' => 'Ok.', 'fields' => $fields],
        ];
    }

    function pfa_boot(?array $templates = null): App
    {
        $app = reg_boot([], [], ['form_templates' => $templates ?? pfa_templates()]);
        reg_now('2026-12-01 10:00:00');
        $root = dirname(__DIR__, 2);
        $env = new ReflectionProperty(Config::class, 'env');
        $values = $env->getValue($app->config);
        $values['paths']['core'] = $root . '/core';
        $env->setValue($app->config, $values);

        $app->db->query('CREATE TABLE users (
            id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
            role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
        )');
        $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
            VALUES (1, 'admin@teste.dev', '', 'Admin', 'admin', 0, NULL, '2026-01-01 00:00:00')");
        $app->auth = new Auth($app->db, $app->session);
        $app->session->put('user_id', 1);
        $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
        return $app;
    }

    /** Refaz a fusão como o boot faria na próxima requisição. */
    function pfa_remerge(App $app): void
    {
        $site = new ReflectionProperty(Config::class, 'site');
        $static = new ReflectionProperty(Config::class, 'staticForms');
        $values = $site->getValue($app->config);
        $values['forms'] = $app->config->staticForms();
        $site->setValue($app->config, $values);
        $static->setValue($app->config, null);
        $app->config->mergePanelForms(PanelForm::rows());
    }

    function pfa_post(App $app, string $action, array $params, array $post = [], array $query = []): Response
    {
        $post['_csrf'] = $app->session->csrfToken();
        $request = new Request('POST', '/admin/forms/' . ($params['id'] ?? 'new'), $query, $post, [], [], []);
        return (new FormController())->{$action}($request, $params);
    }

    function pfa_get(App $app, string $action, array $params = [], array $query = []): Response
    {
        $request = new Request('GET', '/admin/forms/' . ($params['id'] ?? ''), $query, [], [], [], []);
        return (new FormController())->{$action}($request, $params);
    }

    function pfa_count(App $app, string $table, string $formId): int
    {
        return (int) $app->db->fetchColumn("SELECT COUNT(*) FROM {$table} WHERE form_id = ?", [$formId]);
    }
}

test('criar: grava o formulário e leva para a tela dele', function () {
    $app = pfa_boot();
    $res = pfa_post($app, 'storeForm', [], ['label' => 'Workshop de março', 'template' => 'evento'], ['type' => 'registrations']);
    check_same(302, $res->getStatus());
    check(str_ends_with((string) $res->getHeader('Location'), '/forms/workshop-de-marco'), 'redireciona para o formulário');
    $f = PanelForm::find('workshop-de-marco');
    check($f !== null, 'gravado');
    check_same('evento', $f->template);
    check_same('Workshop de março', $f->label);
});

test('criar: nome vazio volta com erro e não grava', function () {
    $app = pfa_boot();
    $res = pfa_post($app, 'storeForm', [], ['label' => '  ', 'template' => 'evento'], ['type' => 'registrations']);
    check_same(200, $res->getStatus());
    check(str_contains($res->getBody(), __('forms.error_name_required')), 'mostra o erro do nome');
    check_same([], PanelForm::rows());
});

test('criar: template de outro tipo ou inexistente é recusado', function () {
    $app = pfa_boot();
    $res = pfa_post($app, 'storeForm', [], ['label' => 'X', 'template' => 'contato'], ['type' => 'registrations']);
    check_same(200, $res->getStatus());
    check(str_contains($res->getBody(), __('forms.error_invalid_template')));
    $res = pfa_post($app, 'storeForm', [], ['label' => 'X', 'template' => 'nada'], ['type' => 'messages']);
    check(str_contains($res->getBody(), __('forms.error_invalid_template')));
    check_same([], PanelForm::rows());
});

test('criar: a tela mostra só os templates do tipo da aba', function () {
    $app = pfa_boot();
    $html = pfa_get($app, 'createForm', [], ['type' => 'registrations'])->getBody();
    check(str_contains($html, 'name="label"'), 'tem o campo do nome');
    // Mesmo com um template só daquele tipo, o seletor aparece: quem cria
    // precisa ver de que modelo o formulário vai nascer.
    check(str_contains($html, '<select class="input input--select" name="template"'), 'o seletor de modelo aparece');
    check(str_contains($html, 'value="evento" selected'), 'o único modelo já vem escolhido');
    check(!str_contains($html, 'type="hidden" name="template"'), 'nada de modelo escondido');
    check(!str_contains($html, 'value="contato"'), 'o de mensagem não aparece');
});

test('renomear: muda o nome e não o id', function () {
    $app = pfa_boot();
    PanelForm::create('evento', 'Workshop');
    pfa_remerge($app);
    $id = 'workshop-2';
    $res = pfa_post($app, 'renameForm', ['id' => $id], ['label' => 'Workshop de abril']);
    check_same(302, $res->getStatus());
    check_same('Workshop de abril', PanelForm::find($id)->label);
});

test('apagar: remove formulário, inscrições, arquivos e ajustes', function () {
    $app = pfa_boot();
    PanelForm::create('evento', 'Evento X');
    pfa_remerge($app);
    $id = 'evento-x';
    foreach (['ana@x.dev' => null, 'bot@x.dev' => 'honeypot'] as $email => $blocked) {
        $app->db->insert('registrations', [
            'form_id' => $id, 'data' => '{}', 'email' => $email, 'identity_key' => $email,
            'status' => 'pending', 'active' => $blocked === null ? 1 : null, 'blocked_by' => $blocked,
            'token_hash' => 'h-' . $email,
        ]);
    }
    $app->db->insert('registration_settings', ['form_id' => $id, 'capacity' => 10]);
    $app->db->insert('form_recipients', ['form_id' => $id, 'email' => 'equipe@x.dev']);
    $app->db->insert('form_settings', ['form_id' => $id]);

    check_same(['submissions' => 0, 'registrations' => 2], PanelFormService::counts($id));

    $res = pfa_post($app, 'deleteForm', ['id' => $id]);
    check_same(302, $res->getStatus());
    foreach (['registrations', 'registration_settings', 'form_recipients', 'form_settings', 'form_submissions'] as $t) {
        check_same(0, pfa_count($app, $t, $id), $t . ' vazio');
    }
    check_same(null, PanelForm::find($id));
});

test('apagar: formulário de mensagem leva os envios junto', function () {
    $app = pfa_boot();
    PanelForm::create('contato', 'Vendas');
    pfa_remerge($app);
    $app->db->insert('form_submissions', ['form_id' => 'vendas', 'data' => '{}']);
    $app->db->insert('form_submissions', ['form_id' => 'vendas', 'data' => '{}', 'pending_step' => 1]);
    check_same(['submissions' => 2, 'registrations' => 0], PanelFormService::counts('vendas'));
    pfa_post($app, 'deleteForm', ['id' => 'vendas']);
    check_same(0, pfa_count($app, 'form_submissions', 'vendas'));
});

test('apagar e renomear dão 404 num formulário do site.json', function () {
    $app = pfa_boot();
    check_same(404, pfa_post($app, 'deleteForm', ['id' => 'workshop'])->getStatus());
    check_same(404, pfa_post($app, 'renameForm', ['id' => 'workshop'], ['label' => 'X'])->getStatus());
    check_same(1, count($app->config->staticForms()));
});

test('tela do formulário do painel: mostra template, renomear e apagar com os números', function () {
    $app = pfa_boot();
    PanelForm::create('evento', 'Evento X');
    pfa_remerge($app);
    $html = pfa_get($app, 'show', ['id' => 'evento-x'])->getBody();
    check(str_contains($html, '/forms/evento-x/rename'), 'renomear');
    check(str_contains($html, '/forms/evento-x/delete'), 'apagar');
    check(str_contains($html, 'Template: Evento'), 'o nome do template, interpolado');
    check(str_contains($html, 'evento-x'), 'o id');
    check(!str_contains($html, ':template') && !str_contains($html, '{template}'), 'nenhum placeholder cru');
    $app->db->insert('registrations', [
        'form_id' => 'evento-x', 'data' => '{}', 'email' => 'a@x.dev', 'identity_key' => 'a@x.dev',
        'status' => 'pending', 'active' => 1, 'token_hash' => 'h1',
    ]);
    $html = pfa_get($app, 'show', ['id' => 'evento-x'])->getBody();
    check(str_contains($html, '0 submission(s) and 1 registration(s)'), 'a confirmação de apagar traz os números');
    $html = pfa_get($app, 'show', ['id' => 'workshop'])->getBody();
    check(!str_contains($html, '/forms/workshop/rename'), 'formulário do site.json não ganha os controles');
});

test('índice: aba aparece só com template, com o botão de criar', function () {
    $app = pfa_boot();
    // O site.json do boot só tem `workshop`, que é de inscrição: sem
    // formulário de mensagem, mas há o template `contato`.
    check_same('messages', FormController::indexType('messages', true, true));
    $html = pfa_get($app, 'index', [], ['type' => 'messages'])->getBody();
    check(str_contains($html, '/forms/new?type=messages'), 'botão de criar formulário de mensagem');
    check(str_contains($html, '?type=registrations'), 'o menu mostra o grupo de inscrições');
});

test('sem template do tipo, sem botão de criar', function () {
    $app = pfa_boot(['evento' => pfa_templates()['evento']]);
    $html = pfa_get($app, 'index', [], ['type' => 'registrations'])->getBody();
    check(str_contains($html, '/forms/new?type=registrations'), 'há template de inscrição');
    check(!str_contains($html, '/forms/new?type=messages'), 'não há template de mensagem');
});

test('menu: o formulário do painel entra no grupo do seu tipo', function () {
    $app = pfa_boot();
    PanelForm::create('evento', 'Evento X');
    pfa_remerge($app);
    $html = pfa_get($app, 'index', [], ['type' => 'registrations'])->getBody();
    check(str_contains($html, 'href="/admin/forms/evento-x"') || str_contains($html, '/forms/evento-x"'), 'link no menu');
    check(str_contains($html, 'Evento X'));
});

test('template removido: o painel abre e não lista o formulário', function () {
    $app = pfa_boot();
    $app->db->insert('forms', ['id' => 'orfao', 'template' => 'sumiu', 'label' => 'Órfão']);
    pfa_remerge($app);
    $res = pfa_get($app, 'index', [], ['type' => 'registrations']);
    check_same(200, $res->getStatus());
    check(!str_contains($res->getBody(), 'Órfão'), 'não aparece');
});

test('formulário que não existe: a tela, a exportação e o destinatário respondem 404', function () {
    $app = pfa_boot();
    pfa_post($app, 'storeForm', [], ['label' => 'Workshop', 'template' => 'evento'], ['type' => 'registrations']);
    pfa_remerge($app);
    check_same(200, pfa_get($app, 'show', ['id' => 'workshop'])->getStatus());
    // `workshop.fields` é um caminho dentro do formulário, não um formulário.
    foreach (['nao-existe', 'workshop.fields'] as $id) {
        check_same(404, pfa_get($app, 'show', ['id' => $id])->getStatus(), "show {$id}");
        check_same(404, pfa_get($app, 'export', ['id' => $id])->getStatus(), "export {$id}");
        check_same(404, pfa_post($app, 'saveConversion', ['id' => $id])->getStatus(), "saveConversion {$id}");
        check_same(404, pfa_post($app, 'addRecipient', ['id' => $id], ['email' => 'a@velk.test'])->getStatus(), "addRecipient {$id}");
        check_same(0, pfa_count($app, 'form_recipients', $id));
    }
});
