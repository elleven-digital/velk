<?php

declare(strict_types=1);

namespace Velk\Admin\Controllers;

use Velk\Admin\ItemFilters;
use Velk\Admin\SlugConflicts;
use Velk\FieldRenderer;
use Velk\Models\Item;
use Velk\Models\Term;
use Velk\Request;
use Velk\Response;
use Velk\Services\ItemBulkService;
use Velk\Services\ItemService;
use Velk\Services\ValidationException;
use Velk\TemplateResolver;

final class ItemController extends Controller
{
    public function index(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $type = (string) ($params['type'] ?? '');
        $config = $this->app->config->itemType($type);
        if ($config === null) {
            return Response::notFound(__('items.error_type_not_found', ['type' => $type]));
        }

        // A primeira listagem depois de ligar a flag materializa a ordem que
        // já está na tela. Uma vez por tipo na vida: `ensureSeeded` sai fora
        // assim que os valores são distintos.
        if (Item::manualOrder($type)) {
            Item::ensureOrderSeeded($type);
        }

        // Admin filters — read from query string so URLs are shareable
        // and persist across edit/delete redirects (when we add that).
        $search = trim((string) ($request->query['q'] ?? ''));
        $statusFilter = (string) ($request->query['status'] ?? '');
        $allowedStatuses = ['', 'published', 'draft'];
        if (!in_array($statusFilter, $allowedStatuses, true)) {
            $statusFilter = '';
        }

        // Filtros avançados: taxonomias, datas e campos `filterable` do
        // site.json. Só o que bate com o schema vira SQL (ItemFilters).
        $termsByTaxonomy = [];
        foreach ((array) ($config['taxonomies'] ?? []) as $taxonomy) {
            $termsByTaxonomy[(string) $taxonomy] = Term::all((string) $taxonomy);
        }
        $filterDefs = ItemFilters::definitions($type, $termsByTaxonomy);
        $activeFilters = ItemFilters::fromQuery($request->query, $filterDefs);
        $filterWhere = ItemFilters::where($activeFilters);

        $total = Item::countAdmin(
            $type,
            $statusFilter !== '' ? $statusFilter : null,
            $search !== '' ? $search : null,
            $filterWhere
        );
        $pg = \Velk\Paginator::make($request->query['page'] ?? null, $total);
        $items = Item::listAdmin(
            $type,
            $statusFilter !== '' ? $statusFilter : null,
            $search !== '' ? $search : null,
            $pg['perPage'],
            $pg['offset'],
            $filterWhere
        );

        // Taxonomias do tipo que têm termos, na ordem do site.json: cada uma
        // vira uma opção "Atribuir …" no menu de ações em massa. Sem termos
        // não há o que atribuir, então a taxonomia vazia fica de fora.
        $bulkTaxonomies = [];
        foreach ($termsByTaxonomy as $taxonomy => $terms) {
            $taxonomy = (string) $taxonomy;
            if ($terms === []) {
                continue;
            }
            $bulkTaxonomies[] = [
                'key' => $taxonomy,
                'label' => (string) ($this->app->config->taxonomy($taxonomy)['label'] ?? $taxonomy),
                'terms' => $terms,
            ];
        }

        return $this->render('items/index', [
            'bulkTaxonomies' => $bulkTaxonomies,
            'filterDefs' => $filterDefs,
            'activeFilters' => $activeFilters,
            'activeFilterCount' => ItemFilters::activeCount($activeFilters),
            'type' => $type,
            'typeConfig' => $config,
            'items' => $items,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'total' => $total,
            'pg' => $pg,
            'pgQuery' => array_diff_key($request->query, ['page' => '']),
            'ordemManual' => Item::manualOrder($type),
        ]);
    }

    public function create(Request $request, array $params): Response
    {
        return $this->editOrCreate($request, $params, null);
    }

    public function edit(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        return $this->editOrCreate($request, $params, $id);
    }

    private function editOrCreate(Request $request, array $params, ?int $id): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $type = (string) ($params['type'] ?? '');
        $config = $this->app->config->itemType($type);
        if ($config === null) {
            return Response::notFound(__('items.error_type_not_found', ['type' => $type]));
        }

        $item = $id !== null ? Item::find($id) : null;
        if ($id !== null && $item === null) {
            return Response::notFound(__('items.error_item_not_found'));
        }
        if ($item !== null && $item->type !== $type) {
            return Response::notFound(__('items.error_type_mismatch'));
        }

        $mode = TemplateResolver::mode($config);
        $fieldsMode = TemplateResolver::fieldsMode($config);
        // Selected template: comes from the form on POST; from the item (or null) on GET.
        $selectedTemplate = $item?->template;
        if ($request->isPost()) {
            $selectedTemplate = $mode === 'list' ? trim((string) ($request->post['template'] ?? '')) : null;
            if ($selectedTemplate === '') $selectedTemplate = null;
        }
        $fieldDefs = $this->app->config->resolveFields(TemplateResolver::fieldsFor($config, $selectedTemplate));
        $taxonomies = (array) ($config['taxonomies'] ?? []);
        // SEO is built-in only for item types that have a public page.
        // Embed-only types (has_page: false) don't need meta tags.
        $hasPage = ($config['has_page'] ?? true) !== false;
        $seoFields = $hasPage ? $this->app->config->seoFields() : [];

        // Sellable types get an auto-attached "price" field (same
        // pattern as SEO). Merged into $fieldDefs so it renders inline;
        // on save, ItemService::fieldDefs() builds the same set to collect.
        if (($config['sellable'] ?? false) === true) {
            $fieldDefs = array_merge($fieldDefs, $this->app->config->saleFields());
        }

        if ($request->isPost()) {
            $csrf = $this->verifyCsrfOrFail($request);
            if ($csrf !== null) return $csrf;

            // A regra de gravação mora no ItemService (o mesmo da API). Aqui
            // o POST vira `$data`, e o erro de validação vira o flash e o
            // redirect de sempre.
            $data = [
                'title' => trim((string) ($request->post['title'] ?? '')),
                'slug' => trim((string) ($request->post['slug'] ?? '')),
                'status' => ($request->post['status'] ?? 'draft') === 'published' ? 'published' : 'draft',
                'template' => $selectedTemplate,
            ];
            if ($this->app->config->isItemTypeHierarchical($type)) {
                $rawParent = trim((string) ($request->post['parent_id'] ?? ''));
                $data['parent_id'] = $rawParent === '' ? null : (int) $rawParent;
            }

            // Per-template fields: when SWITCHING the template of an existing
            // item, persist title/slug/template/status/published_at (and
            // parent_id when hierarchical) and reload the fields for the new
            // template. The per-template fields submitted in this request
            // belong to the OLD template, so they are neither collected nor
            // saved on this pass — the service is called without `fields`,
            // `terms` and translations.
            if ($mode === 'list' && $fieldsMode === 'per_template' && $item !== null && $selectedTemplate !== $item->template) {
                try {
                    ItemService::save($type, $item, $data);
                } catch (ValidationException $e) {
                    return $this->backWithError($request, $type, $e);
                }
                $this->app->session->flash('success', __('items.flash_template_changed'));
                return Response::redirect(admin_url("items/{$type}/{$item->id}"));
            }

            // Template, SEO and sale fields, collected together.
            $allDefs = ItemService::fieldDefs($type, $selectedTemplate);
            $values = FieldRenderer::collect($allDefs, $request->post['fields'] ?? []);
            $data['fields'] = $values;

            // i18n Phase 3 — per-language updates, only for languages actually
            // PRESENT in the POST (array_key_exists, not just non-empty): a
            // language whose panel wasn't submitted (disabled at render time,
            // or a trimmed/tampered form) keeps its stored translation. The
            // service merges these updates over the item's current maps.
            if ($this->app->config->isI18nEnabled()) {
                $defaultLang = $this->app->config->defaultLanguage();
                $titleUpdates = [];
                $slugUpdates = [];
                $fieldsUpdates = [];

                $postedTitles = (array) ($request->post['title_translations'] ?? []);
                $postedSlugs  = (array) ($request->post['slug_translations'] ?? []);
                $postedFields = (array) ($request->post['fields_translations'] ?? []);

                foreach (\Velk\Models\Language::all(onlyEnabled: true) as $lang) {
                    if ($lang->code === $defaultLang) continue;

                    if (array_key_exists($lang->code, $postedTitles)) {
                        $t = trim((string) $postedTitles[$lang->code]);
                        $titleUpdates[$lang->code] = $t !== '' ? $t : null;
                    }

                    if (array_key_exists($lang->code, $postedSlugs)) {
                        $s = trim((string) $postedSlugs[$lang->code]);
                        $slugUpdates[$lang->code] = $s !== '' ? $s : null;
                    }

                    if (array_key_exists($lang->code, $postedFields)) {
                        $f = FieldRenderer::collect($allDefs, (array) $postedFields[$lang->code]);
                        // Keep only the fields the translator actually overrode.
                        // Type-aware (see FieldRenderer::translationOverrides): an
                        // unchecked boolean or an empty image ("0") no longer
                        // freezes into every language and shadows the default.
                        $f = FieldRenderer::translationOverrides($allDefs, $f, $values);
                        $fieldsUpdates[$lang->code] = $f !== [] ? $f : null;
                    }
                }

                $data['title_translations'] = $titleUpdates;
                $data['slug_translations'] = $slugUpdates;
                $data['fields_translations'] = $fieldsUpdates;
            }

            // Every taxonomy of the type is on the form: one left unticked
            // is cleared.
            $data['terms'] = [];
            foreach ($taxonomies as $taxonomy) {
                $data['terms'][(string) $taxonomy] = array_map('intval', (array) ($request->post['terms'][$taxonomy] ?? []));
            }

            try {
                $result = ItemService::save($type, $item, $data);
            } catch (ValidationException $e) {
                return $this->backWithError($request, $type, $e);
            }

            $this->app->session->flash('success', __('items.flash_saved'));
            $this->flashSlugConflicts($result->slugConflicts);
            return Response::redirect(admin_url("items/{$type}/{$result->item->id}"));
        }

        $termOptions = [];
        foreach ($taxonomies as $taxonomy) {
            $termOptions[(string) $taxonomy] = Term::all((string) $taxonomy);
        }
        $itemTerms = [];
        if ($item !== null) {
            foreach ($taxonomies as $taxonomy) {
                $itemTerms[(string) $taxonomy] = array_column(
                    array_map(fn(Term $t) => ['id' => $t->id], $item->terms((string) $taxonomy)),
                    'id'
                );
            }
        }

        return $this->render('items/edit', [
            'type' => $type,
            'typeConfig' => $config,
            'item' => $item,
            'fieldDefs' => $fieldDefs,
            'seoFields' => $seoFields,
            'taxonomies' => $taxonomies,
            'termOptions' => $termOptions,
            'itemTerms' => $itemTerms,
            'templateMode' => $mode,
            'templateOptions' => TemplateResolver::options($config),
            'fieldsMode' => $fieldsMode,
            'selectedTemplate' => $selectedTemplate,
            'hierarchical' => $this->app->config->isItemTypeHierarchical($type),
            'parentOptions' => $this->app->config->isItemTypeHierarchical($type)
                ? $this->itemParentOptions($type, $item?->id)
                : [],
            'i18nEnabled' => $this->app->config->isI18nEnabled(),
            'defaultLanguage' => $this->app->config->defaultLanguage(),
            'languages' => $this->app->config->isI18nEnabled()
                ? \Velk\Models\Language::all(onlyEnabled: true)
                : [],
        ]);
    }

    public function delete(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $type = (string) ($params['type'] ?? '');
        $id = (int) ($params['id'] ?? 0);
        $item = Item::find($id);
        if ($item !== null && $item->type === $type) {
            $item->delete();
            $this->app->session->flash('success', __('items.flash_deleted'));
        }
        return Response::redirect(admin_url("items/{$type}"));
    }

    /**
     * Exclusão em massa. Mesma sequência do delete() individual — auth,
     * csrf, checagem de escopo por id — mas em laço sobre uma lista de
     * ids. Deleta um a um via Item::delete() (não um DELETE...WHERE IN em
     * lote): mantém a mesma semântica do delete individual e, se o model
     * um dia ganhar cascata, o bulk herda de graça.
     *
     * O redirect preserva a query string da requisição (filtros/paginação
     * da listagem) — a view monta a action do form com essa mesma query,
     * então ela chega aqui em $request->query independente do method ser
     * POST.
     */
    public function bulkDelete(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $type = (string) ($params['type'] ?? '');
        $redirect = admin_url("items/{$type}") . ($request->query !== [] ? '?' . http_build_query($request->query) : '');

        $ids = self::parseBulkIds($request->post['ids'] ?? null);
        if ($ids === []) {
            $this->app->session->flash('error', __('items.bulk_flash_none_selected'));
            return Response::redirect($redirect);
        }

        $deleted = ItemBulkService::deleteItems($type, $ids);

        $message = $deleted === 1
            ? __('items.bulk_flash_deleted_one')
            : __('items.bulk_flash_deleted_other', ['count' => $deleted]);
        $this->app->session->flash($deleted > 0 ? 'success' : 'error', $message);

        return Response::redirect($redirect);
    }

    /**
     * Ação em massa da lista (status, termos ou exclusão), escolhida por
     * `action` no POST. Uma rota só, em vez de uma por ação: o formulário da
     * lista é um só e a barra de ações decide o que enviar.
     *
     * Entrada inválida (ação desconhecida, taxonomia fora do tipo, termo
     * inexistente) vira flash de erro e nada muda: o serviço valida tudo
     * antes de escrever. O redirect leva a query da lista, como em
     * bulkDelete(), para o usuário voltar ao mesmo filtro e página.
     */
    public function bulkAction(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $type = (string) ($params['type'] ?? '');
        $config = $this->app->config->itemType($type);
        if ($config === null) {
            return Response::notFound(__('items.error_type_not_found', ['type' => $type]));
        }
        $redirect = admin_url("items/{$type}") . ($request->query !== [] ? '?' . http_build_query($request->query) : '');
        $session = $this->app->session;

        $ids = self::parseBulkIds($request->post['ids'] ?? null);
        if ($ids === []) {
            $session->flash('error', __('items.bulk_flash_none_selected'));
            return Response::redirect($redirect);
        }

        $action = (string) ($request->post['action'] ?? '');
        try {
            switch ($action) {
                case 'status':
                    $changed = ItemBulkService::setStatus($type, $ids, (string) ($request->post['status'] ?? ''));
                    $count = count($changed);
                    // Nada a mudar (já estava no status) não é erro: o
                    // resultado pedido é o que já existe.
                    $session->flash('success', match (true) {
                        $count === 0 => __('items.bulk_flash_nochange'),
                        $count === 1 => __('items.bulk_flash_status_one'),
                        default => __('items.bulk_flash_status_other', ['count' => $count]),
                    });
                    // Publicar em massa pode fazer um slug traduzido passar a
                    // colidir com o de outro conteúdo; o salvar individual
                    // avisa, então o em massa também. Deduplica por idioma +
                    // endereço: dois itens que disputam o mesmo endereço
                    // gerariam o mesmo aviso duas vezes.
                    $conflicts = [];
                    foreach ($changed as $item) {
                        foreach (SlugConflicts::forItem($item) as $c) {
                            $conflicts[$c['language'] . '|' . $c['url']] ??= $c;
                        }
                    }
                    $this->flashSlugConflicts(array_values($conflicts));
                    break;

                case 'terms':
                    $taxonomy = (string) ($request->post['taxonomy'] ?? '');
                    $termIds = array_values((array) ($request->post['terms'] ?? []));
                    $count = ItemBulkService::assignTerms($type, $ids, $taxonomy, $termIds, (string) ($request->post['mode'] ?? ''));
                    $label = (string) ($this->app->config->taxonomy($taxonomy)['label'] ?? $taxonomy);
                    // __raw: o layout escapa o flash ao imprimir; __() escaparia
                    // o rótulo antes e "Q&A" sairia "Q&amp;A".
                    $session->flash('success', match (true) {
                        $count === 0 => __('items.bulk_flash_nochange'),
                        $count === 1 => __raw('items.bulk_flash_terms_one', ['taxonomy' => $label]),
                        default => __raw('items.bulk_flash_terms_other', ['count' => $count, 'taxonomy' => $label]),
                    });
                    break;

                case 'delete':
                    $deleted = ItemBulkService::deleteItems($type, $ids);
                    $session->flash($deleted > 0 ? 'success' : 'error', $deleted === 1
                        ? __('items.bulk_flash_deleted_one')
                        : __('items.bulk_flash_deleted_other', ['count' => $deleted]));
                    break;

                default:
                    $session->flash('error', __('items.bulk_flash_invalid'));
            }
        } catch (\InvalidArgumentException) {
            $session->flash('error', __('items.bulk_flash_invalid'));
        }

        return Response::redirect($redirect);
    }

    /**
     * Endpoint do arrasto. Recebe `ids[]` na nova ordem visual da página que
     * está na tela e reordena essas linhas entre si.
     *
     * Exige `manual_order` no tipo: um endpoint que reordena tipo que não
     * declarou ordem manual gravaria posição que nada lê, e daria a impressão
     * de que a flag não é necessária.
     */
    public function reorder(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $type = (string) ($params['type'] ?? '');
        if ($this->app->config->itemType($type) === null || !Item::manualOrder($type)) {
            return Response::json(['error' => 'manual order is not enabled for this type'], 404);
        }

        $ids = $request->post['ids'] ?? [];
        if (!is_array($ids)) {
            return Response::json(['error' => 'ids must be a list'], 422);
        }

        Item::applyOrder($type, $ids);

        return Response::json(['ok' => true]);
    }

    /**
     * Options for the "Parent item" dropdown: items of the same type as
     * id => title, except the item itself and its descendants.
     *
     * @return array<int,string>
     */
    private function itemParentOptions(string $type, ?int $selfId): array
    {
        $exclude = [];
        if ($selfId !== null) {
            $exclude[$selfId] = true;
            foreach (Item::descendantIds($selfId) as $d) {
                $exclude[$d] = true;
            }
        }
        $opts = [];
        foreach (Item::listAdmin($type, 'all') as $it) {
            if (isset($exclude[$it->id])) continue;
            $opts[$it->id] = $it->title;
        }
        return $opts;
    }

    /**
     * Dado recusado pelo ItemService: a mensagem vai no flash de erro e o
     * usuário volta para a mesma tela, como antes da extração.
     */
    private function backWithError(Request $request, string $type, ValidationException $e): Response
    {
        $this->app->session->flash('error', $e->getMessage());
        return Response::redirect($request->server['REQUEST_URI'] ?? admin_url("items/{$type}"));
    }
}
