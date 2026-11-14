<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

use Velk\App;
use Velk\Config;
use Velk\Models\FormSubmission;
use Velk\Models\Registration;

/**
 * As duas retenções de inscrição, ambas com o relógio do PHP — rodam em
 * SQLite:
 *
 *   - `Registration::cleanup()` (`bin/velk cleanup:registrations`): apaga,
 *     com os arquivos, canceladas há mais de N dias e pendentes criadas há
 *     mais de N dias; nunca confirmadas, nunca bloqueadas; sem webhook.
 *   - `Registration::cleanupBlocked()` (`bin/velk cleanup:spam-submissions`,
 *     junto com os envios bloqueados): apaga, com os arquivos, as bloqueadas
 *     criadas há mais de N dias, seja qual for a situação.
 *
 * Inscrição não tem envio irmão: um formulário de inscrição não grava nada
 * em `form_submissions`, e nenhuma limpeza de inscrição toca lá.
 */

/** Uma pasta de uploads só deste teste, apontada em `paths.form_uploads`. */
function rcl_uploads(App $app): string
{
    $uploads = sys_get_temp_dir() . '/velk-rcl-uploads-' . bin2hex(random_bytes(6));
    mkdir($uploads . '/workshop', 0777, true);
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['form_uploads'] = $uploads;
    $env->setValue($app->config, $values);
    register_shutdown_function(static function () use ($uploads): void {
        foreach (glob($uploads . '/workshop/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($uploads . '/workshop');
        @rmdir($uploads);
    });
    return $uploads;
}

/**
 * Uma inscrição com datas dadas, gravada direto na tabela. `$file`: o nome
 * de um anexo em `<uploads>/workshop/`, criado no disco e referenciado em
 * `data` como o upload de verdade grava.
 */
function rcl_make(
    string $email,
    string $status,
    string $createdAt,
    ?string $cancelledAt = null,
    ?string $confirmedAt = null,
    ?string $blockedBy = null,
    ?string $file = null,
    ?string $updatedAt = null,
    ?string $holdUntil = null,
): Registration {
    $data = ['nome' => 'X', 'email' => $email];
    if ($file !== null) {
        $base = (string) App::instance()->config->path('form_uploads');
        file_put_contents($base . '/workshop/' . $file, 'pdf');
        $data['cv'] = ['_file' => true, 'path' => 'workshop/' . $file, 'name' => $file, 'mime' => 'application/pdf', 'size' => 3];
    }
    $id = App::instance()->db->insert('registrations', [
        'form_id' => 'workshop', 'blocked_by' => $blockedBy, 'data' => json_encode($data),
        'email' => $email, 'identity_key' => Registration::identityKey($email),
        'status' => $status, 'active' => $status === 'cancelled' || $blockedBy !== null ? null : 1,
        'token_hash' => Registration::hashToken(Registration::newToken()),
        'created_at' => $createdAt, 'updated_at' => $updatedAt ?? $createdAt,
        'cancelled_at' => $cancelledAt, 'confirmed_at' => $confirmedAt, 'hold_until' => $holdUntil,
    ]);
    return Registration::find((int) $id);
}

test('cleanup: apaga cancelada e pendente velhas; mantém confirmada velha, pendente nova e cancelada há pouco', function () {
    reg_boot();
    reg_now('2026-12-31 12:00:00');
    $oldCancelled = rcl_make('a@x.dev', 'cancelled', '2026-10-01 00:00:00', '2026-11-01 00:00:00');
    $oldPending = rcl_make('b@x.dev', 'pending', '2026-10-01 00:00:00');
    $oldConfirmed = rcl_make('c@x.dev', 'confirmed', '2026-01-01 00:00:00', null, '2026-01-02 00:00:00');
    $newPending = rcl_make('d@x.dev', 'pending', '2026-12-20 00:00:00');
    // Cancelada há pouco: created_at antigo não conta, vale cancelled_at.
    $newCancelled = rcl_make('e@x.dev', 'cancelled', '2026-01-01 00:00:00', '2026-12-25 00:00:00');

    check_same(2, Registration::cleanup(30), 'devolve quantas apagou');

    check(Registration::find($oldCancelled->id) === null, 'cancelada velha some');
    check(Registration::find($oldPending->id) === null, 'pendente velha some');
    foreach ([$oldConfirmed, $newPending, $newCancelled] as $keep) {
        check(Registration::find($keep->id) !== null, 'fica: ' . $keep->email);
    }
});

test('cleanup: nada a apagar devolve 0 e a fronteira é estrita (exatamente N dias fica)', function () {
    reg_boot();
    reg_now('2026-12-31 12:00:00');
    $edge = rcl_make('a@x.dev', 'pending', '2026-12-01 12:00:00');
    check_same(0, Registration::cleanup(30));
    check(Registration::find($edge->id) !== null);
    reg_now('2026-12-31 12:00:01');
    check_same(1, Registration::cleanup(30));
});

test('cleanup: a inscrição sai com os arquivos; a que fica guarda os dela', function () {
    $app = reg_boot();
    $uploads = rcl_uploads($app);
    reg_now('2026-12-31 12:00:00');
    $old = rcl_make('a@x.dev', 'cancelled', '2026-09-01 00:00:00', '2026-09-02 00:00:00', null, null, 'velho.pdf');
    $kept = rcl_make('b@x.dev', 'confirmed', '2026-09-01 00:00:00', null, '2026-09-02 00:00:00', null, 'fica.pdf');

    check_same(1, Registration::cleanup(30));
    check(Registration::find($old->id) === null);
    check(!is_file($uploads . '/workshop/velho.pdf'), 'o anexo da apagada sai do disco');
    check(is_file($uploads . '/workshop/fica.pdf'), 'o da confirmada fica');
});

test('cleanup: bloqueada não é assunto dele, por mais velha que seja', function () {
    reg_boot();
    reg_now('2026-12-31 12:00:00');
    $spamPending = rcl_make('bot@x.dev', 'pending', '2026-01-01 00:00:00', null, null, 'honeypot');
    $spamCancelled = rcl_make('ana@x.dev', 'cancelled', '2026-01-01 00:00:00', '2026-01-02 00:00:00', null, 'manual');

    check_same(0, Registration::cleanup(30));
    check(Registration::find($spamPending->id) !== null);
    check(Registration::find($spamCancelled->id) !== null);
});

test('cleanup: nunca toca em form_submissions', function () {
    $app = reg_boot();
    reg_now('2026-12-31 12:00:00');
    $sid = $app->db->insert('form_submissions', [
        'form_id' => 'workshop', 'data' => json_encode(['email' => 'a@x.dev']), 'created_at' => '2026-01-01 00:00:00',
    ]);
    rcl_make('a@x.dev', 'cancelled', '2026-01-01 00:00:00', '2026-01-02 00:00:00');
    rcl_make('a@x.dev', 'pending', '2026-01-03 00:00:00', null, null, 'honeypot');

    check_same(1, Registration::cleanup(30));
    check_same(1, Registration::cleanupBlocked(30));
    check(FormSubmission::find((int) $sid) !== null, 'o envio de mesmo form_id continua lá');
});

test('cleanupBlocked: apaga as bloqueadas velhas com os arquivos; deixa as recentes e as não bloqueadas', function () {
    $app = reg_boot();
    $uploads = rcl_uploads($app);
    reg_now('2026-12-31 12:00:00');
    // Bloqueadas velhas: pelo antispam (pendente, sem e-mail) e pela equipe
    // (cancelada ao ir para o spam) — situação não importa.
    $oldBot = rcl_make('', 'pending', '2026-11-01 00:00:00', null, null, 'turnstile', 'bot.pdf');
    $oldManual = rcl_make('ana@x.dev', 'cancelled', '2026-11-01 00:00:00', '2026-11-02 00:00:00', null, 'manual');
    // Bloqueada recente: ainda dentro da retenção do spam.
    $newBot = rcl_make('bot@x.dev', 'pending', '2026-12-20 00:00:00', null, null, 'honeypot', 'recente.pdf');
    // Não bloqueadas e velhas: não são spam — nem a pendente, que é do
    // cleanup:registrations, nem a confirmada, que nunca sai por idade.
    $oldPending = rcl_make('bia@x.dev', 'pending', '2026-11-01 00:00:00', null, null, null, 'bia.pdf');
    $oldConfirmed = rcl_make('caio@x.dev', 'confirmed', '2026-11-01 00:00:00', null, '2026-11-01 01:00:00');

    check_same(2, Registration::cleanupBlocked(30), 'devolve quantas apagou');

    check(Registration::find($oldBot->id) === null, 'bloqueada pelo antispam, velha: sai');
    check(Registration::find($oldManual->id) === null, 'bloqueada pela equipe, velha: sai');
    check(!is_file($uploads . '/workshop/bot.pdf'), 'com o anexo');
    foreach ([$newBot, $oldPending, $oldConfirmed] as $keep) {
        check(Registration::find($keep->id) !== null, 'fica: ' . $keep->email);
    }
    check(is_file($uploads . '/workshop/recente.pdf'), 'o anexo da recente fica');
    check(is_file($uploads . '/workshop/bia.pdf'), 'o da não bloqueada fica');
});

test('cleanupBlocked: fronteira estrita, como a do cleanup', function () {
    reg_boot();
    reg_now('2026-12-31 12:00:00');
    $edge = rcl_make('bot@x.dev', 'pending', '2026-12-01 12:00:00', null, null, 'honeypot');
    check_same(0, Registration::cleanupBlocked(30));
    check(Registration::find($edge->id) !== null);
    reg_now('2026-12-31 12:00:01');
    check_same(1, Registration::cleanupBlocked(30));
});

test('cleanupBlocked: a inscrição que o honeypot guardou de verdade sai pela retenção do spam', function () {
    // O caminho real, não uma linha montada à mão: keep_spam + honeypot.
    $app = reg_boot([], ['keep_spam' => true]);
    reg_now('2026-10-01 10:00:00');
    reg_post($app, ['nome' => 'Bot', 'email' => 'bot@x.dev', '_hp' => 'x']);
    check_same(1, Registration::countSpam('workshop'));

    reg_now('2026-12-31 12:00:00');
    check_same(0, Registration::cleanup(30), 'a limpeza de inscrições não a vê');
    check_same(1, Registration::cleanupBlocked(30), 'a de spam, sim');
    check_same(0, Registration::countSpam('workshop'));
});

// ─── os comandos do bin/velk ────────────────────────────────────────────

/**
 * O corpo de um comando `cleanup:*` do `bin/velk`, sem comentários, do nome
 * dele até o primeiro `echo` que fecha. Guarda ESTRUTURAL, o mesmo atalho de
 * `form_step_persistence_test.php` (de lá vem o porquê): os comandos são
 * closures num script que fixa `$rootPath`, e a consulta dos envios usa
 * `NOW() - INTERVAL`, que o SQLite destes testes não roda. O comportamento
 * da parte de inscrição está nos testes acima; aqui só se prende que o
 * comando a chama.
 */
function rcl_command(string $name): string
{
    $src = '';
    foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 2) . '/bin/velk')) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $src .= is_array($t) ? $t[1] : $t;
    }
    $i = strpos($src, "'{$name}' => function");
    check($i !== false, "o comando {$name} não existe mais em bin/velk");
    $j = strpos($src, "\n    },", (int) $i);
    check($j !== false, "não achei o fim do comando {$name}");
    return substr($src, (int) $i, (int) $j - (int) $i);
}

test('cleanup:spam-submissions apaga também as inscrições bloqueadas, e conta as duas', function () {
    $body = rcl_command('cleanup:spam-submissions');
    check(str_contains($body, 'Velk\Models\Registration::cleanupBlocked($days)'), 'mesmo --days para as duas tabelas');
    check(str_contains($body, 'echo "Removed {$deleted} blocked submission"'), 'a linha de sempre dos envios');
    check(str_contains($body, 'echo "Removed {$deletedRegistrations} blocked registration"'), 'e uma das inscrições');
    check(!str_contains($body, 'deleteForSubmission'), 'envio e inscrição não se ligam mais');
});

test('cleanup:registrations usa Registration::cleanup()', function () {
    $body = rcl_command('cleanup:registrations');
    check(str_contains($body, 'Velk\Models\Registration::cleanup($days)'));
    check(!str_contains($body, 'form_submissions'), 'não toca nos envios');
});

test('cleanup: a recuperada do spam conta da recuperação, não da criação', function () {
    reg_boot();
    reg_now('2026-12-31 12:00:00');
    $r = rcl_make('a@x.dev', 'pending', '2026-10-05 00:00:00', null, null, 'turnstile');
    // A equipe tira do spam hoje: `updated_at` passa a ser agora.
    $r->markNotSpam('a@x.dev');
    check_same(0, Registration::cleanup(30), 'recuperada hoje não é pendente esquecida');
    check(Registration::find($r->id) !== null);
});

test('cleanup: pendente velha com reserva valendo fica; sem reserva, sai', function () {
    reg_boot();
    reg_now('2026-12-31 12:00:00');
    $holding = rcl_make('a@x.dev', 'pending', '2026-10-01 00:00:00', null, null, null, null, '2026-10-01 00:00:00', '2027-01-01 00:00:00');
    $expired = rcl_make('b@x.dev', 'pending', '2026-10-01 00:00:00', null, null, null, null, '2026-10-01 00:00:00', '2026-10-02 00:00:00');
    check_same(1, Registration::cleanup(30));
    check(Registration::find($holding->id) !== null, 'segura vaga: fica');
    check(Registration::find($expired->id) === null, 'reserva vencida: sai');
});

test('cleanupBlocked: confirmada antiga marcada como spam hoje ganha os dias de retenção', function () {
    reg_boot();
    reg_now('2026-12-31 12:00:00');
    $r = rcl_make('a@x.dev', 'confirmed', '2026-09-01 00:00:00', null, '2026-09-01 00:00:00');
    $r->markSpam();
    check_same(0, Registration::cleanupBlocked(30), 'bloqueada hoje: ainda dá para desfazer');
    reg_now('2027-02-15 12:00:00');
    check_same(1, Registration::cleanupBlocked(30), 'passados os dias, sai');
});
