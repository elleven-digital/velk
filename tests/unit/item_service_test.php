<?php

declare(strict_types=1);

use Velk\Admin\Controllers\ItemController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Models\Item;
use Velk\Request;
use Velk\Response;
use Velk\Services\ItemService;
use Velk\Services\ValidationException;

/**
 * A regra de gravação de item (painel hoje, API depois) mora no ItemService:
 * slug único entre irmãos, pai válido, `published_at` na primeira
 * publicação, traduções mescladas e termos por taxonomia. Chave ausente num
 * item existente mantém o valor: é disso que o PATCH parcial da API depende.
 *
 * No fim, a casca do painel: o ItemController monta os dados do POST, chama o
 * serviço e converte o erro no flash e no redirect de sempre.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Site do sib_boot() com `categoria` e `secao` no tipo `post`, uma taxonomia
 * `pais` que o tipo não usa, e um tipo `pagina` com um template por campo.
 */
function its_boot(): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types']['post']['taxonomies'] = ['categoria', 'secao'];
    $site['item_types']['pagina'] = [
        'label' => 'Páginas',
        'slug' => 'pagina',
        'templates' => [
            'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => [['name' => 'x', 'type' => 'text']]],
            'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => [['name' => 'y', 'type' => 'text']]],
        ],
    ];
    $site['taxonomies']['pais'] = ['label' => 'Países', 'slug' => 'pais'];
    $prop->setValue($app->config, $site);

    $root = dirname(__DIR__, 2);
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['core'] = $root . '/core';
    $env->setValue($app->config, $values);
    $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
    return $app;
}

/** Liga a ordem manual num tipo do site montado. */
function its_manual_order(App $app, string $type): void
{
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types'][$type]['manual_order'] = true;
    $prop->setValue($app->config, $site);
}

/** @return list<int> ids dos termos do item naquela taxonomia, em ordem. */
function its_terms(int $itemId, string $taxonomy): array
{
    $rows = App::instance()->db->fetchAll(
        'SELECT t.id FROM item_term it INNER JOIN terms t ON t.id = it.term_id
         WHERE it.item_id = ? AND t.taxonomy = ? ORDER BY t.id',
        [$itemId, $taxonomy]
    );
    return array_map(fn($r) => (int) $r['id'], $rows);
}

/** Roda o save e devolve a ValidationException (falha se não lançar). */
function its_invalid(string $type, ?Item $item, array $data): ValidationException
{
    try {
        ItemService::save($type, $item, $data);
    } catch (ValidationException $e) {
        return $e;
    }
    throw new RuntimeException('esperava ValidationException');
}

// ─── Slug ──────────────────────────────────────────────────────────────────

test('ItemService: criar com slug vazio deriva do título', function () {
    its_boot();
    $item = ItemService::save('post', null, ['title' => 'Olá, Mundo', 'slug' => ''])->item;
    check_same('ola-mundo', $item->slug);
    check_same('Olá, Mundo', $item->title);
    check_same('post', $item->type);
    check_same('draft', $item->status);
});

test('ItemService: criar sem a chave slug também deriva do título', function () {
    its_boot();
    check_same('meu-post', ItemService::save('post', null, ['title' => 'Meu post'])->item->slug);
});

test('ItemService: slug digitado passa pelo slugify', function () {
    its_boot();
    check_same('outro-endereco', ItemService::save('post', null, ['title' => 'T', 'slug' => ' Outro Endereço '])->item->slug);
});

test('ItemService: segundo item com o mesmo slug ganha -2, o terceiro -3', function () {
    its_boot();
    ItemService::save('post', null, ['title' => 'A', 'slug' => 'igual']);
    check_same('igual-2', ItemService::save('post', null, ['title' => 'B', 'slug' => 'igual'])->item->slug);
    check_same('igual-3', ItemService::save('post', null, ['title' => 'C', 'slug' => 'igual'])->item->slug);
});

test('ItemService: o mesmo slug num pai diferente não ganha sufixo', function () {
    its_boot();
    $guia = sib_item('docs', 'guia');
    $manual = sib_item('docs', 'manual');
    sib_item('docs', 'intro', [], $guia);

    check_same('intro', ItemService::save('docs', null, ['title' => 'Intro', 'slug' => 'intro', 'parent_id' => $manual])->item->slug);
    check_same('intro-2', ItemService::save('docs', null, ['title' => 'Intro', 'slug' => 'intro', 'parent_id' => $guia])->item->slug);
});

test('ItemService: regravar o próprio slug não ganha sufixo', function () {
    its_boot();
    $item = ItemService::save('post', null, ['title' => 'A', 'slug' => 'meu'])->item;
    check_same('meu', ItemService::save('post', $item, ['title' => 'A', 'slug' => 'meu'])->item->slug);
});

// ─── published_at ──────────────────────────────────────────────────────────

test('ItemService: publicar carimba published_at e republicar mantém a data', function () {
    $app = its_boot();
    $item = ItemService::save('post', null, ['title' => 'A', 'status' => 'draft'])->item;
    check_same(null, $item->publishedAt);

    $item = ItemService::save('post', $item, ['status' => 'published'])->item;
    check($item->publishedAt !== null, 'a primeira publicação carimba a data');

    $app->db->query('UPDATE items SET published_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $item->id]);
    $item = ItemService::save('post', Item::find($item->id), ['status' => 'draft'])->item;
    check_same('2020-01-01 00:00:00', $item->publishedAt, 'despublicar não apaga a data');
    $item = ItemService::save('post', $item, ['status' => 'published'])->item;
    check_same('2020-01-01 00:00:00', $item->publishedAt, 'republicar mantém a data');
});

// ─── PATCH parcial ─────────────────────────────────────────────────────────

test('ItemService: só status num item existente mantém título, slug, campos e termos', function () {
    its_boot();
    $cat = sib_term('categoria', 'noticias');
    $sec = sib_term('secao', 'brasil');
    $item = ItemService::save('post', null, [
        'title' => 'Título',
        'slug' => 'titulo',
        'status' => 'published',
        'fields' => ['resumo' => 'Um resumo'],
        'title_translations' => ['en' => 'Title'],
        'terms' => ['categoria' => [$cat], 'secao' => [$sec]],
    ])->item;

    $saved = ItemService::save('post', $item, ['status' => 'draft'])->item;

    check_same('draft', $saved->status);
    check_same('Título', $saved->title);
    check_same('titulo', $saved->slug);
    check_same(['resumo' => 'Um resumo'], $saved->fields);
    check_same(['en' => 'Title'], $saved->titleTranslations);
    check_same([$cat], its_terms($saved->id, 'categoria'));
    check_same([$sec], its_terms($saved->id, 'secao'));
});

test('ItemService: só status mantém o template (modo list) e o pai (hierárquico)', function () {
    its_boot();
    $pagina = ItemService::save('pagina', null, ['title' => 'P', 'template' => 'b'])->item;
    check_same('b', ItemService::save('pagina', $pagina, ['status' => 'published'])->item->template);

    $pai = sib_item('docs', 'guia');
    $filho = ItemService::save('docs', null, ['title' => 'Filho', 'parent_id' => $pai])->item;
    $saved = ItemService::save('docs', $filho, ['status' => 'published'])->item;
    check_same($pai, $saved->parentId);
    check_same('filho', $saved->slug);
});

test('ItemService: só título não mexe em published_at nem no status', function () {
    $app = its_boot();
    $item = ItemService::save('post', null, ['title' => 'A', 'status' => 'published'])->item;
    $app->db->query('UPDATE items SET published_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $item->id]);

    $saved = ItemService::save('post', Item::find($item->id), ['title' => 'B'])->item;

    check_same('B', $saved->title);
    check_same('published', $saved->status);
    check_same('2020-01-01 00:00:00', $saved->publishedAt);
});

test('ItemService: save devolve o item recarregado do banco', function () {
    its_boot();
    $item = ItemService::save('post', null, ['title' => 'A'])->item;
    $result = ItemService::save('post', $item, ['title' => 'B']);
    check_same('B', $result->item->title);
    check($result->item !== $item, 'recarregado, não o mesmo objeto');
    check_same('A', $item->title, 'o objeto passado não é alterado');
});

// ─── Validação ─────────────────────────────────────────────────────────────

test('ItemService: item novo sem título lança com chave title', function () {
    its_boot();
    $e = its_invalid('post', null, ['slug' => 'x']);
    check_same(['title' => __('items.error_title_required')], $e->errors);
    check_same(__('items.error_title_required'), $e->getMessage());
    check_same(0, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM items'));
});

test('ItemService: título só com espaços num item existente lança com chave title', function () {
    its_boot();
    $item = ItemService::save('post', null, ['title' => 'A'])->item;
    check_same(['title'], array_keys(its_invalid('post', $item, ['title' => '   '])->errors));
    check_same('A', Item::find($item->id)->title);
});

test('ItemService: status desconhecido lança com chave status e não grava nada', function () {
    its_boot();
    $item = ItemService::save('post', null, ['title' => 'A'])->item;
    $e = its_invalid('post', $item, ['title' => 'B', 'status' => 'publicado']);
    check_same(['status' => __('items.error_invalid_status')], $e->errors);
    $reloaded = Item::find($item->id);
    check_same('A', $reloaded->title);
    check_same('draft', $reloaded->status);
    check_same(['status'], array_keys(its_invalid('post', null, ['title' => 'A', 'status' => ''])->errors));
});

test('ItemService: pai de outro tipo lança com chave parent_id', function () {
    its_boot();
    $post = sib_item('post', 'um-post');
    $e = its_invalid('docs', null, ['title' => 'Filho', 'parent_id' => $post]);
    check_same(['parent_id' => __('items.error_invalid_parent')], $e->errors);
});

test('ItemService: pai inexistente lança com chave parent_id', function () {
    its_boot();
    check_same(['parent_id'], array_keys(its_invalid('docs', null, ['title' => 'Filho', 'parent_id' => 999])->errors));
});

test('ItemService: pai descendente lança com chave parent_id (ciclo)', function () {
    its_boot();
    $raiz = Item::find(sib_item('docs', 'raiz'));
    $filho = sib_item('docs', 'filho', [], $raiz->id);
    $neto = sib_item('docs', 'neto', [], $filho);

    check_same(['parent_id' => __('items.error_parent_cycle')], its_invalid('docs', $raiz, ['parent_id' => $neto])->errors);
    check_same(['parent_id' => __('items.error_self_parent')], its_invalid('docs', $raiz, ['parent_id' => $raiz->id])->errors);
    check_same(null, Item::find($raiz->id)->parentId);
});

test('ItemService: tipo não hierárquico ignora parent_id', function () {
    its_boot();
    $outro = sib_item('post', 'outro');
    check_same(null, ItemService::save('post', null, ['title' => 'A', 'parent_id' => $outro])->item->parentId);
});

test('ItemService: termo de outra taxonomia lança com chave terms.categoria e não grava nada', function () {
    its_boot();
    $cat = sib_term('categoria', 'noticias');
    $sec = sib_term('secao', 'brasil');
    $item = ItemService::save('post', null, ['title' => 'Antigo', 'terms' => ['categoria' => [$cat]]])->item;

    $e = its_invalid('post', $item, ['title' => 'Novo', 'status' => 'published', 'terms' => ['categoria' => [$sec]]]);

    check_same(['terms.categoria' => __raw('items.error_invalid_terms', ['taxonomy' => 'Categorias'])], $e->errors);
    $reloaded = Item::find($item->id);
    check_same('Antigo', $reloaded->title);
    check_same('draft', $reloaded->status);
    check_same(null, $reloaded->publishedAt);
    check_same([$cat], its_terms($item->id, 'categoria'));
});

test('ItemService: termo inexistente e taxonomia fora do tipo também lançam', function () {
    its_boot();
    $pais = sib_term('pais', 'br');
    check_same(['terms.categoria'], array_keys(its_invalid('post', null, ['title' => 'A', 'terms' => ['categoria' => [999]]])->errors));
    check_same(['terms.pais'], array_keys(its_invalid('post', null, ['title' => 'A', 'terms' => ['pais' => [$pais]]])->errors));
    check_same(0, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM items'));
});

test('ItemService: a ordem das validações é template, pai, título, termos', function () {
    its_boot();
    $post = sib_item('post', 'um-post');
    // pagina está no modo list: sem template, nada mais é olhado.
    check_same(['template' => __('items.error_choose_template')], its_invalid('pagina', null, [])->errors);
    check_same(['template'], array_keys(its_invalid('pagina', null, ['template' => 'nao-existe'])->errors));
    // docs: pai inválido vem antes do título vazio.
    check_same(['parent_id'], array_keys(its_invalid('docs', null, ['title' => '', 'parent_id' => $post])->errors));
    // post: título vazio vem antes do termo inválido.
    check_same(['title'], array_keys(its_invalid('post', null, ['title' => '', 'terms' => ['categoria' => [999]]])->errors));
});

// ─── Termos ────────────────────────────────────────────────────────────────

test('ItemService: terms só com categoria não mexe nos termos de secao', function () {
    its_boot();
    $c1 = sib_term('categoria', 'c1');
    $c2 = sib_term('categoria', 'c2');
    $sec = sib_term('secao', 's1');
    $item = ItemService::save('post', null, ['title' => 'A', 'terms' => ['categoria' => [$c1], 'secao' => [$sec]]])->item;

    ItemService::save('post', $item, ['terms' => ['categoria' => [$c2]]]);

    check_same([$c2], its_terms($item->id, 'categoria'));
    check_same([$sec], its_terms($item->id, 'secao'));
});

test('ItemService: lista vazia limpa a taxonomia e id repetido grava uma vez', function () {
    its_boot();
    $c1 = sib_term('categoria', 'c1');
    $item = ItemService::save('post', null, ['title' => 'A', 'terms' => ['categoria' => [$c1, $c1]]])->item;
    check_same(1, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM item_term WHERE item_id = ?', [$item->id]));

    ItemService::save('post', $item, ['terms' => ['categoria' => []]]);
    check_same([], its_terms($item->id, 'categoria'));
});

test('ItemService: item e termos gravam numa transação só (falha nos termos desfaz o item)', function () {
    $app = its_boot();
    $cat = sib_term('categoria', 'c1');
    $item = ItemService::save('post', null, ['title' => 'Antigo'])->item;
    // Sem a tabela, o setTerms falha depois do save() do item.
    $app->db->query('ALTER TABLE item_term RENAME TO item_term_off');

    $failed = false;
    try {
        ItemService::save('post', $item, ['title' => 'Novo', 'terms' => ['categoria' => [$cat]]]);
    } catch (PDOException) {
        $failed = true;
    }

    check($failed, 'o erro do banco sobe');
    check_same('Antigo', Item::find($item->id)->title);
    check(!$app->db->pdo()->inTransaction(), 'a transação foi fechada');
});

test('Item::setTerms: troca só a taxonomia pedida e deduplica (SQL portável)', function () {
    its_boot();
    $c1 = sib_term('categoria', 'c1');
    $c2 = sib_term('categoria', 'c2');
    $sec = sib_term('secao', 's1');
    $item = Item::find(sib_item('post', 'p'));
    $item->setTerms('secao', [$sec]);
    $item->setTerms('categoria', [$c1, $c2, $c1]);
    $item->setTerms('categoria', [$c2, $c2]);

    check_same([$c2], its_terms($item->id, 'categoria'));
    check_same([$sec], its_terms($item->id, 'secao'));
});

// ─── Traduções ─────────────────────────────────────────────────────────────

test('ItemService: tradução com null remove o valor e idioma ausente fica', function () {
    its_boot();
    $item = ItemService::save('post', null, [
        'title' => 'Olá',
        'title_translations' => ['en' => 'Hello', 'es' => 'Hola'],
        'slug_translations' => ['en' => 'hello', 'es' => 'hola'],
        'fields_translations' => ['en' => ['resumo' => 'Sum'], 'es' => ['resumo' => 'Res']],
    ])->item;

    $saved = ItemService::save('post', $item, [
        'title_translations' => ['en' => 'Hi'],
        'slug_translations' => ['es' => null],
        'fields_translations' => ['en' => ['resumo' => 'Summary']],
    ])->item;

    check_same(['en' => 'Hi', 'es' => 'Hola'], $saved->titleTranslations);
    check_same(['en' => 'hello'], $saved->slugTranslations);
    check_same(['en' => ['resumo' => 'Summary'], 'es' => ['resumo' => 'Res']], $saved->fieldsTranslations);
});

test('ItemService: slug traduzido passa pelo slugify', function () {
    its_boot();
    $item = ItemService::save('post', null, ['title' => 'Olá', 'title_translations' => ['en' => 'Hello'], 'slug_translations' => ['en' => 'Hello World']])->item;
    check_same(['en' => 'hello-world'], $item->slugTranslations);
});

test('ItemService: o resultado traz os conflitos de slug do SlugConflicts', function () {
    its_boot();
    sib_item('post', 'my-post');
    $result = ItemService::save('post', null, ['title' => 'Outro', 'status' => 'published', 'title_translations' => ['en' => 'Other'], 'slug_translations' => ['en' => 'my-post']]);
    check_same(1, count($result->slugConflicts));
    check_same('en', $result->slugConflicts[0]['language']);
    check_same(false, $result->slugConflicts[0]['lost']);
});

// ─── Template e ordem manual ───────────────────────────────────────────────

test('ItemService: no modo list o template escolhido é gravado; fora dele vira null', function () {
    its_boot();
    check_same('b', ItemService::save('pagina', null, ['title' => 'P', 'template' => 'b'])->item->template);
    check_same(null, ItemService::save('post', null, ['title' => 'P', 'template' => 'b'])->item->template);
});

test('ItemService: ordem manual põe o item novo no fim; editar não mexe na posição', function () {
    $app = its_boot();
    its_manual_order($app, 'post');
    $a = ItemService::save('post', null, ['title' => 'A'])->item;
    $b = ItemService::save('post', null, ['title' => 'B'])->item;
    $order = fn(int $id) => (int) $app->db->fetchColumn('SELECT sort_order FROM items WHERE id = ?', [$id]);
    check($order($b->id) > $order($a->id), 'o segundo entra depois do primeiro');

    $before = $order($a->id);
    ItemService::save('post', $a, ['title' => 'A2']);
    check_same($before, $order($a->id));
});

test('ItemService: sem ordem manual o item novo fica com sort_order 0', function () {
    $app = its_boot();
    $a = ItemService::save('post', null, ['title' => 'A'])->item;
    check_same(0, (int) $app->db->fetchColumn('SELECT sort_order FROM items WHERE id = ?', [$a->id]));
});

// ─── A casca do painel ─────────────────────────────────────────────────────

/** its_boot() com usuário logado e sessão, para chamar o ItemController. */
function its_panel(): App
{
    $app = its_boot();
    $app->db->query('CREATE TABLE users (
        id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
        role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
    )');
    $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
        VALUES (1, 'admin@teste.dev', '', 'Admin', 'admin', 0, NULL, '2026-01-01 00:00:00')");
    $app->session = new \Velk\Session();
    $app->auth = new Auth($app->db, $app->session);
    $app->session->put('user_id', 1);
    return $app;
}

function its_post(App $app, string $type, ?int $id, array $post): Response
{
    $post['_csrf'] = $app->session->csrfToken();
    $path = $id === null ? "/admin/items/{$type}/new" : "/admin/items/{$type}/{$id}";
    $request = new Request('POST', $path, [], $post, [], ['REQUEST_URI' => $path], []);
    $controller = new ItemController();
    return $id === null
        ? $controller->create($request, ['type' => $type])
        : $controller->edit($request, ['type' => $type, 'id' => (string) $id]);
}

test('painel: o preço da loja aparece só no idioma padrão, e um traduzido some ao salvar', function () {
    $app = its_panel();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types']['post']['sellable'] = true;
    $site['item_types']['post']['fields'] = [['name' => 'resumo', 'type' => 'text']];
    $prop->setValue($app->config, $site);
    $id = sib_item('post', 'caneca');
    $app->db->query('UPDATE items SET fields = ?, fields_translations = ? WHERE id = ?', [
        json_encode(['price' => '49,90', 'resumo' => 'Azul']),
        json_encode(['en' => ['price' => '9,90', 'resumo' => 'Blue']]),
        $id,
    ]);

    $path = "/admin/items/post/{$id}";
    $html = (new ItemController())->edit(new Request('GET', $path, [], [], [], ['REQUEST_URI' => $path], []), ['type' => 'post', 'id' => (string) $id])->getBody();
    check(str_contains($html, 'name="fields[price]"'), 'aba do idioma padrão');
    check(str_contains($html, 'name="fields_translations[en][resumo]"'), 'a aba de tradução tem os outros campos');
    check(!str_contains($html, 'name="fields_translations[en][price]"'), 'aba de tradução sem o preço');

    its_post($app, 'post', $id, [
        'title' => 'Caneca', 'slug' => 'caneca', 'status' => 'published',
        'fields' => ['price' => '59,90', 'resumo' => 'Azul'],
        'title_translations' => ['en' => 'Mug'],
        'fields_translations' => ['en' => ['price' => '9,90', 'resumo' => 'Navy']],
        'active_translations' => ['en' => '1'],
    ]);
    $item = Item::find($id);
    check_same('59,90', $item->fields['price']);
    check_same('Navy', $item->fieldsTranslations['en']['resumo']);
    check(!array_key_exists('price', $item->fieldsTranslations['en']), 'o preço traduzido saiu');
});

test('painel: criar item grava título, slug, status e termos e volta para a edição', function () {
    $app = its_panel();
    $cat = sib_term('categoria', 'c1');

    $res = its_post($app, 'post', null, [
        'title' => 'Novo post',
        'slug' => '',
        'status' => 'published',
        'terms' => ['categoria' => [(string) $cat]],
    ]);

    $item = Item::find((int) $app->db->fetchColumn('SELECT MAX(id) FROM items'));
    check_same("/admin/items/post/{$item->id}", $res->getHeader('Location'));
    check_same('Novo post', $item->title);
    check_same('novo-post', $item->slug);
    check_same('published', $item->status);
    check($item->publishedAt !== null, 'published_at carimbado');
    check_same([$cat], its_terms($item->id, 'categoria'));
    check_same(__('items.flash_saved'), $app->session->getFlash('success'));
});

test('painel: título vazio vira flash de erro e redirect para a mesma tela', function () {
    $app = its_panel();
    $res = its_post($app, 'post', null, ['title' => '  ']);
    check_same('/admin/items/post/new', $res->getHeader('Location'));
    check_same(__('items.error_title_required'), $app->session->getFlash('error'));
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM items'));
});

test('painel: termo de outra taxonomia vira flash de erro e o item não muda', function () {
    $app = its_panel();
    $sec = sib_term('secao', 's1');
    $id = sib_item('post', 'antigo');

    $res = its_post($app, 'post', $id, ['title' => 'Novo', 'terms' => ['categoria' => [(string) $sec]]]);

    check_same("/admin/items/post/{$id}", $res->getHeader('Location'));
    check_same(__raw('items.error_invalid_terms', ['taxonomy' => 'Categorias']), $app->session->getFlash('error'));
    check_same('Antigo', Item::find($id)->title);
});

test('painel: slug traduzido passa pelo slugify, e em branco usa o do idioma padrão', function () {
    $app = its_panel();
    $id = sib_item('post', 'p', ['es' => 'antigo']);

    its_post($app, 'post', $id, [
        'title' => 'P',
        'slug' => 'p',
        'title_translations' => ['en' => 'P en', 'es' => 'P es'],
        'slug_translations' => ['en' => 'Novo Slug!', 'es' => '!!!'],
        'active_translations' => ['en' => '1', 'es' => '1'],
    ]);

    // Só pontuação não vira endereço nenhum: conta como em branco.
    check_same(['en' => 'novo-slug'], Item::find($id)->slugTranslations);
});

test('painel: trocar o template em per_template grava só título/slug/status/template', function () {
    $app = its_panel();
    $item = ItemService::save('pagina', null, ['title' => 'P', 'template' => 'a', 'fields' => ['x' => 'mantido']])->item;

    $res = its_post($app, 'pagina', $item->id, [
        'title' => 'P2',
        'slug' => 'p2',
        'status' => 'published',
        'template' => 'b',
        'fields' => ['x' => 'do template antigo'],
    ]);

    $saved = Item::find($item->id);
    check_same("/admin/items/pagina/{$item->id}", $res->getHeader('Location'));
    check_same('b', $saved->template);
    check_same('P2', $saved->title);
    check_same('p2', $saved->slug);
    check_same('published', $saved->status);
    check($saved->publishedAt !== null, 'published_at carimbado na troca');
    check_same(['x' => 'mantido'], $saved->fields);
    check_same(__('items.flash_template_changed'), $app->session->getFlash('success'));
});

// ─── Guardas de entrada ────────────────────────────────────────────────────

test('ItemService: title, slug, template e status que não são texto lançam com a própria chave', function () {
    its_boot();
    check_same(['title'], array_keys(its_invalid('post', null, ['title' => ['x']])->errors));
    check_same(['slug'], array_keys(its_invalid('post', null, ['title' => 'A', 'slug' => ['x']])->errors));
    check_same(['template'], array_keys(its_invalid('pagina', null, ['title' => 'A', 'template' => ['a']])->errors));
    check_same(['status'], array_keys(its_invalid('post', null, ['title' => 'A', 'status' => ['x']])->errors));
    check_same(__('validation.not_text'), its_invalid('post', null, ['title' => 5])->errors['title']);
});

test('ItemService: valores não textuais nas traduções lançam com {campo}.{idioma}', function () {
    its_boot();
    check_same(['title_translations.en'], array_keys(its_invalid('post', null, ['title' => 'A', 'title_translations' => ['en' => ['x']]])->errors));
    check_same(['slug_translations.es'], array_keys(its_invalid('post', null, ['title' => 'A', 'slug_translations' => ['es' => 3]])->errors));
});

test('ItemService: título e slug além de 255 caracteres lançam; 255 passa', function () {
    its_boot();
    $e = its_invalid('post', null, ['title' => str_repeat('é', 256)]);
    check_same(['title'], array_keys($e->errors));
    check_same(__('validation.too_long', ['max' => 255]), $e->errors['title']);
    check_same(['slug'], array_keys(its_invalid('post', null, ['title' => 'A', 'slug' => str_repeat('a', 256)])->errors));
    check_same(255, mb_strlen(ItemService::save('post', null, ['title' => str_repeat('b', 255)])->item->title));
});

test('ItemService: o sufixo -N que estoura 255 lança com slug e nada é gravado', function () {
    its_boot();
    $slug = str_repeat('a', 255);
    ItemService::save('post', null, ['title' => 'A', 'slug' => $slug]);
    check_same(['slug'], array_keys(its_invalid('post', null, ['title' => 'B', 'slug' => $slug])->errors));
    check_same(1, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM items'));
});
