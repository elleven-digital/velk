<?php
/**
 * O topo da aba de um idioma: a caixa "Tradução ativa" e, separada, a mensagem
 * com o que o site usa em cada caso. O `0` escondido é o que vai no envio com
 * a caixa desmarcada, e distingue uma aba desligada de um envio sem a aba.
 *
 * O initTranslationSwitch do admin.js alterna, na mesma aba, os elementos
 * `data-translation-on` (estes avisos e os campos) e `data-translation-off`.
 *
 * Deixa `$names`, o nome dos dois idiomas, para o resto da aba.
 *
 * @var \Velk\Models\Language $lang
 * @var bool $active
 * @var bool $hasCommonFields há campos iguais em todos os idiomas
 * @var string $defaultLanguage
 * @var string $translationNote outro aviso, da tela; '' = nenhum
 */
$names = ['lang' => $lang->label, 'default' => \Velk\App::instance()->i18n->labelFor($defaultLanguage)];
$on = $active ? '' : ' hidden';
?>
<div class="lang-panel__switch">
    <input type="hidden" name="active_translations[<?= e($lang->code) ?>]" value="0">
    <label class="boolean-field">
        <input type="checkbox" name="active_translations[<?= e($lang->code) ?>]" value="1" data-translation-switch<?= $active ? ' checked' : '' ?>>
        <span><?= __('translation.active') ?></span>
    </label>
</div>
<div class="lang-panel__note">
    <p data-translation-off<?= $active ? ' hidden' : '' ?>><?= __('translation.uses_default', $names) ?></p>
    <p data-translation-on<?= $on ?>><?= __('translation.uses_tab', $names) ?></p>
    <?php if ($hasCommonFields): ?>
        <p data-translation-on<?= $on ?>><?= __('translation.common_fields', $names) ?></p>
    <?php endif; ?>
    <?php if ($translationNote !== ''): ?>
        <p data-translation-on<?= $on ?>><?= $translationNote /* trusted: __() */ ?></p>
    <?php endif; ?>
</div>
