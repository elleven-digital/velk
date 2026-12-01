<?php

declare(strict_types=1);

use Velk\Admin\Controllers\TermController;
use Velk\App;
use Velk\Auth;
use Velk\Config;
use Velk\Models\Term;
use Velk\Request;
use Velk\Response;
use Velk\Services\TermService;
use Velk\Services\ValidationException;

/**
 * A regra de gravação de termo (painel hoje, API depois) mora no
 * TermService: slug único entre irmãos, pai válido, traduções mescladas.
 * Chave ausente num termo existente mantém o valor: é disso que o PATCH
 * parcial da API depende. No fim, a casca do painel (TermController).
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

/**
 * Site do sib_boot() com uma taxonomia `etiqueta` de template único e uma
 * `produto` no modo list com um template por campo.
 */
function tms_boot(): App
{
    $app = sib_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['taxonomies']['categoria']['fields'] = [['name' => 'cor', 'type' => 'text']];
    $site['taxonomies']['linha'] = [
        'label' => 'Linhas',
        'slug' => 'linha',
        'templates' => [
            'a' => ['label' => 'A', 'file' => 'a.php', 'fields' => [['name' => 'x', 'type' => 'text']]],
            'b' => ['label' => 'B', 'file' => 'b.php', 'fields' => [['name' => 'y', 'type' => 'text']]],
        ],
    ];
    $prop->setValue($app->config, $site);

    $root = dirname(__DIR__, 2);
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['core'] = $root . '/core';
    $env->setValue($app->config, $values);
    $app->adminI18n = new \Velk\Admin\I18n($root . '/core/Admin/lang', 'en', 'en');
    return $app;
}

/** Roda o save e devolve a ValidationException (falha se não lançar). */
function tms_invalid(string $taxonomy, ?Term $term, array $data): ValidationException
{
    try {
        TermService::save($taxonomy, $term, $data);
    } catch (ValidationException $e) {
        return $e;
    }
    throw new RuntimeException('esperava ValidationException');
}

test('TermService: criar deriva o slug do nome', function () {
    tms_boot();
    $term = TermService::save('categoria', null, ['name' => 'Olá, Mundo'])->term;
    check_same('ola-mundo', $term->slug);
    check_same('Olá, Mundo', $term->name);
    check_same('categoria', $term->taxonomy);
});

test('TermService: slug vazio também deriva do nome; digitado passa pelo slugify', function () {
    tms_boot();
    check_same('um', TermService::save('categoria', null, ['name' => 'Um', 'slug' => ''])->term->slug);
    check_same('outro-nome', TermService::save('categoria', null, ['name' => 'Dois', 'slug' => ' Outro Nome '])->term->slug);
});

test('TermService: slug repetido entre irmãos ganha -2, depois -3', function () {
    tms_boot();
    TermService::save('categoria', null, ['name' => 'A', 'slug' => 'igual']);
    check_same('igual-2', TermService::save('categoria', null, ['name' => 'B', 'slug' => 'igual'])->term->slug);
    check_same('igual-3', TermService::save('categoria', null, ['name' => 'C', 'slug' => 'igual'])->term->slug);
});

test('TermService: o mesmo slug em outra taxonomia ou sob outro pai não ganha sufixo', function () {
    tms_boot();
    $a = sib_term('secao', 'a');
    $b = sib_term('secao', 'b');
    sib_term('secao', 'x', [], $a);
    sib_term('categoria', 'x');
    check_same('x', TermService::save('secao', null, ['name' => 'X', 'slug' => 'x', 'parent_id' => $b])->term->slug);
    check_same('x-2', TermService::save('secao', null, ['name' => 'X', 'slug' => 'x', 'parent_id' => $a])->term->slug);
});

test('TermService: regravar o próprio slug não ganha sufixo', function () {
    tms_boot();
    $term = TermService::save('categoria', null, ['name' => 'A', 'slug' => 'meu'])->term;
    check_same('meu', TermService::save('categoria', $term, ['name' => 'A', 'slug' => 'meu'])->term->slug);
});

test('TermService: pai de outra taxonomia lança com parent_id', function () {
    tms_boot();
    $outro = sib_term('categoria', 'c');
    $e = tms_invalid('secao', null, ['name' => 'S', 'parent_id' => $outro]);
    check_same(['parent_id'], array_keys($e->errors));
    check_same(__('terms.error_invalid_parent'), $e->errors['parent_id']);
    check_same(0, (int) App::instance()->db->fetchColumn("SELECT COUNT(*) FROM terms WHERE taxonomy = 'secao'"));
});

test('TermService: pai inexistente, o próprio termo e um descendente lançam', function () {
    tms_boot();
    $pai = sib_term('secao', 'pai');
    $filho = sib_term('secao', 'filho', [], $pai);
    $term = Term::find($pai);

    check_same(__('terms.error_invalid_parent'), tms_invalid('secao', null, ['name' => 'S', 'parent_id' => 9999])->errors['parent_id']);
    check_same(__('terms.error_self_parent'), tms_invalid('secao', $term, ['parent_id' => $pai])->errors['parent_id']);
    check_same(__('terms.error_parent_cycle'), tms_invalid('secao', $term, ['parent_id' => $filho])->errors['parent_id']);
});

test('TermService: parent_id numa taxonomia não hierárquica é ignorado', function () {
    tms_boot();
    $pai = sib_term('categoria', 'pai');
    check_same(null, TermService::save('categoria', null, ['name' => 'F', 'parent_id' => $pai])->term->parentId);
});

test('TermService: mudar o pai refaz o slug contra os novos irmãos', function () {
    tms_boot();
    $a = sib_term('secao', 'a');
    $b = sib_term('secao', 'b');
    sib_term('secao', 'x', [], $a);
    $term = TermService::save('secao', null, ['name' => 'X', 'slug' => 'x', 'parent_id' => $b])->term;
    check_same('x', $term->slug);
    $term = TermService::save('secao', $term, ['parent_id' => $a])->term;
    check_same($a, $term->parentId);
    check_same('x-2', $term->slug);
});

test('TermService: nome vazio num termo novo lança com name', function () {
    tms_boot();
    check_same(['name'], array_keys(tms_invalid('categoria', null, ['name' => '  '])->errors));
    check_same(['name'], array_keys(tms_invalid('categoria', null, [])->errors));
    check_same(__('terms.error_name_required'), tms_invalid('categoria', null, [])->errors['name']);
});

test('TermService: nome vazio num termo existente também lança', function () {
    tms_boot();
    $term = TermService::save('categoria', null, ['name' => 'A'])->term;
    check_same(['name'], array_keys(tms_invalid('categoria', $term, ['name' => ''])->errors));
});

test('TermService: save só com fields mantém nome, slug e pai', function () {
    tms_boot();
    $pai = sib_term('secao', 'pai');
    $term = TermService::save('secao', null, ['name' => 'Filho', 'slug' => 'meu-slug', 'parent_id' => $pai])->term;

    $saved = TermService::save('secao', $term, ['fields' => ['cor' => 'azul']])->term;
    check_same('Filho', $saved->name);
    check_same('meu-slug', $saved->slug);
    check_same($pai, $saved->parentId);
    check_same(['cor' => 'azul'], $saved->fields);
    check_same('Filho', Term::find($term->id)->name);
});

test('TermService: só com name mantém slug e fields', function () {
    tms_boot();
    $term = TermService::save('categoria', null, ['name' => 'A', 'slug' => 'fixo', 'fields' => ['cor' => 'azul']])->term;
    $saved = TermService::save('categoria', $term, ['name' => 'Renomeado'])->term;
    check_same('Renomeado', $saved->name);
    check_same('fixo', $saved->slug);
    check_same(['cor' => 'azul'], $saved->fields);
});

test('TermService: traduções mesclam, null remove e o slug passa pelo slugify', function () {
    tms_boot();
    $term = TermService::save('categoria', null, [
        'name' => 'A',
        'name_translations' => ['en' => 'A en', 'es' => 'A es'],
        'slug_translations' => ['en' => 'A Slug'],
        'fields_translations' => ['en' => ['cor' => 'blue']],
    ])->term;
    check_same(['en' => 'a-slug'], $term->slugTranslations);

    $saved = TermService::save('categoria', $term, [
        'name_translations' => ['es' => null, 'pt' => 'Ah'],
        'fields_translations' => ['en' => null],
    ])->term;
    check_same(['en' => 'A en', 'pt' => 'Ah'], $saved->nameTranslations);
    check_same(['en' => 'a-slug'], $saved->slugTranslations);
    check_same([], $saved->fieldsTranslations);
});

test('TermService: taxonomia com ordem manual põe o termo novo no fim, e editar não mexe', function () {
    $app = tms_boot();
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue($app->config);
    $site['taxonomies']['categoria']['manual_order'] = true;
    $prop->setValue($app->config, $site);

    $a = TermService::save('categoria', null, ['name' => 'A'])->term;
    $b = TermService::save('categoria', null, ['name' => 'B'])->term;
    $orderA = (int) $app->db->fetchColumn('SELECT sort_order FROM terms WHERE id = ?', [$a->id]);
    $orderB = (int) $app->db->fetchColumn('SELECT sort_order FROM terms WHERE id = ?', [$b->id]);
    check($orderB > $orderA, 'termo novo entra no fim');

    TermService::save('categoria', $a, ['name' => 'A2']);
    check_same($orderA, (int) $app->db->fetchColumn('SELECT sort_order FROM terms WHERE id = ?', [$a->id]));
});

test('TermService: modo list exige template existente, ao criar e ao trocar', function () {
    tms_boot();
    check_same(['template'], array_keys(tms_invalid('linha', null, ['name' => 'L'])->errors));
    check_same(__('terms.error_choose_template'), tms_invalid('linha', null, ['name' => 'L', 'template' => 'zzz'])->errors['template']);

    $term = TermService::save('linha', null, ['name' => 'L', 'template' => 'a'])->term;
    check_same('a', $term->template);
    check_same(['template'], array_keys(tms_invalid('linha', $term, ['template' => ''])->errors));
    check_same('a', TermService::save('linha', $term, ['name' => 'L2'])->term->template);
    check_same('b', TermService::save('linha', $term, ['template' => 'b'])->term->template);
});

test('TermService: o erro de template vem antes do de pai e do de nome', function () {
    tms_boot();
    check_same(['template'], array_keys(tms_invalid('linha', null, ['name' => '', 'parent_id' => 9999])->errors));
    check_same(['parent_id'], array_keys(tms_invalid('secao', null, ['name' => '', 'parent_id' => 9999])->errors));
});

test('TermService: devolve o termo relido e os avisos de slug', function () {
    tms_boot();
    $result = TermService::save('categoria', null, ['name' => 'A']);
    check($result->term instanceof Term, 'term');
    check_same([], $result->slugConflicts);
});

test('TermService: taxonomia desconhecida e termo de outra taxonomia lançam InvalidArgumentException', function () {
    tms_boot();
    $cat = TermService::save('categoria', null, ['name' => 'A'])->term;
    foreach ([['nada', null], ['secao', $cat]] as [$taxonomy, $term]) {
        try {
            TermService::save($taxonomy, $term, ['name' => 'A']);
            throw new RuntimeException('esperava InvalidArgumentException');
        } catch (InvalidArgumentException) {
        }
    }
});

// ─── A casca do painel ─────────────────────────────────────────────────────

function tms_panel(): App
{
    $app = tms_boot();
    $app->db->query('CREATE TABLE users (
        id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, name TEXT,
        role TEXT, two_factor_enabled INTEGER DEFAULT 0, locale TEXT, created_at TEXT
    )');
    $app->db->query("INSERT INTO users (id, email, password_hash, name, role, two_factor_enabled, locale, created_at)
        VALUES (1, 'admin@teste.dev', '', 'Admin', 'admin', 0, NULL, '2026-01-01 00:00:00')");
    $app->session = new \Velk\Session();
    $app->auth = new Auth($app->db, $app->session);
    $app->session->put('user_id', 1);
    return $app;
}

function tms_post(App $app, string $taxonomy, ?int $id, array $post): Response
{
    $post['_csrf'] = $app->session->csrfToken();
    $path = $id === null ? "/admin/taxonomies/{$taxonomy}/new" : "/admin/taxonomies/{$taxonomy}/{$id}";
    $request = new Request('POST', $path, [], $post, [], ['REQUEST_URI' => $path], []);
    $controller = new TermController();
    return $id === null
        ? $controller->create($request, ['taxonomy' => $taxonomy])
        : $controller->edit($request, ['taxonomy' => $taxonomy, 'id' => (string) $id]);
}

test('painel: criar termo grava nome, slug e campos e volta para a edição', function () {
    $app = tms_panel();
    $res = tms_post($app, 'categoria', null, ['name' => 'Novo', 'slug' => '', 'fields' => ['cor' => 'verde']]);
    $term = Term::find((int) $app->db->fetchColumn('SELECT MAX(id) FROM terms'));
    check_same("/admin/taxonomies/categoria/{$term->id}", $res->getHeader('Location'));
    check_same('novo', $term->slug);
    check_same(['cor' => 'verde'], $term->fields);
    check_same(__('terms.flash_saved'), $app->session->getFlash('success'));
});

test('painel: nome vazio volta para a mesma URL com o flash de sempre e não grava', function () {
    $app = tms_panel();
    $res = tms_post($app, 'categoria', null, ['name' => '']);
    check_same('/admin/taxonomies/categoria/new', $res->getHeader('Location'));
    check_same(__('terms.error_name_required'), $app->session->getFlash('error'));
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM terms'));
});

test('painel: pai inválido mostra a mensagem do pai', function () {
    $app = tms_panel();
    $res = tms_post($app, 'secao', null, ['name' => 'S', 'parent_id' => '9999']);
    check_same(__('terms.error_invalid_parent'), $app->session->getFlash('error'));
    check_same(0, (int) $app->db->fetchColumn('SELECT COUNT(*) FROM terms'));
});

test('painel: modo list sem template escolhido mostra o erro de template', function () {
    $app = tms_panel();
    tms_post($app, 'linha', null, ['name' => 'L', 'template' => '']);
    check_same(__('terms.error_choose_template'), $app->session->getFlash('error'));
});

test('painel: slug traduzido vazio remove o idioma e o preenchido passa pelo slugify', function () {
    $app = tms_panel();
    tms_post($app, 'categoria', null, ['name' => 'A', 'name_translations' => ['en' => 'A en'], 'slug_translations' => ['en' => 'A Slug', 'es' => '']]);
    $term = Term::find((int) $app->db->fetchColumn('SELECT MAX(id) FROM terms'));
    check_same(['en' => 'a-slug'], $term->slugTranslations);
    check_same(['en' => 'A en'], $term->nameTranslations);
});

test('painel: trocar o template em per_template (templates com fields próprios) grava só nome, slug, pai e template', function () {
    $app = tms_panel();
    $term = TermService::save('linha', null, ['name' => 'L', 'template' => 'a', 'fields' => ['x' => 'um']])->term;
    $res = tms_post($app, 'linha', $term->id, ['name' => 'L novo', 'slug' => '', 'template' => 'b', 'fields' => ['x' => 'perdido']]);
    check_same("/admin/taxonomies/linha/{$term->id}", $res->getHeader('Location'));
    $saved = Term::find($term->id);
    check_same('b', $saved->template);
    check_same('L novo', $saved->name);
    check_same('l-novo', $saved->slug);
    check_same(['x' => 'um'], $saved->fields);
    check_same(__('terms.flash_template_changed'), $app->session->getFlash('success'));
});

// ─── Guardas de entrada ────────────────────────────────────────────────────

test('TermService: name, slug e template que não são texto lançam com a própria chave', function () {
    tms_boot();
    check_same(['name'], array_keys(tms_invalid('categoria', null, ['name' => ['x']])->errors));
    check_same(['slug'], array_keys(tms_invalid('categoria', null, ['name' => 'A', 'slug' => ['x']])->errors));
    check_same(['template'], array_keys(tms_invalid('linha', null, ['name' => 'A', 'template' => ['a']])->errors));
    check_same(__('validation.not_text'), tms_invalid('categoria', null, ['name' => 5])->errors['name']);
});

test('TermService: valores não textuais nas traduções lançam com {campo}.{idioma}', function () {
    tms_boot();
    check_same(['name_translations.en'], array_keys(tms_invalid('categoria', null, ['name' => 'A', 'name_translations' => ['en' => ['x']]])->errors));
    check_same(['slug_translations.es'], array_keys(tms_invalid('categoria', null, ['name' => 'A', 'slug_translations' => ['es' => 3]])->errors));
});

test('TermService: nome e slug além de 255 caracteres lançam; 255 passa', function () {
    tms_boot();
    $e = tms_invalid('categoria', null, ['name' => str_repeat('é', 256)]);
    check_same(['name'], array_keys($e->errors));
    check_same(__('validation.too_long', ['max' => 255]), $e->errors['name']);
    check_same(['slug'], array_keys(tms_invalid('categoria', null, ['name' => 'A', 'slug' => str_repeat('a', 256)])->errors));
    check_same(255, mb_strlen(TermService::save('categoria', null, ['name' => str_repeat('b', 255)])->term->name));
});

test('TermService: o sufixo -N que estoura 255 lança com slug e nada é gravado', function () {
    tms_boot();
    $slug = str_repeat('a', 255);
    TermService::save('categoria', null, ['name' => 'A', 'slug' => $slug]);
    check_same(['slug'], array_keys(tms_invalid('categoria', null, ['name' => 'B', 'slug' => $slug])->errors));
    check_same(1, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM terms'));
});

test('Translations::merge: só toca os idiomas dados e null remove', function () {
    check_same(['en' => 'x', 'pt' => 'b'], \Velk\Services\Translations::merge(['en' => 'a', 'es' => 'c', 'pt' => 'b'], ['en' => 'x', 'es' => null]));
});
