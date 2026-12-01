<?php
/**
 * @var list<\Velk\Models\ApiToken> $tokens
 * @var array<int, string> $summaries  "Posts: ler, editar · Mídia: ler" por id
 */
$fmt = static fn(?string $dt): string => $dt !== null && $dt !== '' ? date('d/m/Y', (int) strtotime($dt)) : '';
$count = count($tokens);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= __('api_tokens.title') ?></h1>
        <p class="page-header__subtitle"><?= $count === 1 ? __('api_tokens.count_one') : __('api_tokens.count_other', ['count' => $count]) ?></p>
    </div>
    <div class="page-header__actions">
        <a class="button" href="<?= e(admin_url('api-tokens/new')) ?>"><?= __('api_tokens.new') ?></a>
    </div>
</div>

<?php if ($tokens === []): ?>
    <div class="empty">
        <?= __('api_tokens.empty_prefix') ?> <a href="<?= e(admin_url('api-tokens/new')) ?>"><?= __('items.empty_create_link') ?></a>.
    </div>
<?php else: ?>
    <div class="table-scroll"><table class="table">
        <thead>
            <tr>
                <th><?= __('forms.col_name') ?></th>
                <th><?= __('api_tokens.col_token') ?></th>
                <th><?= __('api_tokens.col_permissions') ?></th>
                <th><?= __('api_tokens.col_expires') ?></th>
                <th><?= __('api_tokens.col_last_used') ?></th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($tokens as $t): ?>
                <?php
                $firstLine = $t->description !== null ? trim((string) strtok($t->description, "\r\n")) : '';
                $expired = $t->expiresAt !== null && $t->expiresAt <= date('Y-m-d H:i:s');
                ?>
                <tr>
                    <td>
                        <div class="table__title"><?= e($t->name) ?></div>
                        <?php if ($firstLine !== ''): ?>
                            <div class="muted" style="font-size:12px"><?= e($firstLine) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="muted"><code><?= e($t->tokenHint) ?></code></td>
                    <td class="muted"><?= ($summaries[$t->id] ?? '') !== '' ? e($summaries[$t->id]) : __('api_tokens.no_permissions') ?></td>
                    <td class="muted">
                        <?= $t->expiresAt === null ? __('api_tokens.never') : e($fmt($t->expiresAt)) ?>
                        <?php if ($expired): ?>
                            <span class="badge badge--danger" style="margin-left:6px"><?= __('api_tokens.badge_expired') ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="muted"><?= $t->lastUsedAt === null ? __('api_tokens.never') : e($fmt($t->lastUsedAt)) ?></td>
                    <td class="table__actions">
                        <a class="button button--small button--ghost" href="<?= e(admin_url('api-tokens/' . $t->id)) ?>"><?= __('common.edit') ?></a>
                        <form method="post" action="<?= e(admin_url('api-tokens/' . $t->id . '/delete')) ?>" data-confirm="<?= __('api_tokens.confirm_delete') ?>" style="display:inline">
                            <?= csrf_field() ?>
                            <button class="button button--small button--danger" type="submit"><?= __('api_tokens.revoke') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
