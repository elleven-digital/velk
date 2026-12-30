<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Models\Media;
use Velk\Services\MediaService;

/**
 * Os endpoints de mídia da API (`/media`): permissões, lista com filtros,
 * upload multipart, GET, PATCH do alt e das traduções do alt, DELETE. Tudo
 * pelo ApiKernel, com token, corpo e `$_FILES` injetados.
 */

require_once dirname(__DIR__) . '/fixtures/api_boot.php';
require_once dirname(__DIR__) . '/fixtures/photo.php';

function amd_boot(bool $i18n = true): App
{
    amd_cleanup(); // sobras do teste anterior, se ele falhou antes do seu cleanup
    $app = api_boot(function (array $site) use ($i18n): array {
        if (!$i18n) {
            $site['i18n'] = ['enabled' => false];
        }
        return $site;
    });
    $app->db->query(
        'CREATE TABLE media (
            id INTEGER PRIMARY KEY AUTOINCREMENT, filename TEXT, original_name TEXT, mime TEXT, size INTEGER,
            width INTEGER NULL, height INTEGER NULL, alt TEXT NULL, alt_translations TEXT NULL,
            meta TEXT NULL, created_at TEXT
        )'
    );
    // Pasta de uploads própria de cada teste.
    $dir = sys_get_temp_dir() . '/velk-amd-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    amd_trash($dir, true);
    if (!defined('AMD_SHUTDOWN')) {
        define('AMD_SHUTDOWN', true);
        register_shutdown_function('amd_cleanup');
    }
    $env = new ReflectionProperty(Config::class, 'env');
    $values = $env->getValue($app->config);
    $values['paths']['uploads'] = $dir;
    $env->setValue($app->config, $values);
    return $app;
}

function amd_uploads(): string
{
    return App::instance()->config->path('uploads');
}

/** Temporários e pastas de uploads a apagar (mesmo se um teste falhar no meio). */
function amd_trash(?string $add = null, bool $dir = false): void
{
    static $files = [];
    static $dirs = [];
    if ($add !== null) {
        $dir ? $dirs[] = $add : $files[] = $add;
        return;
    }
    foreach ($files as $f) {
        @unlink($f);
    }
    foreach ($dirs as $d) {
        foreach (array_merge(glob($d . '/*') ?: [], glob($d . '/_variants/*/*') ?: []) as $f) {
            is_file($f) && @unlink($f);
        }
        foreach (glob($d . '/_variants/*') ?: [] as $v) {
            @rmdir($v);
        }
        @rmdir($d . '/_variants');
        @rmdir($d);
    }
    $files = $dirs = [];
}

function amd_cleanup(): void
{
    amd_trash();
}

function amd_token(): string
{
    return api_token(['media' => ['read', 'write', 'delete']]);
}

/** Uma mídia gravada direto no banco (arquivo em disco opcional). */
function amd_media(string $name = 'foto.jpg', string $mime = 'image/jpeg', ?string $alt = 'velho', ?array $translations = ['en' => 'old', 'es' => 'viejo']): Media
{
    $app = App::instance();
    $id = $app->db->insert('media', [
        'filename' => $name,
        'original_name' => ucfirst($name),
        'mime' => $mime,
        'size' => 2048,
        'width' => 10,
        'height' => 20,
        'alt' => $alt,
        'alt_translations' => $translations === null ? null : json_encode($translations),
        'created_at' => '2026-01-01 00:00:00',
    ]);
    return Media::find($id);
}

/** Um `$_FILES['file']` apontando para um PDF de mentira em disco. */
function amd_pdf(string $name = 'Contrato Final.pdf', int $error = UPLOAD_ERR_OK, ?int $size = null): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'amd');
    amd_trash($tmp);
    file_put_contents($tmp, "%PDF-1.4\n%fake");
    return ['file' => ['name' => $name, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => $error, 'size' => $size ?? filesize($tmp)]];
}

/** O Media::toArray() como a API o devolve: `url` e `thumb_url` absolutas. */
function amd_api(array $payload): array
{
    $payload['url'] = 'https://site.test' . $payload['url'];
    if ($payload['thumb_url'] !== null) {
        $payload['thumb_url'] = 'https://site.test' . $payload['thumb_url'];
    }
    return $payload;
}

function amd_multipart(): array
{
    return ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => '300'];
}

// ─── Permissões ────────────────────────────────────────────────────

test('API mídia: sem a ação na área media, 403; sem token da área, 403', function () {
    amd_boot();
    amd_media();
    $none = api_token(['pages' => ['read']]);
    api_error(api_call('GET', '/media', $none), 403, 'forbidden');
    api_error(api_call('GET', '/media/1', $none), 403, 'forbidden');
    api_error(api_call('POST', '/media', $none, null, [], amd_pdf(), [], amd_multipart()), 403, 'forbidden');
    api_error(api_call('PATCH', '/media/1', $none, ['alt' => 'x']), 403, 'forbidden');
    api_error(api_call('DELETE', '/media/1', $none), 403, 'forbidden');

    $ro = api_token(['media' => ['read']]);
    api_json(api_call('GET', '/media', $ro));
    api_error(api_call('PATCH', '/media/1', $ro, ['alt' => 'x']), 403, 'forbidden');
    api_error(api_call('DELETE', '/media/1', $ro), 403, 'forbidden');
    check_same('velho', Media::find(1)->alt);
    amd_cleanup();
});

// ─── Lista e GET ───────────────────────────────────────────────────

test('API mídia: GET /media lista com o payload do toArray e meta de paginação', function () {
    amd_boot();
    $m = amd_media();
    $r = api_json(api_call('GET', '/media', amd_token()));
    check_same(amd_api($m->toArray()), $r['data'][0]);
    check_same(['page' => 1, 'per_page' => 20, 'total' => 1], $r['meta']);
    amd_cleanup();
});

test('API mídia: filtros category e search; category inválida e search não-texto dão 422', function () {
    amd_boot();
    amd_media('foto.jpg', 'image/jpeg', 'Camiseta roxa', null);
    amd_media('manual.pdf', 'application/pdf', null, null);
    amd_media('clipe.mp4', 'video/mp4', null, null);
    $t = amd_token();

    $img = api_json(api_call('GET', '/media', $t, null, ['category' => 'image']));
    check_same(['foto.jpg'], array_column($img['data'], 'filename'));
    check_same(1, $img['meta']['total']);

    $doc = api_json(api_call('GET', '/media', $t, null, ['category' => 'document']));
    check_same(['manual.pdf'], array_column($doc['data'], 'filename'));

    $found = api_json(api_call('GET', '/media', $t, null, ['search' => 'camiseta roxa']));
    check_same(['foto.jpg'], array_column($found['data'], 'filename'));

    $both = api_json(api_call('GET', '/media', $t, null, ['category' => 'video', 'search' => 'camiseta']));
    check_same([], $both['data']);

    $e = api_error(api_call('GET', '/media', $t, null, ['category' => 'planilha']), 422, 'validation_failed');
    check(isset($e['fields']['category']), 'erro em category');
    $e = api_error(api_call('GET', '/media', $t, null, ['search' => ['a']]), 422, 'validation_failed');
    check(isset($e['fields']['search']), 'erro em search');
    amd_cleanup();
});

test('API mídia: GET /media/{id}; inexistente e id não numérico dão 404', function () {
    amd_boot();
    $m = amd_media();
    $t = amd_token();
    check_same(amd_api($m->toArray()), api_json(api_call('GET', '/media/' . $m->id, $t))['data']);
    api_error(api_call('GET', '/media/999', $t), 404, 'not_found');
    api_error(api_call('GET', '/media/abc', $t), 404, 'not_found');
    amd_cleanup();
});

// ─── PATCH ─────────────────────────────────────────────────────────

test('API mídia: PATCH só de alt_translations.en mantém o alt padrão e o es', function () {
    amd_boot();
    $m = amd_media();
    $r = api_json(api_call('PATCH', '/media/' . $m->id, amd_token(), ['alt_translations' => ['en' => 'new']]))['data'];
    check_same('velho', $r['alt']);
    check_same(['en' => 'new', 'es' => 'viejo'], $r['alt_translations']);
    check_same(['en' => 'new', 'es' => 'viejo'], Media::find($m->id)->altTranslations);
    amd_cleanup();
});

test('API mídia: PATCH alt muda só o alt; "" e null limpam; alt_translations null remove o idioma', function () {
    amd_boot();
    $m = amd_media();
    $t = amd_token();
    $r = api_json(api_call('PATCH', '/media/1', $t, ['alt' => '  novo  ']))['data'];
    check_same('novo', $r['alt']);
    check_same(['en' => 'old', 'es' => 'viejo'], $r['alt_translations']);

    check_same(null, api_json(api_call('PATCH', '/media/1', $t, ['alt' => '']))['data']['alt']);
    api_call('PATCH', '/media/1', $t, ['alt' => 'de novo']);
    check_same(null, api_json(api_call('PATCH', '/media/1', $t, ['alt' => null]))['data']['alt']);
    check_same(['en' => 'old', 'es' => 'viejo'], Media::find(1)->altTranslations);

    $r = api_json(api_call('PATCH', '/media/1', $t, ['alt_translations' => ['es' => null]]))['data'];
    check_same(['en' => 'old'], $r['alt_translations']);

    $r = api_json(api_call('PATCH', '/media/1', $t, ['alt_translations' => ['en' => null]]))['data'];
    check_same([], $r['alt_translations']);
    amd_cleanup();
});

test('API mídia: PATCH de alt e traduções juntos; corpo {} não muda nada', function () {
    amd_boot();
    amd_media();
    $t = amd_token();
    $r = api_json(api_call('PATCH', '/media/1', $t, ['alt' => 'a', 'alt_translations' => ['es' => 'b']]))['data'];
    check_same('a', $r['alt']);
    check_same(['en' => 'old', 'es' => 'b'], $r['alt_translations']);

    $before = amd_api(Media::find(1)->toArray());
    check_same($before, api_json(api_call('PATCH', '/media/1', $t, '{}'))['data']);
    amd_cleanup();
});

test('API mídia: ida e volta, o GET devolvido inteiro no PATCH não muda a mídia e dá 200', function () {
    amd_boot();
    $m = amd_media();
    $t = amd_token();
    $body = api_json(api_call('GET', '/media/1', $t))['data'];
    $r = api_json(api_call('PATCH', '/media/1', $t, $body))['data'];
    check_same($body, $r);
    check_same($m->toArray(), Media::find(1)->toArray());
    amd_cleanup();
});

test('API mídia: alt_translations de idioma desconhecido, desligado ou padrão dá 422 em alt_translations.{lang}', function () {
    amd_boot();
    amd_media();
    $t = amd_token();
    foreach (['fr', 'pt-BR'] as $code) {
        $e = api_error(api_call('PATCH', '/media/1', $t, ['alt' => 'x', 'alt_translations' => [$code => 'z']]), 422, 'validation_failed');
        check(isset($e['fields']["alt_translations.{$code}"]), "erro em alt_translations.{$code}: " . json_encode($e));
    }
    check_same('velho', Media::find(1)->alt); // nada gravado
    amd_cleanup();
});

test('API mídia: com i18n desligado, alt_translations não vazio dá 422; {} passa', function () {
    amd_boot(false);
    amd_media(translations: null);
    $t = amd_token();
    $e = api_error(api_call('PATCH', '/media/1', $t, ['alt_translations' => ['en' => 'x']]), 422, 'validation_failed');
    check(isset($e['fields']['alt_translations']), 'erro em alt_translations');
    $r = api_json(api_call('PATCH', '/media/1', $t, ['alt' => 'ok', 'alt_translations' => new stdClass()]))['data'];
    check_same('ok', $r['alt']);
    amd_cleanup();
});

test('API mídia: tipos errados no PATCH dão 422, nunca 500', function () {
    amd_boot();
    amd_media();
    $t = amd_token();
    $cases = [
        'alt' => [['alt' => 5], ['alt' => ['a']], ['alt' => str_repeat('a', 501)]],
        'alt_translations' => [['alt_translations' => 'x'], ['alt_translations' => [1, 2]], ['alt_translations' => 5]],
        'alt_translations.en' => [['alt_translations' => ['en' => 5]], ['alt_translations' => ['en' => ['x']]]],
        'bogus' => [['bogus' => 1]],
    ];
    foreach ($cases as $field => $bodies) {
        foreach ($bodies as $body) {
            $e = api_error(api_call('PATCH', '/media/1', $t, $body), 422, 'validation_failed');
            check(isset($e['fields'][$field]), "erro em {$field} para " . json_encode($body) . ': ' . json_encode($e));
        }
    }
    api_error(api_call('PATCH', '/media/1', $t, '[1]'), 422, 'invalid_json');
    api_error(api_call('PATCH', '/media/999', $t, ['alt' => 'x']), 404, 'not_found');
    check_same('velho', Media::find(1)->alt);
    amd_cleanup();
});

// ─── POST ──────────────────────────────────────────────────────────

test('API mídia: POST sem file dá 422 no_file', function () {
    amd_boot();
    $e = api_error(api_call('POST', '/media', amd_token(), null, [], [], ['alt' => 'x'], array_merge(amd_multipart(), ['CONTENT_LENGTH' => '10'])), 422, 'no_file');
    check_same('Nenhum arquivo enviado.', $e['message']);
    // Corpo JSON num endpoint multipart: também no_file (não é "grande demais").
    api_error(api_call('POST', '/media', amd_token(), ['alt' => 'x'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '12']), 422, 'no_file');
    amd_cleanup();
});

test('API mídia: POST com arquivo cria a mídia, grava o arquivo e responde 201 com url', function () {
    amd_boot();
    $files = amd_pdf();
    $r = api_json(api_call('POST', '/media', amd_token(), null, [], $files, [], amd_multipart()), 201)['data'];
    check_same('document', $r['category']);
    check_same('Contrato Final.pdf', $r['original_name']);
    check_same(null, $r['alt']);
    check(str_ends_with($r['url'], '/uploads/' . $r['filename']), 'url: ' . $r['url']);
    check_same('pdf', pathinfo($r['filename'], PATHINFO_EXTENSION));
    check(is_file(amd_uploads() . '/' . $r['filename']), 'arquivo em disco');
    check_same($r['id'], Media::find($r['id'])->id);
    amd_cleanup();
});

test('API mídia: POST com alt grava o alt; alt inválido dá 422 sem criar a mídia', function () {
    amd_boot();
    $t = amd_token();
    $files = amd_pdf();
    $r = api_json(api_call('POST', '/media', $t, null, [], $files, ['alt' => '  Contrato  '], amd_multipart()), 201)['data'];
    check_same('Contrato', $r['alt']);
    check_same('Contrato', Media::find($r['id'])->alt);

    $count = (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM media');
    $e = api_error(api_call('POST', '/media', $t, null, [], amd_pdf(), ['alt' => str_repeat('a', 501)], amd_multipart()), 422, 'validation_failed');
    check(isset($e['fields']['alt']), 'erro em alt');
    check_same($count, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM media'));
    $e = api_error(api_call('POST', '/media', $t, null, [], amd_pdf(), ['alt' => ['a']], amd_multipart()), 422, 'validation_failed');
    check(isset($e['fields']['alt']), 'erro em alt (array)');
    amd_cleanup();
});

test('API mídia: POST grande demais (limite da categoria, UPLOAD_ERR_*, corpo descartado) dá 413 too_large', function () {
    amd_boot();
    $t = amd_token();
    api_error(api_call('POST', '/media', $t, null, [], amd_pdf(size: 26 * 1024 * 1024), [], amd_multipart()), 413, 'too_large');
    api_error(api_call('POST', '/media', $t, null, [], amd_pdf(error: UPLOAD_ERR_INI_SIZE), [], amd_multipart()), 413, 'too_large');
    api_error(api_call('POST', '/media', $t, null, [], amd_pdf(error: UPLOAD_ERR_FORM_SIZE), [], amd_multipart()), 413, 'too_large');
    // post_max_size estourado: o PHP descarta o corpo inteiro. Sem teto
    // (post_max_size 0) não há o que estourar.
    $limit = ini_bytes((string) ini_get('post_max_size'));
    if ($limit > 0) {
        api_error(api_call('POST', '/media', $t, null, [], [], [], array_merge(amd_multipart(), ['CONTENT_LENGTH' => (string) ($limit + 1)])), 413, 'too_large');
    }
    check_same(0, (int) App::instance()->db->fetchColumn('SELECT COUNT(*) FROM media'));
    amd_cleanup();
});

test('API mídia: POST de arquivo recusado pelo upload() dá 422 com a mensagem dela', function () {
    amd_boot();
    $tmp = tempnam(sys_get_temp_dir(), 'amd');
    amd_trash($tmp);
    file_put_contents($tmp, "MZ\x90\x00 executável");
    $files = ['file' => ['name' => 'x.exe', 'type' => '', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]];
    $e = api_error(api_call('POST', '/media', amd_token(), null, [], $files, [], amd_multipart()), 422, 'upload_failed');
    check(str_starts_with($e['message'], 'Tipo de arquivo não permitido'), 'mensagem: ' . $e['message']);

    $partial = amd_pdf(error: UPLOAD_ERR_PARTIAL);
    $e = api_error(api_call('POST', '/media', amd_token(), null, [], $partial, [], amd_multipart()), 422, 'upload_failed');
    check_same('Upload incompleto.', $e['message']);
    amd_cleanup();
});

// ─── DELETE ────────────────────────────────────────────────────────

test('API mídia: DELETE dá 204, apaga a linha e o arquivo; de novo dá 404', function () {
    amd_boot();
    $m = amd_media('apagar.pdf', 'application/pdf');
    file_put_contents(amd_uploads() . '/apagar.pdf', 'x');
    $t = amd_token();
    $r = api_call('DELETE', '/media/' . $m->id, $t);
    check_same(204, $r->getStatus());
    check_same('', $r->getBody());
    check_same('no-store', $r->getHeader('Cache-Control'));
    check_same(null, Media::find($m->id));
    check_same(false, is_file(amd_uploads() . '/apagar.pdf'));
    api_error(api_call('DELETE', '/media/' . $m->id, $t), 404, 'not_found');
    amd_cleanup();
});

// ─── Rodada de revisão ─────────────────────────────────────────────

test('API mídia: ida e volta com i18n desligado e mapa gravado: GET mostra {}, PATCH volta 200 e o banco não muda', function () {
    amd_boot(false);
    amd_media(translations: ['en' => 'old']);
    $t = amd_token();
    $body = api_json(api_call('GET', '/media/1', $t))['data'];
    check_same([], $body['alt_translations']);
    api_json(api_call('PATCH', '/media/1', $t, $body));
    check_same(['en' => 'old'], Media::find(1)->altTranslations);
    amd_cleanup();
});

test('API mídia: idioma desativado gravado fica fora do GET, volta 200 e o PATCH de outro idioma o preserva', function () {
    amd_boot();
    amd_media(translations: ['en' => 'old', 'fr' => 'vieux']);
    $t = amd_token();
    $body = api_json(api_call('GET', '/media/1', $t))['data'];
    check_same(['en' => 'old'], $body['alt_translations']);
    api_json(api_call('PATCH', '/media/1', $t, $body));
    check_same(['en' => 'old', 'fr' => 'vieux'], Media::find(1)->altTranslations);
    api_json(api_call('PATCH', '/media/1', $t, ['alt_translations' => ['es' => 'viejo']]));
    check_same(['en' => 'old', 'fr' => 'vieux', 'es' => 'viejo'], Media::find(1)->altTranslations);
    amd_cleanup();
});

test('API mídia: multipart sem partes e abaixo do post_max_size dá 422 no_file; acima dá 413', function () {
    amd_boot();
    $t = amd_token();
    api_error(api_call('POST', '/media', $t, null, [], [], [], array_merge(amd_multipart(), ['CONTENT_LENGTH' => '120'])), 422, 'no_file');
    $limit = ini_bytes((string) ini_get('post_max_size'));
    if ($limit > 0) {
        api_error(api_call('POST', '/media', $t, null, [], [], [], array_merge(amd_multipart(), ['CONTENT_LENGTH' => (string) ($limit + 1)])), 413, 'too_large');
    }
    amd_cleanup();
});

test('API: o `fields` de um erro 422 é sempre objeto JSON, mesmo com chave numérica no corpo', function () {
    amd_boot();
    amd_media();
    $r = api_call('PATCH', '/media/1', amd_token(), '{"0":"x"}');
    api_error($r, 422, 'validation_failed');
    check(str_contains($r->getBody(), '"fields":{"0":'), 'fields como objeto: ' . $r->getBody());
    amd_cleanup();
});

// ─── O envio em si (MediaService::upload) ──────────────────────────

/** Um envio que não veio do navegador: o serviço copia em vez de mover. */
function amd_upload(string $path, string $name): array
{
    return ['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($path)];
}

test('envio: a foto do celular guarda a largura e a altura como aparece', function () {
    amd_boot();
    $photo = tempnam(sys_get_temp_dir(), 'amd');
    amd_trash($photo);
    foreach ([1 => [80, 40], 3 => [80, 40], 6 => [40, 80]] as $orientation => $size) {
        pht_photo($photo, $orientation);
        $media = (new MediaService())->upload(amd_upload($photo, 'foto.jpg'));
        check_same($size, [$media->width, $media->height], "marca {$orientation}");
    }
});

test('envio: nome de arquivo fora do UTF-8 (script no Windows) ou maior que a coluna é ajustado, não recusado pelo banco', function () {
    amd_boot();
    foreach (["caf\xe9.pdf" => 'caf?.pdf', str_repeat('é', 600) . '.pdf' => str_repeat('é', 500)] as $sent => $stored) {
        $media = (new MediaService())->upload(amd_pdf((string) $sent)['file']);
        check_same($stored, $media->originalName);
        check(strlen($media->filename) <= 255, 'cabe no disco: ' . strlen($media->filename));
    }
});

test('envio: dois arquivos com o mesmo nome ao mesmo tempo não ficam um por cima do outro', function () {
    amd_boot();
    // O iPhone chama toda foto de "image.jpg". Os dois pedidos escolhem o
    // nome antes de qualquer um gravar.
    $pick = new ReflectionMethod(MediaService::class, 'uniqueFilename');
    $service = new MediaService();
    check_same(['image.jpg', 'image-1.jpg', 'image-2.jpg'], [
        $pick->invoke($service, 'image.jpg'), $pick->invoke($service, 'image.jpg'), $pick->invoke($service, 'image.jpg'),
    ]);
});

test('envio: se a biblioteca não registra a mídia, o arquivo não fica perdido no disco', function () {
    $app = amd_boot();
    $photo = tempnam(sys_get_temp_dir(), 'amd');
    amd_trash($photo);
    pht_photo($photo, 1);
    $app->db->query('DROP TABLE media');
    $error = null;
    try {
        (new MediaService())->upload(amd_upload($photo, 'foto.jpg'));
    } catch (PDOException $e) {
        $error = $e;
    }
    check($error !== null, 'o erro chega a quem chamou');
    check(is_file($photo), 'o original de quem enviou continua lá');
    $left = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(amd_uploads(), FilesystemIterator::SKIP_DOTS)) as $file) {
        $left[] = $file->getFilename();
    }
    check_same([], $left);
});
