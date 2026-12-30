<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\Admin\SlugConflicts;
use Velk\App;
use Velk\Models\Item;
use Velk\TemplateResolver;

/**
 * A regra de gravação de um item, a mesma para o painel e para a API: o
 * controller (ou o endpoint) só traduz a requisição em `$data` e o resultado
 * em resposta.
 *
 * `$data` traz só o que muda. Num item existente, chave ausente = mantém o
 * valor atual (é disso que o PATCH parcial da API depende). Valida tudo antes
 * de escrever, na ordem do painel, e para no primeiro erro.
 */
final class ItemService
{
    public const STATUSES = ['draft', 'published'];

    /**
     * Cria (`$item` null) ou edita um item do tipo `$type`.
     *
     * Chaves de `$data`, todas opcionais:
     * - `title`, `slug` (`''` = derivar do título), `status`, `template`,
     *   `parent_id` (só em tipo hierárquico; fora dele é ignorado);
     * - `fields`: os valores já coletados de TODOS os campos (template, SEO,
     *   venda); substitui o conjunto inteiro;
     * - `title_translations`, `slug_translations`, `fields_translations`:
     *   atualizações por idioma, valor ou null para remover o idioma;
     * - `terms`: taxonomia → lista de ids; só as taxonomias presentes são
     *   substituídas.
     *
     * Num item novo, `title` é obrigatório.
     *
     * @throws ValidationException
     */
    public static function save(string $type, ?Item $item, array $data): ItemSaveResult
    {
        $app = App::instance();
        $config = $app->config->itemType($type);
        if ($config === null) {
            throw new \InvalidArgumentException("Tipo de item '{$type}' não encontrado.");
        }
        if ($item !== null && $item->type !== $type) {
            throw new \InvalidArgumentException("O item {$item->id} não é do tipo '{$type}'.");
        }
        $isNew = $item === null;
        $mode = TemplateResolver::mode($config);

        // 1. Template: no modo list é obrigatório e a chave tem de existir.
        //    Fora dele o item não guarda template.
        $template = $item?->template;
        if (array_key_exists('template', $data)) {
            $template = TextRules::text('template', $data['template']);
            $template = $mode === 'list' ? $template : '';
            $template = $template !== '' ? $template : null;
        }
        if ($mode === 'list' && ($isNew || array_key_exists('template', $data))) {
            if ($template === null || !isset(TemplateResolver::options($config)[$template])) {
                throw new ValidationException(['template' => __('items.error_choose_template')]);
            }
        }

        // 2. Pai: só em tipo hierárquico. Vem antes do slug, que é único
        //    entre irmãos.
        $hierarchical = $app->config->isItemTypeHierarchical($type);
        $parentId = $hierarchical ? $item?->parentId : null;
        $parentGiven = $hierarchical && array_key_exists('parent_id', $data);
        if ($parentGiven) {
            $parentId = $data['parent_id'] === null || $data['parent_id'] === '' ? null : (int) $data['parent_id'];
            $error = self::parentError($type, $parentId, $item?->id);
            if ($error !== null) {
                throw new ValidationException(['parent_id' => $error]);
            }
        }

        // 3. Título.
        $title = $item?->title;
        if (array_key_exists('title', $data) || $isNew) {
            $title = TextRules::text('title', $data['title'] ?? null);
            if ($title === '') {
                throw new ValidationException(['title' => __('items.error_title_required')]);
            }
        }

        // 4. Termos: cada taxonomia tem de ser do tipo e cada id, um termo dela.
        $terms = [];
        foreach ((array) ($data['terms'] ?? []) as $taxonomy => $ids) {
            $taxonomy = (string) $taxonomy;
            $ids = self::termIds($type, $taxonomy, $ids);
            if ($ids === null) {
                $label = (string) ($app->config->taxonomy($taxonomy)['label'] ?? $taxonomy);
                throw new ValidationException([
                    "terms.{$taxonomy}" => __raw('items.error_invalid_terms', ['taxonomy' => $label]),
                ]);
            }
            $terms[$taxonomy] = $ids;
        }

        $status = $item?->status ?? 'draft';
        if (array_key_exists('status', $data)) {
            $status = is_string($data['status']) ? $data['status'] : '';
            if (!in_array($status, self::STATUSES, true)) {
                throw new ValidationException(['status' => __('items.error_invalid_status')]);
            }
        }

        // Tudo validado: monta o que vai para o banco.
        $payload = [];
        if (array_key_exists('title', $data) || $isNew) {
            $payload['title'] = $title;
        }
        if (array_key_exists('template', $data) || $isNew) {
            $payload['template'] = $template;
        }
        if ($parentGiven || ($isNew && $hierarchical)) {
            $payload['parent_id'] = $parentId;
        }

        // Slug: refeito quando vem, quando o item é novo ou quando o pai muda
        // (o slug atual pode colidir com um irmão novo). Fora disso fica.
        $parentChanged = $parentGiven && $parentId !== $item?->parentId;
        if (array_key_exists('slug', $data) || $isNew || $parentChanged) {
            $slug = array_key_exists('slug', $data) ? TextRules::text('slug', $data['slug']) : (string) $item?->slug;
            if ($slug === '') {
                $slug = (string) $title;
            }
            $unique = self::uniqueSlug($type, slugify($slug), $item?->id, $parentId);
            TextRules::length('slug', $unique);
            $payload['slug'] = $unique;
        }

        if (array_key_exists('status', $data) || $isNew) {
            $payload['status'] = $status;
            $publishedAt = $item?->publishedAt;
            if ($status === 'published' && $publishedAt === null) {
                $publishedAt = date('Y-m-d H:i:s');
            }
            $payload['published_at'] = $publishedAt;
        }

        VariantService::ensureForFields(self::fieldDefs($type, $template), (array) ($data['fields'] ?? []), (array) ($data['fields_translations'] ?? []));
        if (array_key_exists('fields', $data)) {
            $payload['fields'] = (array) $data['fields'];
        }

        foreach (['title_translations' => 'titleTranslations', 'slug_translations' => 'slugTranslations', 'fields_translations' => 'fieldsTranslations'] as $key => $property) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $updates = (array) $data[$key];
            if ($key !== 'fields_translations') {
                $updates = TextRules::translations($key, $updates);
            }
            if ($key === 'slug_translations') {
                // null remove o idioma; o resto grava o que o slugify devolver,
                // como o painel sempre fez.
                foreach ($updates as $code => $value) {
                    $updates[$code] = $value === null ? null : slugify($value);
                }
            }
            $payload[$key] = Translations::merge($item?->{$property} ?? [], $updates);
        }

        $id = $app->db->transaction(function () use ($type, $item, $payload, $terms): int {
            if ($item === null) {
                $payload['type'] = $type;
                // Item novo entra no fim, para não bagunçar ordem curada. Só
                // ao criar: editar não empurra o item para o fim.
                if (Item::manualOrder($type)) {
                    $payload['sort_order'] = Item::nextSortOrder($type);
                }
                $item = Item::create($payload);
            } else {
                $item->save($payload);
            }
            foreach ($terms as $taxonomy => $ids) {
                $item->setTerms($taxonomy, $ids);
            }
            return $item->id;
        });

        $saved = Item::find($id) ?? throw new \RuntimeException('Item sumiu depois de gravado.');
        return new ItemSaveResult($saved, SlugConflicts::forItem($saved));
    }

    /**
     * Todos os campos que o item guarda em `fields` com aquele template: os
     * do template (ou do tipo), o preço se o tipo vende e o SEO se o tipo tem
     * página. É o conjunto que o painel coleta do formulário.
     *
     * `$translated`: os de uma tradução, sem o preço. Ele é um só em todos os
     * idiomas: o checkout atende num endereço sem idioma e cobra o do padrão.
     *
     * @return list<array<string,mixed>>
     */
    public static function fieldDefs(string $type, ?string $template, bool $translated = false): array
    {
        $config = App::instance()->config;
        $def = $config->itemType($type) ?? [];
        $defs = $config->resolveFields(TemplateResolver::fieldsFor($def, $template));
        if (!$translated && ($def['sellable'] ?? false) === true) {
            $defs = array_merge($defs, $config->saleFields());
        }
        if (($def['has_page'] ?? true) !== false) {
            $defs = array_merge($defs, $config->seoFields());
        }
        return $defs;
    }

    /**
     * O pai tem de existir, ser do mesmo tipo e não ser o próprio item nem um
     * descendente dele (ciclo). null = raiz, sempre vale.
     */
    private static function parentError(string $type, ?int $parentId, ?int $selfId): ?string
    {
        if ($parentId === null) return null;

        $parent = Item::find($parentId);
        if ($parent === null || $parent->type !== $type) {
            return __('items.error_invalid_parent');
        }
        if ($selfId !== null) {
            if ($parentId === $selfId) {
                return __('items.error_self_parent');
            }
            if (in_array($parentId, Item::descendantIds($selfId), true)) {
                return __('items.error_parent_cycle');
            }
        }
        return null;
    }

    /**
     * Ids de termo válidos para a taxonomia, sem repetição, ou null quando a
     * taxonomia não é do tipo ou algum id não é um termo dela.
     *
     * @return list<int>|null
     */
    private static function termIds(string $type, string $taxonomy, mixed $ids): ?array
    {
        $app = App::instance();
        $allowed = (array) ($app->config->itemType($type)['taxonomies'] ?? []);
        if (!in_array($taxonomy, $allowed, true) || !is_array($ids)) {
            return null;
        }
        $clean = [];
        foreach ($ids as $raw) {
            if (!(is_int($raw) || (is_string($raw) && ctype_digit($raw))) || (int) $raw < 1) {
                return null;
            }
            $clean[(int) $raw] = true;
        }
        $clean = array_keys($clean);
        if ($clean === []) {
            return [];
        }
        $found = (int) $app->db->fetchColumn(
            'SELECT COUNT(*) FROM terms WHERE taxonomy = ? AND id IN (' . implode(', ', array_fill(0, count($clean), '?')) . ')',
            array_merge([$taxonomy], $clean)
        );
        return $found === count($clean) ? $clean : null;
    }

    /**
     * Slug único entre IRMÃOS (mesmo tipo e mesmo pai), com sufixo -2, -3…
     * na colisão. Em tipo não hierárquico o pai é null e a unicidade vale
     * entre os itens-raiz do tipo.
     */
    private static function uniqueSlug(string $type, string $slug, ?int $excludeId, ?int $parentId): string
    {
        $base = $slug;
        $counter = 1;
        while (self::slugTaken($type, $slug, $excludeId, $parentId)) {
            $counter++;
            $slug = $base . '-' . $counter;
        }
        return $slug;
    }

    /** Outro item do tipo, com o mesmo pai, já tem este slug? */
    public static function slugTaken(string $type, string $slug, ?int $excludeId, ?int $parentId): bool
    {
        $sql = 'SELECT id FROM items WHERE type = ? AND slug = ? AND ' . ($parentId === null ? 'parent_id IS NULL' : 'parent_id = ?');
        $params = $parentId === null ? [$type, $slug] : [$type, $slug, $parentId];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        return App::instance()->db->fetch($sql . ' LIMIT 1', $params) !== null;
    }
}
