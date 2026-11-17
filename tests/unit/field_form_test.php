<?php

declare(strict_types=1);

use Velk\App;
use Velk\FieldRenderer;
use Velk\Models\PanelForm;

/**
 * Campo `form` e helper `form_render()` (spec 2026-11-16 templates de
 * formulário).
 *
 * O campo guarda o id (string) de um formulário criado no painel; o tema
 * chama `form_render($id)`, que inclui o `partial` do template. Formulário do
 * site.json fica de fora dos dois: não tem partial, e o tema já o desenha à
 * mão.
 */

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

if (!function_exists('ffd_boot')) {
    function ffd_boot(): App
    {
        $tpl = static fn(string $label, string $partial): array => [
            'label' => $label,
            'partial' => $partial,
            'fields' => [['name' => 'nome', 'type' => 'text']],
        ];
        $app = reg_boot([], [], ['form_templates' => [
            'evento' => $tpl('Evento', 'forms/evento'),
            'contato' => $tpl('Contato', 'forms/contato-tpl'),
        ]]);
        PanelForm::create('evento', 'Workshop de março');
        PanelForm::create('contato', 'Fale com vendas');
        $app->config->mergePanelForms(PanelForm::rows());
        // O renderer passa os textos por __(), que lê os catálogos reais.
        $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
        return $app;
    }
}

if (!function_exists('ffd_collect')) {
    function ffd_collect(mixed $raw): mixed
    {
        $defs = [['name' => 'f', 'type' => 'form']];
        return FieldRenderer::collect($defs, ['f' => $raw])['f'];
    }
}

if (!function_exists('ffd_render')) {
    function ffd_render(mixed $value, array $extra = []): string
    {
        return FieldRenderer::render(['type' => 'form', 'name' => 'f', 'label' => 'Formulário'] + $extra, $value, 'fields');
    }
}

test('form/collect: string vira id; vazio vira null', function () {
    check_same('workshop-de-marco', ffd_collect('workshop-de-marco'));
    check_same(null, ffd_collect(''));
    check_same(null, ffd_collect(null));
    check_same(null, ffd_collect(['x']));
});

test('form/render: com form_template, lista só os formulários daquele template', function () {
    ffd_boot();
    $html = ffd_render(null, ['form_template' => 'evento']);
    check(str_contains($html, 'data-id="workshop-de-marco"'), 'o formulário do template aparece');
    check(!str_contains($html, 'data-id="fale-com-vendas"'), 'o de outro template não');
    check(!str_contains($html, 'data-id="workshop"'), 'o do site.json não');
});

test('form/render: sem form_template, lista todos os formulários do painel', function () {
    ffd_boot();
    $html = ffd_render(null);
    check(str_contains($html, 'data-id="workshop-de-marco"'));
    check(str_contains($html, 'data-id="fale-com-vendas"'));
});

test('form/render: o selecionado mostra o nome', function () {
    ffd_boot();
    $html = ffd_render('workshop-de-marco', ['form_template' => 'evento']);
    check(str_contains($html, 'value="workshop-de-marco"'), 'o id no input escondido');
    check(str_contains($html, 'value="Workshop de março"'), 'o nome na busca');
});

test('form/render: formulário apagado ou de outro template aparece vazio', function () {
    ffd_boot();
    $html = ffd_render('sumiu');
    check(str_contains($html, 'data-item-field-input>') && !str_contains($html, 'value="sumiu"'), 'id que não existe não volta');
    $html = ffd_render('fale-com-vendas', ['form_template' => 'evento']);
    check(!str_contains($html, 'value="fale-com-vendas"'), 'id de outro template não volta');
});

test('form_render: desenha o partial do template com form_id e form', function () {
    $app = ffd_boot();
    $dir = $app->config->path('theme') . '/partials/forms';
    @mkdir($dir, 0777, true);
    file_put_contents($dir . '/evento.php', '<form data-id="<?= e($form_id) ?>"><?= e($form[\'label\']) ?></form>');
    try {
        ob_start();
        form_render('workshop-de-marco');
        $out = (string) ob_get_clean();
    } finally {
        unlink($dir . '/evento.php');
    }
    check_same('<form data-id="workshop-de-marco">Workshop de março</form>', $out);
});

test('form_render: id vazio, inexistente ou do site.json não desenha nada', function () {
    ffd_boot();
    foreach ([null, '', 'sumiu', 'workshop', 12] as $id) {
        ob_start();
        form_render($id);
        check_same('', (string) ob_get_clean(), 'nada para ' . var_export($id, true));
    }
});

test('form/render: formulário cujo template sumiu não aparece nem como selecionado', function () {
    $app = ffd_boot();
    $app->db->insert('forms', ['id' => 'orfao', 'template' => 'sumiu', 'label' => 'Órfão']);
    $app->config->mergePanelForms(PanelForm::rows());
    $html = ffd_render('orfao');
    check(!str_contains($html, 'data-id="orfao"'), 'fora da lista');
    check(!str_contains($html, 'value="orfao"'), 'não volta como selecionado');
});

test('form_render: partial ausente no tema não derruba a página', function () {
    ffd_boot();
    ob_start();
    form_render('workshop-de-marco');
    check_same('', (string) ob_get_clean());
});
