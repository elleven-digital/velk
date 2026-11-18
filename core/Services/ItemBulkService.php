<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\App;
use Velk\Models\Item;

/**
 * Ações em massa na lista de itens do painel (AGENTS.md, "Bulk actions on the item list"): mudar o
 * status, atribuir termos e apagar vários de uma vez.
 *
 * Todo método recebe o tipo da lista junto com os ids. O que não for daquele
 * tipo é ignorado em silêncio: o POST vem do navegador e um id forjado não
 * pode alcançar item de outra lista (nem de um tipo sem permissão).
 */
final class ItemBulkService
{
    public const MODES = ['add', 'replace'];
    public const STATUSES = ['published', 'draft'];

    /**
     * Publica ou despublica. Devolve, já recarregados, só os itens que
     * mudaram — o que já estava no status escolhido fica de fora, para a
     * mensagem do painel contar o que de fato aconteceu.
     *
     * Ao publicar, `published_at` é preenchido só onde está vazio: quem já
     * tinha data (ou foi agendado) a mantém. Despublicar não a apaga, para
     * republicar depois não perder a data original.
     *
     * @param list<int|string> $ids
     * @return list<Item>
     */
    public static function setStatus(string $type, array $ids, string $status): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Status inválido: {$status}");
        }
        $db = App::instance()->db;

        $changed = $db->transaction(function ($db) use ($type, $ids, $status): array {
            $changed = [];
            foreach (self::itemsOfType($type, $ids) as $row) {
                if ($row['status'] === $status) {
                    continue;
                }
                if ($status === 'published') {
                    // COALESCE, não `= ''`: published_at é DATETIME NULL e o MySQL estrito
                    // (1292) recusa comparar DATETIME com string vazia num UPDATE.
                    // Mesma regra do salvar de item único: só preenche se for nulo.
                    $db->query(
                        "UPDATE items SET status = ?,
                            published_at = COALESCE(published_at, ?)
                         WHERE id = ?",
                        [$status, date('Y-m-d H:i:s'), $row['id']]
                    );
                } else {
                    $db->query('UPDATE items SET status = ? WHERE id = ?', [$status, $row['id']]);
                }
                $changed[] = (int) $row['id'];
            }
            return $changed;
        });

        // Recarrega fora da transação: o chamador recebe o estado final
        // (inclusive o published_at que acabou de ser gravado).
        $items = [];
        foreach ($changed as $id) {
            $item = Item::find($id);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * Acrescenta (`add`) ou substitui (`replace`) os termos de uma taxonomia
     * em vários itens. Devolve quantos itens mudaram: um item só conta se o
     * conjunto de termos dele naquela taxonomia ficou diferente.
     *
     * Valida tudo antes de escrever. `replace` com lista vazia é permitido e
     * limpa a taxonomia; `add` vazio não faz sentido e é recusado. Não mexe
     * em `items.updated_at` — como na tela do item, mudar só os termos não
     * conta como editar o conteúdo.
     *
     * O SQL é portável (SQLite nos testes): nada de INSERT IGNORE nem de
     * DELETE com JOIN; os pares que faltam são calculados em PHP.
     *
     * @param list<int|string> $ids
     * @param list<int|string> $termIds
     */
    public static function assignTerms(string $type, array $ids, string $taxonomy, array $termIds, string $mode): int
    {
        $app = App::instance();
        $allowed = (array) ($app->config->itemType($type)['taxonomies'] ?? []);
        if (!in_array($taxonomy, $allowed, true)) {
            throw new \InvalidArgumentException("Taxonomia '{$taxonomy}' não pertence ao tipo '{$type}'.");
        }
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException("Modo inválido: {$mode}");
        }
        // Id de termo ilegível é recusado, não descartado: em `replace`, uma
        // lista como ['abc'] virava [] e limpava a taxonomia de todos.
        foreach ($termIds as $raw) {
            if (!(is_int($raw) || (is_string($raw) && ctype_digit($raw))) || (int) $raw < 1) {
                throw new \InvalidArgumentException('Termo inválido.');
            }
        }
        $termIds = self::intIds($termIds);
        if ($mode === 'add' && $termIds === []) {
            throw new \InvalidArgumentException('Escolha ao menos um termo para acrescentar.');
        }
        if ($termIds !== []) {
            $found = (int) $app->db->fetchColumn(
                'SELECT COUNT(*) FROM terms WHERE taxonomy = ? AND id IN (' . self::placeholders($termIds) . ')',
                array_merge([$taxonomy], $termIds)
            );
            if ($found !== count($termIds)) {
                throw new \InvalidArgumentException("Há termo que não existe na taxonomia '{$taxonomy}'.");
            }
        }

        $rows = self::itemsOfType($type, $ids);

        return (int) $app->db->transaction(function ($db) use ($rows, $taxonomy, $termIds, $mode): int {
            $changed = 0;
            foreach ($rows as $row) {
                $itemId = (int) $row['id'];
                $current = array_map('intval', array_column($db->fetchAll(
                    'SELECT it.term_id FROM item_term it INNER JOIN terms t ON t.id = it.term_id
                     WHERE it.item_id = ? AND t.taxonomy = ?',
                    [$itemId, $taxonomy]
                ), 'term_id'));

                if ($mode === 'add') {
                    $toInsert = array_values(array_diff($termIds, $current));
                    if ($toInsert === []) {
                        continue; // já tem todos: nada muda, não conta
                    }
                } else {
                    if (count($current) === count($termIds) && array_diff($current, $termIds) === []) {
                        continue; // já está exatamente assim
                    }
                    $db->query(
                        'DELETE FROM item_term WHERE item_id = ? AND term_id IN (SELECT id FROM terms WHERE taxonomy = ?)',
                        [$itemId, $taxonomy]
                    );
                    $toInsert = $termIds;
                }
                foreach ($toInsert as $termId) {
                    try {
                        $db->query('INSERT INTO item_term (item_id, term_id) VALUES (?, ?)', [$itemId, $termId]);
                    } catch (\PDOException $e) {
                        // Outra requisição gravou o mesmo par entre a leitura
                        // e este INSERT (duas ações em massa ao mesmo tempo):
                        // o par já existe, que é o que se queria. No MySQL o
                        // erro de chave duplicada desfaz só este comando, não
                        // a transação.
                        if (!self::isDuplicateKey($e)) {
                            throw $e;
                        }
                    }
                }
                $changed++;
            }
            return $changed;
        });
    }

    /** Chave duplicada (MySQL 1062; no SQLite dos testes, UNIQUE). Outra violação de integridade sobe. */
    private static function isDuplicateKey(\PDOException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $e->getCode() === '23000'
            && ($driverCode === 1062 || str_contains($e->getMessage(), 'UNIQUE constraint failed'));
    }

    /**
     * Apaga os itens do tipo, um a um pelo Item::delete() (que é o caminho
     * único de exclusão). Devolve quantos apagou.
     *
     * @param list<int|string> $ids
     */
    public static function deleteItems(string $type, array $ids): int
    {
        $count = 0;
        foreach (self::itemsOfType($type, $ids) as $row) {
            $item = Item::find((int) $row['id']);
            if ($item === null) {
                continue;
            }
            $item->delete();
            $count++;
        }
        return $count;
    }

    /**
     * Id e status dos itens do tipo entre os ids pedidos, na ordem da lista
     * original. É o filtro que descarta id de outro tipo ou inexistente.
     *
     * @param list<int|string> $ids
     * @return list<array{id: int|string, status: string}>
     */
    private static function itemsOfType(string $type, array $ids): array
    {
        $ids = self::intIds($ids);
        if ($ids === []) {
            return [];
        }
        $rows = App::instance()->db->fetchAll(
            'SELECT id, status FROM items WHERE type = ? AND id IN (' . self::placeholders($ids) . ')',
            array_merge([$type], $ids)
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }
        return $ordered;
    }

    /**
     * @param list<int|string> $ids
     * @return list<int> inteiros positivos, sem repetição
     */
    private static function intIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $n = (int) $id;
            if ($n > 0) {
                $out[$n] = $n;
            }
        }
        return array_values($out);
    }

    /** @param list<int> $values */
    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
