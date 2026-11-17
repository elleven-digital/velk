<?php

declare(strict_types=1);

use Velk\Config;

/**
 * `form_templates` e a fusão dos formulários criados no painel
 * (spec 2026-11-16 templates de formulário).
 *
 * O `Config` junta as linhas da tabela `forms` ao `site['forms']`, cada uma
 * como "a definição do template + o nome dado pelo cliente". Os testes montam
 * o `Config` por reflexão, como o resto da suíte, e chamam a fusão com as
 * linhas prontas — o banco entra só no teste do `PanelForm`.
 */

if (!function_exists('cft_cfg')) {
    function cft_cfg(array $templates = [], array $forms = []): Config
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, []);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, [
            'forms' => $forms + ['contato' => ['label' => 'Contato', 'fields' => [['name' => 'nome', 'type' => 'text']]]],
            'form_templates' => $templates,
        ]);
        return $config;
    }
}

if (!function_exists('cft_evento')) {
    function cft_evento(array $extra = []): array
    {
        return array_merge([
            'label' => 'Inscrição em evento',
            'partial' => 'forms/evento',
            'success_message' => 'Recebido.',
            'fields' => [
                ['name' => 'nome', 'type' => 'text', 'required' => true],
                ['name' => 'email', 'type' => 'email', 'required' => true],
            ],
        ], $extra);
    }
}

test('form_templates: formTemplates e formTemplate leem o site.json', function () {
    $c = cft_cfg(['evento' => cft_evento()]);
    check_same(['evento'], array_keys($c->formTemplates()));
    check_same('forms/evento', $c->formTemplate('evento')['partial']);
    check_same(null, $c->formTemplate('nada'));
});

test('mergePanelForms: formulário do painel herda o template e ganha o nome', function () {
    $c = cft_cfg(['evento' => cft_evento()]);
    $c->mergePanelForms([['id' => 'workshop-marco', 'template' => 'evento', 'label' => 'Workshop de março']]);
    $form = $c->site('forms.workshop-marco');
    check_same('Workshop de março', $form['label']);
    check_same(cft_evento()['fields'], $form['fields']);
    check_same('Recebido.', $form['success_message']);
    check(!array_key_exists('partial', $form), 'o partial é do template, não do formulário');
    check_same('evento', $c->panelFormTemplate('workshop-marco'));
});

test('mergePanelForms: id do site.json vence', function () {
    $c = cft_cfg(['evento' => cft_evento()]);
    $c->mergePanelForms([['id' => 'contato', 'template' => 'evento', 'label' => 'Outro']]);
    check_same('Contato', $c->site('forms.contato.label'));
    check_same(null, $c->panelFormTemplate('contato'));
});

test('mergePanelForms: template sumido não entra', function () {
    $c = cft_cfg(['evento' => cft_evento()]);
    $c->mergePanelForms([['id' => 'orfao', 'template' => 'x', 'label' => 'Órfão']]);
    check_same(null, $c->site('forms.orfao'));
    check_same(null, $c->panelFormTemplate('orfao'));
});

test('staticForms: não vê os formulários do painel', function () {
    $c = cft_cfg(['evento' => cft_evento()]);
    $c->mergePanelForms([['id' => 'workshop-marco', 'template' => 'evento', 'label' => 'W']]);
    check_same(['contato'], array_keys($c->staticForms()));
    check_same(['contato', 'workshop-marco'], array_keys((array) $c->site('forms')));
});

test('formRegistration: template sem page vira inscrição com page null', function () {
    $c = cft_cfg(['evento' => cft_evento(['registration' => ['email_field' => 'email']])]);
    $c->mergePanelForms([['id' => 'w', 'template' => 'evento', 'label' => 'W']]);
    $reg = $c->formRegistration('w');
    check($reg !== null, 'formulário de template com registration é inscrição');
    check_same(null, $reg['page']);
    check_same(true, $c->formHasRegistration('w'));
});

test('formRegistration: formulário do site.json sem page continua comum', function () {
    $c = cft_cfg([], ['solto' => cft_evento(['registration' => ['email_field' => 'email']])]);
    check_same(null, $c->formRegistration('solto'));
});
