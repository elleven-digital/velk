<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

use Velk\Admin\Controllers\FormController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Models\FormSubmission;
use Velk\Models\Registration;
use Velk\Models\RegistrationSettings;
use Velk\Request;
use Velk\Response;
use Velk\Services\RegistrationService;

/**
 * O painel das inscrições (spec "Painel"): o bloco de operação (vagas,
 * datas, encerrar), a lista de inscrições com a situação de cada uma, o
 * filtro, as ações por inscrição e as ações de sempre (apagar, spam, não é
 * spam, arquivo) na versão de inscrição — a lista de um formulário com
 * `registration` é de `Registration`, e nada passa por `form_submissions`.
 *
 * Como o `form_panel_completeness_test.php`, o `FormController` roda de
 * verdade (App, Auth, i18n do painel e SQLite reais, views renderizadas): a
 * fiação que importa é "o clique fez a coisa e disse a verdade", e isso é
 * resposta + flash + banco depois. As regras em si moram no
 * `RegistrationService` e são chamadas direto onde a tela não acrescenta
 * nada. O texto-fonte (rotas POST, auth antes do CSRF, inscrição do
 * formulário da URL) fica em `registration_admin_wiring_test.php`.
 *
 * Relógio fixo em 2026-12-01 10:00:00, reserva de 24 h, os dois webhooks
 * ligados e capturados.
 */

function radm_boot(array $registration = [], array $extra = []): App
{
    $app = reg_boot(['webhook' => 'radm_reg_hook'] + $registration, ['webhook' => 'radm_form_hook'] + $extra);
    reg_now('2026-12-01 10:00:00');
    $GLOBALS['radm_reg_calls'] = [];
    $GLOBALS['radm_form_calls'] = [];

    // O painel renderiza as views de `core/Admin/views`: o boot das
    // inscrições só declara o tema.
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

function radm_reg_hook(string $formId, array $values, array $context): void
{
    $GLOBALS['radm_reg_calls'][] = [$formId, $values, $context];
}

function radm_form_hook(string $formId, array $values, array $context): void
{
    $GLOBALS['radm_form_calls'][] = [$formId, $values, $context];
}

/** O `registration` do último `registration.webhook`. @return array<string,mixed> */
function radm_last_reg_hook(): array
{
    $calls = $GLOBALS['radm_reg_calls'];
    check($calls !== [], 'nenhum registration.webhook');
    return $calls[count($calls) - 1][2]['registration'];
}

/** Inscreve pelo formulário público e devolve a inscrição ativa. */
function radm_signup(App $app, string $email = 'ana@x.dev', string $nome = 'Ana'): Registration
{
    $res = reg_post($app, ['nome' => $nome, 'email' => $email]);
    check_same(200, $res['status'], 'inscrição de ' . $email);
    $r = Registration::findActive('workshop', Registration::identityKey($email));
    check($r !== null, 'inscrição ativa de ' . $email);
    return $r;
}

/**
 * O honeypot pega um envio real (o formulário precisa de `keep_spam`): a
 * inscrição BLOQUEADA que ele grava.
 */
function radm_spam(App $app, string $email, string $nome = 'Ana'): Registration
{
    reg_post($app, ['nome' => $nome, 'email' => $email, '_hp' => 'autofill']);
    $id = (int) $app->db->fetchColumn('SELECT id FROM registrations ORDER BY id DESC LIMIT 1');
    $r = Registration::find($id);
    check($r !== null && $r->blockedBy === 'honeypot', 'inscrição bloqueada pelo honeypot');
    return $r;
}

/** O token do último e-mail capturado. */
function radm_last_token(): string
{
    $mails = reg_mails();
    check($mails !== [], 'nenhum e-mail');
    return reg_token_from($mails[count($mails) - 1]['html']);
}

/** @return array<string,mixed> a linha mais recente deste e-mail */
function radm_row(string $email = 'ana@x.dev'): array
{
    return App::instance()->db->fetch(
        'SELECT * FROM registrations WHERE identity_key = ? ORDER BY id DESC LIMIT 1',
        [Registration::identityKey($email)]
    ) ?? [];
}

/** @return array<string,mixed> a linha pelo id ([] se não existe mais) */
function radm_row_id(int $id): array
{
    return App::instance()->db->fetch('SELECT * FROM registrations WHERE id = ?', [$id]) ?? [];
}

function radm_count(string $table): int
{
    return (int) App::instance()->db->fetchColumn("SELECT COUNT(*) FROM {$table}");
}

function radm_settings(callable $edit): void
{
    $s = RegistrationSettings::forForm('workshop');
    $edit($s);
    $s->save();
}

/** Declara mais um formulário no `site.json` do teste. */
function radm_add_form(App $app, string $id, array $def): void
{
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['forms'][$id] = $def;
    $prop->setValue($app->config, $site);
}

/** Uma ação POST do `FormController`, como o router chamaria, com CSRF válido. */
function radm_call(App $app, string $action, array $params, array $post = []): Response
{
    $post['_csrf'] = $app->session->csrfToken();
    $request = new Request('POST', '/admin/forms/' . ($params['id'] ?? ''), [], $post, [], [], []);
    return (new FormController())->{$action}($request, $params);
}

/** Uma ação GET do `FormController` (o download de arquivo). */
function radm_get(App $app, string $action, array $params): Response
{
    $request = new Request('GET', '/admin/forms/' . ($params['id'] ?? ''), [], [], [], [], []);
    return (new FormController())->{$action}($request, $params);
}

/** `show()` de verdade: o HTML da tela do formulário. */
function radm_show(App $app, array $query = [], string $id = 'workshop'): string
{
    $request = new Request('GET', '/admin/forms/' . $id, $query, [], [], [], []);
    return (new FormController())->show($request, ['id' => $id])->getBody();
}

/** O flash que a ação deixou (e consome). @return array{success:?string, error:?string} */
function radm_flash(App $app): array
{
    return ['success' => $app->session->getFlash('success'), 'error' => $app->session->getFlash('error')];
}

// ─── A lista ────────────────────────────────────────────────────────────

test('FormSubmission::filterWhere: nada de inscrição, SQL idêntico ao de antes', function () {
    // Os valores esperados são os de antes das inscrições, escritos à mão: o
    // formulário de mensagem não pode ganhar nem um espaço na consulta, e
    // uma chave `registration` perdida (de um chamador antigo) não vira SQL.
    check_same([' AND blocked_by IS NULL AND pending_step IS NULL', []], FormSubmission::filterWhere([]));
    $full = ['spam' => true, 'completeness' => 'incomplete', 'date_from' => '2026-01-01', 'date_to' => '2026-01-31'];
    check_same(
        [' AND blocked_by IS NOT NULL AND pending_step IS NOT NULL AND created_at >= ? AND created_at <= ?', ['2026-01-01 00:00:00', '2026-01-31 23:59:59']],
        FormSubmission::filterWhere($full)
    );
    check_same(FormSubmission::filterWhere([]), FormSubmission::filterWhere(['registration' => 'active', 'status' => 'active']));
});

test('a lista de um formulário de inscrição é de inscrições, e nada vai a form_submissions', function () {
    $app = radm_boot([], ['keep_spam' => true]);
    $ana = radm_signup($app, 'ana@x.dev', 'Ana');
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    RegistrationService::confirm($bia, RegistrationService::BY_ADMIN, null);
    $caio = radm_signup($app, 'caio@x.dev', 'Caio');
    RegistrationService::cancel($caio, RegistrationService::BY_ADMIN, null, false);
    $bot = radm_spam($app, 'bot@x.dev', 'Bot');
    // Um envio antigo em `form_submissions` (de antes do `registration`, ou
    // de um bug): a tela da inscrição não olha para ele.
    $old = FormSubmission::create(['form_id' => 'workshop', 'data' => ['nome' => 'Velho', 'email' => 'velho@x.dev']])->id;
    check_same(1, radm_count('form_submissions'), 'só o envio antigo, plantado pelo teste');

    $listed = static fn(string $page, Registration $r): bool => str_contains($page, 'action="/admin/forms/workshop/registrations/' . $r->id . '/delete"');
    $count = static function (string $page): string {
        check(preg_match('#<span class="muted" style="font-size:12px">([^<]*)</span>#', $page, $m) === 1, 'a contagem da lista');
        return $m[1];
    };

    // Padrão: confirmadas e pendentes.
    $html = radm_show($app);
    check($listed($html, $ana) && $listed($html, $bia), 'pendente e confirmada na lista');
    check(!$listed($html, $caio), 'cancelada fora do padrão');
    check(!$listed($html, $bot), 'spam fora da lista');
    check(!str_contains($html, '/submissions/' . $old . '/'), 'o envio antigo não aparece');
    check_same('2 records · filtered', $count($html));

    foreach (['pending' => [$ana], 'confirmed' => [$bia], 'cancelled' => [$caio], 'all' => [$ana, $bia, $caio]] as $filter => $in) {
        $page = radm_show($app, ['registration' => $filter]);
        foreach ([$ana, $bia, $caio] as $r) {
            check_same(in_array($r, $in, true), $listed($page, $r), "{$filter}: {$r->email}");
        }
        check(!$listed($page, $bot), "{$filter}: spam nunca");
        check(str_contains($page, '<option value="' . $filter . '" selected>'), "{$filter} selecionado");
    }
    check_same('3 records', $count(radm_show($app, ['registration' => 'all'])), '"Todas" não é filtro ativo');

    // O "sem inscrição" deixou de existir: não há envio sem inscrição.
    check(!str_contains($html, 'value="none"'), 'sem a opção "sem inscrição"');
    $odd = radm_show($app, ['registration' => 'none']);
    check($listed($odd, $ana) && !$listed($odd, $caio), 'valor desconhecido cai no padrão');
    check(str_contains($odd, '<option value="active" selected>'));

    // O período recorta junto com a situação.
    check(!$listed(radm_show($app, ['date_to' => '2026-11-30']), $ana), 'antes da inscrição: nada');
    check($listed(radm_show($app, ['date_from' => '2026-12-01', 'date_to' => '2026-12-01']), $ana));

    // O spam: a contagem é de inscrições bloqueadas, e a lista também.
    check(str_contains($html, 'href="/admin/forms/workshop?spam=1"'), 'o link do spam');
    check(str_contains($html, 'Spam (1)'), 'contagem de spam das inscrições');
    $spam = radm_show($app, ['spam' => '1']);
    check($listed($spam, $bot), 'a bloqueada no spam');
    foreach ([$ana, $bia, $caio] as $r) {
        check(!$listed($spam, $r), "{$r->email} fora do spam");
    }
    check(!str_contains($spam, 'name="registration"'), 'sem o filtro de situação no spam');
});

// ─── Ações por inscrição ────────────────────────────────────────────────

test('confirmar à mão: respeita vaga, roda os dois webhooks, confirmed.php à pessoa, sem e-mail à equipe, sem conversão', function () {
    $app = radm_boot();
    radm_settings(fn(RegistrationSettings $s) => $s->capacity = 1);
    $ana = radm_signup($app);
    // A reserva de Ana vence; Bia chega e leva a única vaga.
    reg_now('2026-12-02 11:00:00');
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');

    $res = radm_call($app, 'confirmRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(302, $res->getStatus());
    check_same('/admin/forms/workshop', $res->getHeader('Location'));
    check_same(['success' => null, 'error' => 'No seats left: raise the limit to confirm.'], radm_flash($app));
    check_same('pending', radm_row()['status']);

    // Para pôr alguém além do limite, o cliente aumenta o limite.
    radm_call($app, 'saveRegistration', ['id' => 'workshop'], ['limited' => '1', 'capacity' => '2', 'mode' => 'manual', 'open' => '1']);
    radm_flash($app);
    $mails = count(reg_mails());
    $GLOBALS['radm_reg_calls'] = [];
    $GLOBALS['radm_form_calls'] = [];

    radm_call($app, 'confirmRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => 'Registration confirmed.', 'error' => null], radm_flash($app));
    check_same('confirmed', radm_row()['status']);
    check_same(1, count($GLOBALS['radm_form_calls']), 'o webhook do formulário: confirmar é o lead');
    check_same('admin', $GLOBALS['radm_form_calls'][0][2]['registration']['by']);
    check_same(1, count($GLOBALS['radm_reg_calls']));
    $hook = radm_last_reg_hook();
    check_same(['confirmed', 'pending', 'admin'], [$hook['status'], $hook['previous_status'], $hook['by']]);
    check_same($mails + 1, count(reg_mails()), 'um e-mail: o confirmed.php, à pessoa');
    $last = reg_mails()[count(reg_mails()) - 1];
    check_same(['ana@x.dev', 'CONFIRMED Workshop'], [$last['to'], $last['subject']]);
    check_same($ana->id, Registration::findByToken(reg_token_from($last['html']))?->id, 'com o link novo (girado)');
    check_same(null, radm_row()['email_status'], 'o e-mail à equipe não foi tentado');
    check_same([], array_values((array) $app->session->get('_velk_events', [])), 'sem conversão: não há navegador da pessoa');

    // De novo: já confirmada.
    radm_call($app, 'confirmRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => 'This registration was already confirmed.'], radm_flash($app));

    // A inscrição de outro formulário (o da URL não é o dela): nada acontece.
    radm_call($app, 'confirmRegistration', ['id' => 'outro', 'rid' => $bia->id]);
    check_same(['success' => null, 'error' => null], radm_flash($app));
    check_same('pending', radm_row('bia@x.dev')['status']);
});

test('confirmar à mão com inscrições encerradas ou ainda não abertas: o motivo', function () {
    $app = radm_boot();
    $ana = radm_signup($app);
    reg_now('2026-12-03 10:00:00');   // reserva vencida: depende de abertura e vaga

    RegistrationService::saveOperation('workshop', ['mode' => 'manual']);
    radm_call($app, 'confirmRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => 'Registrations are closed.'], radm_flash($app));

    RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => '2026-12-10T09:00']);
    radm_call($app, 'confirmRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => 'Registrations are not open yet.'], radm_flash($app));
    check_same('pending', radm_row()['status']);
});

test('reenviar: gira o token; pendente renova reserva só com vaga', function () {
    $app = radm_boot();
    $ana = radm_signup($app);
    $first = radm_last_token();

    // Dentro dos 300 s do último e-mail: o limite é do formulário público. O
    // painel é a equipe pedindo, e reenvia.
    reg_now('2026-12-01 10:01:00');
    check_same(true, RegistrationService::resend($ana));
    $mails = reg_mails();
    check_same(2, count($mails));
    check_same(['ana@x.dev', 'CONFIRM Workshop'], [$mails[1]['to'], $mails[1]['subject']]);
    $second = radm_last_token();
    check(!hash_equals($first, $second), 'token girado');
    check_same(null, Registration::findByToken($first), 'o link velho morre');
    check_same($ana->id, Registration::findByToken($second)?->id);
    check_same('2026-12-02 10:01:00', radm_row()['hold_until'], 'reserva renovada a partir de agora');
    check_same('2026-12-01 10:01:00', radm_row()['person_email_at']);

    // Pendente vencida e sem vaga: o e-mail sai mesmo assim; a reserva não volta.
    radm_settings(fn(RegistrationSettings $s) => $s->capacity = 1);
    reg_now('2026-12-03 10:00:00');
    radm_signup($app, 'bia@x.dev', 'Bia');
    check_same(true, RegistrationService::resend($ana));
    check_same('CONFIRM Workshop', reg_mails()[count(reg_mails()) - 1]['subject']);
    check_same('2026-12-02 10:01:00', radm_row()['hold_until'], 'sem vaga: a reserva continua vencida');

    // Com vaga de novo: a reserva volta.
    radm_settings(fn(RegistrationSettings $s) => $s->capacity = 2);
    check_same(true, RegistrationService::resend($ana));
    check_same('2026-12-04 10:00:00', radm_row()['hold_until']);

    // Confirmada: "você já está inscrito", com link novo; a situação não muda.
    $bia = Registration::findActive('workshop', 'bia@x.dev');
    RegistrationService::confirm($bia, RegistrationService::BY_ADMIN, null);
    $before = radm_row('bia@x.dev')['token_hash'];
    check_same(true, RegistrationService::resend($bia));
    check_same(['bia@x.dev', 'ALREADY Workshop'], [reg_mails()[count(reg_mails()) - 1]['to'], reg_mails()[count(reg_mails()) - 1]['subject']]);
    check(radm_row('bia@x.dev')['token_hash'] !== $before, 'token girado');
    check_same('confirmed', radm_row('bia@x.dev')['status']);
    check_same($bia->id, Registration::findByToken(radm_last_token())?->id);

    // Cancelada: nada sai, nada gira.
    RegistrationService::cancel($ana, RegistrationService::BY_ADMIN, null, false);
    $count = count(reg_mails());
    $hash = radm_row()['token_hash'];
    check_same(false, RegistrationService::resend($ana));
    check_same($count, count(reg_mails()));
    check_same($hash, radm_row()['token_hash']);
});

test('reenviar com inscrições encerradas: o e-mail sai, a reserva vencida não renova', function () {
    // "Como o reenvio pelo formulário": lá, encerrado, a pendente não ganha
    // reserva — senão o reenvio do painel abriria a porta que o encerramento
    // fechou (reserva válida sempre confirma).
    $app = radm_boot();
    $ana = radm_signup($app);
    reg_now('2026-12-03 10:00:00');
    RegistrationService::saveOperation('workshop', ['mode' => 'manual']);

    check_same(true, RegistrationService::resend($ana));
    check_same('CONFIRM Workshop', reg_mails()[count(reg_mails()) - 1]['subject']);
    check_same('2026-12-02 10:00:00', radm_row()['hold_until']);

    // Quem ainda segura a vaga renova sempre: a vaga já era dela.
    RegistrationService::saveOperation('workshop', ['mode' => 'manual', 'open' => '1']);
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    RegistrationService::saveOperation('workshop', ['mode' => 'manual']);
    reg_now('2026-12-03 12:00:00');
    check_same(true, RegistrationService::resend($bia));
    check_same('2026-12-04 12:00:00', radm_row('bia@x.dev')['hold_until']);
});

test('reenviar sem confirmação e sem already.php: nada sai e o link não gira', function () {
    $app = radm_boot(['confirm' => false]);
    $ana = radm_signup($app);
    unlink($app->config->path('theme') . '/emails/registration/already.php');
    $hash = radm_row()['token_hash'];
    $count = count(reg_mails());

    check_same(false, RegistrationService::resend($ana));
    check_same($count, count(reg_mails()));
    check_same($hash, radm_row()['token_hash'], 'girar sem mandar mataria o único link');
});

test('reenviar pelo painel: o flash diz se o e-mail saiu', function () {
    $app = radm_boot();
    $ana = radm_signup($app);

    $res = radm_call($app, 'resendRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(302, $res->getStatus());
    check_same(['success' => 'Email sent again.', 'error' => null], radm_flash($app));
    check_same(2, count(reg_mails()));

    // A falha do envio fica na inscrição (o e-mail À PESSOA) e o painel avisa.
    \Velk\Services\RegistrationMailer::$transport = static function (): void {
        throw new \RuntimeException('SMTP fora do ar');
    };
    radm_call($app, 'resendRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => 'The email was not sent. If sending failed, the error is on the registration.'], radm_flash($app));
    check_same('failed', radm_row()['person_email_status']);
    check_same(null, radm_row()['email_status'], 'a coluna do aviso à equipe não é tocada');
    check(str_contains(radm_show($app), 'SMTP fora do ar'), 'o erro à vista no cartão');

    // Inscrição de outro formulário na URL: nada.
    $count = count(reg_mails());
    radm_call($app, 'resendRegistration', ['id' => 'outro', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => null], radm_flash($app));
    check_same($count, count(reg_mails()));
});

test('cancelar pelo painel: cancelled_by admin, cancelled.php sai', function () {
    $app = radm_boot();
    $ana = radm_signup($app);
    $first = radm_last_token();
    check_same(1, RegistrationService::state('workshop')['taken']);

    reg_now('2026-12-01 10:05:00');
    $res = radm_call($app, 'cancelRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(302, $res->getStatus());
    check_same('/admin/forms/workshop', $res->getHeader('Location'));
    check_same(['success' => 'Registration cancelled.', 'error' => null], radm_flash($app));

    $row = radm_row();
    check_same(['cancelled', 'admin', null], [$row['status'], $row['cancelled_by'], $row['active']]);
    check_same(0, RegistrationService::state('workshop')['taken'], 'a vaga volta');

    $mail = reg_mails()[count(reg_mails()) - 1];
    check_same(['ana@x.dev', 'CANCELLED Workshop'], [$mail['to'], $mail['subject']]);
    $fresh = reg_token_from($mail['html']);
    check(!hash_equals($first, $fresh), 'o painel não tem o token em claro: gira');
    check_same('cancelled', Registration::findByToken($fresh)?->status);

    $hook = radm_last_reg_hook();
    check_same(['cancelled', 'pending', 'admin', 'admin'], [$hook['status'], $hook['previous_status'], $hook['by'], $hook['cancelled_by']]);
    check_same([], $GLOBALS['radm_form_calls'], 'cancelar não é lead');

    // De novo: já cancelada, nada sai.
    $count = count(reg_mails());
    radm_call($app, 'cancelRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => 'This registration is cancelled.'], radm_flash($app));
    check_same($count, count(reg_mails()));

    // Outro formulário na URL: nada.
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    radm_call($app, 'cancelRegistration', ['id' => 'outro', 'rid' => $bia->id]);
    check_same('pending', radm_row('bia@x.dev')['status']);
});

// ─── Apagar, spam, não é spam ───────────────────────────────────────────

test('marcar spam uma inscrição ativa: cancelada em silêncio, webhook cancelled, vaga liberada, link morto', function () {
    $app = radm_boot([], ['keep_spam' => true]);
    $ana = radm_signup($app);
    RegistrationService::confirm($ana, RegistrationService::BY_ADMIN, null);
    $link = radm_last_token();
    $count = count(reg_mails());
    check_same(1, RegistrationService::state('workshop')['taken']);

    $res = radm_call($app, 'markRegistrationSpam', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(302, $res->getStatus());
    check_same('/admin/forms/workshop', $res->getHeader('Location'), 'volta para a lista em que estava');
    check_same(['success' => 'Moved to spam.', 'error' => null], radm_flash($app));

    $row = radm_row();
    check_same(['manual', 'cancelled', 'admin', null], [$row['blocked_by'], $row['status'], $row['cancelled_by'], $row['active']]);
    $hook = radm_last_reg_hook();
    check_same(['cancelled', 'confirmed', 'admin'], [$hook['status'], $hook['previous_status'], $hook['by']]);
    check_same('Ana', $GLOBALS['radm_reg_calls'][count($GLOBALS['radm_reg_calls']) - 1][1]['nome'], 'o webhook leva as respostas');
    check_same($count, count(reg_mails()), 'sem e-mail à pessoa');
    check_same(0, RegistrationService::state('workshop')['taken'], 'a vaga é liberada');
    check_same(['pending' => 0, 'confirmed' => 0, 'cancelled' => 0], Registration::countByStatus('workshop'), 'spam não conta');
    check_same(null, Registration::findByToken($link), 'o link que a pessoa tinha não abre mais');
    check_same(0, radm_count('form_submissions'));

    // Já no spam: nada (nem flash, nem webhook).
    $calls = count($GLOBALS['radm_reg_calls']);
    radm_call($app, 'markRegistrationSpam', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => null], radm_flash($app));
    check_same($calls, count($GLOBALS['radm_reg_calls']));

    // Cancelada: vai para o spam sem outro webhook.
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    RegistrationService::cancel($bia, RegistrationService::BY_ADMIN, null, false);
    $calls = count($GLOBALS['radm_reg_calls']);
    radm_call($app, 'markRegistrationSpam', ['id' => 'workshop', 'rid' => $bia->id]);
    check_same($calls, count($GLOBALS['radm_reg_calls']));
    check_same('manual', radm_row('bia@x.dev')['blocked_by']);

    // Sem `keep_spam`, como no formulário de mensagem: 404 e nada muda.
    $app = radm_boot();
    $caio = radm_signup($app, 'caio@x.dev', 'Caio');
    check_same(404, radm_call($app, 'markRegistrationSpam', ['id' => 'workshop', 'rid' => $caio->id])->getStatus());
    check_same([null, 'pending'], [radm_row('caio@x.dev')['blocked_by'], radm_row('caio@x.dev')['status']]);
    check_same([], array_slice($GLOBALS['radm_reg_calls'], 1), 'só o webhook da criação');
});

test('apagar uma inscrição ativa: cancela antes (webhook, sem e-mail), e a linha sai com os arquivos', function () {
    $app = radm_boot();
    $uploads = sys_get_temp_dir() . '/velk-radm-uploads-' . bin2hex(random_bytes(6));
    mkdir($uploads . '/workshop', 0777, true);
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['form_uploads'] = $uploads;
    $env->setValue($app->config, $values);

    $ana = radm_signup($app);
    file_put_contents($uploads . '/workshop/cv.pdf', 'pdf');
    $app->db->update('registrations', ['data' => json_encode([
        'nome' => 'Ana', 'email' => 'ana@x.dev',
        'cv' => ['_file' => true, 'path' => 'workshop/cv.pdf', 'name' => 'Currículo.pdf', 'mime' => 'application/pdf', 'size' => 3],
    ])], ['id' => $ana->id]);
    $count = count(reg_mails());

    $res = radm_call($app, 'deleteRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(302, $res->getStatus());
    check_same('/admin/forms/workshop', $res->getHeader('Location'));
    check_same(['success' => 'Registration deleted.', 'error' => null], radm_flash($app));

    $hook = radm_last_reg_hook();
    check_same(['cancelled', 'pending', 'admin', 'admin'], [$hook['status'], $hook['previous_status'], $hook['by'], $hook['cancelled_by']]);
    check_same('Ana', $GLOBALS['radm_reg_calls'][count($GLOBALS['radm_reg_calls']) - 1][1]['nome'], 'o webhook ainda leva as respostas');
    check_same([], radm_row_id($ana->id), 'a inscrição sai');
    check(!is_file($uploads . '/workshop/cv.pdf'), 'o anexo sai junto');
    check_same($count, count(reg_mails()), 'sem e-mail à pessoa');
    check_same(0, RegistrationService::state('workshop')['taken']);

    // Já cancelada: só apaga, sem outro webhook.
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    RegistrationService::cancel($bia, RegistrationService::BY_ADMIN, null, false);
    $calls = count($GLOBALS['radm_reg_calls']);
    radm_call($app, 'deleteRegistration', ['id' => 'workshop', 'rid' => $bia->id]);
    check_same($calls, count($GLOBALS['radm_reg_calls']));
    check_same(0, radm_count('registrations'));
    @rmdir($uploads . '/workshop');
    @rmdir($uploads);
});

test('não é spam: pendente sem reserva, sem e-mail; e-mail duplicado ou inválido continua no spam, com o motivo', function () {
    $app = radm_boot([], ['keep_spam' => true]);

    // O honeypot pegou um envio real: uma inscrição bloqueada, nada em
    // `form_submissions`, nenhuma vaga.
    $ana = radm_spam($app, ' Ana@X.dev ');
    check_same(0, radm_count('form_submissions'));
    check_same(0, RegistrationService::state('workshop')['taken']);

    $res = radm_call($app, 'markRegistrationNotSpam', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same('/admin/forms/workshop', $res->getHeader('Location'));
    check_same(
        ['success' => 'Moved back to submissions as a pending registration, with no seat held. Resend the email or confirm it by hand.', 'error' => null],
        radm_flash($app)
    );
    $row = radm_row_id($ana->id);
    check_same(
        [null, 'pending', 1, null, 'Ana@X.dev', 'ana@x.dev', null],
        [$row['blocked_by'], $row['status'], (int) $row['active'], $row['hold_until'], $row['email'], $row['identity_key'], $row['person_email_at']]
    );
    check_same([], reg_mails(), 'recuperar não manda e-mail');
    check_same([], $GLOBALS['radm_reg_calls'], 'recuperar não dispara nada');
    check_same([], $GLOBALS['radm_form_calls']);
    check_same(0, RegistrationService::state('workshop')['taken'], 'não toma vaga escondido');
    check(str_contains(radm_show($app), 'action="/admin/forms/workshop/registrations/' . $ana->id . '/delete"'), 'de volta à lista, no padrão');

    // A equipe reenvia: agora sim o link sai, e a reserva começa.
    check_same(true, RegistrationService::resend(Registration::find($ana->id)));
    check_same('CONFIRM Workshop', reg_mails()[0]['subject']);
    check_same('2026-12-02 10:00:00', radm_row_id($ana->id)['hold_until']);

    // A mesma pessoa cai no spam de novo: já tem inscrição ativa, então esta
    // CONTINUA no spam — e a tela abre lá, onde ela está, dizendo por quê.
    $again = radm_spam($app, 'ana@x.dev', 'Ana de novo');
    $res = radm_call($app, 'markRegistrationNotSpam', ['id' => 'workshop', 'rid' => $again->id]);
    check_same('/admin/forms/workshop?spam=1', $res->getHeader('Location'));
    check_same(['success' => null, 'error' => 'Still in spam: this email already has an active registration on this form.'], radm_flash($app));
    check_same('honeypot', radm_row_id($again->id)['blocked_by']);
    check_same(null, radm_row_id($again->id)['active']);
    check(str_contains(radm_show($app, ['spam' => '1']), '/registrations/' . $again->id . '/not-spam"'), 'continua na lista de spam');

    // E-mail que não é e-mail: também continua.
    $bot = radm_spam($app, 'nao-e-email', 'Bot?');
    radm_call($app, 'markRegistrationNotSpam', ['id' => 'workshop', 'rid' => $bot->id]);
    check_same(['success' => null, 'error' => 'Still in spam: the email on this registration is not a valid email.'], radm_flash($app));
    check_same('honeypot', radm_row_id($bot->id)['blocked_by']);

    // Fora do spam: nada a fazer, nenhum flash.
    $res = radm_call($app, 'markRegistrationNotSpam', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same('/admin/forms/workshop', $res->getHeader('Location'));
    check_same(['success' => null, 'error' => null], radm_flash($app));
    check_same([], $GLOBALS['radm_reg_calls']);
});

test('baixar o arquivo de uma inscrição: pelo caminho dela, 404 para o resto', function () {
    $app = radm_boot();
    $uploads = sys_get_temp_dir() . '/velk-radm-dl-' . bin2hex(random_bytes(6));
    mkdir($uploads . '/workshop', 0777, true);
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['form_uploads'] = $uploads;
    $env->setValue($app->config, $values);
    file_put_contents($uploads . '/workshop/cv.pdf', 'pdf');

    $ana = radm_signup($app);
    $app->db->update('registrations', ['data' => json_encode([
        'nome' => 'Ana', 'email' => 'ana@x.dev',
        'cv' => ['_file' => true, 'path' => 'workshop/cv.pdf', 'name' => 'Currículo.pdf', 'mime' => 'application/pdf', 'size' => 3],
    ])], ['id' => $ana->id]);

    $res = radm_get($app, 'downloadRegistrationFile', ['id' => 'workshop', 'rid' => $ana->id, 'field' => 'cv']);
    check_same(200, $res->getStatus());
    check_same('application/pdf', $res->getHeader('Content-Type'));
    check(str_contains((string) $res->getHeader('Content-Disposition'), "filename*=UTF-8''Curr%C3%ADculo.pdf"));
    check_same('private, no-store', $res->getHeader('Cache-Control'));

    check_same(404, radm_get($app, 'downloadRegistrationFile', ['id' => 'workshop', 'rid' => $ana->id, 'field' => 'nome'])->getStatus(), 'campo sem arquivo');
    check_same(404, radm_get($app, 'downloadRegistrationFile', ['id' => 'outro', 'rid' => $ana->id, 'field' => 'cv'])->getStatus(), 'outro formulário');
    check_same(404, radm_get($app, 'downloadFile', ['id' => 'workshop', 'sid' => $ana->id, 'field' => 'cv'])->getStatus(), 'a rota do envio não serve a inscrição');

    // O link do cartão (e o do e-mail à equipe) é o da inscrição.
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['forms']['workshop']['fields'][] = ['name' => 'cv', 'type' => 'file', 'label' => 'CV'];
    $prop->setValue($app->config, $site);
    $html = radm_show($app);
    check(str_contains($html, 'href="/admin/forms/workshop/registrations/' . $ana->id . '/file/cv"'), 'o link do cartão');
    $view = new \Velk\View($app->config->path('core') . '/Admin/views');
    $mail = $view->render('emails/form-submission', [
        'form' => (array) $app->config->site('forms.workshop') + ['fields' => []],
        'formId' => 'workshop', 'siteName' => 'Site', 'submission' => Registration::find($ana->id),
        'values' => Registration::find($ana->id)->data,
        'fields' => [['name' => 'cv', 'type' => 'file', 'label' => 'CV']],
    ]);
    check(str_contains($mail, '/admin/forms/workshop/registrations/' . $ana->id . '/file/cv"'), 'o link do e-mail à equipe');

    @unlink($uploads . '/workshop/cv.pdf');
    @rmdir($uploads . '/workshop');
    @rmdir($uploads);
});

test('as rotas de submissions/* dão 404 num formulário de inscrição, e as de registrations/* num de mensagem', function () {
    $app = radm_boot([], ['keep_spam' => true]);
    radm_add_form($app, 'contato', ['label' => 'Contato', 'keep_spam' => true, 'fields' => [['name' => 'nome', 'type' => 'text']]]);
    // Uma inscrição de outro evento, para a guarda "a inscrição é do
    // formulário da URL".
    radm_add_form($app, 'outro', ['label' => 'Outro', 'fields' => [['name' => 'email', 'type' => 'email']],
        'registration' => ['email_field' => 'email', 'page' => '/outro']]);

    $ana = radm_signup($app);
    // Um envio antigo do formulário de inscrição e uma inscrição plantada no
    // de mensagem: nenhuma das rotas trocadas pode tocar neles.
    $sid = FormSubmission::create(['form_id' => 'workshop', 'data' => ['nome' => 'Velho']])->id;
    $planted = Registration::create([
        'form_id' => 'contato', 'email' => 'x@x.dev', 'status' => Registration::PENDING, 'token' => Registration::newToken(),
    ]);
    $contato = FormSubmission::create(['form_id' => 'contato', 'data' => ['nome' => 'Um']])->id;

    foreach (['deleteSubmission', 'markSpam', 'markNotSpam'] as $action) {
        check_same(404, radm_call($app, $action, ['id' => 'workshop', 'sid' => $sid])->getStatus(), "{$action} em formulário de inscrição");
    }
    check_same(404, radm_get($app, 'downloadFile', ['id' => 'workshop', 'sid' => $sid, 'field' => 'nome'])->getStatus());
    check(FormSubmission::find($sid) !== null && FormSubmission::find($sid)->blockedBy === null, 'o envio não foi tocado');

    foreach (['deleteRegistration', 'markRegistrationSpam', 'markRegistrationNotSpam'] as $action) {
        check_same(404, radm_call($app, $action, ['id' => 'contato', 'rid' => $planted->id])->getStatus(), "{$action} em formulário de mensagem");
        check_same(404, radm_call($app, $action, ['id' => 'outro', 'rid' => $ana->id])->getStatus(), "{$action} com inscrição de outro formulário");
        check_same(404, radm_call($app, $action, ['id' => 'workshop', 'rid' => 999999])->getStatus(), "{$action} com inscrição que não existe");
    }
    check_same(404, radm_get($app, 'downloadRegistrationFile', ['id' => 'contato', 'rid' => $planted->id, 'field' => 'nome'])->getStatus());
    check(radm_row_id($planted->id) !== [] && radm_row_id($planted->id)['blocked_by'] === null, 'a inscrição plantada não foi tocada');
    check_same(['pending', null], [radm_row()['status'], radm_row()['blocked_by']], 'a inscrição do workshop não foi tocada');
    check_same([], array_slice($GLOBALS['radm_reg_calls'], 1), 'nenhum webhook além da criação');

    // O formulário de mensagem continua com as rotas dele.
    radm_call($app, 'markSpam', ['id' => 'contato', 'sid' => $contato]);
    check_same('manual', FormSubmission::find($contato)?->blockedBy);
    radm_call($app, 'deleteSubmission', ['id' => 'contato', 'sid' => $contato]);
    check_same(null, FormSubmission::find($contato));

    // O formulário que PERDE o `registration` vira formulário de mensagem
    // para o painel: as rotas de inscrição recusam, e a linha fica no banco
    // (a limpeza por idade e o `cleanup:spam-submissions` continuam a
    // alcançá-la).
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    unset($site['forms']['workshop']['registration']);
    $prop->setValue($app->config, $site);
    check_same(404, radm_call($app, 'deleteRegistration', ['id' => 'workshop', 'rid' => $ana->id])->getStatus());
    check(Registration::find($ana->id) !== null, 'a inscrição fica');
});

// ─── Contagens ──────────────────────────────────────────────────────────

test('contagem do formulário com registration = confirmadas', function () {
    $app = radm_boot([], ['keep_spam' => true]);
    radm_add_form($app, 'contato', ['label' => 'Contato', 'fields' => [['name' => 'nome', 'type' => 'text']]]);
    FormSubmission::create(['form_id' => 'contato', 'data' => ['nome' => 'Um']]);
    FormSubmission::create(['form_id' => 'contato', 'data' => ['nome' => 'Dois']]);

    radm_signup($app, 'ana@x.dev', 'Ana');                       // pendente
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    RegistrationService::confirm($bia, RegistrationService::BY_ADMIN, null);
    $caio = radm_signup($app, 'caio@x.dev', 'Caio');
    RegistrationService::confirm($caio, RegistrationService::BY_ADMIN, null);
    RegistrationService::cancel($caio, RegistrationService::BY_ADMIN, null, false);
    radm_spam($app, 'bot@x.dev', 'Bot');                         // spam não conta

    check_same(1, RegistrationService::confirmedCount('workshop'));

    // Dois índices: mensagens (padrão) e inscrições (`?type=registrations`).
    $html = (new FormController())->index(new Request('GET', '/admin/forms', [], [], [], [], []))->getBody();
    check(preg_match('#>contato</div>\s*</td>\s*<td>(\d+)#', $html, $m) === 1, 'linha do contato na lista de formulários');
    check_same('2', $m[1], 'formulário comum: a contagem de sempre');
    check(!str_contains($html, '>workshop</div>'), 'inscrição fora da lista de formulários');

    $regs = (new FormController())->index(new Request('GET', '/admin/forms', ['type' => 'registrations'], [], [], [], []))->getBody();
    check(preg_match('#>workshop</div>\s*</td>\s*<td>(\d+)#', $regs, $m) === 1, 'linha do workshop na lista de inscrições');
    check_same('1', $m[1], 'lista de inscrições: confirmadas');
    check(!str_contains($regs, '>contato</div>'), 'formulário de mensagem fora da lista de inscrições');

    // O menu lateral: o número em cada formulário; os grupos, sem total.
    check(preg_match('#href="/admin/forms/workshop">\s*<span class="nav__link__label">Workshop</span>\s*<span class="nav__link-count">(\d+)</span>#', $html, $m) === 1, 'badge do workshop');
    check_same('1', $m[1]);
    check(preg_match('#href="/admin/forms/contato">\s*<span class="nav__link__label">Contato</span>\s*<span class="nav__link-count">(\d+)</span>#', $html, $m) === 1, 'badge do contato');
    check_same('2', $m[1]);
    check(preg_match('#href="/admin/forms">\s*<span class="nav__link__icon">.*?</span>\s*<span class="nav__link__label">[^<]+</span>\s*</a>#s', $html) === 1, 'grupo Formulários sem total');
    check(preg_match('#href="/admin/forms\?type=registrations">\s*<span class="nav__link__icon">.*?</span>\s*<span class="nav__link__label">[^<]+</span>\s*</a>#s', $html) === 1, 'grupo Inscrições sem total');
});

test('menu e índice com um tipo só de formulário', function () {
    check_same('messages', FormController::indexType('', true, false));
    check_same('messages', FormController::indexType('registrations', true, false), 'pediu inscrições, não há');
    check_same('registrations', FormController::indexType('', false, true), 'só inscrições: o índice abre nelas');
    check_same('registrations', FormController::indexType('registrations', true, true));
    check_same('messages', FormController::indexType('xyz', true, true));

    // Site só com o formulário de inscrição: o menu não mostra o grupo de mensagens.
    $app = radm_boot();
    $html = (new FormController())->index(new Request('GET', '/admin/forms', [], [], [], [], []))->getBody();
    check(str_contains($html, 'href="/admin/forms?type=registrations"'), 'grupo Inscrições');
    check(!str_contains($html, 'href="/admin/forms"'), 'sem o grupo Formulários');
    check(preg_match('#>workshop</div>#', $html) === 1, 'o índice padrão cai nas inscrições');
});

// ─── Operação: vagas e datas ────────────────────────────────────────────

test('vagas: limitadas só com a caixa marcada, de 1 para cima', function () {
    $app = radm_boot();

    // Desmarcada = sem limite, e o número que vier é ignorado.
    check_same(null, RegistrationService::saveOperation('workshop', ['capacity' => '25', 'mode' => 'manual', 'open' => '1']));
    check_same(null, RegistrationSettings::forForm('workshop')->capacity);

    check_same(null, RegistrationService::saveOperation('workshop', ['limited' => '1', 'capacity' => ' 25 ', 'mode' => 'manual', 'open' => '1']));
    check_same(25, RegistrationSettings::forForm('workshop')->capacity);

    // Marcada sem número, com 0 ou com lixo: recusado, nada gravado.
    foreach (['', '0', '-1', '2.5', 'abc', '1e3', '+5', '9999999999', '0x10'] as $bad) {
        check_same('capacity', RegistrationService::saveOperation('workshop', ['limited' => '1', 'capacity' => $bad, 'mode' => 'manual']), "vagas {$bad}");
    }
    $s = RegistrationSettings::forForm('workshop');
    check_same([25, false], [$s->capacity, $s->closed], 'o que estava gravado continua');
});

test('período manual: só a caixa "Inscrições abertas", e as datas somem', function () {
    $app = radm_boot();
    RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => '2026-12-01T09:00', 'closes_at' => '2026-12-20T18:00']);

    check_same(null, RegistrationService::saveOperation('workshop', ['mode' => 'manual', 'open' => '1', 'opens_at' => '2026-12-05T09:00']));
    $s = RegistrationSettings::forForm('workshop');
    check_same([null, null, false, false], [$s->opensAt, $s->closesAt, $s->closed, $s->isScheduled()]);
    check_same(true, RegistrationService::state('workshop')['open']);

    check_same(null, RegistrationService::saveOperation('workshop', ['mode' => 'manual']));
    check_same(true, RegistrationSettings::forForm('workshop')->closed);
    check_same('registration_closed', RegistrationService::state('workshop')['code']);

    // Modo desconhecido ou ausente = manual.
    check_same(null, RegistrationService::saveOperation('workshop', ['mode' => 'xyz', 'open' => '1']));
    check_same([false, false], [RegistrationSettings::forForm('workshop')->closed, RegistrationSettings::forForm('workshop')->isScheduled()]);
});

test('período automático: datas do datetime-local, pausa e o que é recusado', function () {
    $app = radm_boot();

    check_same(null, RegistrationService::saveOperation('workshop', [
        'mode' => 'auto', 'opens_at' => '2026-12-01T09:00', 'closes_at' => '2026-12-01T23:59', 'paused' => '1', 'open' => '1',
    ]));
    $s = RegistrationSettings::forForm('workshop');
    check_same(['2026-12-01 09:00:00', '2026-12-01 23:59:00', true, true], [$s->opensAt, $s->closesAt, $s->closed, $s->isScheduled()]);
    check_same('registration_closed', RegistrationService::state('workshop')['code'], 'pausa fecha mesmo dentro do período');

    // Só fim, com segundos (o navegador manda quando o valor os tem): o painel
    // fala em minutos, e o fim vale até o último segundo daquele minuto.
    check_same(null, RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => '', 'closes_at' => '2026-12-01T23:59:30']));
    $s = RegistrationSettings::forForm('workshop');
    check_same([null, '2026-12-01 23:59:00', false], [$s->opensAt, $s->closesAt, $s->closed]);
    reg_now('2026-12-01 23:59:30');
    check_same(true, RegistrationService::state('workshop')['open'], 'aberto até o fim do minuto');
    reg_now('2026-12-02 00:00:00');
    check_same('registration_closed', RegistrationService::state('workshop')['code']);
    reg_now('2026-12-01 10:00:00');

    // Recusados: nada gravado (nem os campos válidos do mesmo POST).
    check_same('period', RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => '', 'closes_at' => '']), 'sem data nenhuma');
    check_same('period_order', RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => '2026-12-02T10:00', 'closes_at' => '2026-12-01T10:00']), 'início depois do fim');
    check_same('period_order', RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => '2026-12-01T10:00', 'closes_at' => '2026-12-01T10:00']), 'mesmo minuto');
    foreach (['2026-02-31T10:00', 'amanhã', '2026-12-01', '2026-12-01 23:59', '01/12/2026 23:59', '2026-12-01T24:00', "2026-12-01T10:00\0x"] as $bad) {
        check_same('opens_at', RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => $bad, 'closes_at' => '2026-12-20T10:00']), "início {$bad}");
        check_same('closes_at', RegistrationService::saveOperation('workshop', ['mode' => 'auto', 'opens_at' => '', 'closes_at' => $bad]), "fim {$bad}");
    }
    $s = RegistrationSettings::forForm('workshop');
    check_same([null, '2026-12-01 23:59:00', false], [$s->opensAt, $s->closesAt, $s->closed], 'o que estava gravado continua');
});

test('salvar pelo painel: flash de erro e nada gravado; formulário comum: 404', function () {
    $app = radm_boot();
    radm_add_form($app, 'contato', ['label' => 'Contato', 'fields' => [['name' => 'nome', 'type' => 'text']]]);

    $res = radm_call($app, 'saveRegistration', ['id' => 'workshop'], ['limited' => '1', 'capacity' => '30', 'mode' => 'auto', 'closes_at' => '2026-12-20T18:00']);
    check_same(302, $res->getStatus());
    check_same('/admin/forms/workshop', $res->getHeader('Location'));
    check_same(['success' => 'Registration settings saved.', 'error' => null], radm_flash($app));
    check_same(30, RegistrationSettings::forForm('workshop')->capacity);

    radm_call($app, 'saveRegistration', ['id' => 'workshop'], ['limited' => '1', 'capacity' => '-3', 'mode' => 'manual', 'open' => '1']);
    check_same(
        ['success' => null, 'error' => 'Enter how many seats: a whole number from 1 up, or untick "Limited seats". Nothing was saved.'],
        radm_flash($app)
    );
    radm_call($app, 'saveRegistration', ['id' => 'workshop'], ['mode' => 'auto', 'opens_at' => 'ontem', 'closes_at' => '']);
    check_same(['success' => null, 'error' => 'Invalid date. Nothing was saved.'], radm_flash($app));
    radm_call($app, 'saveRegistration', ['id' => 'workshop'], ['mode' => 'auto', 'opens_at' => '', 'closes_at' => '']);
    check_same(['success' => null, 'error' => 'With automatic control, enter the start, the end or both. Nothing was saved.'], radm_flash($app));
    radm_call($app, 'saveRegistration', ['id' => 'workshop'], ['mode' => 'auto', 'opens_at' => '2026-12-21T10:00', 'closes_at' => '2026-12-20T18:00']);
    check_same(['success' => null, 'error' => 'The start must be before the end. Nothing was saved.'], radm_flash($app));
    $s = RegistrationSettings::forForm('workshop');
    check_same([30, '2026-12-20 18:00:00'], [$s->capacity, $s->closesAt]);

    check_same(404, radm_call($app, 'saveRegistration', ['id' => 'contato'], ['limited' => '1', 'capacity' => '5'])->getStatus());
    check_same(0, radm_count("registration_settings WHERE form_id = 'contato'"));
});

test('baixar o limite abaixo do ocupado não cancela ninguém', function () {
    $app = radm_boot();
    foreach (['ana', 'bia'] as $who) {
        RegistrationService::confirm(radm_signup($app, "{$who}@x.dev", ucfirst($who)), RegistrationService::BY_ADMIN, null);
    }
    check_same(null, RegistrationService::saveOperation('workshop', ['limited' => '1', 'capacity' => '1', 'mode' => 'manual', 'open' => '1']));
    check_same(['confirmed', 'confirmed'], [radm_row('ana@x.dev')['status'], radm_row('bia@x.dev')['status']]);
    $state = RegistrationService::state('workshop');
    check_same([false, 'registration_full', 0], [$state['open'], $state['code'], $state['remaining']]);
});

// ─── A tela ─────────────────────────────────────────────────────────────

test('a tela: bloco de inscrições, situação por inscrição, filtro e botões', function () {
    $app = radm_boot([], ['keep_spam' => true]);
    $dani = radm_signup($app, 'dani@x.dev', 'Dani');
    reg_now('2026-12-02 11:00:00');                              // a reserva de Dani venceu
    $ana = radm_signup($app, 'ana@x.dev', 'Ana');
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    RegistrationService::confirm($bia, RegistrationService::BY_ADMIN, null);
    $caio = radm_signup($app, 'caio@x.dev', 'Caio');
    RegistrationService::cancel($caio, RegistrationService::BY_ADMIN, null, false);
    $bot = radm_spam($app, 'bot@x.dev', 'Bot');
    RegistrationService::saveOperation('workshop', ['limited' => '1', 'capacity' => '10', 'mode' => 'auto', 'closes_at' => '2026-12-20T18:00']);

    $html = radm_show($app);

    // O bloco de operação, com os valores gravados no formato do input.
    check(str_contains($html, 'action="/admin/forms/workshop/registration"'), 'formulário do bloco');
    check(str_contains($html, 'name="limited" value="1" checked'), 'vagas limitadas marcada');
    check(str_contains($html, 'name="capacity"') && str_contains($html, 'value="10" data-required required'), 'vagas, obrigatória porque visível');
    check(str_contains($html, '<option value="auto" selected>'), 'com data: controle automático no select');
    check(str_contains($html, 'type="datetime-local" name="closes_at" id="reg_closes_at" value="2026-12-20T18:00"'), 'fim no formato do datetime-local');
    check(str_contains($html, 'type="datetime-local" name="opens_at" id="reg_opens_at" value=""'), 'início vazio');
    check(preg_match('/data-show-if="[^"]*manual[^"]*" hidden>/', $html) === 1, 'bloco manual escondido');
    check(str_contains($html, '1 confirmed · 2 pending · 8 seats left'), 'resumo: Bia confirmada; Ana segura uma vaga; Dani não; spam não conta');
    check(str_contains($html, '>Open</span>'), 'situação: abertas');

    // Filtro: padrão = confirmadas e pendentes, sem a opção "sem inscrição".
    $listed = fn(string $page, Registration $r): bool => str_contains($page, 'action="/admin/forms/workshop/registrations/' . $r->id . '/delete"');
    check(str_contains($html, 'name="registration" id="filter_registration"'), 'o parâmetro continua `registration`');
    check(str_contains($html, '<option value="active" selected>'), 'padrão active');
    check(!str_contains($html, 'value="none"'));
    foreach ([$ana, $bia, $dani] as $r) {
        check($listed($html, $r), "{$r->email} na lista");
    }
    check(!$listed($html, $caio), 'cancelada fora do padrão');
    check(!str_contains($html, '/submissions/'), 'nenhuma rota de envio na tela de inscrição');

    // Selos e botões: as ações da inscrição e as de sempre, todas na rota dela.
    check(str_contains($html, '>Confirmed</span>'));
    check(str_contains($html, '>Pending</span>'));
    check(str_contains($html, 'seat hold expired'), 'a pendente vencida diz');
    foreach (['confirm', 'resend', 'cancel', 'spam', 'delete'] as $action) {
        check(str_contains($html, 'action="/admin/forms/workshop/registrations/' . $ana->id . '/' . $action . '"'), "Ana: {$action}");
    }
    check(!str_contains($html, '/registrations/' . $bia->id . '/confirm"'), 'confirmada não tem "confirmar"');
    check(str_contains($html, '/registrations/' . $bia->id . '/resend"'));
    check(str_contains($html, '/registrations/' . $bia->id . '/cancel"'));
    check(str_contains($html, 'data-confirm="Delete this registration? An active one is cancelled first'), 'a pergunta do apagar fala da inscrição');
    check(!str_contains($html, 'No registration'), 'nada de "sem inscrição"');

    // "Todas": a cancelada aparece, só com apagar e spam.
    $all = radm_show($app, ['registration' => 'all']);
    check($listed($all, $caio));
    check(str_contains($all, '>Cancelled</span>'));
    foreach (['confirm', 'resend', 'cancel'] as $action) {
        check(!str_contains($all, '/registrations/' . $caio->id . '/' . $action . '"'), "cancelada sem {$action}");
    }
    check(str_contains($all, '<option value="all" selected>'));

    // O spam: a bloqueada, sem selo de situação nem ações de inscrição, com o
    // "não é spam" e o apagar — na rota dela.
    $spam = radm_show($app, ['spam' => '1']);
    check($listed($spam, $bot));
    check(str_contains($spam, 'action="/admin/forms/workshop/registrations/' . $bot->id . '/not-spam"'), 'não é spam');
    check(str_contains($spam, '<span class="form-spam-tag">honeypot</span>'));
    foreach (['confirm', 'resend', 'cancel', 'spam'] as $action) {
        check(!str_contains($spam, '/registrations/' . $bot->id . '/' . $action . '"'), "spam sem {$action}");
    }
    check(!str_contains($spam, '>Pending</span>') && !str_contains($spam, 'no seat held'), 'sem selo de situação no spam');

    // Situação "esgotadas" no bloco.
    RegistrationService::saveOperation('workshop', ['limited' => '1', 'capacity' => '2', 'mode' => 'manual', 'open' => '1']);
    check(str_contains(radm_show($app), '>Full</span>'));
});

test('a tela de um formulário comum não ganha nada de inscrição', function () {
    $app = radm_boot();
    radm_add_form($app, 'contato', ['label' => 'Contato', 'fields' => [['name' => 'nome', 'type' => 'text']]]);
    $sid = FormSubmission::create(['form_id' => 'contato', 'data' => ['nome' => 'Um']])->id;

    $html = radm_show($app, [], 'contato');
    check(str_contains($html, 'action="/admin/forms/contato/submissions/' . $sid . '/delete"'), 'o envio aparece, na rota de sempre');
    foreach (['name="registration"', '/registration"', '/registrations/', 'datetime-local', 'class="form-reg-status"'] as $needle) {
        check(!str_contains($html, $needle), "nada de inscrição: {$needle}");
    }
});

test('"Reenviar e-mail" só aparece quando há modelo a mandar', function () {
    // Sem confirmação, os modelos são opcionais: a confirmada sem
    // `already.php` não tem o que receber, e o botão só levaria a um flash de
    // erro. Com o modelo, ou com confirmação ligada, o botão está lá.
    $app = radm_boot(['confirm' => false]);
    $ana = radm_signup($app);
    $resend = 'action="/admin/forms/workshop/registrations/' . $ana->id . '/resend"';
    check(str_contains(radm_show($app), $resend), 'com already.php: o botão aparece');

    unlink($app->config->path('theme') . '/emails/registration/already.php');
    $html = radm_show($app);
    check(!str_contains($html, $resend), 'sem already.php: o botão some');
    check(str_contains($html, 'action="/admin/forms/workshop/registrations/' . $ana->id . '/cancel"'), 'cancelar continua');

    // Chamado mesmo assim (POST direto), o serviço recusa com o flash de sempre.
    radm_call($app, 'resendRegistration', ['id' => 'workshop', 'rid' => $ana->id]);
    check_same(['success' => null, 'error' => 'The email was not sent. If sending failed, the error is on the registration.'], radm_flash($app));

    // Com confirmação, o modelo é obrigatório: o botão fica mesmo sem o
    // arquivo — a falha vira erro na inscrição, à vista, e é o que avisa o
    // tema quebrado.
    $app = radm_boot();
    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    unlink($app->config->path('theme') . '/emails/registration/confirm.php');
    check(str_contains(radm_show($app), '/registrations/' . $bia->id . '/resend"'), 'confirm: true, sem o modelo: o botão fica');
});

test('lista de formulários: "1 confirmada" no singular, "2 confirmadas" no plural', function () {
    $app = radm_boot();
    $index = static function (App $app, string $locale): string {
        $app->db->query('UPDATE users SET locale = ? WHERE id = 1', [$locale]);
        $app->auth = new Auth($app->db, $app->session);
        return (new FormController())->index(new Request('GET', '/admin/forms', [], [], [], [], []))->getBody();
    };
    $cell = static function (string $html): string {
        check(preg_match('#>workshop</div>\s*</td>\s*<td>(.*?)</td>#s', $html, $m) === 1, 'linha do workshop');
        return trim(strip_tags($m[1]));
    };

    $bia = radm_signup($app, 'bia@x.dev', 'Bia');
    RegistrationService::confirm($bia, RegistrationService::BY_ADMIN, null);
    check_same('1 confirmada', $cell($index($app, 'pt')));
    check_same('1 confirmada', $cell($index($app, 'es')));
    check_same('1 confirmed', $cell($index($app, 'en')));

    $caio = radm_signup($app, 'caio@x.dev', 'Caio');
    RegistrationService::confirm($caio, RegistrationService::BY_ADMIN, null);
    check_same('2 confirmadas', $cell($index($app, 'pt')));
    check_same('2 confirmadas', $cell($index($app, 'es')));
    check_same('2 confirmed', $cell($index($app, 'en')));
});
