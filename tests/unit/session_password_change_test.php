<?php

declare(strict_types=1);

use Velk\Admin\Controllers\UserController;
use Velk\Auth;
use Velk\DecoyHash;
use Velk\MemberAuth;
use Velk\Models\Member;
use Velk\Models\User;
use Velk\Request;

/**
 * Trocar a senha encerra os logins que já estavam abertos.
 *
 * A sessão guardava só o id da conta: quem trocava a senha porque alguém a
 * descobriu continuava com essa pessoa dentro do painel, por até 2 dias sem
 * uso (30, no site). Agora a sessão guarda também uma marca da senha com que
 * o login foi feito, e o login sai quando ela muda.
 */

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/block_boot.php';

if (!function_exists('spc_boot')) {
    /** Sem ninguém logado; usuário 2 e membro 5 com senha. */
    function spc_boot(): \Velk\App
    {
        $app = blkb_boot([], false);
        $hash = password_hash('senha-antiga', PASSWORD_BCRYPT, ['cost' => 4]);
        $app->db->insert('users', ['id' => 2, 'email' => 'b@teste.dev', 'password_hash' => $hash, 'name' => 'B', 'role' => 'admin', 'created_at' => '2026-01-01']);
        (new ReflectionProperty(\Velk\Database::class, 'pdo'))->getValue($app->db)->exec(
            "CREATE TABLE members (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT, type TEXT, fields TEXT,
             two_factor_enabled INTEGER DEFAULT 0, email_verified_at TEXT, last_login_at TEXT, created_at TEXT, updated_at TEXT,
             stripe_customer_id TEXT)"
        );
        $app->db->insert('members', ['id' => 5, 'email' => 'm@teste.dev', 'password_hash' => $hash, 'name' => 'M', 'fields' => '{}', 'created_at' => '2026-01-01']);
        spc_next($app);
        return $app;
    }

    /** A próxima requisição da mesma sessão: nada em memória. */
    function spc_next(\Velk\App $app): void
    {
        $app->auth = new Auth($app->db, $app->session);
        $app->memberAuth = new MemberAuth($app->db, $app->session);
    }

    function spc_troca_senha(\Velk\App $app, string $table, int $id): void
    {
        $app->db->update($table, ['password_hash' => password_hash('senha-nova', PASSWORD_BCRYPT, ['cost' => 4])], ['id' => $id]);
    }
}

test('admin: a senha trocada em outro lugar derruba o login aberto', function () {
    $app = spc_boot();
    $app->auth->login(User::find(2));
    spc_next($app);
    check($app->auth->check(), 'com a mesma senha continua');
    spc_troca_senha($app, 'users', 2);
    spc_next($app);
    check(!$app->auth->check(), 'check() depois da troca');
    check_same(null, $app->auth->user());
    check(!$app->session->has('user_id'), 'user_id saiu da sessão');
});

test('membro: a senha trocada derruba o login dele — e só o dele', function () {
    $app = spc_boot();
    $app->auth->login(User::find(2));
    $app->memberAuth->loginAs(Member::find(5));
    spc_troca_senha($app, 'members', 5);
    spc_next($app);
    check(!$app->memberAuth->check(), 'membro saiu');
    check_same(null, $app->memberAuth->member());
    check($app->auth->check(), 'o admin da mesma sessão continua');
});

test('sessão de antes desta versão (sem a marca) continua, e passa a valer a regra', function () {
    $app = spc_boot();
    $app->session->put('user_id', 2);
    $app->session->put('member_id', 5);
    check($app->auth->check() && $app->memberAuth->check(), 'não cai na atualização');
    spc_troca_senha($app, 'users', 2);
    spc_troca_senha($app, 'members', 5);
    spc_next($app);
    check(!$app->auth->check() && !$app->memberAuth->check(), 'cai na primeira troca de senha');
});

test('conta apagada: check() não diz que há alguém logado', function () {
    $app = spc_boot();
    $app->auth->login(User::find(2));
    $app->db->delete('users', ['id' => 2]);
    spc_next($app);
    check(!$app->auth->check());
});

test('quem troca a própria senha no painel continua logado', function () {
    $app = spc_boot();
    $app->auth->login(User::find(2));
    spc_next($app);
    $res = (new UserController())->edit(new Request('POST', '/admin/users/2', [], [
        '_csrf' => $app->session->csrfToken(), 'name' => 'B', 'email' => 'b@teste.dev', 'password' => 'outra-senha-boa',
    ], [], [], []), ['id' => '2']);
    check_same(302, $res->getStatus());
    check(password_verify('outra-senha-boa', (string) $app->db->fetchColumn('SELECT password_hash FROM users WHERE id = 2')), 'senha trocada');
    spc_next($app);
    check($app->auth->check(), 'a sessão de quem trocou continua');
});

test('login: o token dos formulários de antes do login não vale depois', function () {
    $app = spc_boot();
    $antes = $app->session->csrfToken();
    $app->auth->login(User::find(2));
    check(!$app->session->verifyCsrf($antes), 'admin');

    $app = spc_boot();
    $antes = $app->session->csrfToken();
    $app->memberAuth->loginAs(Member::find(5));
    check(!$app->session->verifyCsrf($antes), 'membro');
});

test('login de membro não invalida o painel aberto na mesma sessão', function () {
    // O token já foi trocado quando o admin entrou; trocar de novo faria o
    // Salvar de uma tela do painel aberta em outra aba perder o que foi escrito.
    $app = spc_boot();
    $app->auth->login(User::find(2));
    $painel = $app->session->csrfToken();
    $app->memberAuth->loginAs(Member::find(5));
    check($app->session->verifyCsrf($painel));
});

test('e-mail que não existe gasta o tempo de uma senha errada', function () {
    // O hash de mentira tinha custo 10; o PHP 8.4 grava com custo 12, quatro
    // vezes mais lento, e a diferença entregava quais e-mails têm conta.
    $app = spc_boot();
    $hash = (string) $app->db->fetchColumn('SELECT password_hash FROM users WHERE id = 2');
    check_same(password_get_info($hash), password_get_info(DecoyHash::like($app->db, 'users')), 'o custo dos que estão gravados');
    check_same(null, $app->auth->validate('ninguem@teste.dev', 'x'));

    $app->db->delete('users', ['id' => 1]);
    $app->db->delete('users', ['id' => 2]);
    check_same(PASSWORD_BCRYPT_DEFAULT_COST, password_get_info(DecoyHash::like($app->db, 'users'))['options']['cost'], 'sem conta nenhuma: o custo padrão do PHP');
    check_same(PASSWORD_BCRYPT_DEFAULT_COST, password_get_info(DecoyHash::fresh())['options']['cost'], 'código por e-mail');
});
