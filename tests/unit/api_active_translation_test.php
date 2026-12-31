<?php

declare(strict_types=1);

use Velk\App;

/**
 * A tradução ativa na API: `translations.<idioma>.active`, em itens, termos,
 * páginas e opções, pelo ApiKernel. As regras campo a campo estão em
 * api_field_input_test.php; aqui vale o que chega ao banco e volta no GET.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';

/**
 * Os mesmos campos em todos os recursos: `texto` obrigatório, `livre`, `fone`
 * igual em todos os idiomas e `itens`, uma lista com `nome` obrigatório.
 */
function aat_boot(): App
{
    $app = api_boot(function (array $site): array {
        $fields = [
            ['name' => 'texto', 'type' => 'text', 'required' => true],
            ['name' => 'livre', 'type' => 'text'],
            ['name' => 'fone', 'type' => 'text', 'translatable' => false],
            ['name' => 'itens', 'type' => 'repeater', 'fields' => [['name' => 'nome', 'type' => 'text', 'required' => true], ['name' => 'nota', 'type' => 'text']]],
        ];
        $site['item_types']['post']['fields'] = $fields;
        $site['taxonomies']['categoria']['fields'] = $fields;
        $site['pages']['sobre']['fields'] = $fields;
        $site['page_templates']['landing']['fields'] = $fields;
        $site['options'] = ['contato' => ['label' => 'Contato', 'fields' => $fields]];
        return $site;
    });
    $app->db->query('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, value TEXT, value_translations TEXT, active_translations TEXT NULL, updated_at TEXT)');
    Velk\Models\Option::flushCache();
    return $app;
}

/**
 * Roda `$check` em cada recurso, com o site recém-criado e um registro só em
 * português. `$check` recebe o caminho do registro, a chave do título (null
 * nas opções), um PATCH de `translations.en`, a leitura da linha no banco e o
 * token.
 *
 * @param \Closure(string, ?string, \Closure(mixed): Velk\Response, \Closure(): array, string): void $check
 */
function aat_each(\Closure $check): void
{
    $pt = ['fields' => ['texto' => 'Oi', 'livre' => 'pt', 'fone' => '11']];
    $resources = [
        'item' => ['/items/post', 'title', 'id', 'items', 'id'],
        'termo' => ['/terms/categoria', 'name', 'id', 'terms', 'id'],
        'página personalizada' => ['/pages', 'title', 'key', 'pages', 'page_key'],
        'página do site.json' => ['/pages/sobre', 'title', null, 'pages', 'page_key'],
        'opções' => ['/options/contato', null, null, 'settings', 'setting_key'],
    ];
    foreach ($resources as $label => [$path, $titleKey, $idKey, $table, $column]) {
        $app = aat_boot();
        $token = api_token(['items:post' => ['read', 'write'], 'terms:categoria' => ['read', 'write'], 'pages' => ['read', 'write'], 'options:contato' => ['read', 'write']]);
        if ($idKey !== null) {
            $body = [$titleKey => 'Um'] + $pt + ($table === 'pages' ? ['template' => 'landing'] : []);
            $id = api_json(api_call('POST', $path, $token, $body), 201)['data'][$idKey];
            $path .= "/{$id}";
        } else {
            api_json(api_call('PATCH', $path, $token, $pt));
            $id = $table === 'settings' ? 'options.contato' : 'sobre';
        }
        // Sem o updated_at, que muda a cada segundo.
        $row = static fn(): array => array_diff_key($app->db->fetch("SELECT * FROM {$table} WHERE {$column} = ?", [$id]), ['updated_at' => 1]);
        try {
            $check($path, $titleKey, static fn(mixed $en): Velk\Response => api_call('PATCH', $path, $token, ['translations' => ['en' => $en]]), $row, $token);
        } catch (Throwable $e) {
            throw new RuntimeException("{$label}: {$e->getMessage()}", 0, $e);
        }
    }
}

test('API tradução ativa: idioma novo nasce ativo, e o GET o mostra', function () {
    aat_each(function (string $path, ?string $titleKey, \Closure $en, \Closure $row, string $token): void {
        $title = $titleKey === null ? [] : [$titleKey => 'Hi'];
        $r = api_json($en($title + ['fields' => ['texto' => 'Hello']]))['data']['translations'];
        $slug = $titleKey === null ? [] : ['slug' => null];
        check_same(['en' => ['active' => true] + $title + $slug + ['fields' => ['texto' => 'Hello']]], $r);
        check_same('{"en":true}', $row()['active_translations']);
        check_same($r, api_json(api_call('GET', $path, $token))['data']['translations']);
    });
});

test('API tradução ativa: active false guarda um rascunho, e ativá-lo cobra o que falta', function () {
    aat_each(function (string $path, ?string $titleKey, \Closure $en, \Closure $row): void {
        $draft = ['livre' => 'free', 'itens' => [['nome' => '', 'nota' => 'n']]];
        $data = api_json($en(['active' => false, 'fields' => $draft]))['data']['translations']['en'];
        check_same([false, $draft], [$data['active'], $data['fields']]);
        check_same('{"en":false}', $row()['active_translations']);

        $before = $row();
        $missing = ['translations.en.fields.itens.0.nome', 'translations.en.fields.texto'];
        if ($titleKey !== null) {
            array_unshift($missing, "translations.en.{$titleKey}");
        }
        $keys = array_keys(api_error($en(['active' => true]), 422, 'validation_failed')['fields']);
        sort($keys);
        sort($missing);
        check_same($missing, $keys);
        check_same($before, $row(), 'nada gravado');

        $title = $titleKey === null ? [] : [$titleKey => 'Hi'];
        $data = api_json($en($title + ['active' => true, 'fields' => ['texto' => 'Hello', 'itens' => [['nome' => 'A', 'nota' => 'n']]]]))['data']['translations']['en'];
        check_same([true, 'free', 'Hello'], [$data['active'], $data['fields']['livre'], $data['fields']['texto']]);

        // Desativar guarda tudo.
        $off = api_json($en(['active' => false]))['data']['translations']['en'];
        check_same(['active' => false] + $data, $off);
    });
});

test('API tradução ativa: mandar o GET de volta não muda o banco, ativa ou não, com campo em branco', function () {
    aat_each(function (string $path, ?string $titleKey, \Closure $en, \Closure $row, string $token): void {
        $title = $titleKey === null ? [] : [$titleKey => 'Hi', 'slug' => 'hi'];
        foreach ([true, false] as $active) {
            api_json($en($title + ['active' => $active, 'fields' => ['texto' => 'Hello', 'livre' => null, 'itens' => []]]));
            $before = $row();
            $data = api_json(api_call('GET', $path, $token))['data'];
            check_same($active, $data['translations']['en']['active']);
            api_json(api_call('PATCH', $path, $token, $data));
            check_same($before, $row(), json_encode($active));
        }
    });
});

test('API tradução ativa: a que um script gravou sem marcação sai ativa, e a edição a marca', function () {
    aat_each(function (string $path, ?string $titleKey, \Closure $en, \Closure $row, string $token): void {
        $old = $row();
        [$table, $column, $pack] = match (true) {
            isset($old['setting_key']) => ['settings', 'setting_key', 'value_translations'],
            isset($old['page_key']) => ['pages', 'page_key', 'fields_translations'],
            isset($old['taxonomy']) => ['terms', 'id', 'fields_translations'],
            default => ['items', 'id', 'fields_translations'],
        };
        App::instance()->db->query("UPDATE {$table} SET {$pack} = ? WHERE {$column} = ?", ['{"en":{"livre":"x"}}', $old[$column]]);
        Velk\Models\Option::flushCache();
        $data = api_json(api_call('GET', $path, $token))['data']['translations']['en'];
        check_same([true, ['livre' => 'x']], [$data['active'], $data['fields']]);
        // Sem título e sem o obrigatório: não trava a edição do resto.
        $data = api_json($en(['fields' => ['livre' => 'y']]))['data']['translations']['en'];
        check_same([true, ['livre' => 'y']], [$data['active'], $data['fields']]);
        check_same('{"en":true}', $row()['active_translations']);
    });
});

test('API tradução ativa: null apaga o idioma inteiro, com a marcação', function () {
    aat_each(function (string $path, ?string $titleKey, \Closure $en, \Closure $row): void {
        $before = $row();
        api_json($en(($titleKey === null ? [] : [$titleKey => 'Hi', 'slug' => 'hi']) + ['fields' => ['texto' => 'Hello']]));
        check_same([], (array) api_json($en(null))['data']['translations']);
        check_same($before, $row());
    });
});

test('API tradução ativa: um campo igual em todos os idiomas não se manda na tradução', function () {
    aat_each(function (string $path, ?string $titleKey, \Closure $en, \Closure $row): void {
        $before = $row();
        $err = api_error($en(['active' => false, 'fields' => ['fone' => '22', 'livre' => 'x']]), 422, 'validation_failed');
        check_same(['translations.en.fields.fone' => __raw('api.translations.common_field')], $err['fields']);
        check_same($before, $row());
    });
});
