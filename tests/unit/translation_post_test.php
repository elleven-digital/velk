<?php

declare(strict_types=1);

use Velk\Admin\Controllers\ItemController;
use Velk\Admin\Controllers\OptionController;
use Velk\Admin\Controllers\PageController;
use Velk\Admin\Controllers\TermController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Models\Item;
use Velk\Models\Option;
use Velk\Models\Page;
use Velk\Models\Term;
use Velk\Request;
use Velk\Response;

/**
 * As cinco telas do painel com abas de idioma (item, termo, página do
 * site.json, página personalizada e opções) mostram e gravam a tradução do
 * mesmo jeito: a caixa "Tradução ativa" no topo da aba decide.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/** @var array<string, array{0: string, 1: ?string}> tela => [endereço, chave do título] */
const TPO_SCREENS = [
    'item' => ['/admin/items/post/1', 'title'],
    'termo' => ['/admin/taxonomies/categoria/1', 'name'],
    'página do site.json' => ['/admin/pages/sobre', 'title'],
    'página personalizada' => ['/admin/pages/promo', 'title'],
    'opções' => ['/admin/options/rodape', null],
];

/** O que o navegador manda de uma aba em que ninguém escreveu. */
const TPO_BLANK = ['frase' => '', 'corpo' => '<p></p>'];

if (!function_exists('tpo_boot')) {
    function tpo_boot(): App
    {
        $app = sib_boot();
        $core = dirname(__DIR__, 2) . '/core';
        $app->adminI18n = new \Velk\Admin\I18n($core . '/Admin/lang', 'pt', 'en');
        $env = new ReflectionProperty(Config::class, 'env');
        $env->setValue($app->config, ['paths' => ['core' => $core]] + $env->getValue($app->config));
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $fields = [
            ['name' => 'frase', 'type' => 'text', 'required' => true],
            ['name' => 'corpo', 'type' => 'richtext'],
            ['name' => 'destaque', 'type' => 'boolean'],
            ['name' => 'fone', 'type' => 'text', 'translatable' => false],
        ];
        $site['item_types']['post']['fields'] = $fields;
        $site['taxonomies']['categoria']['fields'] = $fields;
        $site['pages']['sobre']['fields'] = $fields;
        $site['page_templates']['landing']['fields'] = $fields;
        $site['options'] = ['rodape' => ['label' => 'Rodapé', 'fields' => $fields]];
        $prop->setValue($app->config, $site);

        $app->db->query('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT NULL, active_translations TEXT NULL, updated_at TEXT NULL)');
        $app->db->query('CREATE TABLE users (
            id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
            role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
        )');
        $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
            VALUES (1, 'admin@teste.dev', '', 'Admin', 'admin', 0, 'pt', '2026-01-01 00:00:00')");
        $app->session = new \Velk\Session();
        $app->auth = new Auth($app->db, $app->session);
        $app->session->put('user_id', 1);
        Option::flushCache();

        sib_item('post', 'um');
        sib_term('categoria', 'um');
        sib_page('sobre');
        sib_page('promo', [], 'promo', 'landing');
        $default = json_encode(['frase' => 'Olá', 'corpo' => '<p>Corpo</p>', 'destaque' => true, 'fone' => '11 4000']);
        foreach (['items', 'terms', 'pages'] as $table) {
            $app->db->query("UPDATE {$table} SET fields = ?", [$default]);
        }
        $app->db->insert('settings', ['setting_key' => 'options.rodape', 'value' => $default]);
        return $app;
    }

    /** A tela; com `$post`, o envio dela. */
    function tpo_request(string $path, ?array $post = null): Response
    {
        $app = App::instance();
        if ($post !== null) {
            $post['_csrf'] = $app->session->csrfToken();
        }
        $request = new Request($post === null ? 'GET' : 'POST', $path, [], $post ?? [], [], ['REQUEST_URI' => $path], []);
        [, , $kind, $a, $b] = explode('/', $path) + [4 => null];
        return match ($kind) {
            'items' => (new ItemController())->edit($request, ['type' => $a, 'id' => $b]),
            'taxonomies' => (new TermController())->edit($request, ['taxonomy' => $a, 'id' => $b]),
            'pages' => (new PageController())->edit($request, ['key' => $a]),
            'options' => (new OptionController())->edit($request, ['key' => $a]),
        };
    }

    /** O envio da tela com a aba do inglês como a pessoa deixou. `$active` null: sem a caixa. */
    function tpo_save(string $path, ?string $titleKey, ?string $active, string $title, array $fields): Response
    {
        $post = ['title' => 'Olá', 'name' => 'Olá', 'slug' => 'um', 'status' => 'published', 'template' => 'landing', 'parent' => '',
            'fields' => ['frase' => 'Olá', 'corpo' => '<p>Corpo</p>', 'destaque' => '1', 'fone' => '11 4000'],
            'fields_translations' => ['en' => $fields]];
        if ($titleKey !== null) {
            $post += ["{$titleKey}_translations" => ['en' => $title], 'slug_translations' => ['en' => '']];
        }
        if ($active !== null) {
            $post['active_translations'] = ['en' => $active];
        }
        $app = App::instance();
        $app->session->getFlash('error');
        return tpo_request($path, $post);
    }

    /** O que está guardado em inglês: [título, campos do tema, marcação]. */
    function tpo_stored(string $kind): array
    {
        if ($kind === 'opções') {
            return [null, Option::getTranslations('rodape')['en'] ?? null, Option::getActiveTranslations('rodape')['en'] ?? null];
        }
        $record = ['item' => fn() => Item::find(1), 'termo' => fn() => Term::find(1), 'página do site.json' => fn() => Page::findByKey('sobre'), 'página personalizada' => fn() => Page::findByKey('promo')][$kind]();
        $fields = $record->fieldsTranslations['en'] ?? null;
        $seo = array_flip(array_column(\Velk\Admin\SeoFields::fields(), 'name'));
        return [($record->titleTranslations ?? $record->nameTranslations)['en'] ?? null, $fields === null ? null : array_diff_key($fields, $seo), $record->activeTranslations['en'] ?? null];
    }
}

test('painel: marcar a primeira vez grava a aba como está, em branco onde está em branco', function () {
    foreach (TPO_SCREENS as $kind => [$path, $title]) {
        tpo_boot();
        tpo_save($path, $title, '1', 'Hello', ['frase' => 'Hi', 'corpo' => '<p></p>', 'fone' => 'forjado']);
        check_same([$title === null ? null : 'Hello', ['frase' => 'Hi', 'corpo' => '', 'destaque' => false], true], tpo_stored($kind), $kind);
    }
});

test('painel: desmarcar guarda o rascunho, e a aba volta com ele', function () {
    foreach (TPO_SCREENS as $kind => [$path, $title]) {
        tpo_boot();
        $draft = ['frase' => 'Half', 'corpo' => '<p>way</p>', 'destaque' => '1'];
        tpo_save($path, $title, '0', '', $draft);
        check_same([null, ['frase' => 'Half', 'corpo' => '<p>way</p>', 'destaque' => true], false], tpo_stored($kind), $kind);
        check(str_contains(tpo_request($path)->getBody(), 'name="fields_translations[en][frase]" id="fields_translations_en__frase" value="Half"'), "{$kind}: rascunho na tela");
    }
});

test('painel: aba nunca ativada e em branco não grava nada, e esvaziar uma inativa a remove', function () {
    foreach (TPO_SCREENS as $kind => [$path, $title]) {
        tpo_boot();
        tpo_save($path, $title, '0', '', TPO_BLANK);
        check_same([null, null, null], tpo_stored($kind), $kind);
        tpo_save($path, $title, '0', 'Hello', ['frase' => 'Hi']);
        tpo_save($path, $title, '0', '', TPO_BLANK);
        check_same([null, null, null], tpo_stored($kind), "{$kind}: esvaziada");
    }
});

test('painel: uma tela aberta antes desta versão, sem a caixa, não mexe na tradução guardada', function () {
    foreach (TPO_SCREENS as $kind => [$path, $title]) {
        tpo_boot();
        tpo_save($path, $title, '1', 'Hello', ['frase' => 'Hi']);
        $before = tpo_stored($kind);
        tpo_save($path, $title, null, '', TPO_BLANK);
        check_same($before, tpo_stored($kind), $kind);
    }
});

test('painel: ativa sem título não salva, e o erro aparece', function () {
    foreach (array_filter(TPO_SCREENS, static fn(array $s): bool => $s[1] !== null) as $kind => [$path, $title]) {
        $app = tpo_boot();
        $res = tpo_save($path, $title, '1', '', ['frase' => 'Hi']);
        $message = 'A tradução em English está ativa e precisa de um ' . ($title === 'name' ? 'nome' : 'título') . '.';
        check_same([null, null, null], tpo_stored($kind), $kind);
        if ($kind === 'página personalizada') {
            check(str_contains($res->getBody(), '<div class="flash flash--error">' . $message . '</div>'), "{$kind}: no topo da tela");
            continue;
        }
        check_same($path, $res->getHeader('Location'), $kind);
        check_same($message, $app->session->getFlash('error'), $kind);
    }
});

test('painel: o topo da aba diz o que o site usa, e os campos só aparecem com a tradução ativa', function () {
    foreach (TPO_SCREENS as $kind => [$path, $title]) {
        tpo_boot();
        foreach (['0' => false, '1' => true] as $value => $active) {
            tpo_save($path, $title, (string) $value, 'Hello', ['frase' => 'Hi']);
            preg_match('#data-lang-panel="en" hidden>.*?data-lang-panel="es"#s', tpo_request($path)->getBody(), $m);
            $html = $m[0];
            check(str_contains($html, '<input type="hidden" name="active_translations[en]" value="0">'), "{$kind}: sem marcar, vai 0 no envio");
            check(preg_match('#<input type="checkbox" name="active_translations\[en\]" value="1"([^>]*)>\s*<span>Tradução ativa</span>#', $html, $m) === 1, "{$kind}: caixa");
            check_same($active, str_contains($m[1], ' checked'), $kind);
            // A caixa é um controle, e a mensagem vem depois, no bloco dela.
            check(preg_match('#<div class="lang-panel__note">(.*?)</div>#s', $html, $note) === 1 && !str_contains($note[1], '<input'), "{$kind}: a caixa fica fora da mensagem");
            check(strpos($html, 'data-translation-switch') < strpos($html, 'lang-panel__note'), "{$kind}: a caixa vem antes da mensagem");
            foreach ([
                'O site em English usa só o que está nesta aba.' => $active,
                'Os campos iguais em todos os idiomas ficam na aba Português.' => $active,
                'O site em English usa o conteúdo em Português.' => !$active,
            ] as $line => $visible) {
                check(preg_match('#<(?:p|div)[^>]*?( hidden)?>\s*' . preg_quote($line, '#') . '#', $html, $m) === 1, "{$kind}: {$line}");
                check_same($visible, ($m[1] ?? '') === '', "{$kind}: {$line}");
            }
            check(preg_match('#<div data-translation-on( hidden)?>(?:(?!data-translation-on).)*?\[en\]\[frase\]#s', $html, $m) === 1, "{$kind}: campos");
            check_same($active, ($m[1] ?? '') === '', "{$kind}: campos à vista");
            check(!str_contains($html, 'fields_translations[en][fone]'), "{$kind}: campo comum");
            if ($title !== null) {
                check(preg_match("#name=\"{$title}_translations\\[en\\]\"[^>]* data-required[ >]#", $html) === 1, "{$kind}: título obrigatório com a tradução ativa");
                // Não é um valor que entra se ficar em branco: é o que traduzir.
                $original = $kind === 'página do site.json' ? 'Sobre' : 'Olá';
                check(str_contains($html, "<p class=\"field__help\">Em Português: {$original}</p>"), "{$kind}: o título no idioma padrão, para traduzir");
            }
        }
    }
});
