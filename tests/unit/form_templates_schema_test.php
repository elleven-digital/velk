<?php

declare(strict_types=1);

use Velk\Models\PanelForm;
use Velk\Services\PanelFormService;

/**
 * `form_templates` no schema:validate (spec 2026-11-16).
 *
 * As regras do site.json rodam no `bin/velk schema:validate` de verdade, com
 * o theme/site.json real alterado e restaurado (molde de
 * form_step_schema_test.php). As que dependem do banco — id do site.json que
 * já é de um formulário do painel, formulário cujo template sumiu — moram em
 * `PanelFormService::schemaProblems()` e são testadas com o SQLite do
 * registration_boot, sem tocar o banco local.
 */

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

if (!function_exists('fts_validate')) {
    /** @param array<string,mixed> $patch chaves da raiz do site.json, substituídas */
    function fts_validate(array $patch): string
    {
        $raiz = dirname(__DIR__, 2);
        $origem = $raiz . '/theme/site.json';
        if (!is_file($origem)) {
            throw new RuntimeException('fts_validate: theme/site.json ausente — este teste precisa de um theme/ real');
        }
        $backup = $origem . '.fts-backup';
        if (is_file($backup)) { rename($backup, $origem); }

        $site = json_decode((string) file_get_contents($origem), true);
        $site = array_replace($site, $patch);

        if (!copy($origem, $backup)) { throw new RuntimeException('fts_validate: backup falhou'); }
        try {
            file_put_contents($origem, json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($raiz . '/bin/velk') . ' schema:validate 2>&1');
        } finally {
            if (!rename($backup, $origem)) { throw new RuntimeException('fts_validate: restore falhou'); }
        }
        return is_string($out) ? $out : '';
    }

    /** Um template válido; o partial é o do tema de exemplo. */
    function fts_template(array $extra = []): array
    {
        return array_merge([
            'label' => 'Inscrição',
            'partial' => 'forms/inscricao-evento',
            'success_message' => 'Ok.',
            'fields' => [
                ['name' => 'nome', 'type' => 'text', 'required' => true],
                ['name' => 'email', 'type' => 'email', 'required' => true],
            ],
            'registration' => ['email_field' => 'email'],
        ], $extra);
    }
}

test('validate: template válido passa', function () {
    // Mantém os templates do tema: a página de exemplo aponta para um deles.
    $site = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/theme/site.json'), true);
    $out = fts_validate(['form_templates' => ['ok' => fts_template()] + (array) ($site['form_templates'] ?? [])]);
    check(!str_contains($out, 'Form template'), 'nenhum problema de template: ' . $out);
    check(str_contains($out, 'site.json is valid'), $out);
});

test('validate: template sem partial ou sem label falha', function () {
    $tpl = fts_template();
    unset($tpl['partial'], $tpl['label']);
    $out = fts_validate(['form_templates' => ['ruim' => $tpl]]);
    check(str_contains($out, "Form template \"ruim\": 'partial' is required"), $out);
    check(str_contains($out, "Form template \"ruim\": 'label' is required"), $out);
});

test('validate: template com registration.page falha', function () {
    $out = fts_validate(['form_templates' => ['ruim' => fts_template(['registration' => ['email_field' => 'email', 'page' => '/x']])]]);
    check(str_contains($out, "Form template \"ruim\": registration 'page' is not allowed"), $out);
});

test('validate: as regras de formulário valem no template', function () {
    $out = fts_validate(['form_templates' => ['ruim' => fts_template(['registration' => ['email_field' => 'nome']])]]);
    check(str_contains($out, "Form template \"ruim\": registration 'email_field' \"nome\" must be a field of type \"email\"."), $out);
});

test('validate: campo form com form_template desconhecido falha', function () {
    $raiz = dirname(__DIR__, 2);
    $site = json_decode((string) file_get_contents($raiz . '/theme/site.json'), true);
    $pt = (array) ($site['page_templates'] ?? []);
    $pt['com-form'] = ['label' => 'Com form', 'file' => 'page.php', 'fields' => [
        ['name' => 'f', 'type' => 'form', 'label' => 'F', 'form_template' => 'nao-existe'],
    ]];
    $out = fts_validate(['page_templates' => $pt]);
    check(str_contains($out, 'form field "f" references unknown form_template "nao-existe"'), $out);
});

test('schemaProblems: id do site.json que já é de formulário do painel é erro', function () {
    reg_boot([], [], ['form_templates' => ['evento' => fts_template()]]);
    $rows = [['id' => 'workshop', 'template' => 'evento', 'label' => 'W']];
    $p = PanelFormService::schemaProblems($rows);
    check_same(['site.json form "workshop" uses the id of a form created in the panel — their submissions, registrations and settings would mix. Rename the form in site.json.'], $p['issues']);
    check_same([], $p['warnings']);
});

test('schemaProblems: formulário do painel com template sumido é aviso', function () {
    reg_boot([], [], ['form_templates' => ['evento' => fts_template()]]);
    $rows = [['id' => 'orfao', 'template' => 'sumiu', 'label' => 'Órfão'], ['id' => 'bom', 'template' => 'evento', 'label' => 'Bom']];
    $p = PanelFormService::schemaProblems($rows);
    check_same([], $p['issues']);
    check_same(['Panel form "orfao" uses template "sumiu", which is no longer in form_templates — it is hidden from the panel and the site.'], $p['warnings']);
});
