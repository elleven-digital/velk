<?php

declare(strict_types=1);

use Velk\App;
use Velk\Database;
use Velk\Models\ConfigTranslation;
use Velk\Models\Item;
use Velk\Models\Language;
use Velk\Models\Media;
use Velk\Models\Option;
use Velk\Models\Page;
use Velk\Models\Term;
use Velk\Models\TrackingScript;

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Uma página repete muito a mesma leitura: o idioma de cada link, a página de
 * cada item do menu, a mesma foto no topo e no rodapé. Numa página de blog em
 * inglês eram 490 consultas, 353 delas a mesma. Database::remember() guarda o
 * que a requisição já leu, até a próxima escrita.
 */
if (!function_exists('rrd_boot')) {
    /** O site multilíngue de mentira, com as tabelas que faltam. */
    function rrd_boot(): App
    {
        $app = sib_boot('en');
        $pdo = rrd_pdo();
        $pdo->exec('CREATE TABLE media (id INTEGER PRIMARY KEY, filename TEXT, original_name TEXT, mime TEXT, size INTEGER,
            width INTEGER, height INTEGER, alt TEXT, alt_translations TEXT, meta TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT, active_translations TEXT NULL)');
        $pdo->exec('CREATE TABLE tracking_scripts (id INTEGER PRIMARY KEY, label TEXT, code TEXT, location TEXT,
            category TEXT, enabled INTEGER, sort_order INTEGER, created_at TEXT)');
        $pdo->exec("INSERT INTO media (id, filename, original_name, mime, size, created_at) VALUES (1, 'a.jpg', 'a.jpg', 'image/jpeg', 1, '2026-01-01')");
        $pdo->exec("INSERT INTO settings (setting_key, value, value_translations) VALUES ('options.contato', '{\"fone\":\"11\"}', '{\"en\":{\"fone\":\"+55 11\"}}')");
        $pdo->exec("INSERT INTO tracking_scripts VALUES (1, 'GTM', 'a', 'head', '', 1, 0, '2026-01-01'),
            (2, 'Pixel', 'b', 'head', 'marketing', 1, 1, '2026-01-01'), (3, 'Chat', 'c', 'body_end', '', 1, 0, '2026-01-01'),
            (4, 'Antigo', 'd', 'body_start', 'marketing', 0, 0, '2026-01-01')");
        $pdo->exec("INSERT INTO config_translations (config_type, config_key, translations) VALUES
            ('item_type', 'post', '{\"slug\":{\"en\":\"news\"}}'), ('taxonomy', 'categoria', '{\"slug\":{\"en\":\"category\"}}')");
        Option::flushCache();
        return $app;
    }

    function rrd_pdo(): SibPdo
    {
        return (new ReflectionProperty(Database::class, 'pdo'))->getValue(App::instance()->db);
    }

    /** Quantas consultas $do faz. */
    function rrd_count(Closure $do): int
    {
        $before = sib_queries();
        $do();
        return sib_queries() - $before;
    }
}

test('remember(): a mesma leitura vai ao banco uma vez, até a próxima escrita', function () {
    $db = sib_boot()->db;
    $read = static fn(): int => $db->remember('total', static fn(): int => (int) $db->fetchColumn('SELECT COUNT(*) FROM items'));

    check_same(0, $read());
    check_same(0, rrd_count($read), 'repetida: nenhuma consulta');
    sib_item('post', 'um');
    check_same(1, $read(), 'depois de um INSERT');
    $db->update('items', ['title' => 'x'], ['id' => 1]);
    check_same(1, rrd_count($read), 'depois de um UPDATE volta ao banco');
    $db->delete('items', ['id' => 1]);
    check_same(0, $read(), 'depois de um DELETE');
});

test('remember(): null também é resposta guardada', function () {
    $db = sib_boot()->db;
    $calls = 0;
    $read = static function () use ($db, &$calls): mixed {
        return $db->remember('nada', static function () use (&$calls) { $calls++; return null; });
    };
    check_same(null, $read());
    check_same(null, $read());
    check_same(1, $calls);
});

test('remember(): em transação lê sempre do banco, e um rollback não deixa valor velho', function () {
    $db = sib_boot()->db;
    $read = static fn(): int => $db->remember('total', static fn(): int => (int) $db->fetchColumn('SELECT COUNT(*) FROM items'));
    check_same(0, $read());
    try {
        $db->transaction(function () use ($read): void {
            sib_item('post', 'um');
            check_same(1, $read(), 'dentro da transação vê o que ela gravou');
            check_same(1, rrd_count($read), 'e não guarda');
            throw new RuntimeException('desfaz');
        });
    } catch (RuntimeException) {
    }
    check_same(0, $read(), 'depois do rollback');
});

test('remember(): depois de pegar uma trava, lê de novo', function () {
    $db = sib_boot()->db;
    $define = method_exists(rrd_pdo(), 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    rrd_pdo()->{$define}('GET_LOCK', static fn(): int => 1, 2);
    $read = static fn(): string => $db->remember('x', static fn(): string => uniqid('', true));
    $before = $read();
    check_same($before, $read());
    $db->fetchColumn("SELECT GET_LOCK('velk', 0)");
    check($before !== $read(), 'outra requisição pode ter gravado enquanto esta esperava');
});

test('remember(): quem usa o PDO direto desliga a memória, porque a escrita dele não passa por aqui', function () {
    $db = sib_boot()->db;
    $read = static fn(): int => $db->remember('total', static fn(): int => (int) $db->fetchColumn('SELECT COUNT(*) FROM languages'));
    check_same(3, $read());
    $pdo = $db->pdo();
    $pdo->exec("DELETE FROM languages WHERE code = 'es'");
    check_same(2, $read());
    $pdo->exec("DELETE FROM languages WHERE code = 'en'");
    check_same(1, $read());
});

test('remember(): a memória tem limite', function () {
    $db = sib_boot()->db;
    for ($i = 0; $i < 5000; $i++) {
        $db->remember("k{$i}", static fn(): int => $i);
    }
    $kept = (new ReflectionProperty(Database::class, 'remembered'))->getValue($db);
    check(count($kept) <= 1000, 'guardados: ' . count($kept));
});

test('uma página inteira: cada idioma, página, foto, termo e item é lido uma vez', function () {
    rrd_boot();
    $item = sib_item('post', 'meu-post');
    $term = sib_term('categoria', 'dicas');
    sib_page('sobre', ['en' => 'about']);

    $reads = [
        'idioma' => static fn() => Language::find('en'),
        'idioma pelo prefixo' => static fn() => Language::findByPrefix('/en'),
        'idiomas' => static fn() => Language::all(true),
        'página' => static fn() => Page::findByKey('sobre'),
        'página sem linha' => static fn() => Page::findByKey('servicos'),
        'mídia' => static fn() => Media::find(1),
        'termo' => static fn() => Term::find($term),
        'termos' => static fn() => Term::all('categoria'),
        'item' => static fn() => Item::find($item),
        'opção' => static fn() => Option::getGroupIn('contato', 'en'),
    ];
    foreach ($reads as $what => $read) {
        $first = $read();
        check_same(0, rrd_count($read), $what);
        check(serialize($first) === serialize($read()), "{$what}: a mesma resposta");
    }
    check_same('+55 11', Option::getGroupIn('contato', 'en')['fone']);
});

test('endereços de tipos e taxonomias traduzidos: uma consulta para todos', function () {
    $app = rrd_boot();
    $slugs = [];
    check_same(1, rrd_count(function () use ($app, &$slugs): void {
        $slugs = [
            $app->config->itemTypeSlugIn('post', 'en'), $app->config->itemTypeSlugIn('docs', 'en'),
            $app->config->taxonomySlugIn('categoria', 'en'), $app->config->itemTypeSlugIn('post', 'es'),
        ];
    }));
    check_same(['news', 'docs', 'category', 'post'], $slugs);
    ConfigTranslation::set('item_type', 'post', 'slug', 'en', 'stories');
    check_same('stories', $app->config->itemTypeSlugIn('post', 'en'), 'a tela do painel grava e já vale');
});

test('scripts: uma consulta para as três posições e para o consentimento', function () {
    rrd_boot();
    $out = [];
    check_same(1, rrd_count(function () use (&$out): void {
        $out = [
            'gated' => TrackingScript::hasConsentGated(),
            'head' => array_column(TrackingScript::forOutput('head'), 'label'),
            'body_start' => array_column(TrackingScript::forOutput('body_start'), 'label'),
            'body_end' => array_column(TrackingScript::forOutput('body_end'), 'label'),
        ];
    }));
    check_same(['gated' => true, 'head' => ['GTM', 'Pixel'], 'body_start' => [], 'body_end' => ['Chat']], $out);
});

test('página guardada: mexer no objeto de um não muda o do outro', function () {
    rrd_boot();
    sib_page('sobre', ['en' => 'about']);
    $a = Page::findByKey('sobre');
    $a->title = 'mexido';
    $a->fields['x'] = 1;
    $b = Page::findByKey('sobre');
    check_same('Sobre', $b->title);
    check_same([], $b->fields);
});

test('outline(): todas as páginas numa consulta, sem o conteúdo', function () {
    rrd_boot();
    sib_page('sobre', ['en' => 'about']);
    App::instance()->db->update('pages', ['fields' => '{"texto":"longo"}'], ['page_key' => 'sobre']);
    sib_page('promo', ['en' => 'sale'], 'promocao', 'landing');
    $rows = [];
    check_same(1, rrd_count(function () use (&$rows): void {
        $rows = [Page::outline('sobre'), Page::outline('promo'), Page::outline('servicos')];
    }));
    check_same(['Sobre', []], [$rows[0]->title, $rows[0]->fields]);
    check_same(['promocao', 'landing', 'sale'], [$rows[1]->slug, $rows[1]->template, $rows[1]->slugTranslationFor('en')]);
    check_same(null, $rows[2]);
});

test('outline(): a chave com outra caixa é a mesma página, como no MySQL', function () {
    $app = rrd_boot();
    // A linha foi gravada como "Sobre"; o site.json passou a dizer "sobre".
    sib_page('Sobre', ['en' => 'about']);
    check_same('/about', Page::fullPath('sobre', $app->config, 'en'));
    check_same('sobre', Page::resolveByUrl('/about', $app->config, 'en')['key'] ?? null);
});

test('filhas de uma página: uma consulta para a árvore inteira', function () {
    $app = rrd_boot();
    sib_page('a', [], 'a', 'landing', 'servicos');
    sib_page('b', [], 'b', 'landing', 'a');
    sib_page('c', [], 'c', 'landing', 'b');
    sib_page('orfa', [], null, null, 'a'); // linha de uma página do site.json: o pai dela vem do JSON
    $keys = [];
    check_same(1, rrd_count(function () use ($app, &$keys): void {
        $keys = Page::descendantKeys('servicos', $app->config);
    }));
    sort($keys);
    check_same(['a', 'b', 'c', 'consultoria'], $keys);
});

test('canonical, hreflang e seletor de idiomas: as consultas não crescem com o número de páginas', function () {
    $count = static function (int $pages): int {
        rrd_boot();
        sib_page('sobre', ['en' => 'about']);
        for ($i = 0; $i < $pages; $i++) {
            sib_page("p{$i}", ['en' => "page-{$i}"], "pagina-{$i}", 'landing', $i > 0 ? 'p' . ($i - 1) % 5 : null);
        }
        $_SERVER['REQUEST_URI'] = '/en/about';
        return rrd_count(function (): void {
            check_same('https://site.test/en/about', the_canonical());
            the_hreflangs();
            check_same(['/sobre', '/en/about', '/es/sobre'], array_column(lang_switcher(), 'url'));
        });
    };
    $few = $count(2);
    check($few <= 8, "com 2 páginas: {$few} consultas");
    check_same($few, $count(40), 'com 40 páginas');
});

test('canonical, hreflang e seletor num item: cada endereço é procurado uma vez', function () {
    rrd_boot();
    sib_item('post', 'meu-post', ['en' => 'my-post']);
    $_SERVER['REQUEST_URI'] = '/en/news/my-post';
    $links = static function (): array {
        return [the_canonical(), the_hreflangs(), array_column(lang_switcher(), 'url')];
    };
    $first = $links();
    check_same(['/post/meu-post', '/en/news/my-post', '/es/post/meu-post'], $first[2]);
    check_same(0, rrd_count($links), 'de novo, no rodapé');
    check_same($first, $links());
});

test('menu do painel: uma consulta para os números de todos os tipos, e uma por espécie de formulário', function () {
    rrd_boot();
    foreach (['um', 'dois'] as $slug) {
        sib_item('post', $slug);
    }
    sib_item('docs', 'guia', [], null, 'draft');
    rrd_pdo()->exec('CREATE TABLE form_submissions (id INTEGER PRIMARY KEY, form_id TEXT, blocked_by TEXT, pending_step TEXT)');
    rrd_pdo()->exec("INSERT INTO form_submissions (form_id, blocked_by, pending_step) VALUES
        ('contato', NULL, NULL), ('contato', NULL, NULL), ('contato', 'honeypot', NULL), ('contato', NULL, 'etapa-2'), ('orcamento', NULL, NULL)");
    rrd_pdo()->exec('CREATE TABLE registrations (id INTEGER PRIMARY KEY, form_id TEXT, status TEXT, blocked_by TEXT)');
    rrd_pdo()->exec("INSERT INTO registrations (form_id, status, blocked_by) VALUES
        ('curso', 'confirmed', NULL), ('curso', 'pending', NULL), ('curso', 'confirmed', 'spam'), ('palestra', 'confirmed', NULL)");

    $counts = [];
    check_same(1, rrd_count(function () use (&$counts): void { $counts = Item::countsByType(); }), 'itens');
    ksort($counts);
    check_same(['docs' => 1, 'post' => 2], $counts);

    check_same(1, rrd_count(function () use (&$counts): void {
        $counts = array_map(\Velk\Models\FormSubmission::count(...), ['contato', 'orcamento', 'vazio']);
    }), 'mensagens');
    check_same([2, 1, 0], $counts);

    check_same(1, rrd_count(function () use (&$counts): void {
        $counts = array_map(\Velk\Services\RegistrationService::confirmedCount(...), ['curso', 'palestra', 'vazio']);
    }), 'inscrições');
    check_same([1, 1, 0], $counts);
});

test('campo item repetido: a lista de opções é lida uma vez, sem o conteúdo dos itens', function () {
    $app = rrd_boot();
    $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
    foreach (['Zebra', 'abelha', 'Rascunho'] as $i => $title) {
        $id = sib_item('post', "p{$i}", [], null, $title === 'Rascunho' ? 'draft' : 'published');
        $app->db->update('items', ['title' => $title, 'fields' => json_encode(['texto' => str_repeat('x', 5000)])], ['id' => $id]);
    }
    $field = ['name' => 'ref', 'type' => 'item', 'item_type' => 'post', 'label' => 'Post'];
    $html = [];
    $n = rrd_count(function () use ($field, &$html): void {
        for ($i = 0; $i < 5; $i++) {
            $html[] = \Velk\FieldRenderer::render($field + ['x' => $i], null);
        }
    });
    check_same(1, $n);
    preg_match_all('/data-title="([^"]+)"/', $html[0], $m);
    check_same(['abelha', 'Zebra'], $m[1], 'só os publicados, em ordem alfabética');
});

test('termos de uma lista de itens: uma consulta para a lista, não uma por cartão', function () {
    $app = rrd_boot();
    $dicas = sib_term('categoria', 'dicas');
    $avisos = sib_term('categoria', 'avisos');
    $tema = sib_term('secao', 'tema');
    $ids = [];
    foreach (['a', 'b', 'c'] as $slug) {
        $ids[$slug] = sib_item('post', $slug);
    }
    foreach ([[$ids['a'], $dicas], [$ids['a'], $avisos], [$ids['b'], $dicas], [$ids['b'], $tema]] as [$item, $term]) {
        $app->db->insert('item_term', ['item_id' => $item, 'term_id' => $term]);
    }

    $items = Item::published('post');
    $seen = [];
    check_same(1, rrd_count(function () use ($items, &$seen): void {
        foreach ($items as $item) {
            $seen[$item->slug] = array_column($item->terms(), 'slug');
        }
    }));
    ksort($seen);
    check_same(['a' => ['avisos', 'dicas'], 'b' => ['dicas', 'tema'], 'c' => []], $seen, 'em ordem de nome');

    $a = Item::find($ids['a']);
    $b = Item::find($ids['b']);
    check_same(['tema'], array_column($b->terms('secao'), 'slug'), 'só da taxonomia pedida');
    $b->setTerms('secao', []);
    check_same(['dicas'], array_column($b->terms(), 'slug'), 'mudou: lê de novo');
    foreach ($items as $item) {
        if ($item->slug === 'b') {
            check_same(['dicas'], array_column($item->terms(), 'slug'), 'também no objeto lido antes');
        }
    }
});
