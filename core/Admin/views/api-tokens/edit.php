<?php
/**
 * @var \Velk\Models\ApiToken|null $token
 * @var array{name:string,description:string,validity:string,expires_on:string,permissions:array<mixed>} $values
 * @var array<string,string> $errors
 * @var array<string, array{label: string, group: string, actions: list<string>}> $areas
 * @var list<string> $orphans  áreas gravadas no token que o site não declara mais
 */
use Velk\Api\ApiPermissions;

$isNew = $token === null;
$columns = [
    ApiPermissions::READ => __('api_tokens.action_read_long'),
    ApiPermissions::WRITE => __('api_tokens.action_write'),
    ApiPermissions::DELETE => __('api_tokens.action_delete'),
];
$groups = [];
foreach ($areas as $key => $def) {
    $groups[$def['group']][$key] = $def;
}

$groupLabels = [
    'items'   => __('api_tokens.group_items'),
    'pages'   => __('api_tokens.group_pages'),
    'media'   => __('api_tokens.group_media'),
    'terms'   => __('api_tokens.group_terms'),
    'options' => __('api_tokens.group_options'),
    'forms'   => __('api_tokens.group_forms'),
];
$currentExpiry = '';
if ($token !== null) {
    $currentExpiry = $token->expiresAt === null
        ? __('api_tokens.never')
        : date('d/m/Y', (int) strtotime($token->expiresAt));
}
$validityOptions = [
    'never' => __('api_tokens.validity_never'),
    '30'    => __('api_tokens.validity_30'),
    '90'    => __('api_tokens.validity_90'),
    '365'   => __('api_tokens.validity_365'),
    'date'  => __('api_tokens.validity_date'),
];
if (!$isNew) {
    $validityOptions = ['keep' => __('api_tokens.validity_keep', ['current' => $currentExpiry])] + $validityOptions;
}
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= $isNew ? __('api_tokens.new') : e($token->name) ?></h1>
        <p class="page-header__subtitle">
            <?php if ($isNew): ?>
                <?= __('api_tokens.new_subtitle') ?>
            <?php else: ?>
                <code><?= e($token->tokenHint) ?></code> · <?= __('api_tokens.edit_subtitle') ?>
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if ($orphans !== []): ?>
    <div class="flash flash--warning">
        <?= __('api_tokens.orphans_warning', ['areas' => implode(', ', $orphans)]) ?>
    </div>
<?php endif; ?>

<form method="post" class="form" id="api-token-form">
    <?= csrf_field() ?>

    <div class="form-row">
        <div class="field">
            <label class="field__label" for="name"><?= __('forms.col_name') ?> <span class="field__required">*</span></label>
            <div class="field__control">
                <input class="input" type="text" name="name" id="name" value="<?= e($values['name']) ?>" maxlength="100" required autofocus>
            </div>
            <?php if (!empty($errors['name'])): ?>
                <p class="field__help" style="color:var(--danger)"><?= e($errors['name']) ?></p>
            <?php endif; ?>
        </div>

        <div class="field" data-validity-field>
            <label class="field__label" for="validity"><?= __('api_tokens.validity_label') ?></label>
            <div class="field__control">
                <select class="input input--select" name="validity" id="validity" data-validity-select>
                    <?php foreach ($validityOptions as $value => $label): ?>
                        <option value="<?= e((string) $value) ?>" <?= (string) $values['validity'] === (string) $value ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field__control" data-validity-date style="margin-top:8px">
                <input class="input" type="date" name="expires_on" id="expires_on" value="<?= e($values['expires_on']) ?>" aria-label="<?= e(__raw('api_tokens.validity_date')) ?>">
            </div>
            <?php if (!empty($errors['validity'])): ?>
                <p class="field__help" style="color:var(--danger)"><?= e($errors['validity']) ?></p>
            <?php endif; ?>
            <?php if (!empty($errors['expires_on'])): ?>
                <p class="field__help" style="color:var(--danger)"><?= e($errors['expires_on']) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <div class="field">
        <label class="field__label" for="description"><?= __('api_tokens.description_label') ?></label>
        <div class="field__control">
            <textarea class="input" name="description" id="description" rows="2" maxlength="2000"><?= e($values['description']) ?></textarea>
        </div>
        <?php if (!empty($errors['description'])): ?>
            <p class="field__help" style="color:var(--danger)"><?= e($errors['description']) ?></p>
        <?php endif; ?>
        <p class="field__help"><?= __('api_tokens.description_help') ?></p>
    </div>

    <div class="field">
        <span class="field__label"><?= __('api_tokens.permissions_label') ?></span>
        <p class="field__help"><?= __('api_tokens.permissions_help') ?></p>
        <div class="table-scroll"><table class="table" data-permission-grid>
            <thead>
                <tr>
                    <th><?= __('api_tokens.col_area') ?></th>
                    <?php foreach ($columns as $action => $label): ?>
                        <th style="text-align:center;white-space:nowrap">
                            <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
                                <input type="checkbox" data-check-all="<?= e($action) ?>" aria-label="<?= e(__raw('api_tokens.check_all', ['action' => $label])) ?>">
                                <?= e($label) ?>
                            </label>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <?php foreach ($groups as $group => $rows): ?>
                <tbody>
                    <tr>
                        <th colspan="<?= count($columns) + 1 ?>" class="muted" style="text-align:left;padding:14px 14px 6px;font-size:11px;text-transform:uppercase;letter-spacing:.04em"><?= e($groupLabels[$group] ?? $group) ?></th>
                    </tr>
                    <?php foreach ($rows as $area => $def): ?>
                        <tr data-permission-row>
                            <td><?= e($def['label']) ?></td>
                            <?php foreach ($columns as $action => $label): ?>
                                <td style="text-align:center">
                                    <?php if (in_array($action, $def['actions'], true)): ?>
                                        <input type="checkbox" name="permissions[<?= e($area) ?>][]" value="<?= e($action) ?>" data-permission="<?= e($action) ?>" aria-label="<?= e($def['label'] . ': ' . $label) ?>" <?= ApiPermissions::allows($values['permissions'], $area, $action) ? 'checked' : '' ?>>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            <?php endforeach; ?>
        </table></div>
    </div>
</form>

<div class="form-actions">
    <button class="button" type="submit" form="api-token-form"><?= $isNew ? __('api_tokens.create_button') : __('members.save_changes') ?></button>
    <a class="button button--ghost" href="<?= e(admin_url('api-tokens')) ?>"><?= __('common.cancel') ?></a>
    <span class="spacer"></span>
    <?php if (!$isNew): ?>
        <form method="post" action="<?= e(admin_url('api-tokens/' . $token->id . '/delete')) ?>" data-confirm="<?= __('api_tokens.confirm_delete') ?>" style="margin:0">
            <?= csrf_field() ?>
            <button class="button button--small button--danger" type="submit"><?= __('api_tokens.revoke') ?></button>
        </form>
    <?php endif; ?>
</div>
