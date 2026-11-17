<?php
/**
 * @var string $type
 * @var array $typeConfig
 * @var list<\Velk\Models\Item> $items
 * @var string $search
 * @var string $statusFilter
 * @var bool $ordemManual
 * @var list<array{key:string,label:string,terms:list<\Velk\Models\Term>}> $bulkTaxonomies
 * @var array $filterDefs        o que dá para filtrar (Admin\ItemFilters::definitions)
 * @var array $activeFilters     os filtros válidos da URL (ItemFilters::fromQuery)
 * @var int   $activeFilterCount quantos filtros avançados estão ligados
 */
$filterDefs = $filterDefs ?? ['taxonomies' => [], 'fields' => []];
$activeFilters = $activeFilters ?? ['taxonomies' => [], 'created' => ['from' => null, 'to' => null], 'updated' => ['from' => null, 'to' => null], 'fields' => []];
$activeFilterCount = $activeFilterCount ?? 0;
$hasFilters = $search !== '' || $statusFilter !== '' || $activeFilterCount > 0;
// Valor de um campo filtrado para repor no controle (checkbox vira '1'/'0').
$fieldValue = static fn(string $name, ?string $side = null): string => (string) (
    $side === null
        ? (is_bool($activeFilters['fields'][$name]['value'] ?? null)
            ? ($activeFilters['fields'][$name]['value'] ? '1' : '0')
            : ($activeFilters['fields'][$name]['value'] ?? ''))
        : ($activeFilters['fields'][$name]['value'][$side] ?? '')
);
$singularLabel = (string) ($typeConfig['label_singular'] ?? $type);
// Ações em massa: os formulários das janelas (<dialog>, ver abaixo)
// carregam a MESMA query string da listagem atual (filtros + página) —
// mesma convenção de layout/pagination.php — pra o redirect pós-ação do
// controller voltar exatamente pro mesmo estado.
$bulkQuery = array_merge($pgQuery, ['page' => $pg['page']]);
$bulkAction = admin_url('items/' . $type . '/bulk')
    . ($bulkQuery !== [] ? '?' . http_build_query($bulkQuery) : '');
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= e((string)($typeConfig['label'] ?? $type)) ?></h1>
        <p class="page-header__subtitle"><?= $total === 1 ? __('items.count_one') : __('items.count_other', ['count' => $total]) ?> · <?= __('items.list_type') ?> <code><?= e($type) ?></code></p>
        <?php if ($ordemManual): ?>
            <span class="muted" style="font-size:12px"><?= __('items.drag_hint') ?></span>
        <?php endif; ?>
    </div>
    <div class="page-header__actions">
        <?php if (\Velk\App::instance()->config->isI18nEnabled()): ?>
            <a class="button button--ghost" href="<?= e(admin_url('items/' . $type . '/translations')) ?>" title="<?= __('items.translations_title') ?>"><?= __('items.translations') ?></a>
        <?php endif; ?>
        <a class="button" href="<?= e(admin_url('items/' . $type . '/new')) ?>"><?= __('items.new', ['type' => $singularLabel]) ?></a>
    </div>
</div>

<form class="tbl-toolbar" method="get" action="<?= e(admin_url('items/' . $type)) ?>">
    <label class="tbl-search">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"/>
            <path d="M21 21l-4.35-4.35"/>
        </svg>
        <input
            type="text"
            name="q"
            value="<?= e($search) ?>"
            placeholder="<?= __('items.search_placeholder') ?>"
            autocomplete="off">
    </label>

    <div class="tbl-filters">
        <?php // `type="button"`: a barra é um <form method="get">; sem isto o clique enviaria a busca. ?>
        <button type="button" class="tbl-pill tbl-filters-toggle<?= $activeFilterCount > 0 ? ' is-active' : '' ?>" data-filters-toggle
                aria-expanded="<?= $activeFilterCount > 0 ? 'true' : 'false' ?>" aria-controls="item-filters">
            <span class="tbl-filters-toggle__label"><?= __('items.filters_button') ?></span>
            <?php if ($activeFilterCount > 0): ?><span class="tbl-filters-toggle__count" data-filters-count><?= (int) $activeFilterCount ?></span><span class="sr-only"><?= __('items.filters_active') ?></span><?php endif; ?>
        </button>
        <label class="tbl-pill">
            <span class="tbl-pill__label"><?= __('items.status_label') ?></span>
            <select name="status" class="tbl-pill__select" data-autosubmit>
                <option value="" <?= $statusFilter === '' ? 'selected' : '' ?>><?= __('items.filter_all') ?></option>
                <option value="published" <?= $statusFilter === 'published' ? 'selected' : '' ?>><?= __('items.filter_published') ?></option>
                <option value="draft"     <?= $statusFilter === 'draft'     ? 'selected' : '' ?>><?= __('items.filter_draft') ?></option>
            </select>
        </label>

        <?php if ($hasFilters): ?>
            <a class="tbl-clear" href="<?= e(admin_url('items/' . $type)) ?>" title="<?= __('items.clear_filters') ?>">
                <?= __('items.clear') ?>
            </a>
        <?php endif; ?>
    </div>

    <?php // Filtros avançados, no MESMO form GET da busca e do status: o
          // autosubmit do status e o Enter na busca levam os filtros junto. ?>
    <div class="tbl-filters-panel" id="item-filters" data-filters-panel<?= $activeFilterCount > 0 ? '' : ' hidden' ?>>
        <div class="tbl-filters-panel__grid">
            <?php foreach ($filterDefs['taxonomies'] as $tax): ?>
                <?php if ($tax['terms'] === []) continue; ?>
                <label class="tbl-filter">
                    <span class="tbl-filter__label"><?= e($tax['label']) ?></span>
                    <select class="input input--select" name="tax[<?= e($tax['key']) ?>]">
                        <option value=""><?= __('items.filters_all') ?></option>
                        <?php foreach ($tax['terms'] as $term): ?>
                            <option value="<?= (int) $term['id'] ?>"<?= ($activeFilters['taxonomies'][$tax['key']] ?? null) === $term['id'] ? ' selected' : '' ?>><?= str_repeat('— ', $term['depth']) . e($term['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endforeach; ?>

            <?php foreach (['created' => 'items.filters_created', 'updated' => 'items.filters_updated'] as $dateKey => $dateLabel): ?>
                <div class="tbl-filter">
                    <span class="tbl-filter__label"><?= __($dateLabel) ?></span>
                    <div class="tbl-filter__range">
                        <input class="input" type="date" name="<?= $dateKey ?>_from" value="<?= e((string) ($activeFilters[$dateKey]['from'] ?? '')) ?>" aria-label="<?= __($dateLabel) ?> — <?= __('items.filters_from') ?>">
                        <span class="muted"><?= __('items.filters_to') ?></span>
                        <input class="input" type="date" name="<?= $dateKey ?>_to" value="<?= e((string) ($activeFilters[$dateKey]['to'] ?? '')) ?>" aria-label="<?= __($dateLabel) ?> — <?= __('items.filters_to') ?>">
                    </div>
                </div>
            <?php endforeach; ?>

            <?php foreach ($filterDefs['fields'] as $field): ?>
                <?php $fname = $field['name']; ?>
                <?php if (in_array($field['type'], ['select', 'item'], true)): ?>
                    <label class="tbl-filter">
                        <span class="tbl-filter__label"><?= e($field['label']) ?></span>
                        <select class="input input--select" name="f[<?= e($fname) ?>]">
                            <option value=""><?= __('items.filters_all') ?></option>
                            <?php foreach ($field['options'] as $optValue => $optLabel): ?>
                                <option value="<?= e((string) $optValue) ?>"<?= $fieldValue($fname) === (string) $optValue ? ' selected' : '' ?>><?= e($optLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php elseif ($field['type'] === 'boolean'): ?>
                    <label class="tbl-filter">
                        <span class="tbl-filter__label"><?= e($field['label']) ?></span>
                        <select class="input input--select" name="f[<?= e($fname) ?>]">
                            <option value=""><?= __('items.filters_all') ?></option>
                            <option value="1"<?= $fieldValue($fname) === '1' ? ' selected' : '' ?>><?= __('items.filters_yes') ?></option>
                            <option value="0"<?= $fieldValue($fname) === '0' ? ' selected' : '' ?>><?= __('items.filters_no') ?></option>
                        </select>
                    </label>
                <?php else: ?>
                    <?php [$lo, $hi, $inputType] = $field['type'] === 'date' ? ['from', 'to', 'date'] : ['min', 'max', 'number']; ?>
                    <div class="tbl-filter">
                        <span class="tbl-filter__label"><?= e($field['label']) ?></span>
                        <div class="tbl-filter__range">
                            <input class="input" type="<?= $inputType ?>"<?= $inputType === 'number' ? ' step="any" placeholder="' . __('items.filters_min') . '"' : '' ?> name="f[<?= e($fname) ?>][<?= $lo ?>]" value="<?= e($fieldValue($fname, $lo)) ?>" aria-label="<?= e($field['label']) ?> — <?= $lo === 'from' ? __('items.filters_from') : __('items.filters_min') ?>">
                            <span class="muted"><?= __('items.filters_to') ?></span>
                            <input class="input" type="<?= $inputType ?>"<?= $inputType === 'number' ? ' step="any" placeholder="' . __('items.filters_max') . '"' : '' ?> name="f[<?= e($fname) ?>][<?= $hi ?>]" value="<?= e($fieldValue($fname, $hi)) ?>" aria-label="<?= e($field['label']) ?> — <?= $hi === 'to' ? __('items.filters_to') : __('items.filters_max') ?>">
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="tbl-filters-panel__actions">
            <?php if ($hasFilters): ?>
                <a class="button button--small button--ghost" href="<?= e(admin_url('items/' . $type)) ?>"><?= __('items.clear_filters') ?></a>
            <?php endif; ?>
            <button type="submit" class="button button--small"><?= __('items.filters_apply') ?></button>
        </div>
    </div>
</form>

<?php if (empty($items)): ?>
    <div class="empty">
        <?php if ($hasFilters): ?>
            <?= __('items.empty_filtered_prefix') ?> <a href="<?= e(admin_url('items/' . $type)) ?>"><?= __('items.clear_filters') ?></a>.
        <?php else: ?>
            <?= __('items.empty_prefix') ?> <a href="<?= e(admin_url('items/' . $type . '/new')) ?>"><?= __('items.empty_create_link') ?></a>.
        <?php endif; ?>
    </div>
<?php else: ?>
    <?php // Seleção sempre ligada: as caixas aparecem direto e a barra de ações
          // só surge com ao menos um item marcado (classe `has-selection`). ?>
    <div class="bulk-list is-bulk-always" data-bulk-list data-bulk-always>
        <div class="bulk-list__bar" data-bulk-bar>
            <span class="bulk-list__count" data-bulk-count><?= __('items.bulk_selected_other', ['count' => 0]) ?></span>
            <span class="spacer"></span>
            <?php // Menu de divulgação (botão + lista), não <select>: setas num select
                  // fechado disparam `change` e abririam a janela da primeira opção,
                  // prendendo o teclado (WCAG 3.2.2). Sem nada marcado o botão fica
                  // desabilitado (o papel que o botão de excluir tinha). ?>
            <div class="bulk-list__actions">
                <button type="button" class="button button--small" data-bulk-actions-toggle
                        aria-haspopup="true" aria-expanded="false" disabled><?= __('items.bulk_actions') ?></button>
                <div class="bulk-list__actions-list" data-bulk-actions-list hidden>
                    <button type="button" data-bulk-open="status"><?= __('items.bulk_action_status') ?></button>
                    <?php foreach ($bulkTaxonomies as $bulkTax): ?>
                        <button type="button" data-bulk-open="terms:<?= e($bulkTax['key']) ?>"><?= __('items.bulk_assign', ['taxonomy' => $bulkTax['label']]) ?></button>
                    <?php endforeach; ?>
                    <button type="button" data-bulk-open="delete"><?= __('items.bulk_action_delete') ?></button>
                </div>
            </div>
            <button type="button" class="button button--small button--ghost" data-bulk-cancel><?= __('common.cancel') ?></button>
        </div>

        <div class="table-scroll"><table class="table">
            <thead>
                <tr>
                    <?php if ($ordemManual): ?><th></th><?php endif; ?>
                    <th class="bulk-list__col"><input type="checkbox" data-bulk-select-all aria-label="<?= __('items.bulk_select_all') ?>"></th>
                    <th><?= __('items.col_title') ?></th>
                    <th><?= __('items.status_label') ?></th>
                    <th><?= __('items.col_updated') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody<?php if ($ordemManual): ?>
                   data-sortable-table
                   data-sortable-endpoint="<?= e(admin_url('items/' . $type . '/reorder')) ?>"
                   data-csrf="<?= e(csrf_token()) ?>"<?php endif; ?>>
                <?php foreach ($items as $item): ?>
                    <tr<?php if ($ordemManual): ?> draggable="true" data-sortable-id="<?= (int) $item->id ?>"<?php endif; ?>>
                        <?php if ($ordemManual): ?>
                        <td>
                            <span class="sortable-handle" aria-hidden="true">
                                <svg width="10" height="14" viewBox="0 0 10 14" fill="currentColor"><circle cx="2" cy="3" r="1"/><circle cx="2" cy="7" r="1"/><circle cx="2" cy="11" r="1"/><circle cx="8" cy="3" r="1"/><circle cx="8" cy="7" r="1"/><circle cx="8" cy="11" r="1"/></svg>
                            </span>
                        </td>
                        <?php endif; ?>
                        <td class="bulk-list__col"><input type="checkbox" value="<?= e((string) $item->id) ?>" data-bulk-checkbox></td>
                        <td>
                            <div class="table__title"><?= e($item->title) ?></div>
                            <?php if (($typeConfig['has_page'] ?? true) !== false): ?>
                                <div class="muted">/<?= e((string)($typeConfig['slug'] ?? $type)) ?>/<?= e($item->slug) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge badge--<?= e($item->status) ?>"><?= $item->status === 'published' ? __('items.status_published') : __('items.status_draft') ?></span>
                        </td>
                        <td class="muted"><?= e($item->updatedAt) ?></td>
                        <td class="table__actions">
                            <a class="button button--small button--ghost" href="<?= e(admin_url('items/' . $type . '/' . $item->id)) ?>"><?= __('common.edit') ?></a>
                            <form method="post" action="<?= e(admin_url('items/' . $type . '/' . $item->id . '/delete')) ?>" data-confirm="<?= __('items.confirm_delete') ?>" style="display:inline">
                                <?= csrf_field() ?>
                                <button class="button button--small button--danger" type="submit"><?= __('common.delete') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>

    <?php
    // Uma janela por ação, FORA da tabela (ver admin_no_nested_forms_test.php).
    // Os ids marcados entram como `ids[]` escondidos na hora do envio
    // (initBulkActions) — as caixas das linhas não têm `name` nem `form`.
    $bulkCountHtml = '<span data-bulk-dialog-count>' . __('items.bulk_selected_other', ['count' => 0]) . '</span>';
    ?>
    <dialog class="bulk-dialog" data-bulk-dialog="status" aria-labelledby="bulk-title-status">
        <form method="post" action="<?= e($bulkAction) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="status">
            <h2 class="bulk-dialog__title" id="bulk-title-status"><?= __raw('items.bulk_dialog_status', ['count' => $bulkCountHtml]) ?></h2>
            <div class="bulk-dialog__body">
                <?php // Nenhum status vem escolhido: o placeholder vazio + `required` obriga a escolher. ?>
                <label class="field__label" for="bulk-status"><?= __('items.status_label') ?></label>
                <select class="input input--select" name="status" id="bulk-status" required>
                    <option value="" disabled selected><?= __('items.bulk_status_choose') ?></option>
                    <option value="published"><?= __('items.status_published') ?></option>
                    <option value="draft"><?= __('items.status_draft') ?></option>
                </select>
            </div>
            <div class="bulk-dialog__actions">
                <button type="button" class="button button--ghost" data-bulk-dialog-cancel><?= __('common.cancel') ?></button>
                <button type="submit" class="button"><?= __('items.bulk_apply') ?></button>
            </div>
        </form>
    </dialog>

    <?php foreach ($bulkTaxonomies as $bulkTax): ?>
        <dialog class="bulk-dialog" data-bulk-dialog="terms:<?= e($bulkTax['key']) ?>" data-bulk-taxonomy-label="<?= e($bulkTax['label']) ?>" aria-labelledby="bulk-title-terms-<?= e($bulkTax['key']) ?>">
            <form method="post" action="<?= e($bulkAction) ?>" data-bulk-terms-form>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="terms">
                <input type="hidden" name="taxonomy" value="<?= e($bulkTax['key']) ?>">
                <h2 class="bulk-dialog__title" id="bulk-title-terms-<?= e($bulkTax['key']) ?>"><?= __raw('items.bulk_dialog_terms', ['taxonomy' => e($bulkTax['label']), 'count' => $bulkCountHtml]) ?></h2>
                <div class="bulk-dialog__body">
                    <?php // Os dois modos lado a lado: empilhados ocupavam meia janela. ?>
                    <div class="bulk-dialog__modes">
                    <label class="bulk-dialog__choice">
                        <input type="radio" name="mode" value="add" checked>
                        <span><strong><?= __('items.bulk_mode_add') ?></strong>
                            <small class="muted"><?= __('items.bulk_mode_add_help') ?></small></span>
                    </label>
                    <label class="bulk-dialog__choice">
                        <input type="radio" name="mode" value="replace">
                        <span><strong><?= __('items.bulk_mode_replace') ?></strong>
                            <small class="muted"><?= __('items.bulk_mode_replace_help') ?></small></span>
                    </label>
                    </div>
                    <div class="bulk-dialog__terms">
                        <?php foreach ($bulkTax['terms'] as $term): ?>
                            <label class="bulk-dialog__choice"><input type="checkbox" name="terms[]" value="<?= e((string) $term->id) ?>"> <?= e($term->name) ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="bulk-dialog__actions">
                    <button type="button" class="button button--ghost" data-bulk-dialog-cancel><?= __('common.cancel') ?></button>
                    <button type="submit" class="button"><?= __('items.bulk_apply') ?></button>
                </div>
            </form>
        </dialog>
    <?php endforeach; ?>

    <dialog class="bulk-dialog" data-bulk-dialog="delete" aria-labelledby="bulk-title-delete">
        <form method="post" action="<?= e($bulkAction) ?>" data-confirm="<?= __('items.bulk_confirm_delete') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <h2 class="bulk-dialog__title" id="bulk-title-delete"><?= __raw('items.bulk_dialog_delete', ['count' => $bulkCountHtml]) ?></h2>
            <div class="bulk-dialog__body">
                <p class="muted"><?= __('items.bulk_delete_warning') ?></p>
            </div>
            <div class="bulk-dialog__actions">
                <button type="button" class="button button--ghost" data-bulk-dialog-cancel><?= __('common.cancel') ?></button>
                <button type="submit" class="button button--danger"><?= __('items.bulk_delete_selected') ?></button>
            </div>
        </form>
    </dialog>
<?php endif; ?>

<?php
$page = $pg['page'];
$totalPages = $pg['totalPages'];
$query = $pgQuery;
include __DIR__ . '/../layout/pagination.php';
?>
