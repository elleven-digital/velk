<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Models\Option;
use Velk\Services\OptionService;

/**
 * A regra de gravação de um grupo de opções (painel hoje, API depois) mora no
 * OptionService: valores completos do grupo + atualizações de tradução por
 * idioma (valor grava, null remove). Grupo `translatable: false` ignora tudo
 * o que é tradução, e i18n desligado também.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

function ops_boot(bool $translatable = true, bool $i18n = true): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['i18n']['enabled'] = $i18n;
    $group = ['label' => 'Rodapé', 'fields' => [['name' => 'tagline', 'type' => 'text']]];
    if (!$translatable) {
        $group['translatable'] = false;
    }
    $site['options'] = ['footer' => $group];
    $prop->setValue($app->config, $site);

    $app->db->query('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT NULL, active_translations TEXT NULL, updated_at TEXT NULL)');
    Option::flushCache();
    return $app;
}

test('OptionService: grava os valores e as traduções mescladas; null remove o idioma e mantém os outros', function () {
    ops_boot();
    OptionService::save('footer', ['tagline' => 'Olá'], ['en' => ['tagline' => 'Hello'], 'es' => ['tagline' => 'Hola']]);
    check_same(['tagline' => 'Olá'], Option::getGroup('footer'));
    check_same(['en' => ['tagline' => 'Hello'], 'es' => ['tagline' => 'Hola']], Option::getTranslations('footer'));

    OptionService::save('footer', ['tagline' => 'Oi'], ['en' => null]);
    check_same(['tagline' => 'Oi'], Option::getGroup('footer'));
    check_same(['es' => ['tagline' => 'Hola']], Option::getTranslations('footer'));
});

test('OptionService: sem atualizações de tradução, as existentes ficam', function () {
    ops_boot();
    OptionService::save('footer', ['tagline' => 'A'], ['en' => ['tagline' => 'Hello']]);
    OptionService::save('footer', ['tagline' => 'B'], []);
    check_same(['en' => ['tagline' => 'Hello']], Option::getTranslations('footer'));
});

test('OptionService: grupo translatable false ignora as traduções', function () {
    ops_boot(translatable: false);
    OptionService::save('footer', ['tagline' => 'Olá'], ['en' => ['tagline' => 'Hello']]);
    check_same(['tagline' => 'Olá'], Option::getGroup('footer'));
    check_same([], Option::getTranslations('footer'));
});

test('OptionService: i18n desligado ignora as traduções', function () {
    ops_boot(i18n: false);
    OptionService::save('footer', ['tagline' => 'Olá'], ['en' => ['tagline' => 'Hello']]);
    check_same([], Option::getTranslations('footer'));
});

test('OptionService: se a tradução não grava, os valores também não ficam pela metade', function () {
    $app = ops_boot();
    OptionService::save('footer', ['tagline' => 'A'], ['en' => ['tagline' => 'Hello']]);
    $app->db->query("CREATE TRIGGER quebra BEFORE UPDATE OF value_translations ON settings BEGIN SELECT RAISE(ABORT, 'caiu'); END");
    $failed = false;
    try {
        OptionService::save('footer', ['tagline' => 'B'], ['en' => ['tagline' => 'Hi']]);
    } catch (\PDOException) {
        $failed = true;
    }
    Option::flushCache();
    check_same([true, ['tagline' => 'A']], [$failed, Option::getGroup('footer')]);
});
