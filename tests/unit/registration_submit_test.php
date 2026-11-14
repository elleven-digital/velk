<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

use Velk\App;
use Velk\Config;
use Velk\Database;
use Velk\Models\Registration;
use Velk\Models\RegistrationSettings;
use Velk\Services\RegistrationMailer;
use Velk\Services\RegistrationService;

/**
 * `POST /forms/{id}` de um formulário com `registration` (spec "O fluxo do
 * envio"): depois da validação, o envio vira inscrição — ou reenvio, ou
 * recusa — dentro de uma transação que trava o formulário, e a tela responde
 * igual para quem é novo, quem já está e o bot do honeypot.
 *
 * Um formulário de inscrição grava SÓ em `registrations` (respostas,
 * rastreamento e situação na mesma linha): todo teste aqui confere que
 * `form_submissions` fica vazia.
 *
 * Relógio fixo em 2026-12-01 10:00:00 (`rsub_boot()`); quem precisa passar da
 * janela de 300 s do reenvio avança com `reg_now()`.
 */

function rsub_boot(array $registration = [], array $extra = []): App
{
    $app = reg_boot($registration, $extra);
    reg_now('2026-12-01 10:00:00');
    $GLOBALS['rsub_reg_calls'] = [];
    $GLOBALS['rsub_form_calls'] = [];
    return $app;
}

/** `registration.webhook` de teste: guarda cada chamada. */
function rsub_reg_hook(string $formId, array $values, array $context): void
{
    $GLOBALS['rsub_reg_calls'][] = [$formId, $values, $context];
}

/** `webhook` do formulário de teste: guarda cada chamada. */
function rsub_form_hook(string $formId, array $values, array $context): void
{
    $GLOBALS['rsub_form_calls'][] = [$formId, $values, $context];
}

function rsub_ana(array $over = []): array
{
    return array_merge(['nome' => 'Ana', 'email' => 'ana@x.dev'], $over);
}

function rsub_bia(): array
{
    return ['nome' => 'Bia', 'email' => 'bia@x.dev'];
}

function rsub_count(string $table): int
{
    return (int) App::instance()->db->fetchColumn("SELECT COUNT(*) FROM {$table}");
}

/** @return list<array<string,mixed>> */
function rsub_rows(): array
{
    return App::instance()->db->fetchAll('SELECT * FROM registrations ORDER BY id');
}

/** Muda a operação do formulário como o painel faria. */
function rsub_target(callable $edit): void
{
    $t = RegistrationSettings::forForm('workshop');
    $edit($t);
    $t->save();
}

function rsub_pdo(): PDO
{
    return (new ReflectionProperty(Database::class, 'pdo'))->getValue(App::instance()->db);
}

function rsub_full(string $code): array
{
    return ['status' => 422, 'body' => ['status' => 'error', 'code' => $code]];
}

/** Os arquivos (relativos) que existem debaixo de `$dir`. @return list<string> */
function rsub_files(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $out[] = substr($f->getPathname(), strlen($dir) + 1);
        }
    }
    sort($out);
    return $out;
}

function rsub_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Um `$_FILES` com um PDF de verdade (o `store()` confere os magic bytes). */
function rsub_pdf(string $root, string $field): array
{
    $tmp = $root . '/tmp/' . bin2hex(random_bytes(4)) . '.pdf';
    file_put_contents($tmp, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    return [$field => [
        'name' => 'cv.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp,
        'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp),
    ]];
}

test('novo: check_email, inscrição pendente com respostas e reserva de 24 h, e-mail confirm — nada em form_submissions', function () {
    $app = rsub_boot();
    $app->session->put('velk_params', ['utm_source' => 'google']);
    $res = reg_post($app, rsub_ana(), true, [], ['HTTP_USER_AGENT' => 'Navegador/1.0']);

    check_same(200, $res['status']);
    check_same(['status' => 'success', 'code' => 'check_email', 'message' => 'Recebido.'], $res['body']);

    check_same(0, rsub_count('form_submissions'), 'formulário de inscrição não grava envio');

    $rows = rsub_rows();
    check_same(1, count($rows));
    $r = $rows[0];
    check_same('workshop', $r['form_id']);
    check_same(null, $r['blocked_by']);
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], json_decode($r['data'], true));
    check_same('203.0.113.7', $r['ip']);
    check_same('Navegador/1.0', $r['user_agent']);
    check_same('https://site.com/workshop', $r['referer']);
    check_same(['utm_source' => 'google'], json_decode((string) $r['params'], true), 'a atribuição do primeiro toque');
    check_same(null, $r['email_status'], 'o e-mail à equipe sai só na confirmação');
    check_same('pending', $r['status']);
    check_same('2026-12-02 10:00:00', $r['hold_until']);
    check_same(1, (int) $r['active']);
    check_same('ana@x.dev', $r['identity_key']);
    check_same('pt-BR', $r['locale']);
    check_same(null, $r['member_id']);
    check_same('2026-12-01 10:00:00', $r['created_at']);

    $mails = reg_mails();
    check_same(1, count($mails));
    check_same('ana@x.dev', $mails[0]['to']);
    check_same('CONFIRM Workshop', $mails[0]['subject']);
    $found = Registration::findByToken(reg_token_from($mails[0]['html']));
    check($found !== null && $found->id === (int) $r['id'], 'o link do e-mail abre a inscrição criada');
    check_same('sent', $found->personEmailStatus);
    check_same(null, $found->emailStatus, 'o e-mail à pessoa não é o aviso à equipe');
});

test('registration.webhook na criação: status pending, previous_status null, by visitor', function () {
    $app = rsub_boot(['webhook' => 'rsub_reg_hook']);
    reg_post($app, rsub_ana());

    $calls = $GLOBALS['rsub_reg_calls'];
    check_same(1, count($calls));
    [$formId, $values, $context] = $calls[0];
    check_same('workshop', $formId);
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], $values);
    check(array_key_exists('submission_id', $context), 'a chave continua existindo');
    check_same(null, $context['submission_id'], 'não há envio: o id vai em registration');
    check_same('203.0.113.7', $context['ip']);
    check_same(1, $context['step']);
    check_same(true, $context['completed']);

    $reg = $context['registration'];
    check_same((int) rsub_rows()[0]['id'], $reg['id']);
    check_same('pending', $reg['status']);
    check_same(null, $reg['previous_status']);
    check_same('visitor', $reg['by']);
    check_same('ana@x.dev', $reg['email']);
    check_same(1, $reg['seats']);
    check_same(null, $reg['member_id']);
    check(!array_key_exists('token', $reg) && !array_key_exists('token_hash', $reg), 'o webhook nunca recebe o token');
});

test('o webhook do formulário NÃO roda no envio com confirmação', function () {
    $app = rsub_boot([], ['webhook' => 'rsub_form_hook']);
    $res = reg_post($app, rsub_ana());

    check_same('check_email', $res['body']['code']);
    check_same([], $GLOBALS['rsub_form_calls']);
    // notifyTeam() marca `skipped` mesmo sem destinatário: NULL prova que não rodou.
    check_same(null, $app->db->fetchColumn('SELECT email_status FROM registrations'), 'nem o e-mail à equipe');
    check(!array_key_exists('event', $res['body']), 'nem a conversão');
});

test('mesmo e-mail com outra caixa: mesma resposta, nenhum envio novo, link novo', function () {
    $app = rsub_boot();
    // O modelo mostra o nome: prova que o reenvio usa os dados da PRIMEIRA vez.
    $dir = $app->config->path('theme') . '/emails/registration';
    file_put_contents("{$dir}/confirm.php", '<title>CONFIRM <?= e($form[\'label\']) ?></title><?= e($values[\'nome\']) ?> <a href="<?= e($link) ?>">x</a>');

    $first = reg_post($app, rsub_ana());
    $old = reg_token_from(reg_mails()[0]['html']);

    // Fora da janela de 300 s: dentro dela nada sairia (teste do reenvio).
    reg_now('2026-12-01 10:06:00');
    $second = reg_post($app, ['nome' => 'Outra Pessoa', 'email' => '  ANA@X.Dev ']);

    check_same($first, $second);
    check_same(0, rsub_count('form_submissions'));
    check_same(1, rsub_count('registrations'));

    $mails = reg_mails();
    check_same(2, count($mails));
    check_same('CONFIRM Workshop', $mails[1]['subject']);
    check_same('ana@x.dev', $mails[1]['to'], 'vai para o e-mail gravado, não para o digitado agora');
    check(str_contains($mails[1]['html'], 'Ana ') && !str_contains($mails[1]['html'], 'Outra'), 'o e-mail usa os dados gravados');

    $new = reg_token_from($mails[1]['html']);
    check($new !== $old, 'link novo');
    check_same(null, Registration::findByToken($old), 'o link antigo deixa de valer');
    $r = Registration::findByToken($new);
    check($r !== null, 'o link novo abre');
    check_same('ana@x.dev', $r->email, 'a inscrição não é sobrescrita');
    check_same('2026-12-02 10:06:00', $r->holdUntil, 'reserva renovada');
    check_same(
        ['nome' => 'Ana', 'email' => 'ana@x.dev'],
        json_decode((string) $app->db->fetchColumn('SELECT data FROM registrations'), true),
        'as respostas gravadas não são sobrescritas'
    );
});

test('reenvio dentro de 300 s não manda e-mail', function () {
    $app = rsub_boot();
    $first = reg_post($app, rsub_ana());
    $token = reg_token_from(reg_mails()[0]['html']);

    reg_now('2026-12-01 10:04:59');
    check_same($first, reg_post($app, rsub_ana()), 'a resposta não muda');
    check_same(1, count(reg_mails()));
    $r = Registration::findByToken($token);
    check($r !== null, 'nada sai, então o link de antes continua valendo');
    check_same('2026-12-02 10:00:00', $r->holdUntil, 'nem a reserva mexe');

    // 300 s exatos: libera.
    reg_now('2026-12-01 10:05:00');
    reg_post($app, rsub_ana());
    check_same(2, count(reg_mails()));
});

test('confirmada que envia de novo: already, sem envio novo', function () {
    $app = rsub_boot();
    $first = reg_post($app, rsub_ana());
    $old = reg_token_from(reg_mails()[0]['html']);
    Registration::findByToken($old)->confirm();

    reg_now('2026-12-01 10:10:00');
    check_same($first, reg_post($app, rsub_ana()));
    check_same(1, rsub_count('registrations'));

    $mails = reg_mails();
    check_same(2, count($mails));
    check_same('ALREADY Workshop', $mails[1]['subject']);
    $new = reg_token_from($mails[1]['html']);
    check_same(null, Registration::findByToken($old), 'o link gira');
    check_same('confirmed', Registration::findByToken($new)?->status);
});

test('a resposta é idêntica para novo, pendente, confirmada e honeypot', function () {
    $app = rsub_boot();
    $novo = reg_post($app, rsub_ana());

    reg_now('2026-12-01 10:10:00');
    $pendente = reg_post($app, rsub_ana());

    Registration::findActive('workshop', 'ana@x.dev')->confirm();
    reg_now('2026-12-01 10:20:00');
    $confirmada = reg_post($app, rsub_ana());

    $honeypot = reg_post($app, ['nome' => 'Bot', 'email' => 'bot@x.dev', '_hp' => 'x']);

    check_same($novo, $pendente, 'pendente');
    check_same($novo, $confirmada, 'confirmada');
    check_same($novo, $honeypot, 'honeypot');
    check_same(3, count(reg_mails()), 'confirm, confirm, already — e nada para o bot');
});

test('esgotado: registration_full 422, nada gravado', function () {
    $app = rsub_boot();
    rsub_target(static function (RegistrationSettings $t): void { $t->capacity = 0; });

    check_same(rsub_full('registration_full'), reg_post($app, rsub_ana()));
    check_same(0, rsub_count('registrations'));
    check_same([], reg_mails());
});

test('esgotado: a confirmada recebe already e a pendente COM reserva recebe confirm, em silêncio', function () {
    $app = rsub_boot();
    reg_post($app, rsub_ana());                    // pendente, segura a vaga
    reg_post($app, rsub_bia());
    $bia = Registration::findActive('workshop', 'bia@x.dev');
    $bia->confirm();
    $anaOld = reg_token_from(reg_mails()[0]['html']);
    $biaOld = reg_token_from(reg_mails()[1]['html']);
    $anaHold = rsub_rows()[0]['hold_until'];
    rsub_target(static function (RegistrationSettings $t): void { $t->capacity = 2; });

    reg_now('2026-12-01 10:10:00');
    $ana = reg_post($app, rsub_ana());
    $biaRes = reg_post($app, rsub_bia());

    check_same(rsub_full('registration_full'), $ana);
    check_same($ana, $biaRes, 'a tela não revela quem está inscrito');
    check_same(2, rsub_count('registrations'), 'nenhuma inscrição nova');

    $mails = reg_mails();
    check_same(4, count($mails), 'as duas recebem o link de volta');
    // A pendente segura uma das vagas que esgotaram o evento: a vaga é dela,
    // e reserva válida sempre confirma — sem o link, ela não teria como.
    check_same(['ana@x.dev', 'CONFIRM Workshop'], [$mails[2]['to'], $mails[2]['subject']]);
    check_same(null, Registration::findByToken($anaOld), 'o link da pendente gira');
    $anaNew = Registration::findByToken(reg_token_from($mails[2]['html']));
    check_same('pending', $anaNew?->status);
    check_same($anaHold, $anaNew?->holdUntil, 'a reserva não é renovada: encerrar não desfaz, nem estende');
    check_same(['bia@x.dev', 'ALREADY Workshop'], [$mails[3]['to'], $mails[3]['subject']]);
    check_same(null, Registration::findByToken($biaOld), 'o link gira');
    check_same($bia->id, Registration::findByToken(reg_token_from($mails[3]['html']))?->id);

    // O limite de reenvio vale aqui também, para as duas.
    reg_now('2026-12-01 10:12:00');
    reg_post($app, rsub_ana());
    reg_post($app, rsub_bia());
    check_same(4, count(reg_mails()));

    // E o link novo confirma, mesmo esgotado (a reserva ainda vale).
    check_same(302, reg_open($app, reg_token_from($mails[2]['html']))->getStatus());
    check_same('registration_confirmed', reg_act($app, 'confirm')['body']['code']);
});

test('fechado: pendente SEM reserva (vencida) não recebe nada; com reserva, mesmo encerrado à mão, recebe', function () {
    // Vencida, a pendente não tem vaga garantida: confirmar agora dependeria
    // de abertura e vaga, que não há. Um link novo só a mandaria para um
    // "esgotado".
    $app = rsub_boot();
    reg_post($app, rsub_ana());
    reg_now('2026-12-02 10:00:00');                // a reserva de 24 h venceu agora
    reg_post($app, rsub_bia());                    // Bia leva a única vaga
    rsub_target(static function (RegistrationSettings $t): void { $t->capacity = 1; });
    check_same(rsub_full('registration_full'), reg_post($app, rsub_ana()));
    check_same(2, count(reg_mails()), 'a pendente vencida não recebe nada');

    // Encerrado à mão com a reserva valendo: recebe o confirm.php.
    $app = rsub_boot();
    reg_post($app, rsub_ana());
    rsub_target(static function (RegistrationSettings $t): void { $t->closed = true; });
    reg_now('2026-12-01 10:06:00');
    check_same(rsub_full('registration_closed'), reg_post($app, rsub_ana()));
    $mails = reg_mails();
    check_same(['CONFIRM Workshop', 'CONFIRM Workshop'], array_column($mails, 'subject'));
    check_same('pending', Registration::findByToken(reg_token_from($mails[1]['html']))?->status);
});

test('antes da abertura / depois do encerramento / encerrada à mão', function () {
    $cases = [
        ['registration_not_open', static function (RegistrationSettings $t): void { $t->opensAt = '2026-12-05 00:00:00'; }],
        ['registration_closed', static function (RegistrationSettings $t): void { $t->closesAt = '2026-12-01 09:00:00'; }],
        ['registration_closed', static function (RegistrationSettings $t): void { $t->closed = true; }],
    ];
    foreach ($cases as $i => [$code, $edit]) {
        $app = rsub_boot();
        rsub_target($edit);
        check_same(rsub_full($code), reg_post($app, rsub_ana()), "caso {$i}");
        check_same(0, rsub_count('registrations'), "caso {$i}");
        check_same([], reg_mails(), "caso {$i}");
    }
});

test('última vaga: dois e-mails seguidos, o segundo recebe registration_full', function () {
    $app = rsub_boot();
    rsub_target(static function (RegistrationSettings $t): void { $t->capacity = 1; });

    check_same('check_email', reg_post($app, rsub_ana())['body']['code']);
    check_same(rsub_full('registration_full'), reg_post($app, rsub_bia()));
    check_same(1, rsub_count('registrations'));
    check_same(0, rsub_count('form_submissions'));
    check_same(1, count(reg_mails()));
});

test('confirm false: registered 200 com event, inscrição confirmada, webhook do formulário roda', function () {
    $app = rsub_boot(['confirm' => false, 'webhook' => 'rsub_reg_hook'], ['webhook' => 'rsub_form_hook']);
    $res = reg_post($app, rsub_ana());
    $rid = (int) $app->db->fetchColumn('SELECT id FROM registrations');
    check_same(0, rsub_count('form_submissions'));

    check_same(200, $res['status']);
    check_same('success', $res['body']['status']);
    check_same('registration_confirmed', $res['body']['code']);
    check_same('Recebido.', $res['body']['message']);
    check_same('velk_form_success', $res['body']['event']['name']);
    check_same('workshop', $res['body']['event']['data']['form_id']);
    // Formulário de inscrição: sem envio, `submission_id` null e `registration_id` logo depois.
    check_same(['form_id', 'submission_id', 'registration_id', 'params', 'user_data'], array_keys($res['body']['event']['data']));
    check_same(null, $res['body']['event']['data']['submission_id']);
    check_same($rid, $res['body']['event']['data']['registration_id']);

    $r = rsub_rows()[0];
    check_same('confirmed', $r['status']);
    check_same(null, $r['hold_until']);
    check_same('2026-12-01 10:00:00', $r['confirmed_at']);

    check_same('skipped', $r['email_status'], 'notifyTeam rodou, e marcou na inscrição');

    check_same(1, count($GLOBALS['rsub_form_calls']));
    [, $values, $ctx] = $GLOBALS['rsub_form_calls'][0];
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], $values);
    check_same(null, $ctx['submission_id']);
    check_same($rid, $ctx['registration']['id']);
    check_same('confirmed', $ctx['registration']['status']);
    check_same(null, $ctx['registration']['previous_status']);
    check_same('visitor', $ctx['registration']['by']);

    check_same(1, count($GLOBALS['rsub_reg_calls']));
    check_same('confirmed', $GLOBALS['rsub_reg_calls'][0][2]['registration']['status']);
    check_same(null, $GLOBALS['rsub_reg_calls'][0][2]['registration']['previous_status']);

    $mails = reg_mails();
    check_same(1, count($mails));
    check_same('CONFIRMED Workshop', $mails[0]['subject']);
    check_same((int) $r['id'], Registration::findByToken(reg_token_from($mails[0]['html']))?->id);
});

test('confirm false sem AJAX: flash registered e conversão na fila', function () {
    $app = rsub_boot(['confirm' => false]);
    $res = reg_post($app, rsub_ana(), false);

    check_same(302, $res['status']);
    check_same(
        ['status' => 'success', 'code' => 'registration_confirmed', 'message' => 'Recebido.'],
        $app->session->get('_form_status_workshop')
    );
    $queued = (array) $app->session->get('_velk_events');
    check_same(1, count($queued));
    check_same('velk_form_success', $queued[0]['name']);
});

test('confirm false repetido: already_registered 422, nenhum envio novo', function () {
    $app = rsub_boot(['confirm' => false], ['webhook' => 'rsub_form_hook']);
    reg_post($app, rsub_ana());

    $first = reg_token_from(reg_mails()[0]['html']);

    reg_now('2026-12-01 10:10:00');
    check_same(rsub_full('already_registered'), reg_post($app, rsub_ana(['email' => 'Ana@X.dev'])));
    check_same(1, rsub_count('registrations'));
    check_same(1, count($GLOBALS['rsub_form_calls']), 'o webhook do formulário não roda de novo');

    // O tema tem already.php (opcional sem confirmação): ele sai, com link girado.
    $mails = reg_mails();
    check_same(['CONFIRMED Workshop', 'ALREADY Workshop'], array_column($mails, 'subject'));
    check_same(null, Registration::findByToken($first), 'o link gira');
    check_same('confirmed', Registration::findByToken(reg_token_from($mails[1]['html']))?->status);
});

test('confirm false sem already.php: repetido ou fechado, nenhum e-mail e a mesma resposta', function () {
    $app = rsub_boot(['confirm' => false]);
    unlink($app->config->path('theme') . '/emails/registration/already.php');
    reg_post($app, rsub_ana());
    $token = reg_token_from(reg_mails()[0]['html']);

    reg_now('2026-12-01 10:10:00');
    check_same(rsub_full('already_registered'), reg_post($app, rsub_ana()));
    rsub_target(static function (RegistrationSettings $t): void { $t->closed = true; });
    reg_now('2026-12-01 10:20:00');
    check_same(rsub_full('registration_closed'), reg_post($app, rsub_ana()));

    check_same(1, count(reg_mails()), 'só o confirmed da criação');
    check(Registration::findByToken($token) !== null, 'nada sai, então o token não gira');
    check_same('sent', Registration::findByToken($token)->personEmailStatus, 'nenhuma falha de modelo registrada');
});

test('confirm false fechado: a confirmada recebe already.php em silêncio (com limite)', function () {
    $app = rsub_boot(['confirm' => false]);
    reg_post($app, rsub_ana());
    rsub_target(static function (RegistrationSettings $t): void { $t->closed = true; });

    reg_now('2026-12-01 10:10:00');
    check_same(rsub_full('registration_closed'), reg_post($app, rsub_ana()));
    check_same(['CONFIRMED Workshop', 'ALREADY Workshop'], array_column(reg_mails(), 'subject'));

    reg_now('2026-12-01 10:12:00');
    reg_post($app, rsub_ana());
    check_same(2, count(reg_mails()), 'dentro dos 300 s nada sai');
});

test('envio que chega entre o commit e o e-mail não manda um segundo link', function () {
    // Duplo clique: o segundo request pega o lock depois do commit do
    // primeiro e ANTES de o e-mail dele sair. O transporte de captura simula
    // isso entrando de novo no formulário na primeira chamada.
    $app = rsub_boot();
    $inner = null;
    $reentered = false;
    RegistrationMailer::$transport = static function (string $to, string $subject, string $html) use ($app, &$inner, &$reentered): void {
        if (!$reentered) {
            $reentered = true;
            $inner = reg_post($app, rsub_ana());
        }
        $GLOBALS['reg_mails'][] = ['to' => $to, 'subject' => $subject, 'html' => $html];
    };

    $outer = reg_post($app, rsub_ana());

    check_same($outer, $inner, 'a mesma resposta');
    $mails = reg_mails();
    check_same(1, count($mails), 'um e-mail só');
    check_same('CONFIRM Workshop', $mails[0]['subject']);
    check(Registration::findByToken(reg_token_from($mails[0]['html'])) !== null, 'o link do único e-mail continua valendo');
    check_same(1, rsub_count('registrations'));
});

test('limite por IP: rate_limited 422 com params.minutes 60', function () {
    $app = rsub_boot();
    $seen = [];
    RegistrationService::$rateLimiter = static function (string $formId, string $ip) use (&$seen): bool {
        $seen[] = [$formId, $ip];
        return false;
    };

    check_same(
        ['status' => 422, 'body' => ['status' => 'error', 'code' => 'rate_limited', 'params' => ['minutes' => 60]]],
        reg_post($app, rsub_ana())
    );
    check_same([['workshop', '203.0.113.7']], $seen);
    check_same(0, rsub_count('registrations'));
    check_same([], reg_mails());

    check_same(300, RegistrationService::RESEND_INTERVAL);
    check_same(60, RegistrationService::RATE_WINDOW_MINUTES);
    // 100, e não 20: o público de um evento chega atrás de UM IP — o Wi-Fi do
    // local, o NAT da empresa, a CGNAT da operadora. Com 20, a vigésima
    // primeira pessoa do auditório era barrada.
    check_same(100, RegistrationService::RATE_MAX);
});

test('erro de validação continua validation_failed e não cria inscrição', function () {
    $app = rsub_boot();
    $seen = 0;
    RegistrationService::$rateLimiter = static function () use (&$seen): bool {
        $seen++;
        return true;
    };
    $res = reg_post($app, rsub_ana(['email' => 'nao-e-email']));
    check_same(422, $res['status']);
    check_same('validation_failed', $res['body']['code']);
    check_same(['code' => 'invalid_email'], $res['body']['errors']['email']);
    check_same(0, rsub_count('registrations'));
    check_same(0, $seen, 'recusa de validação não gasta o limite');

    // `email_field` declarado sem `required` por engano: vazio é `required` mesmo assim.
    $app = rsub_boot([], ['fields' => [
        ['name' => 'nome', 'type' => 'text', 'required' => true],
        ['name' => 'email', 'type' => 'email'],
    ]]);
    $res = reg_post($app, ['nome' => 'Ana', 'email' => '   ']);
    check_same(422, $res['status']);
    check_same([
        'status' => 'error',
        'code' => 'validation_failed',
        'errors' => ['email' => ['code' => 'required']],
        'values' => ['nome' => 'Ana', 'email' => ''],
    ], $res['body']);
    check_same(0, rsub_count('registrations'));
});

test('honeypot sem keep_spam: check_email e nada gravado', function () {
    $app = rsub_boot();
    check_same(
        ['status' => 200, 'body' => ['status' => 'success', 'code' => 'check_email', 'message' => 'Recebido.']],
        reg_post($app, rsub_ana(['_hp' => 'x']))
    );
    check_same(0, rsub_count('registrations'));
    check_same(0, rsub_count('form_submissions'));
    check_same([], reg_mails());

    // Sem confirmação o sucesso real é `registration_confirmed`, e a mentira também.
    $app = rsub_boot(['confirm' => false]);
    check_same(
        ['status' => 200, 'body' => ['status' => 'success', 'code' => 'registration_confirmed', 'message' => 'Recebido.']],
        reg_post($app, rsub_ana(['_hp' => 'x']))
    );
    check_same(0, rsub_count('registrations'));
});

test('formulário sem registration: submitted como sempre', function () {
    $app = rsub_boot();
    $site = new ReflectionProperty(Config::class, 'site');
    $data = $site->getValue($app->config);
    unset($data['forms']['workshop']['registration']);
    $site->setValue($app->config, $data);
    $seen = 0;
    RegistrationService::$rateLimiter = static function () use (&$seen): bool {
        $seen++;
        return true;
    };

    $res = reg_post($app, rsub_ana());
    check_same(200, $res['status']);
    check_same('submitted', $res['body']['code']);
    check_same('Recebido.', $res['body']['message']);
    check_same('velk_form_success', $res['body']['event']['name']);
    check_same(1, rsub_count('form_submissions'));
    check_same(0, rsub_count('registrations'));
    check_same([], reg_mails());
    check_same(0, $seen, 'o limitador de inscrição não vale para formulário comum');
    $ev = $res['body']['event']['data'];
    check_same(['form_id', 'submission_id', 'params', 'user_data'], array_keys($ev), 'formulário de mensagem: o evento de sempre');
    check_same((int) $app->db->fetchColumn('SELECT id FROM form_submissions'), $ev['submission_id']);
});

test('membro logado: member_id gravado', function () {
    $app = rsub_boot();
    rsub_pdo()->exec("CREATE TABLE members (id INTEGER PRIMARY KEY, email TEXT, name TEXT, password_hash TEXT, type TEXT,
        fields TEXT, stripe_customer_id TEXT, two_factor_enabled INTEGER DEFAULT 0, email_verified_at TEXT,
        last_login_at TEXT, created_at TEXT, updated_at TEXT)");
    rsub_pdo()->exec("INSERT INTO members (id, email, name, password_hash, type, fields, created_at, updated_at)
        VALUES (7, 'ana@x.dev', 'Ana', '', 'member', '[]', '2026-01-01', '2026-01-01')");
    $app->session->put('member_id', 7);

    // A identidade continua sendo o e-mail digitado; o membro é só registro.
    reg_post($app, rsub_ana(['email' => 'outra@x.dev']));
    $r = rsub_rows()[0];
    check_same(7, (int) $r['member_id']);
    check_same('outra@x.dev', $r['identity_key']);
});

test('corrida perdida no índice único: sem 500 e sem envio pela metade', function () {
    // O lock do formulário serializa dois envios do mesmo e-mail; o índice
    // único é a última defesa. Simulado aqui: o primeiro INSERT em
    // `registrations` colide (SQLSTATE 23000), a transação volta inteira e a
    // segunda tentativa decide de novo.
    $app = rsub_boot();
    $pdo = rsub_pdo();
    $fired = 0;
    $define = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $pdo->{$define}('rsub_race', static function () use (&$fired): int {
        return $fired++ === 0 ? 1 : 0;
    }, 0);
    $pdo->exec("CREATE TRIGGER rsub_race BEFORE INSERT ON registrations WHEN rsub_race() = 1
        BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: registrations.identity_key'); END");

    $res = reg_post($app, rsub_ana());

    check_same(2, $fired, 'a primeira tentativa colidiu, a segunda decidiu de novo');
    check_same(['status' => 200, 'body' => ['status' => 'success', 'code' => 'check_email', 'message' => 'Recebido.']], $res);
    check_same(0, rsub_count('form_submissions'));
    check_same(1, rsub_count('registrations'));
    check_same(1, count(reg_mails()));
});

test('arquivo de quem não vira inscrição (já inscrito, esgotado, limite) não fica no disco', function () {
    $root = sys_get_temp_dir() . '/velk-rsub-' . bin2hex(random_bytes(6));
    mkdir($root . '/uploads', 0775, true);
    mkdir($root . '/tmp', 0775, true);

    $app = rsub_boot([], ['fields' => [
        ['name' => 'nome', 'type' => 'text', 'required' => true],
        ['name' => 'email', 'type' => 'email', 'required' => true],
        ['name' => 'cv', 'type' => 'file'],
    ]]);
    $env = new ReflectionProperty(Config::class, 'env');
    $paths = $env->getValue($app->config);
    $paths['paths']['form_uploads'] = $root . '/uploads';
    $env->setValue($app->config, $paths);

    reg_post($app, rsub_ana(), true, rsub_pdf($root, 'cv'));            // vira inscrição: o arquivo fica
    reg_post($app, rsub_ana(), true, rsub_pdf($root, 'cv'));            // já inscrita
    rsub_target(static function (RegistrationSettings $t): void { $t->capacity = 1; });
    $full = reg_post($app, rsub_bia(), true, rsub_pdf($root, 'cv'));     // esgotado
    RegistrationService::$rateLimiter = static fn(): bool => false;
    $limited = reg_post($app, ['nome' => 'Cris', 'email' => 'cris@x.dev'], true, rsub_pdf($root, 'cv'));

    $left = rsub_files($root . '/uploads');
    $stored = json_decode((string) $app->db->fetchColumn('SELECT data FROM registrations'), true);
    rsub_rm($root);

    check_same('registration_full', $full['body']['code']);
    check_same('rate_limited', $limited['body']['code']);
    check_same([$stored['cv']['path']], $left, 'só o arquivo da inscrição gravada');
});

test('idioma da inscrição: o prefixo do Referer do mesmo host; sem prefixo válido, o padrão', function () {
    // O `POST /forms/{id}` não passa pelo FrontRouter, que é quem lê o
    // prefixo do idioma: `i18n->current()` aqui seria sempre o padrão (ou o
    // `?lang=` de prévia). A página de onde o formulário saiu é o Referer.
    $cases = [
        'prefixo en'                => ['https://site.com/en/workshop', 'en'],
        'home do idioma'            => ['https://site.com/en', 'en'],
        'sem prefixo'               => ['https://site.com/workshop', 'pt-BR'],
        'prefixo inexistente'       => ['https://site.com/xx/workshop', 'pt-BR'],
        'idioma desligado'          => ['https://site.com/es/workshop', 'pt-BR'],
        'parece prefixo, não é'     => ['https://site.com/english/workshop', 'pt-BR'],
        'outro host'                => ['https://outro.com/en/workshop', 'pt-BR'],
        'sem Referer'               => ['', 'pt-BR'],
    ];
    foreach ($cases as $case => [$referer, $locale]) {
        $app = rsub_boot();
        reg_i18n($app);
        $res = reg_post($app, rsub_ana(), true, [], ['HTTP_REFERER' => $referer]);
        check_same(200, $res['status'], $case);
        check_same($locale, rsub_rows()[0]['locale'], $case);
    }

    // `?lang=` de prévia não decide o idioma da inscrição: é ferramenta de
    // autoria, e a página que a pessoa via é a do Referer.
    $app = rsub_boot();
    reg_i18n($app);
    (new ReflectionProperty(\Velk\I18n::class, 'activeLanguage'))->setValue($app->i18n, 'en');
    reg_post($app, rsub_ana());
    check_same('pt-BR', rsub_rows()[0]['locale'], 'o idioma do request não vale, só o do Referer');

    // Instalação num subdiretório: o base path sai antes de procurar o prefixo.
    $app = rsub_boot();
    reg_i18n($app);
    $app->basePath = '/velk';
    reg_post($app, rsub_ana(), true, [], ['HTTP_REFERER' => 'https://site.com/velk/en/workshop']);
    check_same('en', rsub_rows()[0]['locale'], 'subdiretório');

    // i18n desligado: sempre o padrão, sem nem consultar `languages`.
    $app = rsub_boot();
    reg_post($app, rsub_ana(), true, [], ['HTTP_REFERER' => 'https://site.com/en/workshop']);
    check_same('pt-BR', rsub_rows()[0]['locale'], 'i18n desligado');
});

test('e-mail com mais de 255 caracteres: max_length (max 255), nada gravado — não um 500', function () {
    // 256–320 caracteres passam no FILTER_VALIDATE_EMAIL e no `maxlength`
    // padrão (1000), mas não cabem em `registrations.email` (VARCHAR(255)):
    // no MySQL estrito o INSERT estourava, e a pessoa via um erro 500.
    // O filtro do PHP conta um par escapado (`\a`) de uma parte local entre
    // aspas como UM caractere, então o endereço passa de 255 bytes sem
    // passar do teto dele.
    $app = rsub_boot();
    $domain = str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 58) . '.dev';
    $long = '"' . str_repeat('\\a', 40) . '"@' . $domain;
    check(strlen($long) === 273 && filter_var($long, FILTER_VALIDATE_EMAIL) !== false, 'o caso: e-mail válido e longo');

    $res = reg_post($app, rsub_ana(['email' => $long]));
    check_same(422, $res['status']);
    check_same('validation_failed', $res['body']['code']);
    check_same(['code' => 'max_length', 'params' => ['max' => 255]], $res['body']['errors']['email']);
    check_same(0, rsub_count('registrations'));
    check_same([], reg_mails());

    // Exatamente 255 cabe.
    $edge = '"' . str_repeat('\\a', 31) . '"@' . $domain;
    check_same(255, strlen($edge));
    check(filter_var($edge, FILTER_VALIDATE_EMAIL) !== false, 'o limite: válido');
    check_same(200, reg_post($app, rsub_ana(['email' => $edge]))['status']);
    check_same(1, rsub_count('registrations'));

    // Formulário comum: o teto é só da inscrição — o `maxlength` de sempre vale.
    $app = rsub_boot();
    $site = new ReflectionProperty(Config::class, 'site');
    $values = $site->getValue($app->config);
    unset($values['forms']['workshop']['registration']);
    $site->setValue($app->config, $values);
    $res = reg_post($app, rsub_ana(['email' => $long]));
    check_same(200, $res['status'], 'formulário comum aceita como antes');
});

test('honeypot com keep_spam: inscrição BLOQUEADA, com respostas e rastreamento; não ocupa vaga nem conta', function () {
    $app = rsub_boot(['webhook' => 'rsub_reg_hook'], ['keep_spam' => true, 'webhook' => 'rsub_form_hook']);
    rsub_target(static function (RegistrationSettings $t): void { $t->capacity = 1; });

    $res = reg_post($app, rsub_ana(['_hp' => 'x']));
    check_same(['status' => 200, 'body' => ['status' => 'success', 'code' => 'check_email', 'message' => 'Recebido.']], $res, 'a mesma mentira de sempre');

    check_same(0, rsub_count('form_submissions'), 'o spam do formulário de inscrição vai para registrations');
    $rows = rsub_rows();
    check_same(1, count($rows));
    $r = $rows[0];
    check_same('honeypot', $r['blocked_by']);
    check_same('pending', $r['status']);
    check_same(null, $r['active']);
    check_same(null, $r['hold_until']);
    check_same('ana@x.dev', $r['email']);
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], json_decode($r['data'], true));
    check_same('203.0.113.7', $r['ip']);
    check_same([], reg_mails(), 'nenhum e-mail à pessoa');
    check_same(null, $r['email_status'], 'nem à equipe');
    check_same([], $GLOBALS['rsub_reg_calls'], 'nem registration.webhook');
    check_same([], $GLOBALS['rsub_form_calls'], 'nem o webhook do formulário');

    check_same(0, Registration::seatsTaken('workshop'));
    check_same(['pending' => 0, 'confirmed' => 0, 'cancelled' => 0], Registration::countByStatus('workshop'));
    check_same(1, Registration::countSpam('workshop'));
    check_same(1, registration_state('workshop')['remaining'], 'a vaga continua livre');

    // A pessoa de verdade com o mesmo e-mail entra normalmente (a bloqueada não segura a identidade).
    check_same('check_email', reg_post($app, rsub_ana())['body']['code']);
    check_same(2, rsub_count('registrations'));
    check_same(1, Registration::seatsTaken('workshop'));
});

test('Turnstile com keep_spam: inscrição bloqueada e erro honesto; sem e-mail, string vazia', function () {
    $old = [$_ENV['TURNSTILE_SITE_KEY'] ?? null, $_ENV['TURNSTILE_SECRET_KEY'] ?? null];
    $_ENV['TURNSTILE_SITE_KEY'] = 'site';
    $_ENV['TURNSTILE_SECRET_KEY'] = 'secret';
    try {
        $app = rsub_boot([], ['keep_spam' => true]);
        // Sem token do widget: reprovado sem tocar na rede.
        check_same(rsub_full('captcha_failed'), reg_post($app, ['nome' => 'Ana']));
        check_same(rsub_full('captcha_failed'), reg_post($app, ['nome' => 'Bia', 'email' => str_repeat('a', 300) . '@x.dev']));
    } finally {
        foreach (['TURNSTILE_SITE_KEY', 'TURNSTILE_SECRET_KEY'] as $i => $key) {
            if ($old[$i] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $old[$i];
            }
        }
    }

    check_same(0, rsub_count('form_submissions'));
    $rows = rsub_rows();
    check_same(['turnstile', 'turnstile'], array_column($rows, 'blocked_by'));
    check_same(['', ''], array_column($rows, 'email'), 'sem e-mail, ou grande demais para a coluna: vazio');
    check_same(['', ''], array_column($rows, 'identity_key'));
    check_same(['nome' => 'Ana', 'email' => ''], json_decode($rows[0]['data'], true), 'o que chegou, como chegou');
    check_same(0, Registration::seatsTaken('workshop'));
    check_same(2, Registration::countSpam('workshop'));
    check_same([], reg_mails());
});

test('spam de formulário de inscrição sem keep_spam: nada gravado em lugar nenhum', function () {
    $app = rsub_boot();
    reg_post($app, rsub_ana(['_hp' => 'x']));
    check_same(0, rsub_count('registrations'));
    check_same(0, rsub_count('form_submissions'));
});
