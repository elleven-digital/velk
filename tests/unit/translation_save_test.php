<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Models\Item;
use Velk\Models\Option;
use Velk\Models\Page;
use Velk\Models\Term;
use Velk\Services\ItemService;
use Velk\Services\OptionService;
use Velk\Services\PageService;
use Velk\Services\TermService;
use Velk\Services\Translations;
use Velk\Services\ValidationException;

/**
 * Gravar a tradução de um idioma: título, slug, campos e a marcação "Tradução
 * ativa" andam juntos, pela mesma regra nos quatro lugares (item, termo,
 * página e opções) — Services\Translations.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('trs_item')) {
    /** Um item como está no banco, só com as traduções. */
    function trs_item(array $titles = [], array $slugs = [], array $fields = [], array $active = []): Item
    {
        $item = new Item();
        [$item->titleTranslations, $item->slugTranslations, $item->fieldsTranslations, $item->activeTranslations] = [$titles, $slugs, $fields, $active];
        return $item;
    }

    /** As colunas gravadas, na ordem título, slug, campos, marcação. */
    function trs_apply(?Item $item, array $data): array
    {
        return array_values(Translations::apply($item, $data, 'title'));
    }

    /** @return array<string,string> os erros */
    function trs_errors(callable $save): array
    {
        try {
            $save();
        } catch (ValidationException $e) {
            return $e->errors;
        }
        throw new RuntimeException('esperava ValidationException');
    }

    function trs_boot(): App
    {
        $app = sib_boot();
        $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $site['options'] = ['rodape' => ['label' => 'Rodapé', 'fields' => [['name' => 'frase', 'type' => 'text']]]];
        $prop->setValue($app->config, $site);
        $app->db->query('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT NULL, active_translations TEXT NULL, updated_at TEXT NULL)');
        Option::flushCache();
        return $app;
    }
}

test('Translations: só toca nos idiomas que vieram, e a marcação fica escrita', function () {
    trs_boot();
    $item = trs_item(['en' => 'Hello', 'es' => 'Hola'], [], ['en' => ['a' => '1']], ['es' => false]);
    check_same([], Translations::apply($item, ['title' => 'Olá'], 'title'), 'gravação sem tradução');
    check_same(
        [['en' => 'Hello', 'es' => 'Hola'], ['en' => 'hello-world'], ['en' => ['a' => '1']], ['es' => false, 'en' => true]],
        trs_apply($item, ['slug_translations' => ['en' => ' Hello, World ']])
    );
});

test('Translations: ativar, desativar e ativar de novo mantém o que está guardado', function () {
    trs_boot();
    $item = trs_item(['en' => 'Hello'], ['en' => 'hello'], ['en' => ['a' => '1']], ['en' => true]);
    foreach ([false, true] as $active) {
        check_same(
            [['en' => 'Hello'], ['en' => 'hello'], ['en' => ['a' => '1']], ['en' => $active]],
            trs_apply($item, ['active_translations' => ['en' => $active]])
        );
    }
});

test('Translations: um rascunho inativo fica guardado, mesmo sem título', function () {
    trs_boot();
    check_same(
        [[], [], ['en' => ['a' => 'x']], ['en' => false]],
        trs_apply(null, ['title_translations' => ['en' => ''], 'fields_translations' => ['en' => ['a' => 'x']], 'active_translations' => ['en' => false]])
    );
});

test('Translations: idioma que fica sem nada guardado sai de tudo, marcação incluída', function () {
    trs_boot();
    $item = trs_item(['en' => 'Hello', 'es' => 'Hola'], ['en' => 'hello'], ['en' => ['a' => '1']], ['en' => true, 'es' => true]);
    $nada = ['title_translations' => ['en' => null], 'slug_translations' => ['en' => ''], 'fields_translations' => ['en' => null]];
    $so_es = [['es' => 'Hola'], [], [], ['es' => true]];
    check_same($so_es, trs_apply($item, $nada), 'quem não conhece a marcação também remove');
    check_same($so_es, trs_apply($item, $nada + ['active_translations' => ['en' => null]]));
    check_same($so_es, trs_apply($item, $nada + ['active_translations' => ['en' => false]]), 'inativa sem nada é o mesmo que não ter');
    check_same([[], [], [], []], trs_apply(null, ['active_translations' => ['en' => false]]));
});

test('Translations: uma tradução ativa precisa de título', function () {
    trs_boot();
    $sem = fn(?Item $item, array $data): array => trs_errors(fn() => Translations::apply($item, $data, 'title'));
    $msg = 'A tradução em English está ativa e precisa de um título.';
    check_same(['title_translations.en' => $msg], $sem(null, ['active_translations' => ['en' => true]]));
    check_same(['title_translations.en' => $msg], $sem(null, ['fields_translations' => ['en' => ['a' => 'x']]]), 'sem a marcação, a que tem conteúdo é ativa');
    check_same(['title_translations.en' => $msg], $sem(trs_item([], [], ['en' => ['a' => 'x']], ['en' => false]), ['active_translations' => ['en' => true]]));
    check_same(['title_translations.en' => $msg], $sem(trs_item(['en' => 'Hello'], ['en' => 'hello']), ['title_translations' => ['en' => ' ']]), 'apagar o título de uma ativa');
    check_same(['title_translations.en', 'title_translations.es'], array_keys($sem(null, ['active_translations' => ['en' => true, 'es' => true]])));

    // Uma que já estava assim no banco não trava a edição do resto.
    $antiga = trs_item([], [], ['en' => ['a' => 'x']]);
    check_same([[], [], ['en' => ['a' => 'y']], ['en' => true]], trs_apply($antiga, ['fields_translations' => ['en' => ['a' => 'y']]]));
});

test('Translations: slug sem nenhuma letra ou número é um slug em branco', function () {
    trs_boot();
    check_same([['en' => 'Hi'], [], [], ['en' => true]], trs_apply(null, ['title_translations' => ['en' => 'Hi'], 'slug_translations' => ['en' => '!!!']]));
    check_same(['en' => '0'], trs_apply(null, ['title_translations' => ['en' => '0'], 'slug_translations' => ['en' => '0']])[1]);
});

test('item, termo e página gravam a marcação, e desativar não apaga', function () {
    $app = trs_boot();
    $app->db->query("ALTER TABLE terms ADD COLUMN created_at TEXT NULL");
    $json = fn(?Page $p, array $data): Page => PageService::updateJson('sobre', $app->config->page('sobre'), $data)->page;
    foreach ([
        'item' => ['title', fn(?Item $i, array $d): Item => ItemService::save('post', $i, $d + ['title' => 'Olá'])->item],
        'termo' => ['name', fn(?Term $t, array $d): Term => TermService::save('categoria', $t, $d + ['name' => 'Olá'])->term],
        'página' => ['title', fn(?Page $p, array $d): Page => PageService::updateCustom($p ?? PageService::createCustom('Olá', '', 'landing', null), $d)->page],
        'página do site.json' => ['title', $json],
    ] as $kind => [$title, $save]) {
        $saved = $save(null, ["{$title}_translations" => ['en' => 'Hello'], 'fields_translations' => ['en' => ['a' => 'x']], 'active_translations' => ['en' => true]]);
        check_same([['en' => 'Hello'], ['en' => ['a' => 'x']], ['en' => true]], [$saved->{"{$title}Translations"}, $saved->fieldsTranslations, $saved->activeTranslations], $kind);

        $saved = $save($saved, ['active_translations' => ['en' => false]]);
        check_same([['en' => 'Hello'], ['en' => ['a' => 'x']], ['en' => false]], [$saved->{"{$title}Translations"}, $saved->fieldsTranslations, $saved->activeTranslations], $kind);
        check_same(false, $saved->hasTranslationIn('en'), $kind);

        check_same(["{$title}_translations.es"], array_keys(trs_errors(fn() => $save($saved, ['active_translations' => ['es' => true]]))), $kind);
    }
});

test('termo sem nome na tradução: a mensagem fala em nome', function () {
    trs_boot();
    check_same(
        ['name_translations.en' => 'A tradução em English está ativa e precisa de um nome.'],
        trs_errors(fn() => TermService::save('categoria', null, ['name' => 'Olá', 'active_translations' => ['en' => true]]))
    );
});

test('página personalizada: o erro da tradução vem junto com os outros', function () {
    trs_boot();
    $page = PageService::createCustom('Olá', '', 'landing', null);
    check_same(['title', 'title_translations.en'], array_keys(trs_errors(fn() => PageService::updateCustom($page, ['title' => '', 'active_translations' => ['en' => true]]))));
});

test('opções: a marcação é gravada junto, e uma ativa pode estar toda em branco', function () {
    trs_boot();
    $maps = fn(): array => [Option::getTranslations('rodape'), Option::getActiveTranslations('rodape')];
    OptionService::save('rodape', ['frase' => 'Olá'], ['en' => ['frase' => 'Hello']]);
    check_same([['en' => ['frase' => 'Hello']], ['en' => true]], $maps(), 'sem a marcação, vale ativa');
    OptionService::save('rodape', ['frase' => 'Olá'], [], ['en' => false]);
    check_same([['en' => ['frase' => 'Hello']], ['en' => false]], $maps());
    check_same(['frase' => 'Olá'], Option::getGroupIn('rodape', 'en'));
    OptionService::save('rodape', ['frase' => 'Olá'], ['en' => ['frase' => '']], ['en' => true]);
    check_same(['frase' => ''], Option::getGroupIn('rodape', 'en'));
    OptionService::save('rodape', ['frase' => 'Olá'], ['en' => null], ['en' => null]);
    check_same([[], []], $maps());
});
