<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Config;
use Velk\View;

/**
 * Um endereço que começa pelo mesmo texto não é o mesmo lugar: `/entrar` não
 * é o prefixo `/en`, `/site-novo` não é a pasta `/site`, e o tipo `post-x`
 * não é o tipo `post`.
 */

test('image_url: uma imagem pelo nome do arquivo leva a pasta da instalação', function () {
    $app = sib_boot();
    foreach (['' => '/uploads/2026/a.jpg', '/site' => '/site/uploads/2026/a.jpg'] as $base => $expected) {
        $app->basePath = $base;
        check_same($expected, image_url(['filename' => '2026/a.jpg']), "array, base '{$base}'");
        check_same($expected, image_url('2026/a.jpg'), "texto, base '{$base}'");
    }
});

test('endereço da página: só tira a pasta e o prefixo de idioma quando são o trecho inteiro', function () {
    $app = sib_boot('en');
    $before = $_SERVER['REQUEST_URI'] ?? null;
    try {
        foreach ([
            ['/site', '/site/en/about?x=1', '/about'],
            ['/site', '/site/en', '/'],
            ['/site', '/site', '/'],
            ['', '/en/enviar', '/enviar'],
            ['', '/enviar', '/enviar'],
            ['/site', '/site-novo/en-casa', '/site-novo/en-casa'],
        ] as [$base, $uri, $expected]) {
            $app->basePath = $base;
            $_SERVER['REQUEST_URI'] = $uri;
            check_same($expected, _velk_request_path(), "{$uri} com base '{$base}'");
        }
    } finally {
        unset($_SERVER['REQUEST_URI']);
        if ($before !== null) {
            $_SERVER['REQUEST_URI'] = $before;
        }
    }
});

test('menu do painel: abrir um tipo não acende o outro que começa pelo mesmo nome', function () {
    $app = sib_boot();
    $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'en', 'en');
    $prop = new ReflectionProperty(Config::class, 'site');
    $prop->setValue($app->config, [
        'item_types' => ['post' => ['label' => 'Posts'], 'post-x' => ['label' => 'Outros']],
        'options' => ['contato' => ['label' => 'Contato'], 'contato-sp' => ['label' => 'Contato SP']],
    ]);
    $before = $_SERVER['REQUEST_URI'] ?? null;
    try {
        foreach ([
            '/admin/items/post-x' => ['items/post-x'],
            '/admin/items/post-x/new' => ['items/post-x'],
            '/admin/items/post?page=2' => ['items/post'],
            '/admin/options/contato-sp' => ['options/contato-sp'],
        ] as $uri => $expected) {
            $_SERVER['REQUEST_URI'] = $uri;
            $html = (new View(dirname(__DIR__, 2) . '/core/Admin/views'))
                ->render('layout/main', ['_content' => '', 'authUser' => null, 'config' => $app->config]);
            preg_match_all('~class="nav__link[^"]*nav__link--active" href="[^"]*/admin/([^"]*)"~', $html, $m);
            check_same($expected, $m[1], $uri);
        }
    } finally {
        unset($_SERVER['REQUEST_URI']);
        if ($before !== null) {
            $_SERVER['REQUEST_URI'] = $before;
        }
    }
});
