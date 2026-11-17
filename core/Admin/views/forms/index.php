<?php
/**
 * @var array<string, array{def:array, submission_count:int, recipient_count:int, registration:bool}> $forms
 *      `registration`: o formulário tem inscrições, e `submission_count` é
 *      de inscrições confirmadas
 * @var string $type `messages` | `registrations` — qual dos dois índices
 * @var bool $canCreate há `form_templates` deste tipo: o botão de criar
 */
$type = $type ?? 'messages';
$canCreate = $canCreate ?? false;
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= $type === 'registrations' ? __('forms.registrations_title') : __('forms.title') ?></h1>
        <p class="page-header__subtitle"><?= __('forms.subtitle') ?></p>
    </div>
    <?php if ($canCreate): ?>
        <div class="page-header__actions">
            <a class="button" href="<?= e(admin_url('forms/new') . '?type=' . $type) ?>"><?= __('forms.create_button') ?></a>
        </div>
    <?php endif; ?>
</div>

<?php if (empty($forms)): ?>
    <div class="empty">
        <?= $canCreate ? __('forms.empty_can_create') : __('forms.empty') ?>
    </div>
<?php else: ?>
    <div class="table-scroll"><table class="table">
        <thead>
            <tr>
                <th><?= __('forms.col_form') ?></th>
                <th><?= __('forms.col_submissions') ?></th>
                <th><?= __('forms.col_recipients') ?></th>
                <th><?= __('forms.col_fields') ?></th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($forms as $id => $f): ?>
                <tr>
                    <td>
                        <div class="table__title"><?= e((string)($f['def']['label'] ?? $id)) ?></div>
                        <div class="muted" style="font-family:var(--font-mono);font-size:11px"><?= e($id) ?></div>
                    </td>
                    <td><?= e((string) $f['submission_count']) ?><?php if (!empty($f['registration'])): ?> <span class="muted"><?= $f['submission_count'] === 1 ? __('forms.registration.index_confirmed_one') : __('forms.registration.index_confirmed_other') ?></span><?php endif; ?></td>
                    <td>
                        <?php if ($f['recipient_count'] === 0): ?>
                            <span class="badge badge--draft"><?= __('forms.none') ?></span>
                        <?php else: ?>
                            <?= e((string) $f['recipient_count']) ?>
                        <?php endif; ?>
                    </td>
                    <td class="muted"><?= e((string) count((array)($f['def']['fields'] ?? []))) ?></td>
                    <td class="table__actions">
                        <a class="button button--small button--ghost" href="<?= e(admin_url('forms/' . $id)) ?>"><?= __('forms.open') ?></a>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
