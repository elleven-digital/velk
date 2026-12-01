<?php
/**
 * Resposta do POST que cria o token: o único momento em que o texto dele
 * existe. Renderizada direto pelo controller (sem redirect, sem sessão, sem
 * flash) com `Cache-Control: no-store`.
 *
 * @var \Velk\Models\ApiToken $token
 * @var string $plain
 */
$curl = 'curl -H "Authorization: Bearer ' . $plain . '" ' . absolute_path_url('/api/v1/schema');
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title"><?= __('api_tokens.created_title') ?></h1>
        <p class="page-header__subtitle"><?= e($token->name) ?></p>
    </div>
</div>

<div class="flash flash--warning"><?= __('api_tokens.created_warning') ?></div>

<div class="form">
    <div class="field">
        <label class="field__label" for="api-token-value"><?= __('api_tokens.created_token_label') ?></label>
        <div class="field__control" style="display:flex;gap:8px;flex-wrap:wrap">
            <input class="input" type="text" id="api-token-value" value="<?= e($plain) ?>" readonly autocomplete="off" spellcheck="false" style="flex:1 1 280px;min-width:0;font-family:ui-monospace,SFMono-Regular,Menlo,monospace">
            <button class="button" type="button" data-copy-value="api-token-value" data-copied-label="<?= e(__raw('api_tokens.copied')) ?>"><?= __('api_tokens.copy') ?></button>
        </div>
    </div>

    <div class="field">
        <label class="field__label" for="api-token-curl"><?= __('api_tokens.created_example_label') ?></label>
        <p class="field__help"><?= __('api_tokens.created_example_help') ?></p>
        <div class="field__control" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-start">
            <pre id="api-token-curl" style="flex:1 1 280px;min-width:0;margin:0;padding:10px 12px;overflow-x:auto;white-space:pre-wrap;word-break:break-all;background:var(--surface-2);border-radius:var(--radius, 6px);font-size:12px"><?= e($curl) ?></pre>
            <button class="button button--ghost" type="button" data-copy-value="api-token-curl" data-copied-label="<?= e(__raw('api_tokens.copied')) ?>"><?= __('api_tokens.copy') ?></button>
        </div>
    </div>
</div>

<div class="form-actions">
    <a class="button" href="<?= e(admin_url('api-tokens')) ?>"><?= __('api_tokens.created_done') ?></a>
</div>
