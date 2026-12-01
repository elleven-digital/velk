<?php

declare(strict_types=1);

use Velk\Api\ApiPermissions;
use Velk\App;

require_once __DIR__ . '/../fixtures/slug_i18n_boot.php';

/**
 * Permissões por área da API: grade, normalização, checagem e órfãs.
 */

if (!function_exists('apm_boot')) {
    function apm_boot(): void
    {
        $app = sib_boot();
        $site = $app->config->site();
        $site['options'] = [
            'geral' => ['label' => 'Geral', 'fields' => []],
            'rodape' => ['label' => 'Rodapé', 'fields' => []],
        ];
        $site['forms'] = [
            'contato' => ['label' => 'Contato', 'fields' => []],
        ];
        $site['members'] = ['enabled' => true, 'plans' => ['gold' => ['label' => 'Gold', 'price' => 10]]];
        (new ReflectionProperty(Velk\Config::class, 'site'))->setValue($app->config, $site);
    }
}

test('ApiPermissions::areas: ordem, grupos e ações de cada área', function () {
    apm_boot();
    $areas = ApiPermissions::areas(App::instance()->config);
    check_same(['read', 'write', 'delete'], $areas['items:post']['actions']);
    check_same('items', $areas['items:post']['group']);
    check_same('Posts', $areas['items:post']['label']);
    check_same(['read', 'write', 'delete'], $areas['pages']['actions']);
    check_same(['read', 'write', 'delete'], $areas['media']['actions']);
    check_same(['read', 'write'], $areas['terms:categoria']['actions']);
    check_same('terms', $areas['terms:categoria']['group']);
    check_same(['read', 'write'], $areas['options:geral']['actions']);
    check_same('options', $areas['options:geral']['group']);
    check_same(['read'], $areas['forms:contato']['actions']);
    check_same('forms', $areas['forms:contato']['group']);
    check_same('Contato', $areas['forms:contato']['label']);
    check(!isset($areas['options:subscriptions']), 'subscriptions é embutido');
    $groups = array_values(array_unique(array_column($areas, 'group')));
    check_same(['items', 'pages', 'media', 'terms', 'options', 'forms'], $groups);
});

test('ApiPermissions::normalize: descarta o desconhecido, completa read e ordena', function () {
    apm_boot();
    $config = App::instance()->config;
    check_same(
        ['items:post' => ['read', 'write']],
        ApiPermissions::normalize(['items:post' => ['write'], 'items:nao-existe' => ['read'], 'forms:contato' => ['write']], $config)
    );
    check_same(
        ['items:post' => ['read', 'write', 'delete']],
        ApiPermissions::normalize(['items:post' => ['delete', 'write', 'bogus']], $config)
    );
    check_same([], ApiPermissions::normalize(['items:post' => []], $config));
    check_same(['terms:categoria' => ['read']], ApiPermissions::normalize(['terms:categoria' => ['read', 'delete']], $config));
});

test('ApiPermissions::allows: read vale com write ou delete; tipo novo não herda', function () {
    check(ApiPermissions::allows(['items:post' => ['write']], 'items:post', 'read'), 'write implica read');
    check(ApiPermissions::allows(['items:post' => ['delete']], 'items:post', 'read'), 'delete implica read');
    check(!ApiPermissions::allows(['items:post' => ['read']], 'items:post', 'write'), 'read não dá write');
    check(!ApiPermissions::allows(['items:post' => ['read']], 'items:servico', 'read'), 'tipo novo não herda');
    check(!ApiPermissions::allows([], 'media', 'read'), 'vazio nega');
});

test('ApiPermissions::orphans: áreas gravadas que não existem mais', function () {
    apm_boot();
    check_same(['items:velho'], ApiPermissions::orphans(['items:velho' => ['read'], 'items:post' => ['read']], App::instance()->config));
    check_same([], ApiPermissions::orphans([], App::instance()->config));
});

test('ApiPermissions::normalize: entrada malformada é descartada sem warning', function () {
    apm_boot();
    $config = App::instance()->config;
    $warnings = [];
    set_error_handler(function (int $no, string $str) use (&$warnings) {
        $warnings[] = $str;
        return true;
    });
    try {
        $a = ApiPermissions::normalize(['items:post' => ['write', ['x'], 5, null, new stdClass()]], $config);
        $b = ApiPermissions::normalize([0 => ['read'], 'items:post' => 'write', 'pages' => ['read', ['delete']]], $config);
    } finally {
        restore_error_handler();
    }
    check_same([], $warnings);
    check_same(['items:post' => ['read', 'write']], $a);
    check_same(['pages' => ['read']], $b);
});

test('ApiPermissions::allows: concessão que não é lista nega', function () {
    check(!ApiPermissions::allows(['items:post' => 'write'], 'items:post', 'read'), 'string não vale');
    check(!ApiPermissions::allows(['items:post' => 'write'], 'items:post', 'write'), 'string não vale');
});
