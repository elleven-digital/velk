<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

use Velk\App;
use Velk\Config;
use Velk\Models\Registration;
use Velk\Models\RegistrationSettings;
use Velk\RegistrationController;
use Velk\Request;
use Velk\Services\RegistrationMailer;
use Velk\Services\RegistrationService;

/**
 * O link do e-mail, a página da inscrição e os botões dela (spec "O link e a
 * página da inscrição"): `GET /registration/{token}` só abre (guarda o token
 * na sessão e manda para a página do tema); `POST /registration` confirma ou
 * cancela, e a confirmação é quando saem os efeitos de "chegou um lead".
 *
 * Relógio fixo em 2026-12-01 10:00:00 (`rpg_boot()`), reserva de 24 h.
 */

function rpg_boot(array $registration = [], array $extra = []): App
{
    $app = reg_boot($registration, $extra);
    reg_now('2026-12-01 10:00:00');
    $GLOBALS['rpg_reg_calls'] = [];
    $GLOBALS['rpg_form_calls'] = [];
    return $app;
}

/** Boot com os dois webhooks de captura ligados. */
function rpg_boot_hooks(array $registration = []): App
{
    return rpg_boot(['webhook' => 'rpg_reg_hook'] + $registration, ['webhook' => 'rpg_form_hook']);
}

/** `registration.webhook` de teste. */
function rpg_reg_hook(string $formId, array $values, array $context): void
{
    $GLOBALS['rpg_reg_calls'][] = [$formId, $values, $context];
}

/** `webhook` do formulário de teste. */
function rpg_form_hook(string $formId, array $values, array $context): void
{
    $GLOBALS['rpg_form_calls'][] = [$formId, $values, $context];
}

/** Inscreve (`reg_post`) e devolve o token do e-mail que chegou. */
function rpg_signup(App $app, string $email = 'ana@x.dev', string $nome = 'Ana'): string
{
    $before = count(reg_mails());
    $res = reg_post($app, ['nome' => $nome, 'email' => $email]);
    check_same(200, $res['status'], 'inscrição de ' . $email);
    $mails = reg_mails();
    check_same($before + 1, count($mails), 'o e-mail de confirmação de ' . $email);
    return reg_token_from($mails[count($mails) - 1]['html']);
}

/** Inscreve e abre o link (o token vai para a sessão). */
function rpg_signup_open(App $app, string $email = 'ana@x.dev'): string
{
    $token = rpg_signup($app, $email);
    check_same(302, reg_open($app, $token)->getStatus());
    return $token;
}

/** @return array<string,mixed> */
function rpg_row(string $email = 'ana@x.dev'): array
{
    return App::instance()->db->fetch(
        'SELECT * FROM registrations WHERE email = ? ORDER BY id DESC LIMIT 1',
        [$email]
    ) ?? [];
}

function rpg_count(string $table): int
{
    return (int) App::instance()->db->fetchColumn("SELECT COUNT(*) FROM {$table}");
}

function rpg_target(callable $edit): void
{
    $t = RegistrationSettings::forForm('workshop');
    $edit($t);
    $t->save();
}

/** O `site.json` passa a declarar o `workshop` sem `registration`. */
function rpg_drop_registration(App $app): void
{
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    unset($site['forms']['workshop']['registration']);
    $prop->setValue($app->config, $site);
}

/** Um `POST /registration` montado à mão (CSRF, Referer e `_event` à escolha). */
function rpg_request(array $post, bool $json = true, array $server = []): Request
{
    $server += [
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'site.com',
        'HTTP_REFERER' => 'https://site.com/workshop',
        'REMOTE_ADDR' => '203.0.113.7',
    ];
    if ($json) {
        $server['HTTP_ACCEPT'] = 'application/json';
    }
    return new Request('POST', '/registration', [], $post, [], $server, []);
}

/** @return list<array<string,mixed>> */
function rpg_events(App $app): array
{
    return array_values((array) $app->session->get('_velk_events', []));
}

function rpg_error(string $code): array
{
    return ['status' => 422, 'body' => ['status' => 'error', 'code' => $code]];
}

// ─── O link ─────────────────────────────────────────────────────────────

test('GET com token válido: 302 para /workshop, token na sessão, não na URL', function () {
    $app = rpg_boot();
    $token = rpg_signup($app);

    $res = reg_open($app, $token);

    check_same(302, $res->getStatus());
    check_same('/workshop', $res->getHeader('Location'));
    check(!str_contains((string) $res->getHeader('Location'), $token), 'o token não vai para a URL da página');
    check_same(['workshop' => $token], $app->session->get('_registration_tokens'));
    check_same('pending', rpg_row()['status'], 'abrir o link não confirma (antivírus de e-mail abre links)');
    check_same(null, $app->session->get('_velk_events'), 'abrir não dispara conversão');
});

test('GET em instalação num subdiretório: a página com o prefixo', function () {
    $app = rpg_boot();
    $token = rpg_signup($app);
    $app->basePath = '/velk';

    check_same('/velk/workshop', reg_open($app, $token)->getHeader('Location'));
});

test('GET com token malformado, desconhecido, ou de formulário sem registration: 404', function () {
    $app = rpg_boot();
    $token = rpg_signup($app);

    foreach ([
        'curto'       => 'abc123',
        'maiúsculo'   => strtoupper($token),
        'com barra'   => substr($token, 0, 32) . '/' . substr($token, 33),
        'vazio'       => '',
        'desconhecido' => bin2hex(random_bytes(32)),
        'o hash'      => Registration::hashToken($token),
    ] as $case => $bad) {
        check_same(404, reg_open($app, $bad)->getStatus(), $case);
    }
    check_same(null, $app->session->get('_registration_tokens'), 'nada guardado na sessão');

    // O formulário deixou de ter `registration` (spec, "Convivência"): o link
    // das inscrições que ficaram no banco responde 404.
    rpg_drop_registration($app);
    check_same(404, reg_open($app, $token)->getStatus(), 'formulário sem registration');
    check_same(null, $app->session->get('_registration_tokens'));
});

test('GET de uma cancelada ainda abre a página', function () {
    $app = rpg_boot();
    $token = rpg_signup_open($app);
    check_same('registration_cancelled', reg_act($app, 'cancel')['body']['code']);

    $_SESSION = [];
    check_same(302, reg_open($app, $token)->getStatus());
    check_same('cancelled', registration('workshop')['status']);
});

test('GET guarda um token por formulário: abrir outro link troca o do mesmo formulário', function () {
    $app = rpg_boot();
    $ana = rpg_signup($app);
    $bia = rpg_signup($app, 'bia@x.dev');

    reg_open($app, $ana);
    reg_open($app, $bia);

    check_same(['workshop' => $bia], $app->session->get('_registration_tokens'));
    check_same('bia@x.dev', registration('workshop')['email']);
});

// ─── Helpers do tema ────────────────────────────────────────────────────

test('registration(): a pendente da sessão; null para outro formulário', function () {
    $app = rpg_boot();
    check_same(null, registration('workshop'), 'sem link aberto, nada');

    rpg_signup_open($app);

    $r = registration('workshop');
    check_same(['id', 'status', 'holds_seat', 'email', 'seats', 'values', 'created_at', 'confirmed_at', 'cancelled_at'], array_keys($r));
    check_same('pending', $r['status']);
    check_same(true, $r['holds_seat']);
    check_same('ana@x.dev', $r['email']);
    check_same(1, $r['seats']);
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], $r['values']);
    check_same('2026-12-01 10:00:00', $r['created_at']);
    check_same(null, $r['confirmed_at']);
    check_same(null, $r['cancelled_at']);

    check_same(null, registration('outro'));
});

test('registration(): link girado depois de abrir, ou formulário sem registration: null', function () {
    $app = rpg_boot();
    rpg_signup_open($app);

    // Reenvio pelo formulário (fora da janela de 300 s): o token gira e o da
    // sessão morre.
    reg_now('2026-12-01 10:10:00');
    reg_post($app, ['nome' => 'Ana', 'email' => 'ana@x.dev']);
    check_same(null, registration('workshop'), 'token girado');

    $fresh = reg_token_from(reg_mails()[1]['html']);
    reg_open($app, $fresh);
    check_same('pending', registration('workshop')['status']);

    rpg_drop_registration($app);
    check_same(null, registration('workshop'), 'formulário sem registration');
});

test('registration_url(): a action dos botões', function () {
    $app = rpg_boot();
    check_same('/registration', registration_url());
    $app->basePath = '/velk';
    check_same('/velk/registration', registration_url());
});

test('registration_status(): lê e apaga', function () {
    $app = rpg_boot();
    check_same(null, registration_status());

    rpg_signup_open($app);
    reg_act($app, 'confirm', false);

    check_same(['status' => 'success', 'code' => 'registration_confirmed'], registration_status());
    check_same(null, registration_status(), 'flash: só uma vez');
});

test('registration_state(): formato da spec', function () {
    $app = rpg_boot();

    check_same(
        ['open' => true, 'code' => null, 'limit' => null, 'taken' => 0, 'remaining' => null, 'opens_at' => null, 'closes_at' => null],
        registration_state('workshop'),
        'sem operação: sem limite e aberta'
    );

    rpg_target(function (RegistrationSettings $t): void {
        $t->capacity = 120;
        $t->closesAt = '2026-12-01 23:59:00';
    });
    rpg_signup($app);

    check_same(
        ['open' => true, 'code' => null, 'limit' => 120, 'taken' => 1, 'remaining' => 119, 'opens_at' => null, 'closes_at' => '2026-12-01 23:59:00'],
        registration_state('workshop')
    );

    rpg_target(fn(RegistrationSettings $t) => $t->capacity = 1);
    $state = registration_state('workshop');
    check_same(false, $state['open']);
    check_same('registration_full', $state['code']);
    check_same(0, $state['remaining']);
});

// ─── Confirmar ──────────────────────────────────────────────────────────

test('confirmar: registration_confirmed, confirmada, efeitos de lead uma vez', function () {
    $app = rpg_boot_hooks();
    $token = rpg_signup_open($app);
    check_same(0, rpg_count('form_submissions'), 'formulário de inscrição não grava envio');
    check_same(null, rpg_row()['email_status'], 'nada à equipe no envio');
    check_same(1, count($GLOBALS['rpg_reg_calls']), 'registration.webhook da criação');
    check_same([], $GLOBALS['rpg_form_calls'], 'o webhook do formulário espera a confirmação');

    reg_now('2026-12-01 10:30:00');
    $res = reg_act($app, 'confirm', false);

    // Modo redirect: volta para a página (Referer do mesmo host) com o flash.
    check_same(302, $res['status']);
    check_same('https://site.com/workshop', $res['location']);
    check_same(['status' => 'success', 'code' => 'registration_confirmed'], $app->session->get('_registration_status'));

    $row = rpg_row();
    check_same('confirmed', $row['status']);
    check_same('2026-12-01 10:30:00', $row['confirmed_at']);
    check_same(null, $row['hold_until']);
    check_same(1, (int) $row['active']);

    // E-mail à equipe: o notifyTeam rodou (sem destinatários, marca skipped)
    // — na própria inscrição, que é o lead.
    check_same('skipped', $row['email_status']);
    check_same(0, rpg_count('form_submissions'));

    // Webhook do formulário: uma vez, com o lead gravado e a inscrição.
    check_same(1, count($GLOBALS['rpg_form_calls']));
    [$formId, $values, $context] = $GLOBALS['rpg_form_calls'][0];
    check_same('workshop', $formId);
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], $values);
    check_same(null, $context['submission_id'], 'não há envio');
    check_same((int) $row['id'], $context['registration']['id']);
    check_same('confirmed', $context['registration']['status']);
    check_same('pending', $context['registration']['previous_status']);
    check_same('visitor', $context['registration']['by']);
    check(!array_key_exists('token', $context['registration']), 'nunca o token');

    // registration.webhook: criação + confirmação.
    check_same(2, count($GLOBALS['rpg_reg_calls']));
    $reg = $GLOBALS['rpg_reg_calls'][1][2]['registration'];
    check_same('confirmed', $reg['status']);
    check_same('pending', $reg['previous_status']);
    check_same('visitor', $reg['by']);
    check_same('2026-12-01 10:30:00', $reg['confirmed_at']);

    // Conversão na fila (modo redirect), com a atribuição gravada na
    // inscrição: `submission_id` null e o id da inscrição em `registration_id`.
    $events = rpg_events($app);
    check_same(1, count($events));
    check_same('velk_form_success', $events[0]['name']);
    check_same('workshop', $events[0]['data']['form_id']);
    check_same(null, $events[0]['data']['submission_id']);
    check_same((int) $row['id'], $events[0]['data']['registration_id']);

    // confirmed.php com o MESMO token: o link continua valendo, sem girar.
    $mails = reg_mails();
    check_same(['CONFIRM Workshop', 'CONFIRMED Workshop'], array_column($mails, 'subject'));
    check_same('ana@x.dev', $mails[1]['to']);
    check_same($token, reg_token_from($mails[1]['html']));
    check_same('confirmed', Registration::findByToken($token)?->status);
    check_same('2026-12-01 10:30:00', $row['person_email_at'], 'o e-mail carimba a janela de reenvio');
});

test('confirmar: um envio do formulário entre o commit e o confirmed.php não gira o link dele', function () {
    $app = rpg_boot();
    $token = rpg_signup_open($app);

    // O transporte, ao mandar o confirmed.php, reenvia o formulário com o
    // mesmo e-mail: é a pessoa (ou alguém com o e-mail dela) apertando
    // "inscrever" de novo no instante em que o e-mail sai. Sem a janela
    // carimbada DENTRO da transação, o `person_email_at` ainda seria o da
    // inscrição (10:00), o reenvio giraria o token e mandaria um `already` —
    // e o link do confirmed.php chegaria morto.
    RegistrationMailer::$transport = static function (string $to, string $subject, string $html) use ($app): void {
        $GLOBALS['reg_mails'][] = ['to' => $to, 'subject' => $subject, 'html' => $html];
        if (str_starts_with($subject, 'CONFIRMED') && empty($GLOBALS['rpg_reentry'])) {
            $GLOBALS['rpg_reentry'] = reg_post($app, ['nome' => 'Ana', 'email' => 'ana@x.dev']);
        }
    };
    $GLOBALS['rpg_reentry'] = null;

    reg_now('2026-12-01 10:30:00');
    check_same('registration_confirmed', reg_act($app, 'confirm')['body']['code']);

    check_same('check_email', $GLOBALS['rpg_reentry']['body']['code'] ?? null, 'o reenvio aconteceu');
    check_same(['CONFIRM Workshop', 'CONFIRMED Workshop'], array_column(reg_mails(), 'subject'));
    check_same('confirmed', Registration::findByToken($token)?->status, 'o link do confirmed.php vale');
});

test('confirmar em JSON: o evento vai no corpo; com _event=queue, vai para a fila', function () {
    $app = rpg_boot();
    rpg_signup_open($app);

    $res = reg_act($app, 'confirm');
    check_same(200, $res['status']);
    check_same('success', $res['body']['status']);
    check_same('registration_confirmed', $res['body']['code']);
    check_same('velk_form_success', $res['body']['event']['name']);
    check_same([], rpg_events($app), 'no corpo OU na fila, nunca os dois');
    check_same(null, $app->session->get('_registration_status'), 'JSON não grava flash');

    // Outra pessoa, com o tema pedindo a fila (vai navegar para um obrigado).
    $bia = rpg_signup($app, 'bia@x.dev');
    reg_open($app, $bia);
    $post = ['_csrf' => $app->session->csrfToken(), 'form' => 'workshop', 'action' => 'confirm', '_event' => 'queue'];
    $raw = (new RegistrationController())->act(rpg_request($post), []);
    $body = json_decode($raw->getBody(), true);
    check_same(200, $raw->getStatus());
    check_same(['status' => 'success', 'code' => 'registration_confirmed'], $body);
    check_same(1, count(rpg_events($app)));
});

test('confirmar de novo: already_confirmed, nenhum efeito', function () {
    $app = rpg_boot_hooks();
    $token = rpg_signup_open($app);
    reg_act($app, 'confirm');
    $app->db->query('UPDATE registrations SET email_status = NULL');
    $mails = count(reg_mails());

    reg_now('2026-12-01 11:00:00');
    $res = reg_act($app, 'confirm');

    check_same(['status' => 200, 'body' => ['status' => 'info', 'code' => 'already_confirmed']], ['status' => $res['status'], 'body' => $res['body']]);
    check_same(1, count($GLOBALS['rpg_form_calls']));
    check_same(2, count($GLOBALS['rpg_reg_calls']));
    check_same($mails, count(reg_mails()));
    check_same(null, rpg_row()['email_status'], 'equipe não avisada de novo');
    check_same([], rpg_events($app));
    check_same('2026-12-01 10:00:00', rpg_row()['confirmed_at'], 'a data da confirmação não muda');
    check_same('confirmed', Registration::findByToken($token)?->status);
});

test('reserva vencida com vaga: confirma; sem vaga: registration_full', function () {
    // Sem limite: a reserva venceu, mas há vaga e está aberto.
    $app = rpg_boot();
    rpg_signup_open($app);
    reg_now('2026-12-03 10:00:00');
    check_same(false, Registration::findByToken($app->session->get('_registration_tokens')['workshop'])->holdsSeat());
    check_same('registration_confirmed', reg_act($app, 'confirm')['body']['code']);
    check_same('confirmed', rpg_row()['status']);

    // Limite 1: a reserva de Ana venceu e Bia ficou com a vaga.
    $app = rpg_boot();
    rpg_target(fn(RegistrationSettings $t) => $t->capacity = 1);
    rpg_signup_open($app);
    reg_now('2026-12-03 10:00:00');
    rpg_signup($app, 'bia@x.dev');

    check_same(rpg_error('registration_full'), array_slice(reg_act($app, 'confirm'), 0, 2));
    check_same('pending', rpg_row()['status'], 'continua pendente: sem situação "expirada"');
    check_same(['CONFIRM Workshop', 'CONFIRM Workshop'], array_column(reg_mails(), 'subject'), 'nenhum confirmed.php');
});

test('reserva vencida: a vaga conta os LUGARES da inscrição, não a linha', function () {
    // Acompanhantes (depois da v1) são `seats > 1`; a conta já é de lugares.
    // Limite 2, Bia segura 1: há vaga (aberto), mas não para os 2 de Ana.
    $app = rpg_boot();
    rpg_target(fn(RegistrationSettings $t) => $t->capacity = 2);
    rpg_signup_open($app);
    $app->db->query("UPDATE registrations SET seats = 2 WHERE email = 'ana@x.dev'");
    reg_now('2026-12-03 10:00:00');
    rpg_signup($app, 'bia@x.dev');

    check_same(true, registration_state('workshop')['open']);
    check_same(rpg_error('registration_full'), array_slice(reg_act($app, 'confirm'), 0, 2));
    check_same('pending', rpg_row()['status']);
});

test('reserva vencida e inscrições encerradas ou ainda não abertas: o motivo', function () {
    $app = rpg_boot();
    rpg_signup_open($app);
    reg_now('2026-12-03 10:00:00');

    rpg_target(fn(RegistrationSettings $t) => $t->closed = true);
    check_same(rpg_error('registration_closed'), array_slice(reg_act($app, 'confirm'), 0, 2));

    rpg_target(function (RegistrationSettings $t): void {
        $t->closed = false;
        $t->opensAt = '2026-12-10 00:00:00';
    });
    check_same(rpg_error('registration_not_open'), array_slice(reg_act($app, 'confirm'), 0, 2));
    check_same('pending', rpg_row()['status']);
});

test('reserva válida depois de encerrar: confirma', function () {
    $app = rpg_boot();
    rpg_target(fn(RegistrationSettings $t) => $t->capacity = 1);
    rpg_signup_open($app);

    // Esgotado (a vaga é dela) e, depois, encerrado à mão: a reserva vale.
    check_same('registration_full', registration_state('workshop')['code']);
    rpg_target(fn(RegistrationSettings $t) => $t->closed = true);
    reg_now('2026-12-01 20:00:00');

    check_same('registration_confirmed', reg_act($app, 'confirm')['body']['code']);
    check_same('confirmed', rpg_row()['status']);
    check_same(1, registration_state('workshop')['taken']);
});

test('confirmar em redirect sem Referer do mesmo host: volta para a página', function () {
    $app = rpg_boot();
    rpg_signup_open($app);

    $post = ['_csrf' => $app->session->csrfToken(), 'form' => 'workshop', 'action' => 'confirm'];
    $res = (new RegistrationController())->act(rpg_request($post, false, ['HTTP_REFERER' => 'https://evil.example/x']), []);
    check_same(302, $res->getStatus());
    check_same('/workshop', $res->getHeader('Location'));

    $res = (new RegistrationController())->act(rpg_request($post, false, ['HTTP_REFERER' => '']), []);
    check_same('/workshop', $res->getHeader('Location'));
    check_same(['status' => 'info', 'code' => 'already_confirmed'], registration_status());
});

// ─── Cancelar ───────────────────────────────────────────────────────────

test('cancelar: libera a vaga, cancelled.php, webhook by visitor; de novo: already_cancelled', function () {
    $app = rpg_boot_hooks();
    rpg_target(fn(RegistrationSettings $t) => $t->capacity = 1);
    $token = rpg_signup_open($app);
    check_same(rpg_error('registration_full'), reg_post($app, ['nome' => 'Bia', 'email' => 'bia@x.dev']));

    reg_now('2026-12-01 10:20:00');
    $res = reg_act($app, 'cancel');
    check_same(200, $res['status']);
    check_same(['status' => 'success', 'code' => 'registration_cancelled'], $res['body']);

    $row = rpg_row();
    check_same('cancelled', $row['status']);
    check_same(null, $row['active']);
    check_same('self', $row['cancelled_by']);
    check_same('2026-12-01 10:20:00', $row['cancelled_at']);
    check_same(null, $row['hold_until']);

    // A vaga voltou.
    check_same(0, registration_state('workshop')['taken']);
    check_same(true, registration_state('workshop')['open']);

    // cancelled.php com o mesmo token; o link ainda abre a página.
    $mails = reg_mails();
    check_same(['CONFIRM Workshop', 'CANCELLED Workshop'], array_column($mails, 'subject'));
    check_same($token, reg_token_from($mails[1]['html']));
    check_same('cancelled', registration('workshop')['status']);

    // registration.webhook: criação + cancelamento; o do formulário, nada.
    check_same(2, count($GLOBALS['rpg_reg_calls']));
    $reg = $GLOBALS['rpg_reg_calls'][1][2]['registration'];
    check_same('cancelled', $reg['status']);
    check_same('pending', $reg['previous_status']);
    check_same('visitor', $reg['by']);
    check_same('self', $reg['cancelled_by']);
    check_same([], $GLOBALS['rpg_form_calls']);
    check_same([], rpg_events($app), 'cancelar não é conversão');

    // De novo: nada muda.
    reg_now('2026-12-01 10:30:00');
    check_same(['status' => 'info', 'code' => 'already_cancelled'], reg_act($app, 'cancel')['body']);
    check_same(2, count(reg_mails()));
    check_same(2, count($GLOBALS['rpg_reg_calls']));
    check_same('2026-12-01 10:20:00', rpg_row()['cancelled_at']);

    // E a vaga é de quem chegar.
    check_same(200, reg_post($app, ['nome' => 'Bia', 'email' => 'bia@x.dev'])['status']);
});

test('cancelar uma confirmada: previous_status confirmed', function () {
    $app = rpg_boot_hooks();
    rpg_signup_open($app);
    reg_act($app, 'confirm');

    check_same('registration_cancelled', reg_act($app, 'cancel')['body']['code']);
    $reg = $GLOBALS['rpg_reg_calls'][2][2]['registration'];
    check_same('cancelled', $reg['status']);
    check_same('confirmed', $reg['previous_status']);
    check_same(1, count($GLOBALS['rpg_form_calls']), 'só a confirmação chamou o webhook do formulário');
});

test('confirmar cancelada: already_cancelled', function () {
    $app = rpg_boot_hooks();
    rpg_signup_open($app);
    reg_act($app, 'cancel');

    check_same(['status' => 'info', 'code' => 'already_cancelled'], reg_act($app, 'confirm')['body']);
    $row = rpg_row();
    check_same('cancelled', $row['status']);
    check_same(null, $row['active'], 'continua liberando a pessoa (índice único)');
    check_same(null, $row['confirmed_at']);
    check_same([], $GLOBALS['rpg_form_calls']);
    check_same([], rpg_events($app));
});

test('depois de cancelar, o mesmo e-mail se inscreve de novo', function () {
    $app = rpg_boot();
    $old = rpg_signup_open($app);
    reg_act($app, 'cancel');

    $new = rpg_signup($app, ' Ana@X.dev ');
    check(!hash_equals($old, $new), 'token novo');
    check_same(2, rpg_count('registrations'));
    check_same(0, rpg_count('form_submissions'));
    check_same('pending', Registration::findByToken($new)?->status);
    check_same('cancelled', Registration::findByToken($old)?->status);

    reg_open($app, $new);
    check_same('registration_confirmed', reg_act($app, 'confirm')['body']['code']);
});

test('sem confirmed.php nem cancelled.php: nada sai e a janela de reenvio não muda', function () {
    $app = rpg_boot();
    $dir = $app->config->path('theme') . '/emails/registration';
    unlink($dir . '/confirmed.php');
    unlink($dir . '/cancelled.php');
    rpg_signup_open($app);

    reg_now('2026-12-01 10:30:00');
    check_same('registration_confirmed', reg_act($app, 'confirm')['body']['code']);
    check_same('registration_cancelled', reg_act($app, 'cancel')['body']['code']);

    check_same(['CONFIRM Workshop'], array_column(reg_mails(), 'subject'));
    check_same('2026-12-01 10:00:00', rpg_row()['person_email_at']);
    check_same('sent', rpg_row()['person_email_status'], 'opcional ausente não é falha');
});

// ─── Sessão, CSRF, ação ─────────────────────────────────────────────────

test('POST sem token na sessão: registration_not_found', function () {
    $app = rpg_boot_hooks();
    rpg_signup($app);

    // Outro navegador, ou o cookie se perdeu entre abrir o link e o botão.
    check_same(rpg_error('registration_not_found'), array_slice(reg_act($app, 'confirm'), 0, 2));
    check_same(rpg_error('registration_not_found'), array_slice(reg_act($app, 'cancel'), 0, 2));

    $res = reg_act($app, 'confirm', false);
    check_same(302, $res['status']);
    check_same('https://site.com/workshop', $res['location']);
    check_same(['status' => 'error', 'code' => 'registration_not_found'], registration_status());

    check_same('pending', rpg_row()['status']);
    check_same(1, count($GLOBALS['rpg_reg_calls']), 'só a criação');
});

test('POST com token velho, de outro formulário ou de formulário sem registration: registration_not_found', function () {
    $app = rpg_boot();
    $token = rpg_signup_open($app);

    // `form` diferente: o token da sessão é por formulário.
    check_same(rpg_error('registration_not_found'), array_slice(reg_act($app, 'confirm', true, 'outro'), 0, 2));
    check_same(rpg_error('registration_not_found'), array_slice(reg_act($app, 'confirm', true, ''), 0, 2));

    // O token da sessão girou (reenvio pelo formulário): o link velho morreu.
    reg_now('2026-12-01 10:10:00');
    reg_post($app, ['nome' => 'Ana', 'email' => 'ana@x.dev']);
    check_same(rpg_error('registration_not_found'), array_slice(reg_act($app, 'confirm'), 0, 2));
    check_same(null, Registration::findByToken($token));

    // Link novo aberto, e então o formulário perde `registration`.
    reg_open($app, reg_token_from(reg_mails()[1]['html']));
    rpg_drop_registration($app);
    check_same(rpg_error('registration_not_found'), array_slice(reg_act($app, 'confirm'), 0, 2));
    check_same('pending', rpg_row()['status']);
});

test('token de um formulário guardado sob outro não age nem aparece', function () {
    $app = rpg_boot();
    // Um segundo formulário com `registration`, para a sessão ter onde errar.
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['forms']['palestra'] = $site['forms']['workshop'];
    $prop->setValue($app->config, $site);

    $token = rpg_signup($app);
    $app->session->put('_registration_tokens', ['palestra' => $token]);

    check_same(null, registration('palestra'));
    check_same(rpg_error('registration_not_found'), array_slice(reg_act($app, 'confirm', true, 'palestra'), 0, 2));
    check_same('pending', rpg_row()['status']);
});

test('POST com CSRF errado: session_expired', function () {
    $app = rpg_boot();
    rpg_signup_open($app);

    $post = ['_csrf' => 'errado', 'form' => 'workshop', 'action' => 'confirm'];
    $res = (new RegistrationController())->act(rpg_request($post), []);
    check_same(422, $res->getStatus());
    check_same(['status' => 'error', 'code' => 'session_expired'], json_decode($res->getBody(), true));

    unset($post['_csrf']);
    $res = (new RegistrationController())->act(rpg_request($post, false), []);
    check_same(302, $res->getStatus());
    check_same(['status' => 'error', 'code' => 'session_expired'], registration_status());

    check_same('pending', rpg_row()['status']);
});

test('POST com ação desconhecida: 404, nada muda', function () {
    $app = rpg_boot();
    rpg_signup_open($app);

    foreach (['', 'delete', 'CONFIRM'] as $action) {
        check_same(404, reg_act($app, $action)['status'], "ação '{$action}'");
    }
    check_same('pending', rpg_row()['status']);
    check_same(null, $app->session->get('_registration_status'));
});

// ─── O serviço, pelo painel (Task 7) e por baixo do controller ──────────

test('serviço: confirmar pelo painel — os dois webhooks e o confirmed.php à pessoa, com link novo', function () {
    $app = rpg_boot_hooks();
    $token = rpg_signup($app);
    $r = Registration::findByToken($token);

    $result = RegistrationService::confirm($r, 'admin', null);

    check_same(['code' => 'registration_confirmed', 'event' => null], $result);
    check_same('confirmed', rpg_row()['status']);
    // A pessoa precisa saber que a vaga está garantida — e ganha o link para
    // cancelar. O painel não tem o token em claro: gira.
    $mails = reg_mails();
    check_same(['CONFIRM Workshop', 'CONFIRMED Workshop'], array_column($mails, 'subject'));
    check_same('ana@x.dev', $mails[1]['to']);
    check_same(null, Registration::findByToken($token), 'o link anterior morre');
    check_same($r->id, Registration::findByToken(reg_token_from($mails[1]['html']))?->id, 'o novo abre');
    check_same('2026-12-01 10:00:00', rpg_row()['person_email_at']);
    check_same(null, rpg_row()['email_status'], 'nada à equipe');
    check_same(1, count($GLOBALS['rpg_form_calls']));
    check_same('admin', $GLOBALS['rpg_form_calls'][0][2]['registration']['by']);
    check_same(2, count($GLOBALS['rpg_reg_calls']));
    check_same('admin', $GLOBALS['rpg_reg_calls'][1][2]['registration']['by']);
    check_same([], rpg_events($app), 'sem conversão: não há navegador da pessoa');
});

test('serviço: confirmar pelo painel sem confirmed.php — nada sai e o link da pessoa continua valendo', function () {
    // Girar sem mandar mataria o único link que a pessoa tem.
    $app = rpg_boot();
    unlink($app->config->path('theme') . '/emails/registration/confirmed.php');
    $token = rpg_signup($app);

    check_same('registration_confirmed', RegistrationService::confirm(Registration::findByToken($token), 'admin', null)['code']);
    check_same(['CONFIRM Workshop'], array_column(reg_mails(), 'subject'));
    check_same('confirmed', Registration::findByToken($token)?->status, 'o token não gira');
});

test('serviço: confirmar pelo painel obedece vaga e abertura', function () {
    $app = rpg_boot();
    rpg_target(fn(RegistrationSettings $t) => $t->capacity = 1);
    $r = Registration::findByToken(rpg_signup($app));
    reg_now('2026-12-03 10:00:00');
    rpg_signup($app, 'bia@x.dev');

    check_same(['code' => 'registration_full', 'event' => null], RegistrationService::confirm($r, 'admin', null));
    check_same('pending', rpg_row()['status']);
});

test('serviço: cancelar pelo painel gira o token só se um e-mail sai', function () {
    $app = rpg_boot_hooks();
    $ana = rpg_signup($app);
    $bia = rpg_signup($app, 'bia@x.dev');

    // Sem avisar a pessoa: nada sai e o link continua o mesmo.
    reg_now('2026-12-01 10:01:00');
    check_same('registration_cancelled', RegistrationService::cancel(Registration::findByToken($ana), 'admin', null, false));
    check_same('cancelled', Registration::findByToken($ana)?->status);
    check_same('admin', rpg_row()['cancelled_by']);
    check_same(2, count(reg_mails()));
    check_same('admin', $GLOBALS['rpg_reg_calls'][2][2]['registration']['by']);
    check_same('admin', $GLOBALS['rpg_reg_calls'][2][2]['registration']['cancelled_by']);

    // Avisando: cancelled.php com um link novo (o motor não tem o token em
    // claro), e o velho morre.
    check_same('registration_cancelled', RegistrationService::cancel(Registration::findByToken($bia), 'admin', null));
    $mails = reg_mails();
    check_same('CANCELLED Workshop', $mails[2]['subject']);
    check_same('bia@x.dev', $mails[2]['to']);
    $fresh = reg_token_from($mails[2]['html']);
    check(!hash_equals($bia, $fresh), 'token girado');
    check_same(null, Registration::findByToken($bia));
    check_same('cancelled', Registration::findByToken($fresh)?->status);
    check_same('2026-12-01 10:01:00', rpg_row('bia@x.dev')['person_email_at']);
});

test('serviço: token da sessão que girou no meio do caminho não age', function () {
    $app = rpg_boot();
    $token = rpg_signup($app);
    $r = Registration::findByToken($token);

    // Entre o controller achar a inscrição e a transação travar o formulário, um
    // reenvio girou o token: o token em mãos não é mais desta inscrição.
    reg_now('2026-12-01 10:10:00');
    reg_post($app, ['nome' => 'Ana', 'email' => 'ana@x.dev']);

    check_same(['code' => 'registration_not_found', 'event' => null], RegistrationService::confirm($r, 'visitor', $token));
    check_same('registration_not_found', RegistrationService::cancel($r, 'visitor', $token));
    check_same('pending', rpg_row()['status']);
});

test('serviço: quem age é visitor ou admin', function () {
    $app = rpg_boot();
    $r = Registration::findByToken(rpg_signup($app));

    foreach (['self', 'Visitor', ''] as $by) {
        try {
            RegistrationService::confirm($r, $by, null);
            check(false, "confirm aceitou by '{$by}'");
        } catch (\InvalidArgumentException) {
        }
        try {
            RegistrationService::cancel($r, $by, null);
            check(false, "cancel aceitou by '{$by}'");
        } catch (\InvalidArgumentException) {
        }
    }
    check_same('pending', rpg_row()['status']);
});

test('rotas: GET /registration/{token} (64 hex) e POST /registration, em RegistrationController::registerRoutes', function () {
    // A ordem no App (depois de membros e loja) mora em registration_routes_test.php.
    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/core/RegistrationController.php');
    check(str_contains($src, "\$router->get('/registration/{token:[a-f0-9]{64}}', [self::class, 'open']);"), 'GET');
    check(str_contains($src, "\$router->post('/registration', [self::class, 'act']);"), 'POST');
});

test('GET com token que não abre: o 404 do tema (not_found_page), status 404', function () {
    // Quem chega aqui é uma pessoa clicando num link do e-mail — velho,
    // girado, cortado pelo cliente de e-mail. Ela tem de cair no 404 do site,
    // com menu e "voltar", e não numa página crua do motor.
    $app = rpg_boot();
    $token = rpg_signup($app);

    $theme = $app->config->path('theme');
    mkdir($theme . '/templates', 0777, true);
    file_put_contents($theme . '/templates/erro.php', '<main>404 DO TEMA</main>');
    register_shutdown_function(static function () use ($theme): void {
        @unlink($theme . '/templates/erro.php');
        @rmdir($theme . '/templates');
    });
    $app->db->query('CREATE TABLE pages (id INTEGER PRIMARY KEY, page_key TEXT, title TEXT, fields TEXT,
        template TEXT NULL, slug TEXT NULL, parent_key TEXT NULL, updated_at TEXT NULL,
        title_translations TEXT NULL, slug_translations TEXT NULL, fields_translations TEXT NULL, active_translations TEXT NULL)');
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['not_found_page'] = 'erro';
    $site['pages'] = ['erro' => ['label' => 'Não encontrada', 'template' => 'erro.php']];
    $prop->setValue($app->config, $site);

    $expected = \Velk\FrontRouter::renderNotFound($app->config);
    check_same(404, $expected->getStatus());
    foreach (['desconhecido' => bin2hex(random_bytes(32)), 'malformado' => 'abc'] as $case => $bad) {
        $res = reg_open($app, $bad);
        check_same(404, $res->getStatus(), $case);
        check_same($expected->getBody(), $res->getBody(), $case . ': o corpo é o do 404 do tema');
        check(str_contains($res->getBody(), '404 DO TEMA'), $case);
    }

    // Formulário que deixou de ter `registration`: o mesmo 404 do tema.
    rpg_drop_registration($app);
    $res = reg_open($app, $token);
    check_same(404, $res->getStatus());
    check(str_contains($res->getBody(), '404 DO TEMA'), 'sem registration');
});

// ─── Spam e apagar, pelo serviço (o painel só chama) ───────────────────

test('serviço: marcar spam numa ativa cancela em silêncio (webhook), libera a vaga, mata o link e bloqueia', function () {
    $app = rpg_boot_hooks();
    rpg_target(fn(RegistrationSettings $t) => $t->capacity = 1);
    $token = rpg_signup($app);
    reg_open($app, $token);
    check_same('registration_confirmed', reg_act($app, 'confirm')['body']['code']);
    $mails = count(reg_mails());
    check_same('registration_full', registration_state('workshop')['code']);

    reg_now('2026-12-01 11:00:00');
    RegistrationService::markSpam(Registration::find((int) rpg_row()['id']));

    $row = rpg_row();
    check_same('manual', $row['blocked_by']);
    check_same('cancelled', $row['status']);
    check_same('admin', $row['cancelled_by']);
    check_same(null, $row['active']);
    check_same($mails, count(reg_mails()), 'nenhum e-mail à pessoa');
    $last = $GLOBALS['rpg_reg_calls'][count($GLOBALS['rpg_reg_calls']) - 1][2]['registration'];
    check_same(['cancelled', 'confirmed', 'admin'], [$last['status'], $last['previous_status'], $last['by']]);
    check_same(null, Registration::findByToken($token), 'o link de quem foi para o spam não abre');
    check_same(null, RegistrationController::fromSession('workshop'));
    check_same(true, registration_state('workshop')['open'], 'a vaga voltou');
    check_same(['pending' => 0, 'confirmed' => 0, 'cancelled' => 0], Registration::countByStatus('workshop'));
    check_same(1, Registration::countSpam('workshop'));

    // Já bloqueada: nada (nem outro webhook).
    $calls = count($GLOBALS['rpg_reg_calls']);
    RegistrationService::markSpam(Registration::find((int) $row['id']));
    check_same($calls, count($GLOBALS['rpg_reg_calls']));
});

test('serviço: não é spam — pendente sem reserva, sem e-mail nem webhook; o link antigo não volta', function () {
    $app = rpg_boot_hooks();
    $token = rpg_signup($app);
    $r = Registration::findByToken($token);
    RegistrationService::markSpam($r);
    $mails = count(reg_mails());
    $calls = count($GLOBALS['rpg_reg_calls']);

    check_same(null, RegistrationService::recoverFromSpam(Registration::find($r->id)));

    $row = rpg_row();
    check_same(null, $row['blocked_by']);
    check_same('pending', $row['status']);
    check_same(1, (int) $row['active']);
    check_same(null, $row['hold_until'], 'não toma vaga escondido');
    check_same(null, $row['cancelled_at']);
    check_same(null, $row['cancelled_by']);
    check_same($mails, count(reg_mails()));
    check_same($calls, count($GLOBALS['rpg_reg_calls']));
    check_same(null, Registration::findByToken($token), 'o link condenado no markSpam não revive');
    check_same(0, Registration::countSpam('workshop'));
    check_same(1, Registration::countByStatus('workshop')['pending']);

    // O próximo passo é da equipe: reenviar manda o primeiro link e começa a reserva.
    check(RegistrationService::resend(Registration::find($r->id)));
    check_same('2026-12-02 10:00:00', rpg_row()['hold_until']);
});

test('serviço: não é spam com outra inscrição ativa da mesma pessoa — continua no spam e diz por quê', function () {
    $app = rpg_boot([], ['keep_spam' => true]);
    reg_post($app, ['nome' => 'Ana', 'email' => 'ana@x.dev', '_hp' => 'x']);   // o honeypot pegou
    rpg_signup($app);                                                           // e ela se inscreveu de verdade
    $blocked = Registration::find((int) $app->db->fetchColumn("SELECT id FROM registrations WHERE blocked_by = 'honeypot'"));

    check_same(RegistrationService::RECOVER_DUPLICATE, RegistrationService::recoverFromSpam($blocked));
    $row = $app->db->fetch('SELECT * FROM registrations WHERE id = ?', [$blocked->id]);
    check_same('honeypot', $row['blocked_by'], 'continua no spam');
    check_same(null, $row['active']);
    check_same(1, Registration::countSpam('workshop'));
    check_same(1, Registration::countByStatus('workshop')['pending']);

    // Cancelada a de verdade, a do spam pode voltar.
    RegistrationService::cancel(Registration::findActive('workshop', 'ana@x.dev'), 'admin', null, false);
    check_same(null, RegistrationService::recoverFromSpam(Registration::find($blocked->id)));
    check_same('pending', Registration::find($blocked->id)->status);
});

test('serviço: não é spam com e-mail inválido (ou sem registration) — continua no spam', function () {
    $app = rpg_boot([], ['keep_spam' => true]);
    reg_post($app, ['nome' => 'Bot', 'email' => 'nao-e-email', '_hp' => 'x']);
    reg_post($app, ['nome' => 'Bot', '_hp' => 'x']);
    $rows = $app->db->fetchAll('SELECT id FROM registrations ORDER BY id');
    foreach ($rows as $row) {
        $r = Registration::find((int) $row['id']);
        check_same(RegistrationService::RECOVER_INVALID_EMAIL, RegistrationService::recoverFromSpam($r));
        check_same('honeypot', Registration::find($r->id)->blockedBy);
    }

    // Um e-mail válido digitado com espaço e maiúscula volta, com a identidade normalizada.
    reg_post($app, ['nome' => 'Cris', 'email' => ' Cris@X.dev ', '_hp' => 'x']);
    $cris = Registration::find((int) $app->db->fetchColumn('SELECT MAX(id) FROM registrations'));
    rpg_drop_registration($app);
    check_same(RegistrationService::RECOVER_NO_REGISTRATION, RegistrationService::recoverFromSpam($cris));
});

test('serviço: não é spam do antispam com e-mail válido — volta com a identidade de data', function () {
    $app = rpg_boot([], ['keep_spam' => true]);
    reg_post($app, ['nome' => 'Cris', 'email' => ' Cris@X.dev ', '_hp' => 'x']);
    $r = Registration::find((int) $app->db->fetchColumn('SELECT id FROM registrations'));
    check_same(null, RegistrationService::recoverFromSpam($r));
    $row = rpg_row('Cris@X.dev');
    check_same('cris@x.dev', $row['identity_key']);
    check_same('pending', $row['status']);
    check_same(null, $row['hold_until']);
    check_same($r->id, Registration::findActive('workshop', 'cris@x.dev')?->id);
    check_same(null, RegistrationService::recoverFromSpam(Registration::find($r->id)), 'fora do spam: nada a fazer');
});

test('serviço: apagar uma ativa cancela antes (webhook, sem e-mail); cancelada ou spam só apaga', function () {
    $app = rpg_boot_hooks();
    $ana = Registration::findByToken(rpg_signup($app));
    $bia = Registration::findByToken(rpg_signup($app, 'bia@x.dev'));
    RegistrationService::cancel($bia, 'visitor', null, false);
    $mails = count(reg_mails());
    $calls = count($GLOBALS['rpg_reg_calls']);

    RegistrationService::delete(Registration::find($ana->id));
    check_same(null, Registration::find($ana->id));
    check_same($calls + 1, count($GLOBALS['rpg_reg_calls']));
    $last = $GLOBALS['rpg_reg_calls'][$calls][2]['registration'];
    check_same(['cancelled', 'pending', 'admin', 'admin'], [$last['status'], $last['previous_status'], $last['by'], $last['cancelled_by']]);
    check_same($mails, count(reg_mails()), 'nenhum e-mail à pessoa');

    RegistrationService::delete(Registration::find($bia->id));
    check_same(null, Registration::find($bia->id));
    check_same($calls + 1, count($GLOBALS['rpg_reg_calls']), 'cancelada: nenhuma mudança de situação a avisar');
    check_same(0, rpg_count('registrations'));
});

test('serviço: quem está no spam não é reenviado, confirmado nem cancelado', function () {
    $app = rpg_boot([], ['keep_spam' => true]);
    reg_post($app, ['nome' => 'Ana', 'email' => 'ana@x.dev', '_hp' => 'x']);
    $r = Registration::find((int) $app->db->fetchColumn('SELECT id FROM registrations'));
    $reg = $app->config->formRegistration('workshop');
    check_same(null, RegistrationService::resendKind($r, $reg));
    check_same(false, RegistrationService::resend($r));
    check_same(['code' => 'registration_not_found', 'event' => null], RegistrationService::confirm($r, 'admin', null));
    check_same('registration_not_found', RegistrationService::cancel($r, 'admin', null));
    $row = rpg_row();
    check_same(['pending', 'honeypot', null], [$row['status'], $row['blocked_by'], $row['active']]);
    check_same([], reg_mails());
});
