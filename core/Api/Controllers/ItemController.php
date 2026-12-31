<?php

declare(strict_types=1);

namespace Velk\Api\Controllers;

use Velk\Api\ApiContext;
use Velk\Api\ApiError;
use Velk\Api\ApiFieldInput;
use Velk\Api\ApiInput;
use Velk\Api\ApiPermissions;
use Velk\Api\ApiResponse;
use Velk\Api\ApiTranslations;
use Velk\Api\Presenter;
use Velk\App;
use Velk\FieldRenderer;
use Velk\Models\Item;
use Velk\Models\Term;
use Velk\Response;
use Velk\Services\ItemService;
use Velk\TemplateResolver;

/**
 * `/items/{type}` e `/items/{type}/{id}`. A regra de gravação é a do
 * ItemService (a mesma do painel); aqui o JSON é checado, convertido no
 * `$data` do serviço e o resultado vira o item no formato do Presenter.
 *
 * Tipo inexistente é 404 antes de olhar a permissão: a área `items:{tipo}`
 * nem existe.
 */
final class ItemController
{
    /** Chaves que o GET devolve e a escrita ignora (ida e volta). */
    private const READ_ONLY = ['id', 'type', 'url', 'published_at', 'created_at', 'updated_at', 'sort_order'];

    private const WRITABLE = ['title', 'slug', 'status', 'template', 'parent_id', 'fields', 'seo', 'terms', 'translations'];

    public static function index(ApiContext $ctx, array $params): Response
    {
        $type = self::area($ctx, $params, ApiPermissions::READ);
        [$status, $search, $extra] = self::filters($type, $ctx->request->request->query);

        $page = $ctx->request->page();
        $perPage = $ctx->request->perPage();
        $total = Item::countAdmin($type, $status, $search, $extra);
        $items = Item::listAdmin($type, $status, $search, $perPage, ($page - 1) * $perPage, $extra);

        $config = App::instance()->config;
        $rows = array_map(static fn(Item $item): array => Presenter::item($item, $config), $items);
        return ApiResponse::list($rows, $page, $perPage, $total);
    }

    public static function show(ApiContext $ctx, array $params): Response
    {
        $type = self::area($ctx, $params, ApiPermissions::READ);
        return ApiResponse::data(Presenter::item(self::find($type, $params), App::instance()->config));
    }

    public static function create(ApiContext $ctx, array $params): Response
    {
        $type = self::area($ctx, $params, ApiPermissions::WRITE);
        return self::save($ctx, $type, null);
    }

    public static function update(ApiContext $ctx, array $params): Response
    {
        $type = self::area($ctx, $params, ApiPermissions::WRITE);
        return self::save($ctx, $type, self::find($type, $params));
    }

    public static function delete(ApiContext $ctx, array $params): Response
    {
        $type = self::area($ctx, $params, ApiPermissions::DELETE);
        self::find($type, $params)->delete();
        return ApiResponse::noContent();
    }

    /** O tipo da rota: 404 se não existe, 403 se o token não tem a ação. */
    private static function area(ApiContext $ctx, array $params, string $action): string
    {
        $type = (string) ($params['type'] ?? '');
        if (App::instance()->config->itemType($type) === null) {
            throw ApiError::notFound();
        }
        $ctx->requirePermission("items:{$type}", $action);
        return $type;
    }

    /** O item da rota, do tipo da rota; senão 404. */
    private static function find(string $type, array $params): Item
    {
        $item = Item::find((int) ($params['id'] ?? 0));
        if ($item === null || $item->type !== $type) {
            throw ApiError::notFound();
        }
        return $item;
    }

    /**
     * POST (`$item` null) e PATCH. Checa o corpo inteiro e junta os erros;
     * só chama o serviço se não houver nenhum. Num PATCH, chave ausente
     * mantém o valor, e um valor idêntico ao gravado não é checado de novo
     * (o GET mandado de volta inteiro não muda o item nem dá 422).
     */
    private static function save(ApiContext $ctx, string $type, ?Item $item): Response
    {
        $config = App::instance()->config;
        $def = $config->itemType($type) ?? [];
        $hasPage = ($def['has_page'] ?? true) !== false;
        $creating = $item === null;
        $body = $ctx->request->json();
        $errors = [];
        $warnings = [];
        $data = self::topLevel($type, $body, $item, $hasPage, $errors);

        // Template: as defs dos campos dependem dele. No modo list tem de
        // existir (o serviço também confere); sem isso os campos seriam
        // checados contra defs que não existem.
        $mode = TemplateResolver::mode($def);
        $template = $item?->template;
        $templateGiven = array_key_exists('template', $data);
        if ($templateGiven) {
            $template = $data['template'] !== null && trim($data['template']) !== '' ? trim($data['template']) : null;
        }
        // Com campos por template, sem um template válido não se sabe quais
        // campos o item tem: gravá-los apagaria todos (o painel também recusa).
        $perTemplate = $mode === 'list' && TemplateResolver::fieldsMode($def) === 'per_template';
        $writesFields = array_key_exists('fields', $body) || array_key_exists('seo', $body)
            || ($body['translations'] ?? []) !== [];
        if ($mode === 'list' && ($creating || $templateGiven || ($perTemplate && $writesFields)) && !isset($errors['template'])
            && ($template === null || !isset(TemplateResolver::options($def)[$template]))) {
            $errors['template'] = __raw('items.error_choose_template');
        }
        // site.json inválido (só parte dos templates com `fields`): gravar os
        // campos apagaria todos, e trocar o template deixaria os do antigo.
        if (!$creating && ($writesFields || $templateGiven) && TemplateResolver::hasMixedFields($def)) {
            $errors['template'] = __raw('api.template.mixed_fields');
        }
        $templateOk = !isset($errors['template']);
        $fieldsTemplate = $mode === 'list' ? $template : null;

        [$contentDefs, $seoDefs] = Presenter::splitSeo(ItemService::fieldDefs($type, $fieldsTemplate), $config);
        $existing = $item?->fields ?? [];

        // Na troca de template com campos por template fica o campo igual nos
        // dois (ApiInput::carryOver), mais SEO e preço. Os campos são
        // regravados mesmo sem `fields` no corpo, para os valores do template
        // antigo não sobreviverem.
        $switch = !$creating && $templateGiven && $perTemplate && $fieldsTemplate !== $item->template;
        $contentExisting = $existing;
        $packs = $item?->fieldsTranslations ?? [];
        if ($switch && $templateOk) {
            $newDefs = $config->resolveFields(TemplateResolver::fieldsFor($def, $fieldsTemplate));
            $oldDefs = isset(TemplateResolver::options($def)[(string) $item->template])
                ? $config->resolveFields(TemplateResolver::fieldsFor($def, $item->template))
                : null;
            $extraDefs = array_merge(
                ($def['sellable'] ?? false) === true ? $config->saleFields() : [],
                $hasPage ? $config->seoFields() : []
            );
            $contentExisting = ApiInput::carryOver($existing, $oldDefs, $newDefs, $warnings, $body['fields'] ?? [])
                + array_intersect_key($existing, array_diff_key(ApiFieldInput::leaves($extraDefs), ApiFieldInput::leaves($newDefs)));
            $packs = ApiInput::carryOverPacks($packs, $oldDefs, $newDefs, $hasPage ? $config->seoFields() : []);
        }

        $values = null;
        if ($templateOk && ($creating || $switch || array_key_exists('fields', $body) || array_key_exists('seo', $body))) {
            // Ausente = nada muda ali; presente tem de ser objeto (null também é erro).
            $results = [ApiFieldInput::normalize($contentDefs, array_key_exists('fields', $body) ? $body['fields'] : [], $contentExisting, $creating, 'fields')];
            if ($hasPage) {
                $results[] = ApiFieldInput::normalize($seoDefs, array_key_exists('seo', $body) ? $body['seo'] : [], $existing, $creating, 'seo');
            }
            $values = [];
            foreach ($results as $result) {
                $values += $result['values'];
                $errors += $result['errors'];
                array_push($warnings, ...$result['warnings']);
            }
            // O conjunto inteiro, como no painel: o que o site.json não
            // declara mais sai.
            $data['fields'] = $values;
        }

        if ($templateOk && array_key_exists('translations', $body)) {
            $result = ApiTranslations::updates(
                $body['translations'],
                ['fields' => $packs] + ApiTranslations::stored($item),
                ItemService::fieldDefs($type, $fieldsTemplate),
                $values ?? $existing
            );
            $errors += $result['errors'];
            array_push($warnings, ...$result['warnings']);
            $data += ApiInput::translationData($result);
        }
        if ($switch && $templateOk) {
            $updates = ApiInput::packUpdates($item->fieldsTranslations, $packs, $data['fields_translations'] ?? []);
            if ($updates !== []) {
                $data['fields_translations'] = $updates;
            }
        }

        if ($errors !== []) {
            throw ApiError::validation($errors);
        }

        $saved = ItemService::save($type, $item, $data);

        $requested = ApiInput::requestedSlug($data, 'title', $item?->title, $item?->slug);
        array_push($warnings, ...Presenter::slugAdjustedWarnings($requested, $saved->item->slug));
        array_push($warnings, ...Presenter::slugConflictWarnings($saved->slugConflicts));

        return ApiResponse::data(Presenter::item($saved->item, $config), $creating ? 201 : 200, $warnings);
    }

    /**
     * As chaves de topo do corpo: as só de leitura são ignoradas, as
     * desconhecidas são erro, e título, slug, status, template, pai e termos
     * têm o tipo checado (valor torto aqui seria TypeError no serviço). Num
     * PATCH, valor idêntico ao gravado não entra no `$data`.
     *
     * @param array<string,mixed>  $body
     * @param array<string,string> $errors
     * @return array<string,mixed> o `$data` do ItemService, sem campos e traduções
     */
    private static function topLevel(string $type, array $body, ?Item $item, bool $hasPage, array &$errors): array
    {
        $creating = $item === null;
        $data = [];

        // `seo` só em tipo com página.
        ApiInput::rejectUnknown($body, array_merge(self::READ_ONLY, array_diff(self::WRITABLE, $hasPage ? [] : ['seo'])), $errors);

        // Texto; slug e template aceitam null (slug null = derivar do título).
        $current = ['title' => $item?->title, 'slug' => $item?->slug, 'status' => $item?->status, 'template' => $item?->template];
        foreach ($current as $key => $stored) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $value = $body[$key];
            if (!ApiInput::isText($value, $key === 'slug' || $key === 'template')) {
                $errors[$key] = __raw('validation.not_text');
            } elseif ($key === 'status' && !in_array($value, ItemService::STATUSES, true)) {
                $errors[$key] = __raw('items.error_invalid_status');
            } elseif ($creating || $value !== $stored) {
                $data[$key] = $value;
            }
        }
        if ($creating && !array_key_exists('title', $body)) {
            $errors['title'] = __raw('api.field.required');
        }

        if (array_key_exists('parent_id', $body)) {
            $parent = $body['parent_id'];
            if ($parent !== null && !(is_int($parent) && $parent > 0)) {
                $errors['parent_id'] = __raw('api.field.not_id');
            } elseif (!$creating && $parent === $item->parentId) {
                // Igual ao gravado: nada muda (ida e volta).
            } elseif (!App::instance()->config->isItemTypeHierarchical($type)) {
                // Tipo plano não tem pai. null passa (é o que um item sem pai
                // devolve), e o pai que sobrou de quando o tipo era
                // hierárquico também, igual ao gravado (acima).
                if ($parent !== null) {
                    $errors['parent_id'] = __raw('api.field.unknown');
                }
            } else {
                $data['parent_id'] = $parent;
            }
        }

        if (array_key_exists('terms', $body)) {
            $terms = self::terms($body['terms'], $errors);
            if ($terms !== null) {
                $data['terms'] = $terms;
            }
        }

        return $data;
    }

    /**
     * `terms`: objeto taxonomia => lista de ids inteiros. Taxonomia do tipo
     * e termo existente quem confere é o serviço.
     *
     * @param array<string,string> $errors
     * @return array<string,list<int>>|null
     */
    private static function terms(mixed $terms, array &$errors): ?array
    {
        if (!ApiFieldInput::isObject($terms)) {
            $errors['terms'] = __raw('api.field.not_object');
            return null;
        }
        $out = [];
        foreach ($terms as $taxonomy => $ids) {
            $key = "terms.{$taxonomy}";
            if (!is_array($ids) || !array_is_list($ids)) {
                $errors[$key] = __raw('api.field.not_list');
                continue;
            }
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    $errors[$key] = __raw('api.field.not_id');
                    continue 2;
                }
            }
            $out[(string) $taxonomy] = $ids;
        }
        return $out;
    }

    /**
     * Os filtros da lista no formato de Admin\ItemFilters::where() (cláusulas
     * e parâmetros), mais status e busca. Filtro inválido é 422.
     *
     * @param array<string,mixed> $query
     * @return array{0: ?string, 1: ?string, 2: array{0: list<string>, 1: list<mixed>}}
     */
    private static function filters(string $type, array $query): array
    {
        $config = App::instance()->config;
        $errors = [];
        $clauses = [];
        $params = [];

        $status = $query['status'] ?? null;
        if ($status !== null && !in_array($status, ItemService::STATUSES, true)) {
            $errors['status'] = __raw('items.error_invalid_status');
        }

        $search = $query['search'] ?? null;
        if ($search !== null && !is_string($search)) {
            $errors['search'] = __raw('validation.not_text');
        }

        if (array_key_exists('term', $query)) {
            $taxonomies = (array) ($config->itemType($type)['taxonomies'] ?? []);
            if (!is_array($query['term']) || $query['term'] === []) {
                $errors['term'] = __raw('api.query.invalid_term');
            } else {
                foreach ($query['term'] as $taxonomy => $raw) {
                    $taxonomy = (string) $taxonomy;
                    if (!in_array($taxonomy, $taxonomies, true) || !ApiInput::isId($raw)) {
                        $errors["term.{$taxonomy}"] = __raw('api.query.invalid_term');
                        continue;
                    }
                    // Taxonomia hierárquica: o termo traz os itens dos
                    // descendentes, como o filtro do painel.
                    $ids = [(int) $raw];
                    if ($config->isTaxonomyHierarchical($taxonomy)) {
                        array_push($ids, ...Term::descendantIds((int) $raw));
                    }
                    $clauses[] = 'id IN (SELECT item_id FROM item_term WHERE term_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . '))';
                    array_push($params, ...$ids);
                }
            }
        }

        if (array_key_exists('updated_since', $query)) {
            $since = ApiInput::dateTime($query['updated_since']);
            if ($since === null) {
                $errors['updated_since'] = __raw('api.query.invalid_date');
            } else {
                $clauses[] = 'updated_at >= ?';
                $params[] = $since;
            }
        }

        if (array_key_exists('parent', $query)) {
            $parent = $query['parent'];
            if ($parent === 'root') {
                $clauses[] = 'parent_id IS NULL';
            } elseif (ApiInput::isId($parent)) {
                $clauses[] = 'parent_id = ?';
                $params[] = (int) $parent;
            } else {
                $errors['parent'] = __raw('api.query.invalid_parent');
            }
        }

        if ($errors !== []) {
            throw ApiError::validation($errors);
        }
        return [$status, $search, [$clauses, $params]];
    }
}
