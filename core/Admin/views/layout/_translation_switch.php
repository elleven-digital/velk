<?php
/**
 * O topo da aba de um idioma: a caixa "Tradução ativa" e, sem marcar, a
 * mensagem de que o site usa o idioma padrão. O `0` escondido é o que vai no
 * envio com a caixa desmarcada, e distingue uma aba desligada de um envio sem
 * a aba.
 *
 * O initTranslationSwitch do admin.js alterna, na mesma aba, os elementos
 * `data-translation-on` (os campos) e `data-translation-off` (a mensagem).
 *
 * Deixa `$names`, o nome dos dois idiomas, para o resto da aba.
 *
 * @var \Velk\Models\Language $lang
 * @var bool $active
 * @var string $defaultLanguage
 */
$names = ['lang' => $lang->label, 'default' => \Velk\App::instance()->i18n->labelFor($defaultLanguage)];
?>
<div class="lang-panel__switch">
    <input type="hidden" name="active_translations[<?= e($lang->code) ?>]" value="0">
    <label class="boolean-field">
        <input type="checkbox" name="active_translations[<?= e($lang->code) ?>]" value="1" data-translation-switch<?= $active ? ' checked' : '' ?>>
        <span><?= __('translation.active') ?></span>
    </label>
</div>
<div class="lang-panel__note" data-translation-off<?= $active ? ' hidden' : '' ?>>
    <?= __('translation.uses_default', $names) ?>

</div>
