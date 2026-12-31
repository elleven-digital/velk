<?php

declare(strict_types=1);

use Velk\ActiveTranslation;
use Velk\App;
use Velk\Models\Item;
use Velk\Models\Option;
use Velk\Models\Page;
use Velk\Models\Term;
use Velk\Sitemap;

/**
 * Tradução ativa: um interruptor por idioma em cada item, termo, página e
 * grupo de opções. Ligada, o site usa a tradução inteira, com os campos vazios
 * dela; desligada, usa tudo do idioma padrão. Até a v3.11.0 cada campo em
 * branco caía sozinho no idioma padrão, e não havia como deixar um campo vazio
 * só num idioma.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('atv_records')) {
    /**
     * Um item, um termo e uma página personalizada com o mesmo conteúdo em
     * português e a tradução pedida.
     *
     * @return array<string, Item|Term|Page>
     */
    function atv_records(string $title, string $slug, ?array $fields, ?array $active, string $current = 'en'): array
    {
        $app = sib_boot($current);
        $ids = ['items' => sib_item('post', 'meu-post'), 'terms' => sib_term('categoria', 'meu-post')];
        sib_page('meu-post', [], 'meu-post', 'landing');
        $ids['pages'] = (int) $app->db->fetchColumn('SELECT id FROM pages');
        foreach ($ids as $table => $id) {
            $name = $table === 'terms' ? 'name' : 'title';
            $json = static fn(?array $map): ?string => $map === null ? null : json_encode($map, JSON_UNESCAPED_UNICODE);
            $app->db->update($table, [
                $name => 'Meu post',
                'fields' => $json(['resumo' => 'Olá', 'destaque' => true, 'lista' => [1]]),
                "{$name}_translations" => $json($title === '' ? null : ['en' => $title]),
                'slug_translations' => $json($slug === '' ? null : ['en' => $slug]),
                'fields_translations' => $json($fields === null ? null : ['en' => $fields]),
                'active_translations' => $json($active),
            ], ['id' => $id]);
        }
        return ['item' => Item::find($ids['items']), 'termo' => Term::find($ids['terms']), 'página' => Page::findByKey('meu-post')];
    }

    function atv_title(Item|Term|Page $record, string $lang): string
    {
        return $record instanceof Term ? $record->nameIn($lang) : $record->titleIn($lang);
    }

    /** O último pedaço do endereço que o registro monta e o que ele de fato abre, em inglês. */
    function atv_address(Item|Term|Page $record): array
    {
        $config = App::instance()->config;
        $opens = static fn(string $slug): bool => match (true) {
            $record instanceof Item => Item::findBySlugIn('post', $slug, 'en', 'pt-BR') !== null,
            $record instanceof Term => Term::findBySlugIn('categoria', $slug, 'en', 'pt-BR') !== null,
            default => Page::resolveByUrl('/' . $slug, $config, 'en') !== null,
        };
        return [basename($record->url()), array_values(array_filter(['my-post', 'meu-post'], $opens))];
    }
}

test('ActiveTranslation::isActive: a marcação manda; sem ela, vale ativa a que tem algo guardado', function () {
    check_same(true, ActiveTranslation::isActive(['en' => true], 'en', []));
    check_same(false, ActiveTranslation::isActive(['en' => false], 'en', ['en' => 'About']));
    check_same(true, ActiveTranslation::isActive([], 'en', ['en' => 'About'], []));
    check_same(true, ActiveTranslation::isActive([], 'en', [], ['en' => ['resumo' => '']]));
    check_same(false, ActiveTranslation::isActive([], 'en', ['en' => ''], ['en' => []], ['es' => 'x']));
    check_same(false, ActiveTranslation::isActive(['es' => true], 'en'));
});

test('ActiveTranslation::fields: os campos comuns são sempre os do idioma padrão', function () {
    $default = ['texto' => 'Olá', 'foto' => 7];
    check_same(['texto' => ''], ActiveTranslation::fields($default, ['texto' => ''], []));
    check_same(['texto' => '', 'foto' => 7], ActiveTranslation::fields($default, ['texto' => ''], ['foto']));
    check_same(['texto' => 'Hi', 'foto' => 7], ActiveTranslation::fields($default, ['texto' => 'Hi', 'foto' => 9], ['foto']));
    check_same(['texto' => 'Hi'], ActiveTranslation::fields(['texto' => 'Olá'], ['texto' => 'Hi', 'foto' => 9], ['foto']));
});

test('tradução ativa: o site usa a tradução inteira, e o que está vazio fica vazio', function () {
    foreach (atv_records('My post', 'my-post', ['resumo' => '', 'lista' => []], ['en' => true]) as $kind => $record) {
        check_same(true, $record->hasTranslationIn('en'), $kind);
        check_same('My post', atv_title($record, 'en'), $kind);
        check_same('', $record->fieldIn('resumo', 'en'), "{$kind}: texto vazio");
        check_same([], $record->fieldIn('lista', 'en'), "{$kind}: lista vazia");
        check_same(null, $record->fieldIn('destaque', 'en'), "{$kind}: o que a tradução não tem");
        check_same('reserva', $record->fieldIn('destaque', 'en', 'reserva'), $kind);
        check_same(['resumo' => '', 'lista' => []], $record->fieldsIn('en'), $kind);
        check_same('', $record->field('resumo'), "{$kind}: no idioma do visitante");
        check_same('Olá', $record->fieldIn('resumo', 'pt-BR'), $kind);
        check_same(['my-post', ['my-post']], atv_address($record), "{$kind}: endereço");
    }
});

test('tradução inativa: tudo vem do idioma padrão, e o que estava traduzido fica guardado', function () {
    foreach (atv_records('My post', 'my-post', ['resumo' => 'Hi'], ['en' => false]) as $kind => $record) {
        check_same(false, $record->hasTranslationIn('en'), $kind);
        check_same('Meu post', atv_title($record, 'en'), $kind);
        check_same('Olá', $record->fieldIn('resumo', 'en'), $kind);
        check_same($record->fields, $record->fieldsIn('en'), $kind);
        check_same(['meu-post', ['meu-post']], atv_address($record), "{$kind}: endereço");
        check_same(['en' => ['resumo' => 'Hi']], $record->fieldsTranslations, "{$kind}: guardado");
    }
});

test('tradução sem a marcação (gravada por script ou SQL) vale como ativa', function () {
    foreach (atv_records('My post', 'my-post', ['resumo' => 'Hi'], null) as $kind => $record) {
        check_same(true, $record->hasTranslationIn('en'), $kind);
        check_same('Hi', $record->fieldIn('resumo', 'en'), $kind);
        check_same(null, $record->fieldIn('destaque', 'en'), $kind);
        check_same(['my-post', ['my-post']], atv_address($record), "{$kind}: endereço");
        check_same(false, $record->hasTranslationIn('es'), "{$kind}: idioma sem nada");
        check_same('Olá', $record->fieldIn('resumo', 'es'), $kind);
        check_same(true, $record->hasTranslationIn('pt-BR'), "{$kind}: o idioma padrão está sempre lá");
    }
});

test('tradução ativa: sem título nem slug próprios, usa os do idioma padrão', function () {
    foreach (atv_records('', '', ['resumo' => 'Hi'], ['en' => true]) as $kind => $record) {
        check_same('Meu post', atv_title($record, 'en'), $kind);
        check_same(['meu-post', ['meu-post']], atv_address($record), $kind);
    }
});

test('hierarquia: cada nível usa o slug traduzido só se a tradução dele está ativa', function () {
    $app = sib_boot('en');
    $parent = sib_item('docs', 'guia', ['en' => 'guide']);
    $child = sib_item('docs', 'instalar', ['en' => 'install'], $parent);
    check_same('/docs/guide/install', Item::fullPath(Item::find($child), $app->config, 'en'));

    $app->db->update('items', ['active_translations' => json_encode(['en' => false])], ['id' => $parent]);
    check_same('/docs/guia/install', Item::fullPath(Item::find($child), $app->config, 'en'));
    check_same($child, Item::findByPath('docs', ['guia', 'install'], 'en', 'pt-BR')?->id);
    check_same(null, Item::findByPath('docs', ['guide', 'install'], 'en', 'pt-BR'));

    sib_page('empresa', ['en' => 'company'], 'empresa', 'landing');
    sib_page('time', ['en' => 'team'], 'time', 'landing', 'empresa');
    $app->db->query('UPDATE pages SET active_translations = ? WHERE page_key = ?', [json_encode(['en' => false]), 'empresa']);
    check_same('/empresa/team', Page::fullPath('time', $app->config, 'en'));
    check_same('time', Page::resolveByUrl('/empresa/team', $app->config, 'en')['key'] ?? null);
    check_same(null, Page::resolveByUrl('/company/team', $app->config, 'en'));
});

test('sitemap: o endereço do idioma é o da tradução só quando ela está ativa', function () {
    foreach ([['en' => true], null, ['en' => false]] as $active) {
        atv_records('My post', 'my-post', ['resumo' => 'Hi'], $active);
        $xml = Sitemap::generate(App::instance()->config);
        foreach (['/en/post/', '/en/'] as $prefix) {
            [$in, $out] = $active === ['en' => false] ? ['meu-post', 'my-post'] : ['my-post', 'meu-post'];
            check(str_contains($xml, $prefix . $in . '"'), json_encode($active) . ": falta {$prefix}{$in}");
            check(!str_contains($xml, $prefix . $out . '"'), json_encode($active) . ": sobra {$prefix}{$out}");
        }
    }
});

test('opções: option() e options() seguem a mesma regra', function () {
    $app = sib_boot('en');
    Option::flushCache();
    $app->db->query('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT NULL, active_translations TEXT NULL, updated_at TEXT NULL)');
    $values = ['slogan' => 'Olá', 'fone' => '11 4000', 'redes' => [['url' => '/pt']]];
    $app->db->insert('settings', [
        'setting_key' => 'options.rodape', 'value' => json_encode($values),
        'value_translations' => json_encode(['en' => ['slogan' => 'Hello', 'fone' => '', 'redes' => [['url' => '']]]]),
    ]);
    foreach ([null, ['en' => true]] as $active) {
        $app->db->update('settings', ['active_translations' => $active === null ? null : json_encode($active)], ['setting_key' => 'options.rodape']);
        check_same(['slogan' => 'Hello', 'fone' => '', 'redes' => [['url' => '']]], options('rodape'));
        check_same('Hello', option('rodape.slogan'));
        check_same('', option('rodape.fone'));
        check_same('', option('rodape.redes.0.url'), 'uma linha da lista traduzida não mistura os idiomas');
        check_same('x', option('rodape.nao_existe', 'x'));
        check_same(true, Option::hasTranslationIn('rodape', 'en'));
    }

    $app->db->update('settings', ['active_translations' => json_encode(['en' => false])], ['setting_key' => 'options.rodape']);
    check_same($values, options('rodape'));
    check_same('/pt', option('rodape.redes.0.url'));
    check_same(false, Option::hasTranslationIn('rodape', 'en'));
    check_same(true, Option::hasTranslationIn('rodape', 'pt-BR'));
    Option::flushCache();
});
