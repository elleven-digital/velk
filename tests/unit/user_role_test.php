<?php

declare(strict_types=1);

use Velk\Admin\Controllers\UserController;
use Velk\Models\User;
use Velk\Request;
use Velk\View;

/** A função do usuário é uma das duas que existem; o painel gravava qualquer texto. */

require_once dirname(__DIR__, 2) . '/core/helpers.php';
require_once dirname(__DIR__) . '/fixtures/block_boot.php';

if (!function_exists('url_save_user')) {
    function url_save_user(\Velk\App $app, array $post, ?int $id = null): void
    {
        $request = new Request('POST', '/admin/users/new', [], $post + [
            '_csrf' => $app->session->csrfToken(), 'name' => 'C', 'email' => 'c@teste.dev', 'password' => 'senha-de-teste',
        ], [], [], []);
        $controller = new UserController();
        $id === null ? $controller->create($request) : $controller->edit($request, ['id' => (string) $id]);
    }
}

test('usuário: função desconhecida vira editor, nunca um texto solto nem administrador', function () {
    foreach (['superhacker', '', 'Admin', ['admin']] as $role) {
        $app = blkb_boot([]);
        url_save_user($app, ['role' => $role]);
        check_same('editor', User::findByEmail('c@teste.dev')?->role, var_export($role, true));
    }
});

test('usuário: administrador e editor continuam valendo, ao criar e ao editar', function () {
    $app = blkb_boot([]);
    url_save_user($app, ['role' => 'admin']);
    $user = User::findByEmail('c@teste.dev');
    check_same('admin', $user?->role);
    url_save_user($app, ['role' => 'editor', 'password' => ''], $user->id);
    check_same('editor', User::find($user->id)?->role);
});

test('usuário: a lista mostra a função traduzida', function () {
    $app = blkb_boot([]);
    url_save_user($app, ['role' => 'editor']);
    $html = (new View(dirname(__DIR__, 2) . '/core/Admin/views'))->render('users/index', [
        'users' => User::all(), 'currentUserId' => 1, 'total' => 2, 'pg' => \Velk\Paginator::make(null, 2), 'pgQuery' => [],
    ]);
    check(str_contains($html, '>' . __('users.role_admin') . '</td>'), 'administrador');
    check(str_contains($html, '>' . __('users.role_editor') . '</td>'), 'editor');
});
