<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

use Velk\Models\FormSubmission;
use Velk\Models\Lead;
use Velk\Models\Registration;
use Velk\Models\RegistrationSettings;

/** Cria uma inscrição com padrões razoáveis; `$o` sobrescreve. */
function rm_make(string $email, array $o = []): Registration
{
    return Registration::create($o + [
        'form_id' => 'workshop',
        'data' => ['nome' => 'X', 'email' => $email],
        'email' => $email,
        'member_id' => null,
        'status' => Registration::CONFIRMED,
        'locale' => null,
        'hold_until' => null,
        'token' => Registration::newToken(),
    ]);
}

test('identidade ignora caixa e espaços', fn() => check_same('ana@x.dev', Registration::identityKey(' Ana@X.dev ')));

test('identidade mantém pontos e + (são endereços diferentes)', function () {
    check(Registration::identityKey('a.na+x@x.dev') !== Registration::identityKey('ana@x.dev'));
});

test('token: acha pelo claro, não pelo hash nem maiúsculo', function () {
    reg_boot();
    $t = Registration::newToken();
    check(preg_match('/^[a-f0-9]{64}$/', $t) === 1, 'token = 64 hex minúsculos');
    $r = rm_make('a@x.dev', ['token' => $t]);
    check_same($r->id, Registration::findByToken($t)?->id);
    check_same(null, Registration::findByToken(Registration::hashToken($t)));
    check_same(null, Registration::findByToken(strtoupper($t)));
    check_same(null, Registration::findByToken('abc/../x'));
});

test('o banco guarda o hash, nunca o token em claro', function () {
    $app = reg_boot();
    $t = Registration::newToken();
    rm_make('a@x.dev', ['token' => $t]);
    check_same(Registration::hashToken($t), $app->db->fetchColumn('SELECT token_hash FROM registrations'));
});

test('o banco recusa segunda ativa da mesma pessoa', function () {
    reg_boot();
    rm_make('ana@x.dev');
    $threw = false;
    try {
        rm_make(' ANA@x.dev ');
    } catch (PDOException) {
        $threw = true;
    }
    check($threw, 'segunda ativa deveria lançar PDOException');
});

test('cancelada libera a pessoa', function () {
    reg_boot();
    $a = rm_make('ana@x.dev');
    $a->cancel('self');
    check_same('cancelled', Registration::find($a->id)->status);
    check_same('self', Registration::find($a->id)->cancelledBy);
    check_same(null, Registration::findActive('workshop', 'ana@x.dev'));
    $b = rm_make('ana@x.dev');
    check_same($b->id, Registration::findActive('workshop', 'ana@x.dev')?->id);
    $b->cancel('admin');
    rm_make('ana@x.dev'); // várias canceladas antigas não colidem
});

test('lugares: confirmada + pendente com reserva; não conta vencida, sem reserva, cancelada', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    rm_make('c@x.dev');                                                                   // confirmada
    rm_make('p1@x.dev', ['status' => 'pending', 'hold_until' => '2026-06-01 12:00:00']);   // reserva valendo
    rm_make('p2@x.dev', ['status' => 'pending', 'hold_until' => '2026-06-01 09:00:00']);   // vencida
    rm_make('p3@x.dev', ['status' => 'pending', 'hold_until' => null]);                    // sem reserva
    $x = rm_make('x@x.dev');
    $x->cancel('self');
    check_same(2, Registration::seatsTaken('workshop'));
    check_same(['pending' => 3, 'confirmed' => 1, 'cancelled' => 1], Registration::countByStatus('workshop'));
    check_same(0, Registration::seatsTaken('outro'));
});

test('bloqueada (spam): não ocupa vaga, não conta, não segura a identidade, o link não abre', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    $t = Registration::newToken();
    // O chamador manda reserva e status confirmado por engano: bloqueada não segura nada mesmo assim.
    $b = rm_make('ana@x.dev', ['blocked_by' => 'honeypot', 'status' => 'pending', 'hold_until' => '2026-06-02 10:00:00', 'token' => $t]);
    check_same('honeypot', $b->blockedBy);
    check_same(null, $b->holdUntil, 'bloqueada nasce sem reserva');
    check(!$b->holdsSeat() && !$b->occupiesSeat() && !$b->isActive());
    check_same(0, Registration::seatsTaken('workshop'));
    check_same(['pending' => 0, 'confirmed' => 0, 'cancelled' => 0], Registration::countByStatus('workshop'));
    check_same(1, Registration::countSpam('workshop'));
    check_same(null, Registration::findActive('workshop', 'ana@x.dev'));
    check_same(null, Registration::findByToken($t), 'link de inscrição no spam não abre');

    // A inscrição de verdade da mesma pessoa não colide com o spam (active NULL),
    // nem dois spams sem e-mail entre si.
    $real = rm_make('ana@x.dev', ['status' => 'pending', 'hold_until' => '2026-06-01 12:00:00']);
    rm_make('', ['blocked_by' => 'turnstile', 'status' => 'pending']);
    rm_make('', ['blocked_by' => 'turnstile', 'status' => 'pending']);
    check_same($real->id, Registration::findActive('workshop', 'ana@x.dev')?->id);
    check_same(1, Registration::seatsTaken('workshop'));
    check_same(3, Registration::countSpam('workshop'));
});

test('markSpam / markNotSpam: só o estado de spam e de identidade, numa escrita', function () {
    $app = reg_boot();
    reg_now('2026-06-01 10:00:00');
    $r = rm_make('ana@x.dev', ['status' => 'pending', 'hold_until' => '2026-06-01 12:00:00']);
    $r->cancel('admin');
    $r->markSpam();
    $row = $app->db->fetch('SELECT * FROM registrations WHERE id = ?', [$r->id]);
    check_same('manual', $row['blocked_by']);
    check_same(null, $row['active']);
    check_same(null, $row['hold_until']);

    $r->markNotSpam(' Ana@X.dev ');
    $row = $app->db->fetch('SELECT * FROM registrations WHERE id = ?', [$r->id]);
    check_same(null, $row['blocked_by']);
    check_same(1, (int) $row['active']);
    check_same('pending', $row['status']);
    check_same(null, $row['hold_until']);
    check_same(null, $row['cancelled_at']);
    check_same(null, $row['cancelled_by']);
    check_same(null, $row['confirmed_at']);
    check_same('ana@x.dev', $row['identity_key']);
    check_same($r->id, Registration::findActive('workshop', 'ana@x.dev')?->id);
});

test('holdsSeat e occupiesSeat acompanham o relógio', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    $p = rm_make('p@x.dev', ['status' => 'pending', 'hold_until' => '2026-06-01 12:00:00']);
    check($p->holdsSeat() && $p->occupiesSeat());
    reg_now('2026-06-01 12:00:01');
    check(!$p->holdsSeat() && !$p->occupiesSeat());
    $p->confirm();
    check($p->occupiesSeat() && !$p->holdsSeat());
    check_same('2026-06-01 12:00:01', $p->confirmedAt);
});

test('estado: antes da abertura / depois do encerramento / encerrada à mão / cheio / limite 0 / sem limite', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    $t = RegistrationSettings::forForm('workshop');
    $s = $t->state();
    check_same(true, $s['open']);
    check_same(null, $s['limit']);
    check_same(null, $s['remaining']);

    $t->opensAt = '2026-06-02 00:00:00';
    check_same('registration_not_open', $t->state()['code']);
    $t->opensAt = null;

    $t->closesAt = '2026-05-31 00:00:00';
    check_same('registration_closed', $t->state()['code']);
    $t->closesAt = null;

    $t->closed = true;
    check_same('registration_closed', $t->state()['code']);
    $t->closed = false;

    // precedência: não aberta ganha de encerrada e de cheia
    $t->opensAt = '2026-06-02 00:00:00';
    $t->closed = true;
    $t->capacity = 0;
    check_same('registration_not_open', $t->state()['code']);
    $t->opensAt = null;
    check_same('registration_closed', $t->state()['code']);
    $t->closed = false;

    $t->capacity = 0;
    $s = $t->state();
    check_same('registration_full', $s['code']);
    check_same(0, $s['remaining']);
    check(!$t->hasRoom());

    $t->capacity = 2;
    rm_make('a@x.dev');
    $s = $t->state();
    check_same(true, $s['open']);
    check_same(1, $s['taken']);
    check_same(1, $s['remaining']);
    check($t->hasRoom() && !$t->hasRoom(2));
    rm_make('b@x.dev');
    check_same('registration_full', $t->state()['code']);

    // baixar abaixo do ocupado: remaining nunca negativo, ninguém é cancelado
    $t->capacity = 1;
    check_same(0, $t->state()['remaining']);
    check_same(2, Registration::seatsTaken('workshop'));
});

test('closes_at 23:59 aberto em 23:59:30, fechado em 00:00:00', function () {
    reg_boot();
    $t = RegistrationSettings::forForm('workshop');
    $t->closesAt = '2026-12-01 23:59:00';
    reg_now('2026-12-01 23:59:30');
    check_same(true, $t->state()['open']);
    reg_now('2026-12-02 00:00:00');
    check_same('registration_closed', $t->state()['code']);
});

test('operação: save grava e relê; ensureExists é idempotente e lock roda na transação', function () {
    $app = reg_boot();
    $t = RegistrationSettings::forForm('workshop');
    check_same(null, $t->capacity);
    $t->ensureExists();
    $t->ensureExists(); // segunda chamada: sem erro, ainda uma linha
    check_same(1, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM registration_settings'));
    check_same('workshop', $app->db->fetchColumn('SELECT form_id FROM registration_settings'));
    $ran = false;
    $app->db->transaction(function () use ($t, &$ran) { $t->lock(); $ran = true; });
    check($ran);
    check_same(1, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM registration_settings'));
    $t->capacity = 5;
    $t->opensAt = '2026-01-01 00:00:00';
    $t->closed = true;
    $t->save();
    $again = RegistrationSettings::forForm('workshop');
    check_same(5, $again->capacity);
    check_same('2026-01-01 00:00:00', $again->opensAt);
    check_same(true, $again->closed);

    $new = RegistrationSettings::forForm('outro');
    $new->capacity = 3;
    $new->save(); // sem linha: INSERT
    check_same(3, RegistrationSettings::forForm('outro')->capacity);
});

test('rotateToken: o antigo deixa de achar, o novo acha', function () {
    reg_boot();
    $old = Registration::newToken();
    $r = rm_make('a@x.dev', ['token' => $old]);
    $new = $r->rotateToken();
    check($new !== $old);
    check_same(null, Registration::findByToken($old));
    check_same($r->id, Registration::findByToken($new)?->id);
});

test('renewHold, clearHold, recordEmail (à pessoa), markEmail (à equipe) e delete', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    $r = rm_make('a@x.dev', ['status' => 'pending']);
    $r->renewHold(24);
    check_same('2026-06-02 10:00:00', Registration::find($r->id)->holdUntil);
    $r->recordEmail('failed', 'smtp caiu');
    $f = Registration::find($r->id);
    check_same('failed', $f->personEmailStatus);
    check_same('smtp caiu', $f->personEmailError);
    check_same('2026-06-01 10:00:00', $f->personEmailAt);
    check_same(null, $f->emailStatus, 'o e-mail à pessoa não mexe no aviso à equipe');

    // O aviso à equipe tem o mesmo nome e sentido de form_submissions (LeadFields).
    $r->markEmail('sent', null, 'equipe@x.dev');
    $f = Registration::find($r->id);
    check_same(['sent', null, 'equipe@x.dev'], [$f->emailStatus, $f->emailError, $f->sentTo]);
    check_same('failed', $f->personEmailStatus, 'e o aviso à equipe não mexe no e-mail à pessoa');
    $r->clearHold();
    check_same(null, Registration::find($r->id)->holdUntil);
    $r->delete();
    check_same(null, Registration::find($r->id));
});

test('formatos públicos: toArray leva as respostas gravadas, webhookArray nunca o token', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    $a = rm_make('a@x.dev', ['data' => ['nome' => 'Ana'], 'status' => 'pending', 'hold_until' => '2026-06-01 11:00:00', 'member_id' => 3]);

    $arr = $a->toArray();
    check_same(['id', 'status', 'holds_seat', 'email', 'seats', 'values', 'created_at', 'confirmed_at', 'cancelled_at'], array_keys($arr));
    check_same(true, $arr['holds_seat']);
    check_same(['nome' => 'Ana'], $arr['values']);
    check_same(1, $arr['seats']);

    $a->confirm();
    $w = $a->webhookArray('pending', 'visitor');
    check_same(['id', 'status', 'previous_status', 'email', 'seats', 'created_at', 'confirmed_at', 'cancelled_at', 'cancelled_by', 'member_id', 'by'], array_keys($w));
    check_same('pending', $w['previous_status']);
    check_same(3, $w['member_id']);
    check_same('visitor', $w['by']);
});

test('respostas e rastreamento: mesmos cortes e flags de FormSubmission::create', function () {
    $app = reg_boot();
    $r = rm_make('a@x.dev', [
        'data' => ['nome' => "Jos\xC3\xA9 \xFF", 'email' => 'a@x.dev'],
        'ip' => '203.0.113.7',
        'user_agent' => str_repeat('u', 600),
        'referer' => str_repeat('r', 600),
        'params' => [],
    ]);
    $row = $app->db->fetch('SELECT * FROM registrations WHERE id = ?', [$r->id]);
    check_same(500, mb_strlen((string) $row['user_agent']));
    check_same(500, mb_strlen((string) $row['referer']));
    check_same(null, $row['params'], 'params vazio é NULL, não "[]"');
    check(str_contains((string) $row['data'], 'José'), 'UNESCAPED_UNICODE');
    check_same("José \u{FFFD}", Registration::find($r->id)->data['nome'], 'byte inválido substituído, não um 500');
    check_same('203.0.113.7', $r->ip);

    $p = rm_make('b@x.dev', ['params' => ['utm_source' => 'google']]);
    check_same(['utm_source' => 'google'], $p->params);
});

test('Lead: as duas classes, adminPath e deleteWithFiles com os anexos', function () {
    $app = reg_boot();
    $root = sys_get_temp_dir() . '/velk-rm-' . bin2hex(random_bytes(6));
    mkdir($root, 0775, true);
    $env = new ReflectionProperty(\Velk\Config::class, 'env');
    $paths = $env->getValue($app->config);
    $paths['paths']['form_uploads'] = $root;
    $env->setValue($app->config, $paths);
    file_put_contents($root . '/cv.pdf', '%PDF');

    $r = rm_make('a@x.dev', ['data' => ['cv' => ['_file' => true, 'path' => 'cv.pdf', 'name' => 'cv.pdf']]]);
    check($r instanceof Lead);
    check(new FormSubmission() instanceof Lead);
    check_same('forms/workshop/registrations/' . $r->id, $r->adminPath());

    $r->deleteWithFiles();
    $gone = !is_file($root . '/cv.pdf');
    @unlink($root . '/cv.pdf');
    @rmdir($root);
    check_same(null, Registration::find($r->id));
    check($gone, 'o anexo sai junto');
});

test('painel: filterWhere, filteredRecent, countFiltered, countSpam', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    $c = rm_make('c@x.dev');
    $p = rm_make('p@x.dev', ['status' => 'pending']);
    $x = rm_make('x@x.dev');
    $x->cancel('self');
    reg_now('2026-06-03 10:00:00');
    $late = rm_make('late@x.dev');
    $spam = rm_make('bot@x.dev', ['blocked_by' => 'honeypot', 'status' => 'pending']);

    check_same([' AND blocked_by IS NULL', []], Registration::filterWhere([]));
    check_same([' AND blocked_by IS NOT NULL', []], Registration::filterWhere(['spam' => true]));
    check_same(
        [' AND blocked_by IS NULL AND status IN (?, ?)', ['pending', 'confirmed']],
        Registration::filterWhere(['status' => 'active'])
    );
    check_same([' AND blocked_by IS NULL', []], Registration::filterWhere(['status' => 'all']));
    check_same([' AND blocked_by IS NULL', []], Registration::filterWhere(['status' => 'none']), 'o "sem inscrição" deixou de existir');

    $ids = static fn(array $list): array => array_map(static fn(Registration $r): int => $r->id, $list);
    check_same([$late->id, $x->id, $p->id, $c->id], $ids(Registration::filteredRecent('workshop')));
    check_same([$late->id, $p->id, $c->id], $ids(Registration::filteredRecent('workshop', ['status' => 'active'])));
    check_same([$x->id], $ids(Registration::filteredRecent('workshop', ['status' => 'cancelled'])));
    check_same([$p->id], $ids(Registration::filteredRecent('workshop', ['status' => 'pending'])));
    check_same([$spam->id], $ids(Registration::filteredRecent('workshop', ['spam' => true])));
    check_same([$late->id], $ids(Registration::filteredRecent('workshop', ['date_from' => '2026-06-02'])));
    check_same([$x->id, $p->id, $c->id], $ids(Registration::filteredRecent('workshop', ['date_to' => '2026-06-01'])));
    check_same([$x->id], $ids(Registration::filteredRecent('workshop', [], 1, 1)), 'paginação');
    check_same(3, Registration::countFiltered('workshop', ['status' => 'active']));
    check_same(4, Registration::countFiltered('workshop'));
    check_same(1, Registration::countSpam('workshop'));
    check_same(0, Registration::countFiltered('outro'));
});

test('exportRows: só confirmadas por padrão; active inclui pendentes; nunca canceladas nem spam', function () {
    reg_boot();
    reg_now('2026-06-01 10:00:00');
    $c1 = rm_make('c1@x.dev');
    $p = rm_make('p@x.dev', ['status' => 'pending']);
    rm_make('x@x.dev')->cancel('self');
    rm_make('bot@x.dev', ['blocked_by' => 'manual', 'status' => 'confirmed']);
    $c2 = rm_make('c2@x.dev');

    $ids = static function (iterable $rows): array {
        $out = [];
        foreach ($rows as $r) {
            $out[] = $r->id;
        }
        return $out;
    };
    check_same([$c2->id, $c1->id], $ids(Registration::exportRows('workshop', [], 1)), 'blocos de 1 linha, keyset');
    check_same([$c2->id, $p->id, $c1->id], $ids(Registration::exportRows('workshop', ['status' => 'active'])));
    check_same([$c2->id, $c1->id], $ids(Registration::exportRows('workshop', ['status' => 'cancelled', 'spam' => true])), 'nem pedindo');
    check_same([], Registration::exportRows('outro', []));
});

test('cleanup: canceladas e pendentes antigas saem com os arquivos; confirmadas e spam ficam', function () {
    $app = reg_boot();
    reg_now('2026-01-01 10:00:00');
    $oldPending = rm_make('p@x.dev', ['status' => 'pending']);
    $oldConfirmed = rm_make('c@x.dev');
    $oldCancelled = rm_make('x@x.dev');
    $oldCancelled->cancel('self');
    $oldSpam = rm_make('bot@x.dev', ['blocked_by' => 'honeypot', 'status' => 'pending']);
    reg_now('2026-01-30 10:00:00');
    $recent = rm_make('r@x.dev', ['status' => 'pending']);

    reg_now('2026-01-31 10:00:00');
    check_same(0, Registration::cleanup(30), 'exatamente 30 dias ainda fica');
    reg_now('2026-01-31 10:00:01');
    check_same(2, Registration::cleanup(30));
    check_same(null, Registration::find($oldPending->id));
    check_same(null, Registration::find($oldCancelled->id));
    check(Registration::find($oldConfirmed->id) !== null, 'confirmada nunca sai por idade');
    check(Registration::find($recent->id) !== null);
    check(Registration::find($oldSpam->id) !== null, 'spam tem a limpeza dele');

    check_same(1, Registration::cleanupBlocked(30));
    check_same(null, Registration::find($oldSpam->id));
    check_same(2, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM registrations'));
});
