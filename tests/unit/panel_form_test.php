<?php

declare(strict_types=1);

use Velk\App;
use Velk\Models\PanelForm;

/**
 * `PanelForm`: o formulário criado no painel (tabela `forms`).
 *
 * O que importa aqui é o id. Ele nunca muda, e um formulário novo nunca pode
 * herdar envios, inscrições ou links de outro — por isso o id gerado foge de
 * tudo que já usou aquele `form_id`, e não só da tabela `forms`.
 */

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

if (!function_exists('pf_boot')) {
    function pf_boot(): App
    {
        return reg_boot([], [], ['form_templates' => [
            'evento' => [
                'label' => 'Evento',
                'partial' => 'forms/evento',
                'fields' => [['name' => 'nome', 'type' => 'text']],
            ],
        ]]);
    }
}

test('PanelForm::generateId: o nome vira slug', function () {
    pf_boot();
    check_same('workshop-de-marco', PanelForm::generateId('Workshop de Março'));
});

test('PanelForm::generateId: colide com o site.json e ganha sufixo', function () {
    pf_boot();
    check_same('workshop-2', PanelForm::generateId('Workshop'));
});

test('PanelForm::generateId: id com dados antigos não é reaproveitado', function () {
    $app = pf_boot();
    $app->db->insert('registrations', [
        'form_id' => 'antigo', 'data' => '{}', 'email' => 'a@b.c', 'identity_key' => 'a@b.c',
        'status' => 'cancelled', 'token_hash' => 'x',
    ]);
    check_same('antigo-2', PanelForm::generateId('Antigo'));
    $app->db->insert('form_recipients', ['form_id' => 'avisos', 'email' => 'x@y.z']);
    check_same('avisos-2', PanelForm::generateId('Avisos'));
});

test('PanelForm::generateId: nome reservado de rota', function () {
    pf_boot();
    check_same('new-2', PanelForm::generateId('New'));
    check_same('create-2', PanelForm::generateId('Create'));
});

test('PanelForm::generateId: slug vazio cai no id padrão', function () {
    pf_boot();
    check_same('formulario', PanelForm::generateId('!!!'));
    PanelForm::create('evento', '!!!');
    check_same('formulario-2', PanelForm::generateId('???'));
});

test('PanelForm::generateId: nome longo é cortado antes do sufixo', function () {
    pf_boot();
    $long = str_repeat('a', 150);
    check_same(str_repeat('a', 100), PanelForm::generateId($long));
    PanelForm::create('evento', $long);
    $second = PanelForm::generateId($long);
    check_same(100, strlen($second));
    check_same(str_repeat('a', 98) . '-2', $second);
});

test('PanelForm::create grava e find devolve', function () {
    pf_boot();
    $f = PanelForm::create('evento', 'Workshop de março');
    check_same('workshop-de-marco', $f->id);
    $again = PanelForm::find('workshop-de-marco');
    check($again !== null, 'find acha o formulário criado');
    check_same('evento', $again->template);
    check_same('Workshop de março', $again->label);
});

test('PanelForm::rename muda o nome e não o id', function () {
    pf_boot();
    $f = PanelForm::create('evento', 'A');
    $f->rename('B');
    check_same('B', PanelForm::find('a')->label);
    check_same(null, PanelForm::find('b'));
});

test('PanelForm::all filtra por template e ordena pelo nome', function () {
    $app = pf_boot();
    PanelForm::create('evento', 'Zeta');
    PanelForm::create('evento', 'Alfa');
    $app->db->insert('forms', ['id' => 'outro', 'template' => 'x', 'label' => 'Beta']);
    check_same(['alfa', 'outro', 'zeta'], array_map(fn($f) => $f->id, PanelForm::all()));
    check_same(['alfa', 'zeta'], array_map(fn($f) => $f->id, PanelForm::all('evento')));
});

test('PanelForm::rows: devolve as linhas para a fusão', function () {
    pf_boot();
    PanelForm::create('evento', 'Alfa');
    check_same([['id' => 'alfa', 'template' => 'evento', 'label' => 'Alfa']], PanelForm::rows());
});

test('PanelForm::rows: sem tabela devolve vazio', function () {
    $app = pf_boot();
    $app->db->query('DROP TABLE forms');
    check_same([], PanelForm::rows());
});
