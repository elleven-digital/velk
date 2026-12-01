<?php

declare(strict_types=1);

use Velk\App;
use Velk\Models\FormSubmission;
use Velk\Models\Registration;

/**
 * Envios e inscrições de formulário pela API (só leitura): permissão por
 * `forms:{id}`, o formato (Presenter::submission e ::registration), os
 * filtros `since`, `include` e `status`, a separação entre formulário de
 * mensagens e de inscrições e o download de arquivos.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

/** Formulários `contato` (mensagens) e `workshop` (inscrições), com as tabelas dos leads. */
function afm_boot(): App
{
    $app = api_boot(function (array $site): array {
        $site['forms'] = [
            'contato' => ['label' => 'Contato', 'fields' => [
                ['name' => 'nome', 'type' => 'text'],
                ['name' => 'anexo', 'type' => 'file'],
            ]],
            'workshop' => ['label' => 'Workshop', 'fields' => [['name' => 'email', 'type' => 'email']],
                'registration' => ['email_field' => 'email', 'page' => '/workshop']],
        ];
        return $site;
    });
    $app->db->query("CREATE TABLE form_submissions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, form_id TEXT NOT NULL, blocked_by TEXT NULL,
        pending_step INTEGER NULL, step_token TEXT NULL, data TEXT NOT NULL,
        ip TEXT NULL, user_agent TEXT NULL, referer TEXT NULL,
        email_status TEXT NULL, email_error TEXT NULL, sent_to TEXT NULL, params TEXT NULL,
        created_at TEXT NOT NULL DEFAULT '2026-01-01 00:00:00'
    )");
    $app->db->query("CREATE TABLE registrations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        form_id TEXT NOT NULL, blocked_by TEXT NULL, data TEXT NOT NULL,
        email TEXT NOT NULL, identity_key TEXT NOT NULL,
        member_id INTEGER NULL, status TEXT NOT NULL, active INTEGER NULL,
        seats INTEGER NOT NULL DEFAULT 1, token_hash TEXT NOT NULL, locale TEXT NULL,
        hold_until TEXT NULL, confirmed_at TEXT NULL, cancelled_at TEXT NULL, cancelled_by TEXT NULL,
        person_email_at TEXT NULL, person_email_status TEXT NULL, person_email_error TEXT NULL,
        email_status TEXT NULL, email_error TEXT NULL, sent_to TEXT NULL,
        ip TEXT NULL, user_agent TEXT NULL, referer TEXT NULL, params TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (form_id, identity_key, active), UNIQUE (token_hash)
    )");
    return $app;
}

function afm_token(): string
{
    return api_token(['forms:contato' => ['read'], 'forms:workshop' => ['read']]);
}

/** Um envio; `$at` fixa o `created_at`. */
function afm_sub(array $o = [], ?string $at = null): FormSubmission
{
    $s = FormSubmission::create($o + ['form_id' => 'contato', 'data' => ['nome' => 'Ana']]);
    if ($at !== null) {
        App::instance()->db->query('UPDATE form_submissions SET created_at = ? WHERE id = ?', [$at, $s->id]);
    }
    return $s;
}

function afm_reg(string $email, array $o = []): Registration
{
    return Registration::create($o + [
        'form_id' => 'workshop', 'data' => ['email' => $email], 'email' => $email,
        'status' => Registration::CONFIRMED, 'token' => Registration::newToken(),
    ]);
}

/** @return list<int> */
function afm_ids(array $body): array
{
    return array_map(static fn(array $row): int => $row['id'], $body['data']);
}

test('submissions: spam e incompletos ficam de fora, mais nova primeiro; include liga os dois', function () {
    afm_boot();
    $t = afm_token();
    $a = afm_sub([], '2026-05-01 10:00:00');
    $spam = afm_sub(['blocked_by' => 'honeypot'], '2026-05-02 10:00:00');
    $open = afm_sub(['pending_step' => 2], '2026-05-03 10:00:00');
    $b = afm_sub([], '2026-05-04 10:00:00');

    $body = api_json(api_call('GET', '/forms/contato/submissions', $t));
    check_same([$b->id, $a->id], afm_ids($body));
    check_same(['page' => 1, 'per_page' => 20, 'total' => 2], $body['meta']);

    check_same([$b->id, $open->id, $spam->id, $a->id], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['include' => 'spam,incomplete']))));
    check_same([$b->id, $spam->id, $a->id], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['include' => 'spam']))));
    check_same([$b->id, $open->id, $a->id], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['include' => 'incomplete']))));
});

test('submissions: since com só dígitos é id; data vira instante; o resto é 422', function () {
    afm_boot();
    $t = afm_token();
    $ids = [];
    foreach (['2026-05-01 10:00:00', '2026-05-02 10:00:00', '2026-05-03 10:00:00'] as $at) {
        $ids[] = afm_sub([], $at)->id;
    }
    [$one, $two, $three] = $ids;

    check_same([$three, $two], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['since' => (string) $one]))));
    check_same([], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['since' => '999']))));
    check_same([$three, $two], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['since' => '2026-05-02']))));
    check_same([$three], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['since' => '2026-05-02 10:00:01']))));
    check_same([$three, $two], afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['since' => '2026-05-02 10:00:00']))));

    foreach (['ontem', '2026-02-30', '2026-05-02 25:00:00', '010', '99999999999999999999', '', '-1', ['1'], 'x'] as $bad) {
        $err = api_error(api_call('GET', '/forms/contato/submissions', $t, null, ['since' => $bad]), 422, 'validation_failed');
        check(isset($err['fields']['since']), 'since inválido: ' . json_encode($bad));
    }
    foreach ([['spam'], 'nada', 'spam,x', ''] as $bad) {
        $err = api_error(api_call('GET', '/forms/contato/submissions', $t, null, ['include' => $bad]), 422, 'validation_failed');
        check(isset($err['fields']['include']), 'include inválido: ' . json_encode($bad));
    }
});

test('submissions: paginação e formato do envio', function () {
    afm_boot();
    $t = afm_token();
    $s = afm_sub([
        'ip' => '203.0.113.9', 'user_agent' => 'UA', 'referer' => 'https://site.com/x', 'email_status' => 'sent',
        'params' => ['utm_source' => 'google'], 'data' => ['nome' => 'Ana'],
    ], '2026-05-01 10:00:00');
    afm_sub([], '2026-05-02 10:00:00');

    $body = api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['per_page' => '1', 'page' => '2']));
    check_same([$s->id], afm_ids($body));
    check_same(['page' => 2, 'per_page' => 1, 'total' => 2], $body['meta']);

    $one = api_json(api_call('GET', "/forms/contato/submissions/{$s->id}", $t))['data'];
    check_same([
        'id' => $s->id, 'form_id' => 'contato', 'created_at' => '2026-05-01 10:00:00', 'spam' => false,
        'complete' => true, 'email_status' => 'sent', 'ip' => '203.0.113.9', 'user_agent' => 'UA',
        'referer' => 'https://site.com/x', 'params' => ['utm_source' => 'google'], 'values' => ['nome' => 'Ana'],
    ], $one);

    $spam = afm_sub(['blocked_by' => 'manual', 'pending_step' => 1, 'data' => []]);
    $flags = api_json(api_call('GET', "/forms/contato/submissions/{$spam->id}", $t))['data'];
    check_same([true, false], [$flags['spam'], $flags['complete']]);
    $raw = api_call('GET', "/forms/contato/submissions/{$spam->id}", $t)->getBody();
    check(str_contains($raw, '"params":{}') && str_contains($raw, '"values":{}'), 'vazios saem como objeto: ' . $raw);
});

test('submissions: mesmo created_at pagina por id, sem repetir nem pular', function () {
    afm_boot();
    $t = afm_token();
    $ids = [];
    for ($i = 0; $i < 4; $i++) {
        $ids[] = afm_sub([], '2026-05-01 10:00:00')->id;
    }
    $seen = [];
    for ($page = 1; $page <= 4; $page++) {
        $seen = array_merge($seen, afm_ids(api_json(api_call('GET', '/forms/contato/submissions', $t, null, ['per_page' => '1', 'page' => (string) $page]))));
    }
    check_same(array_reverse($ids), $seen);
});

test('submissions: envio de outro formulário, inexistente ou formulário errado dá 404', function () {
    afm_boot();
    $t = afm_token();
    $other = afm_sub(['form_id' => 'outro']);
    $mine = afm_sub();

    api_error(api_call('GET', "/forms/contato/submissions/{$other->id}", $t), 404, 'not_found');
    api_error(api_call('GET', '/forms/contato/submissions/9999', $t), 404, 'not_found');
    api_error(api_call('GET', "/forms/contato/submissions/{$mine->id}/files/anexo", $t), 404, 'not_found');
    api_error(api_call('GET', '/forms/naoexiste/submissions', $t), 404, 'not_found');
    api_error(api_call('GET', "/forms/outro/submissions/{$other->id}", $t), 404, 'not_found');
});

test('submissions: formulário de inscrição dá 404 apontando /registrations (e o inverso)', function () {
    afm_boot();
    $t = afm_token();
    $err = api_error(api_call('GET', '/forms/workshop/submissions', $t), 404, 'not_found');
    check(str_contains($err['message'], '/registrations'), 'mensagem: ' . $err['message']);
    $r = afm_reg('a@x.dev');
    $err = api_error(api_call('GET', "/forms/workshop/submissions/{$r->id}", $t), 404, 'not_found');
    check(str_contains($err['message'], '/registrations'), 'mensagem: ' . $err['message']);
    $err = api_error(api_call('GET', '/forms/contato/registrations', $t), 404, 'not_found');
    check(str_contains($err['message'], '/submissions'), 'mensagem: ' . $err['message']);
});

test('permissão: token sem forms:{id} dá 403; sem token 401; só leitura', function () {
    afm_boot();
    $s = afm_sub();
    $r = afm_reg('a@x.dev');
    $noContato = api_token(['forms:workshop' => ['read']]);
    api_error(api_call('GET', '/forms/contato/submissions', $noContato), 403, 'forbidden');
    api_error(api_call('GET', "/forms/contato/submissions/{$s->id}", $noContato), 403, 'forbidden');
    api_error(api_call('GET', "/forms/contato/submissions/{$s->id}/files/anexo", $noContato), 403, 'forbidden');
    api_json(api_call('GET', '/forms/workshop/registrations', $noContato));
    $noWorkshop = api_token(['forms:contato' => ['read']]);
    api_error(api_call('GET', '/forms/workshop/registrations', $noWorkshop), 403, 'forbidden');
    api_error(api_call('GET', "/forms/workshop/registrations/{$r->id}", $noWorkshop), 403, 'forbidden');
    api_error(api_call('GET', '/forms/contato/submissions', 'velk_errado'), 401, 'invalid_token');
    api_error(api_call('DELETE', "/forms/contato/submissions/{$s->id}", afm_token()), 405, 'method_not_allowed');
});

test('registrations: spam fora por padrão, status, since e formato', function () {
    afm_boot();
    $t = afm_token();
    $a = afm_reg('a@x.dev');
    $b = afm_reg('b@x.dev', ['status' => Registration::PENDING]);
    $c = afm_reg('c@x.dev', ['status' => Registration::CANCELLED]);
    $spam = afm_reg('s@x.dev', ['blocked_by' => 'honeypot']);

    check_same([$c->id, $b->id, $a->id], afm_ids(api_json(api_call('GET', '/forms/workshop/registrations', $t))));
    check_same([$spam->id, $c->id, $b->id, $a->id], afm_ids(api_json(api_call('GET', '/forms/workshop/registrations', $t, null, ['include' => 'spam']))));
    check_same([$b->id], afm_ids(api_json(api_call('GET', '/forms/workshop/registrations', $t, null, ['status' => 'pending']))));
    check_same([$b->id, $a->id], afm_ids(api_json(api_call('GET', '/forms/workshop/registrations', $t, null, ['status' => 'active']))));
    check_same([$c->id, $b->id], afm_ids(api_json(api_call('GET', '/forms/workshop/registrations', $t, null, ['since' => (string) $a->id]))));

    foreach (['bogus', ['x'], ''] as $bad) {
        $err = api_error(api_call('GET', '/forms/workshop/registrations', $t, null, ['status' => $bad]), 422, 'validation_failed');
        check(isset($err['fields']['status']), 'status inválido');
    }
    api_error(api_call('GET', '/forms/workshop/registrations', $t, null, ['include' => 'incomplete']), 422, 'validation_failed');

    $one = api_json(api_call('GET', "/forms/workshop/registrations/{$a->id}", $t))['data'];
    check_same(['id', 'status', 'holds_seat', 'email', 'seats', 'values', 'created_at', 'confirmed_at', 'cancelled_at', 'spam'], array_keys($one));
    check_same([$a->id, 'confirmed', 'a@x.dev', false, ['email' => 'a@x.dev']], [$one['id'], $one['status'], $one['email'], $one['spam'], $one['values']]);
    check_same(true, api_json(api_call('GET', "/forms/workshop/registrations/{$spam->id}", $t))['data']['spam']);
    api_error(api_call('GET', '/forms/workshop/registrations/9999', $t), 404, 'not_found');
});

test('arquivos: o valor vira {name, mime, size, url} e a rota devolve o arquivo', function () {
    $app = afm_boot();
    $t = afm_token();
    $base = sys_get_temp_dir() . '/velk-afm-' . bin2hex(random_bytes(4));
    $env = new ReflectionProperty(Velk\Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['form_uploads'] = $base;
    $env->setValue($app->config, $values);
    $dir = $base . '/afm-test';
    mkdir($dir, 0775, true);
    file_put_contents($dir . '/a.pdf', '%PDF-1.4 x');
    $meta = ['_file' => true, 'path' => 'afm-test/a.pdf', 'name' => 'CV.pdf', 'size' => 10, 'mime' => 'application/pdf'];
    try {
        $s = afm_sub(['data' => ['nome' => 'Ana', 'anexo' => $meta]]);
        $r = afm_reg('f@x.dev', ['data' => ['email' => 'f@x.dev', 'cv' => $meta]]);

        $values = api_json(api_call('GET', "/forms/contato/submissions/{$s->id}", $t))['data']['values'];
        check_same(['name' => 'CV.pdf', 'mime' => 'application/pdf', 'size' => 10, 'url' => "https://site.test/api/v1/forms/contato/submissions/{$s->id}/files/anexo"], $values['anexo']);
        $list = api_json(api_call('GET', '/forms/contato/submissions', $t))['data'][0]['values']['anexo'];
        check_same($values['anexo'], $list);
        $rv = api_json(api_call('GET', "/forms/workshop/registrations/{$r->id}", $t))['data']['values'];
        check_same("https://site.test/api/v1/forms/workshop/registrations/{$r->id}/files/cv", $rv['cv']['url']);
        check(!str_contains(json_encode($values), 'afm-test/a.pdf'), 'o caminho em disco não vaza');

        $res = api_call('GET', "/forms/contato/submissions/{$s->id}/files/anexo", $t);
        check_same(200, $res->getStatus());
        check_same('application/pdf', $res->getHeader('Content-Type'));
        check_same('no-store', $res->getHeader('Cache-Control'));
        check(str_contains((string) $res->getHeader('Content-Disposition'), 'CV.pdf'), 'Content-Disposition');
        ob_start();
        $res->send();
        check_same('%PDF-1.4 x', ob_get_clean());

        $res = api_call('GET', "/forms/workshop/registrations/{$r->id}/files/cv", $t);
        check_same(200, $res->getStatus());

        api_error(api_call('GET', "/forms/contato/submissions/{$s->id}/files/nome", $t), 404, 'not_found');
        api_error(api_call('GET', "/forms/contato/submissions/{$s->id}/files/nada", $t), 404, 'not_found');
        $res = api_call('GET', "/forms/contato/submissions/{$s->id}/files/nome", $t);
        check(str_contains((string) $res->getHeader('Content-Type'), 'json'), 'o 404 é JSON');
    } finally {
        @unlink($dir . '/a.pdf');
        @rmdir($dir);
        @rmdir($base);
    }
});

test('arquivos: a url do download respeita o caminho base do site', function () {
    $app = afm_boot();
    $app->basePath = '/sub';
    $s = afm_sub(['data' => ['anexo' => ['_file' => true, 'path' => 'x/a.pdf', 'name' => 'a.pdf', 'size' => 1, 'mime' => 'application/pdf']]]);
    $url = api_json(api_call('GET', "/forms/contato/submissions/{$s->id}", afm_token()))['data']['values']['anexo']['url'];
    check_same("https://site.test/sub/api/v1/forms/contato/submissions/{$s->id}/files/anexo", $url);
});

test('filterWhere: as chaves novas e a saída de sempre sem elas', function () {
    afm_boot();
    check_same([' AND blocked_by IS NULL AND pending_step IS NULL', []], FormSubmission::filterWhere([]));
    check_same([' AND blocked_by IS NULL', []], Registration::filterWhere([]));
    check_same([' AND pending_step IS NULL', []], FormSubmission::filterWhere(['spam' => 'all']));
    check_same(['', []], FormSubmission::filterWhere(['spam' => 'all', 'completeness' => 'all']));
    check_same(['', []], Registration::filterWhere(['spam' => 'all']));
    check_same([' AND blocked_by IS NOT NULL', []], Registration::filterWhere(['spam' => true]));
    check_same([' AND blocked_by IS NOT NULL AND pending_step IS NULL', []], FormSubmission::filterWhere(['spam' => true]));
    check_same([' AND blocked_by IS NULL AND id > ? AND created_at >= ?', [10, '2026-05-01 00:00:00']], Registration::filterWhere(['after_id' => 10, 'created_since' => '2026-05-01 00:00:00']));
    check_same([' AND blocked_by IS NULL AND pending_step IS NULL AND id > ?', [0]], FormSubmission::filterWhere(['after_id' => 0]));
});
