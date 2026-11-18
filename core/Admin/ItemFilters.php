<?php

declare(strict_types=1);

namespace Velk\Admin;

use Velk\App;
use Velk\Models\Term;
use Velk\TemplateResolver;

/**
 * Filtros avançados da lista de itens do painel (`/admin/items/{tipo}`):
 * taxonomias, datas de criação e atualização, e campos personalizados que o
 * site.json marca com `"filterable": true`.
 *
 * Três passos, sempre nesta ordem:
 *   1. `definitions()` — o que dá para filtrar neste tipo (vem do schema e do
 *      banco: termos, itens referenciados);
 *   2. `fromQuery()` — lê a URL e guarda SÓ o que bate com as definições.
 *      Nome de campo, taxonomia, termo, opção e data inválidos somem aqui;
 *   3. `where()` — monta o SQL a partir do que sobrou.
 *
 * Por que validar antes de montar o SQL: o nome do campo vai dentro do
 * caminho JSON (`$."cor"`), que não dá para passar como valor ligado ao
 * placeholder junto com aspas arbitrárias. Só nomes que existem no schema —
 * e que passam no padrão abaixo — chegam lá; os valores vão sempre ligados.
 */
final class ItemFilters
{
    /**
     * Tipos de campo que podem ser filtráveis: os de valor fechado, que dão
     * para montar o controle do filtro (lista de opções, sim/não, faixa).
     * Texto livre fica de fora de propósito.
     */
    public const FIELD_TYPES = ['select', 'boolean', 'date', 'number', 'item'];

    private const NAME_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * @param array<string,list<Term>> $termsByTaxonomy termos já carregados, por taxonomia
     * @return array{
     *   taxonomies: list<array{key:string,label:string,hierarchical:bool,terms:list<array{id:int,label:string,depth:int}>}>,
     *   fields: list<array{name:string,label:string,type:string,options:array<string,string>}>
     * }
     */
    public static function definitions(string $type, array $termsByTaxonomy = []): array
    {
        $config = App::instance()->config;
        $def = $config->itemType($type) ?? [];

        $taxonomies = [];
        foreach ((array) ($def['taxonomies'] ?? []) as $key) {
            $key = (string) $key;
            $taxDef = $config->taxonomy($key);
            if ($taxDef === null) continue;
            $taxonomies[] = [
                'key' => $key,
                'label' => (string) ($taxDef['label'] ?? $key),
                'hierarchical' => $config->isTaxonomyHierarchical($key),
                // Quem já carregou os termos (a lista de itens, para as ações
                // em massa) passa a mesma lista: uma consulta por taxonomia.
                'terms' => self::termTree($termsByTaxonomy[$key] ?? Term::all($key)),
            ];
        }

        $fields = [];
        foreach (self::filterableFields($def) as $field) {
            $name = (string) $field['name'];
            $fieldType = (string) $field['type'];
            $options = [];
            if ($fieldType === 'select') {
                foreach ((array) ($field['options'] ?? []) as $value => $label) {
                    $options[(string) $value] = (string) $label;
                }
            } elseif ($fieldType === 'item') {
                $target = (string) ($field['item_type'] ?? '');
                // Só id e título: a lista do painel monta isto a cada abertura.
                $rows = $target === '' ? [] : App::instance()->db->fetchAll(
                    'SELECT id, title FROM items WHERE type = ? ORDER BY title',
                    [$target]
                );
                foreach ($rows as $row) {
                    $options[(string) $row['id']] = (string) $row['title'];
                }
            }
            $fields[] = [
                'name' => $name,
                'label' => (string) ($field['label'] ?? $name),
                'type' => $fieldType,
                'options' => $options,
            ];
        }

        return ['taxonomies' => $taxonomies, 'fields' => $fields];
    }

    /**
     * Lê os filtros da URL e devolve só os válidos.
     *
     * Parâmetros:
     *   tax[<taxonomia>]=<id do termo>
     *   created_from / created_to / updated_from / updated_to = AAAA-MM-DD
     *   f[<campo>]=<valor>               seleção, item; checkbox: 1 ou 0
     *   f[<campo>][from|to]=AAAA-MM-DD   data
     *   f[<campo>][min|max]=<número>     número
     *
     * `taxonomy_terms` traz, por taxonomia, o termo e os descendentes — é o
     * que o SQL procura.
     *
     * @return array{taxonomies: array<string,int>, taxonomy_terms: array<string,list<int>>, created: array{from:?string,to:?string}, updated: array{from:?string,to:?string}, fields: array<string,mixed>}
     */
    public static function fromQuery(array $query, array $defs): array
    {
        $active = [
            'taxonomies' => [],
            'taxonomy_terms' => [],
            'created' => ['from' => self::date($query['created_from'] ?? null), 'to' => self::date($query['created_to'] ?? null)],
            'updated' => ['from' => self::date($query['updated_from'] ?? null), 'to' => self::date($query['updated_to'] ?? null)],
            'fields' => [],
        ];

        $taxQuery = is_array($query['tax'] ?? null) ? $query['tax'] : [];
        foreach ($defs['taxonomies'] as $tax) {
            $raw = $taxQuery[$tax['key']] ?? null;
            if (!is_string($raw) || !ctype_digit($raw)) continue;
            $id = (int) $raw;
            foreach ($tax['terms'] as $i => $term) {
                if ($term['id'] !== $id) continue;
                $active['taxonomies'][$tax['key']] = $id;
                // Os descendentes saem da árvore já carregada: em ordem de
                // árvore, são as entradas seguintes mais fundas que o termo.
                $ids = [$id];
                for ($j = $i + 1; $j < count($tax['terms']) && $tax['terms'][$j]['depth'] > $term['depth']; $j++) {
                    $ids[] = $tax['terms'][$j]['id'];
                }
                $active['taxonomy_terms'][$tax['key']] = $ids;
                break;
            }
        }

        $fieldQuery = is_array($query['f'] ?? null) ? $query['f'] : [];
        foreach ($defs['fields'] as $field) {
            $name = $field['name'];
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || !array_key_exists($name, $fieldQuery)) continue;
            $raw = $fieldQuery[$name];
            $value = match ($field['type']) {
                'select', 'item' => is_string($raw) && array_key_exists($raw, $field['options']) ? $raw : null,
                'boolean' => $raw === '1' ? true : ($raw === '0' ? false : null),
                'date' => self::range($raw, 'from', 'to', fn($v) => self::date($v)),
                'number' => self::range($raw, 'min', 'max', fn($v) => is_string($v) && is_numeric($v) && is_finite((float) $v) ? (float) $v : null),
                default => null,
            };
            if ($value !== null) {
                $active['fields'][$name] = ['type' => $field['type'], 'value' => $value];
            }
        }

        return $active;
    }

    /** Quantos filtros avançados estão ligados (o status e a busca não contam). */
    public static function activeCount(array $active): int
    {
        $n = count($active['taxonomies']) + count($active['fields']);
        foreach (['created', 'updated'] as $k) {
            if ($active[$k]['from'] !== null || $active[$k]['to'] !== null) $n++;
        }
        return $n;
    }

    /**
     * O SQL dos filtros ativos, para somar ao WHERE da lista.
     *
     * @return array{0: list<string>, 1: list<mixed>}
     */
    public static function where(array $active): array
    {
        $clauses = [];
        $params = [];

        foreach ($active['taxonomies'] as $key => $termId) {
            // Taxonomia hierárquica: o termo traz os itens dos descendentes —
            // filtrar por "Américas" tem de mostrar quem está em "Brasil".
            $ids = $active['taxonomy_terms'][$key] ?? [$termId];
            $clauses[] = 'id IN (SELECT item_id FROM item_term WHERE term_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . '))';
            array_push($params, ...$ids);
        }

        // Datas por dia inteiro: "até 10/02" inclui o dia 10 inteiro.
        foreach (['created' => 'created_at', 'updated' => 'updated_at'] as $key => $column) {
            if ($active[$key]['from'] !== null) {
                $clauses[] = "{$column} >= ?";
                $params[] = $active[$key]['from'] . ' 00:00:00';
            }
            if ($active[$key]['to'] !== null) {
                $clauses[] = "{$column} < ?";
                $params[] = date('Y-m-d', strtotime($active[$key]['to'] . ' +1 day')) . ' 00:00:00';
            }
        }

        foreach ($active['fields'] as $name => $filter) {
            $path = '$."' . $name . '"';
            $value = 'JSON_UNQUOTE(JSON_EXTRACT(fields, ?))';
            switch ($filter['type']) {
                case 'select':
                case 'item':
                    $clauses[] = "{$value} = ?";
                    array_push($params, $path, $filter['value']);
                    break;
                case 'boolean':
                    // "Não" inclui quem nunca salvou o campo: na tela do item,
                    // checkbox desmarcado e campo ausente são a mesma coisa.
                    $clauses[] = $filter['value']
                        ? "{$value} = 'true'"
                        : "COALESCE({$value}, '') <> 'true'";
                    $params[] = $path;
                    break;
                case 'date':
                    // Campo salvo em branco fica de fora: o painel grava "" (e
                    // `'' <= '2026-12-31'` é verdadeiro), e um JSON null vira o
                    // texto 'null' no JSON_UNQUOTE do MySQL.
                    $clauses[] = "COALESCE({$value}, '') NOT IN ('', 'null')";
                    $params[] = $path;
                    foreach (['from' => '>=', 'to' => '<='] as $side => $op) {
                        if ($filter['value'][$side] === null) continue;
                        $clauses[] = "{$value} {$op} ?";
                        array_push($params, $path, $filter['value'][$side]);
                    }
                    break;
                case 'number':
                    // Sem esta guarda, um item sem o número viraria 0 no CAST e
                    // entraria em "máximo 50". Não basta `IS NOT NULL`: o painel
                    // grava o campo em branco como JSON null, que o MySQL
                    // devolve como valor JSON (não NULL do SQL) e 'null' no
                    // JSON_UNQUOTE.
                    $clauses[] = "COALESCE({$value}, '') NOT IN ('', 'null')";
                    $params[] = $path;
                    foreach (['min' => '>=', 'max' => '<='] as $side => $op) {
                        if ($filter['value'][$side] === null) continue;
                        $clauses[] = "CAST({$value} AS DECIMAL(20,6)) {$op} ?";
                        array_push($params, $path, $filter['value'][$side]);
                    }
                    break;
            }
        }

        return [$clauses, $params];
    }

    /**
     * Campos filtráveis do tipo: de todos os templates, quando os campos são
     * por template; os de grupo e abas entram (ficam no mesmo nível do item),
     * os de repetidor e conteúdo flexível não (o valor é uma lista).
     *
     * @return list<array<string,mixed>>
     */
    private static function filterableFields(array $def): array
    {
        $config = App::instance()->config;
        $lists = [];
        if (TemplateResolver::fieldsMode($def) === 'per_template') {
            foreach ((array) ($def['templates'] ?? []) as $key => $tpl) {
                $lists[] = TemplateResolver::fieldsFor($def, (string) $key);
            }
        } else {
            $lists[] = TemplateResolver::fieldsFor($def, null);
        }

        $out = [];
        $walk = function (array $fields) use (&$walk, &$out): void {
            foreach ($fields as $field) {
                if (!is_array($field)) continue;
                $type = (string) ($field['type'] ?? 'text');
                if ($type === 'group') {
                    $walk((array) ($field['fields'] ?? []));
                    continue;
                }
                if ($type === 'tabs') {
                    foreach ((array) ($field['tabs'] ?? []) as $tab) {
                        if (is_array($tab)) $walk((array) ($tab['fields'] ?? []));
                    }
                    continue;
                }
                $name = (string) ($field['name'] ?? '');
                if ($name === '' || ($field['filterable'] ?? false) !== true || !in_array($type, self::FIELD_TYPES, true)) {
                    continue;
                }
                if (!isset($out[$name])) {
                    $out[$name] = $field;
                } elseif (($out[$name]['type'] ?? null) === 'select' && $type === 'select') {
                    // O mesmo campo de seleção em templates diferentes: o
                    // filtro oferece as opções de todos.
                    $out[$name]['options'] = (array) ($out[$name]['options'] ?? []) + (array) ($field['options'] ?? []);
                }
                // Mesmo nome com tipo diferente: vale o primeiro — um filtro só
                // por nome, e o schema:validate não garante o tipo entre templates.
            }
        };
        foreach ($lists as $fields) {
            $walk($config->resolveFields($fields));
        }
        return array_values($out);
    }

    /**
     * Termos em ordem de árvore (pai, depois os filhos), com a profundidade
     * para o recuo no select. Taxonomia plana sai na ordem de `Term::all`.
     *
     * @param list<Term> $terms
     * @return list<array{id:int,label:string,depth:int}>
     */
    private static function termTree(array $terms): array
    {
        $byParent = [];
        $ids = [];
        foreach ($terms as $term) {
            $ids[$term->id] = true;
        }
        foreach ($terms as $term) {
            // Pai que não está na lista (apagado) vira raiz: o termo não some.
            $parent = $term->parentId !== null && isset($ids[$term->parentId]) ? $term->parentId : 0;
            $byParent[$parent][] = $term;
        }
        $out = [];
        $add = function (int $parent, int $depth) use (&$add, &$out, $byParent): void {
            foreach ($byParent[$parent] ?? [] as $term) {
                $out[] = ['id' => $term->id, 'label' => $term->name, 'depth' => $depth];
                $add($term->id, $depth + 1);
            }
        };
        $add(0, 0);
        return $out;
    }

    private static function date(mixed $raw): ?string
    {
        if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        // Até 9998: o "até" vira o dia seguinte às 00:00, e 9999-12-31 + 1
        // dia daria um ano de cinco dígitos que o MySQL recusa.
        return $d !== false && $d->format('Y-m-d') === $raw && (int) $d->format('Y') <= 9998 ? $raw : null;
    }

    /** @return array<string,mixed>|null faixa com ao menos um lado válido */
    private static function range(mixed $raw, string $lo, string $hi, callable $parse): ?array
    {
        if (!is_array($raw)) return null;
        $out = [$lo => $parse($raw[$lo] ?? null), $hi => $parse($raw[$hi] ?? null)];
        return $out[$lo] === null && $out[$hi] === null ? null : $out;
    }
}
