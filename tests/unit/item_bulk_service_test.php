<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Models\Item;
use Velk\Services\ItemBulkService;

/**
 * Ações em massa na lista de itens: status, termos e exclusão. O serviço
 * recebe o tipo da lista junto com os ids — o que não for daquele tipo é
 * ignorado, para um POST forjado não mexer em item de outra lista.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';

/** Sobe o site com taxonomias no tipo `post` e uma `pais` que o tipo não usa. */
function ibs_boot(): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['item_types']['post']['taxonomies'] = ['categoria', 'secao'];
    $site['taxonomies']['pais'] = ['label' => 'Países', 'slug' => 'pais'];
    $prop->setValue($app->config, $site);
    return $app;
}

/** @return list<int> ids dos termos do item naquela taxonomia, em ordem. */
function ibs_terms(int $itemId, string $taxonomy): array
{
    $rows = App::instance()->db->fetchAll(
        'SELECT t.id FROM item_term it INNER JOIN terms t ON t.id = it.term_id
         WHERE it.item_id = ? AND t.taxonomy = ? ORDER BY t.id',
        [$itemId, $taxonomy]
    );
    return array_map(fn($r) => (int) $r['id'], $rows);
}

function ibs_link(int $itemId, int $termId): void
{
    App::instance()->db->query('INSERT INTO item_term (item_id, term_id) VALUES (?, ?)', [$itemId, $termId]);
}

function ibs_status(int $id): string
{
    return (string) App::instance()->db->fetchColumn('SELECT status FROM items WHERE id = ?', [$id]);
}

function ibs_throws(callable $fn): bool
{
    try {
        $fn();
    } catch (\InvalidArgumentException) {
        return true;
    }
    return false;
}

test('setStatus: publica rascunhos e devolve só os que mudaram', function () {
    ibs_boot();
    $a = sib_item('post', 'a', status: 'draft');
    $b = sib_item('post', 'b', status: 'draft');
    $c = sib_item('post', 'c', status: 'published');

    $changed = ItemBulkService::setStatus('post', [$a, $b, $c], 'published');

    check_same([$a, $b], array_map(fn(Item $i) => $i->id, $changed));
    check($changed[0] instanceof Item);
    check_same('published', $changed[0]->status);
    foreach ([$a, $b, $c] as $id) {
        check_same('published', ibs_status($id));
    }
});

test('setStatus: publicar preenche published_at vazio e mantém o existente', function () {
    ibs_boot();
    $dated = sib_item('post', 'dated', status: 'draft');
    $empty = sib_item('post', 'empty', status: 'draft');
    $db = App::instance()->db;
    $db->query('UPDATE items SET published_at = ? WHERE id = ?', ['2025-05-05 10:00:00', $dated]);

    ItemBulkService::setStatus('post', [$dated, $empty], 'published');

    check_same('2025-05-05 10:00:00', $db->fetchColumn('SELECT published_at FROM items WHERE id = ?', [$dated]));
    check($db->fetchColumn('SELECT published_at FROM items WHERE id = ?', [$empty]) !== null, 'published_at deveria ter sido preenchido');
});

test('setStatus: SQL não compara published_at com string vazia (MySQL estrito)', function () {
    // O SQLite aceita `published_at = ''`, mas o MySQL com STRICT_TRANS_TABLES
    // lança 1292 (valor DATETIME inválido) num UPDATE. A suíte roda em SQLite e
    // não consegue reproduzir isso, então o guarda é sobre o código-fonte: a
    // coluna é DATETIME NULL e só pode ser testada com IS NULL / COALESCE.
    $src = file_get_contents(dirname(__DIR__, 2) . '/core/Services/ItemBulkService.php');
    check(!preg_match("/published_at\\s*=\\s*''/", $src), "published_at não pode ser comparado com ''");
    check(str_contains($src, 'COALESCE(published_at'), 'usa COALESCE(published_at, ?)');
});

test('setStatus: despublicar mantém published_at', function () {
    ibs_boot();
    $id = sib_item('post', 'p');
    $db = App::instance()->db;
    $db->query('UPDATE items SET published_at = ? WHERE id = ?', ['2025-05-05 10:00:00', $id]);

    $changed = ItemBulkService::setStatus('post', [$id], 'draft');

    check_same(1, count($changed));
    check_same('draft', ibs_status($id));
    check_same('2025-05-05 10:00:00', $db->fetchColumn('SELECT published_at FROM items WHERE id = ?', [$id]));
});

test('setStatus: id de outro tipo não muda', function () {
    ibs_boot();
    $post = sib_item('post', 'p', status: 'draft');
    $doc = sib_item('docs', 'd', status: 'draft');

    $changed = ItemBulkService::setStatus('post', [$post, $doc], 'published');

    check_same([$post], array_map(fn(Item $i) => $i->id, $changed));
    check_same('draft', ibs_status($doc));
});

test('setStatus: status inválido lança', function () {
    ibs_boot();
    $id = sib_item('post', 'p', status: 'draft');

    check(ibs_throws(fn() => ItemBulkService::setStatus('post', [$id], 'archived')), 'deveria lançar');
    check_same('draft', ibs_status($id));
});

test('assignTerms add: acrescenta e mantém os que o item já tinha', function () {
    ibs_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    $b = sib_term('categoria', 'b');
    ibs_link($item, $a);

    $n = ItemBulkService::assignTerms('post', [$item], 'categoria', [$b], 'add');

    check_same(1, $n);
    check_same([$a, $b], ibs_terms($item, 'categoria'));
});

test('assignTerms add: termo que o item já tem não duplica nem conta', function () {
    ibs_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    ibs_link($item, $a);

    $n = ItemBulkService::assignTerms('post', [$item], 'categoria', [$a], 'add');

    check_same(0, $n);
    check_same(1, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM item_term'));
});

test('assignTerms replace: deixa exatamente os marcados e não toca outra taxonomia', function () {
    ibs_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    $b = sib_term('categoria', 'b');
    $x = sib_term('secao', 'x');
    ibs_link($item, $a);
    ibs_link($item, $x);

    $n = ItemBulkService::assignTerms('post', [$item], 'categoria', [$b], 'replace');

    check_same(1, $n);
    check_same([$b], ibs_terms($item, 'categoria'));
    check_same([$x], ibs_terms($item, 'secao'));
});

test('assignTerms replace vazio: limpa só aquela taxonomia', function () {
    ibs_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    $x = sib_term('secao', 'x');
    ibs_link($item, $a);
    ibs_link($item, $x);

    $n = ItemBulkService::assignTerms('post', [$item], 'categoria', [], 'replace');

    check_same(1, $n);
    check_same([], ibs_terms($item, 'categoria'));
    check_same([$x], ibs_terms($item, 'secao'));
});

test('assignTerms: taxonomia fora do tipo, termo de outra taxonomia, modo inválido ou add vazio lançam e não mudam nada', function () {
    ibs_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    $x = sib_term('secao', 'x');
    $pais = sib_term('pais', 'br');
    ibs_link($item, $a);

    check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'pais', [$pais], 'add')), 'taxonomia fora do tipo');
    check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'inexistente', [$a], 'add')), 'taxonomia inexistente');
    check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'categoria', [$x], 'add')), 'termo de outra taxonomia');
    check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'categoria', [$a, 999], 'replace')), 'termo inexistente');
    check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'categoria', [$a], 'merge')), 'modo inválido');
    check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'categoria', [], 'add')), 'add vazio');

    check_same([$a], ibs_terms($item, 'categoria'));
    check_same(1, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM item_term'));
});

test('assignTerms: ids de outro tipo são ignorados', function () {
    ibs_boot();
    $post = sib_item('post', 'p');
    $doc = sib_item('docs', 'd');
    $a = sib_term('categoria', 'a');

    $n = ItemBulkService::assignTerms('post', [$post, $doc], 'categoria', [$a], 'add');

    check_same(1, $n);
    check_same([], ibs_terms($doc, 'categoria'));
});

test('assignTerms: falha no meio desfaz tudo', function () {
    ibs_boot();
    $first = sib_item('post', 'one');
    $second = sib_item('post', 'two');
    $a = sib_term('categoria', 'a');
    $b = sib_term('categoria', 'b');
    ibs_link($first, $a);
    $pdo = (new ReflectionProperty(\Velk\Database::class, 'pdo'))->getValue(App::instance()->db);
    $pdo->exec("CREATE TRIGGER boom BEFORE INSERT ON item_term WHEN NEW.item_id = {$second}
        BEGIN SELECT RAISE(ABORT, 'x'); END");

    $threw = false;
    try {
        ItemBulkService::assignTerms('post', [$first, $second], 'categoria', [$b], 'replace');
    } catch (\PDOException) {
        $threw = true;
    }

    check($threw, 'deveria lançar');
    check_same([$a], ibs_terms($first, 'categoria'));
    check_same([], ibs_terms($second, 'categoria'));
});

test('deleteItems: apaga só os do tipo e devolve a contagem', function () {
    ibs_boot();
    $p1 = sib_item('post', 'a');
    $p2 = sib_item('post', 'b');
    $doc = sib_item('docs', 'd');

    $n = ItemBulkService::deleteItems('post', [$p1, $p2, $doc]);

    check_same(2, $n);
    check_same(null, Item::find($p1));
    check_same(null, Item::find($p2));
    check($doc === Item::find($doc)?->id, 'o doc deveria continuar');
});

test('assignTerms: id de termo inválido lança e não muda nada', function () {
    ibs_boot();
    $item = sib_item('post', 'p');
    $a = sib_term('categoria', 'a');
    ibs_link($item, $a);

    // Um id ilegível não pode virar "lista vazia" e limpar a taxonomia.
    foreach ([['abc'], [0], [-3], ['1x'], [$a, 'abc']] as $bad) {
        check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'categoria', $bad, 'replace')), 'replace ' . json_encode($bad));
    }
    check(ibs_throws(fn() => ItemBulkService::assignTerms('post', [$item], 'categoria', ['abc'], 'add')), 'add abc');
    check_same([$a], ibs_terms($item, 'categoria'));
});

test('assignTerms add: par que outra requisição inseriu no meio não vira erro 500', function () {
    // Duas ações "Adicionar" ao mesmo tempo: entre a leitura dos termos que o
    // item tem e o INSERT, a outra grava o mesmo par. No MySQL `item_term`
    // tem chave primária (item_id, term_id); aqui o índice único e um
    // trigger reproduzem a corrida.
    $app = ibs_boot();
    $item = sib_item('post', 'x');
    $a = sib_term('categoria', 'a');
    $app->db->query('CREATE UNIQUE INDEX ut_item_term ON item_term (item_id, term_id)');
    $app->db->query("CREATE TRIGGER corrida BEFORE INSERT ON item_term WHEN NEW.term_id = {$a}
        BEGIN INSERT OR IGNORE INTO item_term (item_id, term_id) VALUES (NEW.item_id, NEW.term_id); END");
    // Não lança (antes: PDOException → 500). O par em si não dá para conferir
    // aqui: o SQLite desfaz também o INSERT do trigger quando o comando falha
    // — no MySQL a outra requisição gravou na conexão dela e o par fica.
    check_same(1, ItemBulkService::assignTerms('post', [$item], 'categoria', [$a], 'add'));
});
