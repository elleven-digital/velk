<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

use Velk\Admin\Controllers\FormController;
use Velk\App;
use Velk\Auth;
use Velk\Commands\Forms;
use Velk\Config;
use Velk\Models\Registration;
use Velk\Request;
use Velk\Response;
use Velk\Services\RegistrationService;

/**
 * O CSV de um formulário com `registration`: as linhas vêm de
 * `registrations` (o formulário não grava nada em `form_submissions`), com
 * três colunas de situação depois das de sempre, lidas da própria inscrição.
 * Só confirmadas por padrão; `pending=1` (painel) / `--pending` (CLI) inclui
 * as pendentes; cancelada e spam nunca saem.
 *
 * Formulário de mensagem: nada muda — o arquivo sai de `form_submissions`,
 * byte a byte como antes (os `form_export_*_test.php` cobrem as regras do
 * `FormCsv`; aqui se confere o caminho inteiro, painel e CLI).
 *
 * Cenário: Ana confirmada, Bia pendente, Caio cancelado, tudo pelo
 * formulário público, com relógio fixo.
 */

/** Painel com um admin logado e as views do core, sobre o boot de inscrição. */
function rexp_admin(App $app): App
{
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

/** A inscrição ativa de `$email` no `workshop`. */
function rexp_reg(string $email): Registration
{
    $r = Registration::findActive('workshop', Registration::identityKey($email));
    check($r !== null, "inscrição ativa de {$email}");
    return $r;
}

/**
 * @param array<string,mixed> $registration sobrescreve `forms.workshop.registration`
 * @param array<string,mixed> $extra        chaves extras de `forms.workshop`
 */
function rexp_boot(array $registration = [], array $extra = []): App
{
    $app = rexp_admin(reg_boot($registration, $extra));

    reg_now('2026-12-01 10:00:00');
    foreach ([['Ana', 'ana@x.dev'], ['Bia', 'bia@x.dev'], ['Caio', 'caio@x.dev']] as [$nome, $email]) {
        reg_post($app, ['nome' => $nome, 'email' => $email]);
    }
    reg_now('2026-12-02 11:00:00');
    rexp_reg('ana@x.dev')->confirm();
    reg_now('2026-12-03 12:00:00');
    rexp_reg('caio@x.dev')->cancel('admin');
    return $app;
}

/** @return list<list<string>> */
function rexp_rows(string $csv): array
{
    $csv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
    $rows = [];
    foreach (explode("\n", rtrim($csv, "\n")) as $line) {
        $rows[] = str_getcsv($line, ';', '"', '');
    }
    return $rows;
}

/** O arquivo do painel, cru (com BOM). @param array<string,mixed> $query */
function rexp_panel_raw(array $query = []): string
{
    $request = new Request('GET', '/admin/forms/workshop/export', $query, [], [], [], []);
    $res = (new FormController())->export($request, ['id' => 'workshop']);
    check_same(200, $res->getStatus(), 'a exportação responde 200');
    $streamer = (new ReflectionProperty(Response::class, 'streamer'))->getValue($res);
    ob_start();
    $streamer();
    return (string) ob_get_clean();
}

/** @param array<string,mixed> $query @return list<list<string>> */
function rexp_panel(array $query = []): array
{
    return rexp_rows(rexp_panel_raw($query));
}

/**
 * O CLI (`Forms::export`), em memória.
 *
 * @param array<string,string|bool> $flags
 * @return array{0:int, 1:string, 2:string} código, stdout, stderr
 */
function rexp_cli(array $flags = []): array
{
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');
    $code = Forms::export(App::instance(), 'workshop', $flags, $out, $err);
    rewind($out);
    rewind($err);
    return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
}

test('csv de inscrição: três colunas de situação depois das do formulário, só confirmadas', function () {
    rexp_boot();
    $rows = rexp_panel();

    check_same(['nome', 'email', 'registration_status', 'registration_confirmed_at', 'registration_cancelled_at'], $rows[0]);
    check_same(2, count($rows), 'cabeçalho + só a confirmada');
    check_same(['Ana', 'ana@x.dev', 'confirmed', '2026-12-02 11:00:00', ''], $rows[1]);
});

test('csv de inscrição: as linhas vêm de `registrations` — form_submissions vazia não importa', function () {
    $app = rexp_boot();
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM form_submissions'), 'o formulário de inscrição não grava envio');
    check_same(['ana@x.dev'], array_column(array_slice(rexp_panel(), 1), 1));
});

test('csv de inscrição: pending=1 inclui as pendentes e continua sem as canceladas', function () {
    rexp_boot();
    $rows = rexp_panel(['pending' => '1']);

    check_same(3, count($rows), 'cabeçalho + confirmada + pendente');
    $byEmail = array_column(array_slice($rows, 1), null, 1);
    check_same('pending', $byEmail['bia@x.dev'][2]);
    check_same('', $byEmail['bia@x.dev'][3]);
    check(!isset($byEmail['caio@x.dev']), 'cancelada fica de fora');
});

test('csv de inscrição: cols explícito escolhe; o grupo @registration traz as três colunas', function () {
    rexp_boot();
    $rows = rexp_panel(['p' => '1', 'cols' => ['email', '@registration']]);
    check_same(['email', 'registration_status', 'registration_confirmed_at', 'registration_cancelled_at'], $rows[0]);

    $rows = rexp_panel(['p' => '1', 'cols' => ['email']]);
    check_same(['email'], $rows[0], 'sem o grupo, sem a situação');
});

test('csv de inscrição: @meta e @params leem o rastreamento da própria inscrição', function () {
    $app = rexp_boot();
    $ana = rexp_reg('ana@x.dev');
    $app->db->update('registrations', ['params' => json_encode(['utm_source' => 'google'])], ['id' => $ana->id]);
    $ana->markEmail('sent', null, 'equipe@x.dev');

    $rows = rexp_panel(['p' => '1', 'cols' => ['email', '@meta', '@params']]);
    $head = $rows[0];
    $line = array_combine($head, $rows[1]);
    check_same('ana@x.dev', $line['email']);
    check_same((string) $ana->id, $line['ID'], 'id da inscrição');
    check_same('2026-12-01 10:00:00', $line['Date'], 'created_at da inscrição');
    check_same((string) $ana->ip, $line['IP']);
    check_same('https://site.com/workshop', $line['Referrer']);
    check_same('sent', $line['Email status'], 'o aviso à equipe, não o e-mail à pessoa');
    check_same('equipe@x.dev', $line['Sent to']);
    check_same('google', $line['utm_source']);
});

test('csv de inscrição: cancelada nunca sai, nem com pending=1', function () {
    rexp_boot();
    rexp_reg('ana@x.dev')->cancel('self');
    $emails = array_column(array_slice(rexp_panel(['pending' => '1']), 1), 1);
    check_same(['bia@x.dev'], $emails, 'só a pendente sobra');
});

test('csv de inscrição: spam nunca sai — nem a bloqueada pelo antispam, nem a marcada pela equipe', function () {
    $app = rexp_boot([], ['keep_spam' => true]);
    // Honeypot com keep_spam: uma inscrição bloqueada, com respostas.
    reg_post($app, ['nome' => 'Bot', 'email' => 'bot@x.dev', '_hp' => 'x']);
    check_same(1, Registration::countSpam('workshop'), 'o antispam guardou uma');
    // A equipe manda a confirmada (Ana) para o spam: cancela e bloqueia.
    RegistrationService::markSpam(rexp_reg('ana@x.dev'));
    check_same(2, Registration::countSpam('workshop'));

    check_same(1, count(rexp_panel()), 'sem confirmada nenhuma: só o cabeçalho');
    check_same(['bia@x.dev'], array_column(array_slice(rexp_panel(['pending' => '1']), 1), 1), 'só a pendente');
    [$code, $csv] = rexp_cli(['pending' => true]);
    check_same(0, $code);
    check_same(['bia@x.dev'], array_column(array_slice(rexp_rows($csv), 1), 1), 'o CLI recorta igual');
});

test('csv de inscrição: o CLI usa as mesmas colunas e o mesmo recorte; --pending inclui pendentes', function () {
    rexp_boot();

    [$code, $csv, $err] = rexp_cli();
    check_same(0, $code, $err);
    check_same(rexp_panel_raw(), $csv, 'o mesmo arquivo do painel, byte a byte');
    $rows = rexp_rows($csv);
    check_same(['nome', 'email', 'registration_status', 'registration_confirmed_at', 'registration_cancelled_at'], $rows[0]);
    check_same(2, count($rows));

    [$code, $csv] = rexp_cli(['pending' => true]);
    check_same(0, $code);
    check_same(rexp_panel_raw(['pending' => '1']), $csv, '--pending = pending=1');
    check_same(3, count(rexp_rows($csv)));
});

test('csv de inscrição: o recorte de datas vale para as inscrições', function () {
    $app = rexp_boot();
    reg_now('2026-12-10 09:00:00');
    reg_post($app, ['nome' => 'Duda', 'email' => 'duda@x.dev']);
    rexp_reg('duda@x.dev')->confirm();

    check_same(['duda@x.dev', 'ana@x.dev'], array_column(array_slice(rexp_panel(), 1), 1), 'mais nova primeiro');
    check_same(['duda@x.dev'], array_column(array_slice(rexp_panel(['date_from' => '2026-12-05']), 1), 1));
    [, $csv] = rexp_cli(['to' => '2026-12-05']);
    check_same(['ana@x.dev'], array_column(array_slice(rexp_rows($csv), 1), 1));
});

test('csv de formulário de mensagem: sai de form_submissions, igual a antes, painel e CLI', function () {
    $app = reg_boot();
    // O mesmo `workshop`, declarado como formulário de mensagem.
    $cfg = new ReflectionProperty(Config::class, 'site');
    $site = $cfg->getValue($app->config);
    unset($site['forms']['workshop']['registration']);
    $cfg->setValue($app->config, $site);
    rexp_admin($app);

    reg_now('2026-12-01 10:00:00');
    reg_post($app, ['nome' => 'Ana', 'email' => 'ana@x.dev']);
    reg_post($app, ['nome' => '=Bia', 'email' => 'bia@x.dev']);
    check_same(2, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM form_submissions'));
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM registrations'), 'formulário comum não cria inscrição');
    // Uma inscrição perdida no mesmo form_id (de quando o formulário era de
    // inscrição) não entra: o formulário de mensagem só lê form_submissions.
    Registration::create([
        'form_id' => 'workshop', 'email' => 'velha@x.dev', 'status' => Registration::CONFIRMED,
        'token' => Registration::newToken(), 'data' => ['nome' => 'Velha', 'email' => 'velha@x.dev'],
    ]);

    $cols = \Velk\Services\FormCsv::columns($site['forms']['workshop'], fn(string $k): string => $k, $app->config->formHasRegistration('workshop'));
    check(!in_array('registration_status', array_column($cols, 'key'), true), 'sem colunas de situação');

    // Os bytes exatos: BOM, cabeçalho, mais novo primeiro, anti-fórmula.
    $expected = "\xEF\xBB\xBFnome;email\n'=Bia;bia@x.dev\nAna;ana@x.dev\n";
    check_same($expected, rexp_panel_raw());
    [$code, $csv, $err] = rexp_cli();
    check_same(0, $code, $err);
    check_same($expected, $csv);
    [, $csv] = rexp_cli(['pending' => true]);
    check_same($expected, $csv, '--pending não muda nada num formulário de mensagem');
    check_same($expected, rexp_panel_raw(['pending' => '1']), 'nem pending=1');

    // @registration não existe aqui: o painel descarta em silêncio, o CLI aceita
    // a chave de grupo (é conhecida) e não acrescenta coluna.
    check_same("\xEF\xBB\xBFemail\nbia@x.dev\nana@x.dev\n", rexp_panel_raw(['p' => '1', 'cols' => ['email', '@registration']]));
});

test('csv de inscrição: o bloco Exportar da tela traz o grupo de situação e a opção de pendentes', function () {
    rexp_boot();
    $request = new Request('GET', '/admin/forms/workshop', [], [], [], [], []);
    $html = (new FormController())->show($request, ['id' => 'workshop'])->getBody();

    check(str_contains($html, '<input type="checkbox" name="cols[]" value="@registration" checked>'), 'grupo de situação marcado');
    check(str_contains($html, '<input type="checkbox" name="pending" value="1">'), 'opção de incluir pendentes, desmarcada');
});
