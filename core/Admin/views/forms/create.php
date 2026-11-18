<?php
/**
 * Criar um formulário a partir de um `form_templates` (AGENTS.md, "Form templates").
 * O cliente dá só o nome; campos, mensagens e inscrição vêm do template.
 *
 * @var string $type `messages` | `registrations` — a aba de onde veio
 * @var array<string,array> $templates os templates daquele tipo
 * @var array{label:string,template:string} $values
 * @var array<string,string> $errors
 */
$action = admin_url('forms/new') . '?type=' . $type;
$back = admin_url('forms') . ($type === 'registrations' ? '?type=registrations' : '');
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= __('forms.create_title') ?></h1>
        <p class="page-header__subtitle"><?= __('forms.create_subtitle') ?></p>
    </div>
</div>

<form method="post" action="<?= e($action) ?>" class="form">
    <?= csrf_field() ?>

    <div class="field">
        <label class="field__label" for="label"><?= __('forms.name_label') ?> <span class="field__required">*</span></label>
        <div class="field__control">
            <input class="input" type="text" name="label" id="label" value="<?= e($values['label']) ?>" maxlength="255" required autofocus>
        </div>
        <p class="field__help"><?= __('forms.name_help') ?></p>
        <?php if (!empty($errors['label'])): ?>
            <p class="field__help" style="color:var(--danger)"><?= e($errors['label']) ?></p>
        <?php endif; ?>
    </div>

    <?php // Sempre visível, mesmo com um modelo só: quem cria vê de que modelo o formulário nasce. ?>
    <div class="field">
        <label class="field__label" for="template"><?= __('forms.template_label') ?> <span class="field__required">*</span></label>
        <div class="field__control">
            <select class="input input--select" name="template" id="template" required>
                <?php foreach ($templates as $key => $tpl): ?>
                    <option value="<?= e((string) $key) ?>" <?= $values['template'] === (string) $key ? 'selected' : '' ?>><?= e((string) ($tpl['label'] ?? $key)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <?php if (!empty($errors['template'])): ?>
        <p class="field__help" style="color:var(--danger)"><?= e($errors['template']) ?></p>
    <?php endif; ?>

    <div class="form-actions">
        <button class="button" type="submit"><?= __('forms.create_title') ?></button>
        <a class="button button--ghost" href="<?= e($back) ?>"><?= __('common.cancel') ?></a>
    </div>
</form>
