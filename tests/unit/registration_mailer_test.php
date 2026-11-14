<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

use Velk\App;
use Velk\Config;
use Velk\Models\Registration;
use Velk\Services\RegistrationMailer;

/** Envia `$kind` para uma inscrição recém-criada; devolve [resultado, inscrição relida, token]. */
function rmail_send(string $kind = 'confirm', string $email = 'ana@x.dev', ?string $locale = null): array
{
    $app = App::instance();
    $token = Registration::newToken();
    $r = Registration::create([
        'form_id' => 'workshop', 'data' => ['nome' => 'Ana', 'email' => $email],
        'email' => $email, 'member_id' => null, 'status' => Registration::PENDING,
        'locale' => $locale, 'hold_until' => null, 'token' => $token,
    ]);
    $form = $app->config->site('forms.workshop');
    $reg = $app->config->formRegistration('workshop');
    // Os `values` do modelo são as respostas gravadas na inscrição.
    $ok = RegistrationMailer::send($r, $kind, $token, 'workshop', $form, $reg);
    return [$ok, Registration::find($r->id), $token];
}

test('assunto = <title>, entidades decodificadas', fn() => check_same(
    'Confirme & vá',
    RegistrationMailer::subjectFrom("<html><title>\n Confirme &amp;   vá </title>", 'X')
));

test('assunto: tags dentro do title saem', fn() => check_same(
    'Olá Ana',
    RegistrationMailer::subjectFrom('<title>Olá <b>Ana</b></title>', 'X')
));

test('sem <title>: o label do formulário', function () {
    check_same('Workshop', RegistrationMailer::subjectFrom('<p>oi</p>', 'Workshop'));
    check_same('Workshop', RegistrationMailer::subjectFrom('<title>  </title>', 'Workshop'));
});

test('confirm: modelo do tema, link absoluto com o token', function () {
    reg_boot();
    [$ok, $r, $t] = rmail_send('confirm');
    check_same(true, $ok);
    $m = reg_mails();
    check_same(1, count($m));
    check_same('ana@x.dev', $m[0]['to']);
    check_same('CONFIRM Workshop', $m[0]['subject']);
    check(str_contains($m[0]['html'], absolute_path_url('/registration/' . $t)), 'link absoluto com o token');
    check_same('sent', $r->personEmailStatus);
    check_same(null, $r->personEmailError);
    check($r->personEmailAt !== null, 'person_email_at gravado');
    check_same(null, $r->emailStatus, 'o aviso à equipe é outra coluna');
});

test('modelo recebe registration, values, form e site', function () {
    reg_boot();
    $dir = App::instance()->config->path('theme') . '/emails/registration';
    file_put_contents("$dir/confirm.php", '<title>t</title><?= $registration["status"] ?>|<?= $values["nome"] ?>|<?= $form["label"] ?>|<?= $site ?>');
    rmail_send('confirm');
    check_same('<title>t</title>pending|Ana|Workshop|', reg_mails()[0]['html']);
});

test('opcional ausente: false, nada enviado, nada registrado', function () {
    reg_boot();
    unlink(App::instance()->config->path('theme') . '/emails/registration/cancelled.php');
    [$ok, $r] = rmail_send('cancelled');
    check_same(false, $ok);
    check_same(0, count(reg_mails()));
    check_same(null, $r->personEmailStatus);
    check_same(null, $r->personEmailAt);
});

test('opcional presente (confirmed) sai', function () {
    reg_boot();
    [$ok, $r] = rmail_send('confirmed');
    check_same(true, $ok);
    check_same('CONFIRMED Workshop', reg_mails()[0]['subject']);
});

test('obrigatório ausente: falha registrada com o nome do arquivo', function () {
    reg_boot();
    unlink(App::instance()->config->path('theme') . '/emails/registration/confirm.php');
    [$ok, $r] = rmail_send('confirm');
    check_same(false, $ok);
    check_same(0, count(reg_mails()));
    check_same('failed', $r->personEmailStatus);
    check(str_contains((string) $r->personEmailError, 'confirm.php'), 'erro cita confirm.php');
});

test('kind desconhecido: falha, sem enviar', function () {
    reg_boot();
    [$ok, $r] = rmail_send('xyz');
    check_same(false, $ok);
    check_same(0, count(reg_mails()));
});

test('transporte lança: falha registrada com a mensagem', function () {
    reg_boot();
    RegistrationMailer::$transport = function (string $to, string $subject, string $html): void {
        throw new RuntimeException('SMTP caiu');
    };
    [$ok, $r] = rmail_send('confirm');
    check_same(false, $ok);
    check_same('failed', $r->personEmailStatus);
    check_same('SMTP caiu', $r->personEmailError);
});

test('erro no modelo (exceção ao renderizar): falha registrada', function () {
    reg_boot();
    file_put_contents(App::instance()->config->path('theme') . '/emails/registration/confirm.php', '<?php throw new RuntimeException("boom");');
    [$ok, $r] = rmail_send('confirm');
    check_same(false, $ok);
    check_same('failed', $r->personEmailStatus);
    check(str_contains((string) $r->personEmailError, 'boom'));
});

test('pasta de e-mails vem de registration.emails', function () {
    $app = reg_boot(['emails' => 'outra']);
    $dir = $app->config->path('theme') . '/emails/outra';
    mkdir($dir, 0777, true);
    file_put_contents("$dir/confirm.php", '<title>OUTRA</title>');
    register_shutdown_function(static function () use ($dir): void { @unlink("$dir/confirm.php"); @rmdir($dir); });
    rmail_send('confirm');
    check_same('OUTRA', reg_mails()[0]['subject']);
});

test('renderiza no idioma da inscrição e restaura o idioma', function () {
    $app = reg_boot();
    $dir = $app->config->path('theme') . '/emails/registration';
    file_put_contents("$dir/confirm.php", '<title>x</title><?= $GLOBALS["__lang_seen"] = \Velk\App::instance()->i18n->current() ?>');
    $before = $app->i18n->current();
    rmail_send('confirm', 'ana@x.dev', 'en');
    check_same('en', $GLOBALS['__lang_seen']);
    check_same($before, $app->i18n->current());
});

test('idioma restaurado mesmo quando o modelo lança', function () {
    $app = reg_boot();
    file_put_contents($app->config->path('theme') . '/emails/registration/confirm.php', '<?php throw new RuntimeException("x");');
    $before = $app->i18n->current();
    rmail_send('confirm', 'ana@x.dev', 'en');
    check_same($before, $app->i18n->current());
});

test('hasTemplate: mesma pasta do send(); tipo desconhecido nunca vira caminho', function () {
    reg_boot();
    $app = App::instance();
    $reg = $app->config->formRegistration('workshop');
    check_same(true, RegistrationMailer::hasTemplate($reg, 'already'));
    unlink($app->config->path('theme') . '/emails/registration/already.php');
    check_same(false, RegistrationMailer::hasTemplate($reg, 'already'));
    check_same(false, RegistrationMailer::hasTemplate(['emails' => 'outra'] + $reg, 'confirm'), 'a pasta vem do reg');
    check_same(false, RegistrationMailer::hasTemplate($reg, '../registration/confirm'));
});

test('link do e-mail: rota fixa, sem prefixo de idioma, mesmo com a inscrição em outro idioma', function () {
    // O mailer põe o idioma da inscrição no ar para renderizar o modelo; um
    // link montado com `url()` herdaria o prefixo (`/en/registration/…`), e
    // essa rota não existe em idioma nenhum — o link do e-mail daria 404.
    $app = reg_boot();
    reg_i18n($app);
    [$ok, , $t] = rmail_send('confirm', 'ana@x.dev', 'en');
    check_same(true, $ok);

    check(preg_match('#href="([^"]+)"#', reg_mails()[0]['html'], $m) === 1, 'link no e-mail');
    $link = html_entity_decode($m[1]);
    check_same('https://site.com/registration/' . $t, $link);

    // E o GET nele resolve, pela mesma rota que o App registra (uma só, sem
    // idioma): abre e manda para a página NO idioma da inscrição.
    $router = new \Velk\Router();
    $router->get('/registration/{token}', [\Velk\RegistrationController::class, 'open']);
    $res = $router->dispatch(new \Velk\Request('GET', (string) parse_url($link, PHP_URL_PATH), [], [], [], [
        'REQUEST_METHOD' => 'GET',
        'HTTP_HOST' => 'site.com',
    ], []));
    check_same(302, $res->getStatus());
    check_same('/en/workshop', $res->getHeader('Location'));

    // Instalação num subdiretório: o base path entra, o idioma não.
    $app->basePath = '/velk';
    rmail_send('confirm', 'bia@x.dev', 'en');
    $mails = reg_mails();
    check(str_contains($mails[1]['html'], 'href="https://site.com/velk/registration/'), 'base path sem idioma');
});
