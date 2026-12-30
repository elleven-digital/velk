<?php

declare(strict_types=1);

use Velk\Models\Media;
use Velk\Services\MediaService;
use Velk\Services\MediaTooLargeException;

/**
 * MediaService::setAlt: o alt padrão sempre é gravado ('' vira NULL);
 * `$altTranslations` é o mapa completo que substitui o atual, null não mexe.
 * Media::toArray() é o payload JSON da biblioteca. O upload grande demais
 * lança MediaTooLargeException.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

function mat_boot(): void
{
    $app = sib_boot();
    $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
    $app->db->query(
        'CREATE TABLE media (
            id INTEGER PRIMARY KEY, filename TEXT, original_name TEXT, mime TEXT, size INTEGER,
            width INTEGER NULL, height INTEGER NULL, alt TEXT NULL, alt_translations TEXT NULL,
            meta TEXT NULL, created_at TEXT
        )'
    );
}

function mat_media(?string $alt = 'velho', ?array $translations = ['en' => 'old', 'es' => 'viejo']): Media
{
    mat_boot();
    $app = \Velk\App::instance();
    $app->db->query(
        'INSERT INTO media (id, filename, original_name, mime, size, width, height, alt, alt_translations, created_at)
         VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        ['foto.jpg', 'Foto.jpg', 'image/jpeg', 2048, 10, 20, $alt, $translations === null ? null : json_encode($translations), '2026-01-01 00:00:00']
    );
    return Media::find(1);
}

test('MediaService::setAlt: alt novo com mapa null mantém alt_translations', function () {
    $m = mat_media();
    $out = (new MediaService())->setAlt($m, '  novo  ', null);
    check_same('novo', $out->alt);
    check_same(['en' => 'old', 'es' => 'viejo'], $out->altTranslations);
    check_same(['en' => 'old', 'es' => 'viejo'], Media::find(1)->altTranslations);
    check_same('novo', Media::find(1)->alt);
});

test('MediaService::setAlt: alt null e mapa vazio limpam os dois', function () {
    $m = mat_media();
    $out = (new MediaService())->setAlt($m, null, []);
    check_same(null, $out->alt);
    check_same([], $out->altTranslations);
    $row = Media::find(1);
    check_same(null, $row->alt);
    check_same([], $row->altTranslations);
});

test('MediaService::setAlt: o mapa substitui o atual por inteiro e alt vazio vira null', function () {
    $m = mat_media();
    $out = (new MediaService())->setAlt($m, '', ['en' => 'only']);
    check_same(null, $out->alt);
    check_same(['en' => 'only'], Media::find(1)->altTranslations);
});

test('Media::toArray: o payload da biblioteca', function () {
    $m = mat_media();
    $a = $m->toArray();
    check_same(1, $a['id']);
    check_same('foto.jpg', $a['filename']);
    check_same('Foto.jpg', $a['original_name']);
    check_same('image/jpeg', $a['mime']);
    check_same(10, $a['width']);
    check_same(20, $a['height']);
    check_same(2048, $a['size']);
    check_same('2.0 KB', $a['human_size']);
    check_same('velho', $a['alt']);
    check_same(['en' => 'old', 'es' => 'viejo'], $a['alt_translations']);
    check_same(true, $a['is_image']);
    check_same('image', $a['category']);
    check_same($m->url('full'), $a['url']);
    check_same($m->url('thumb'), $a['thumb_url']);
    check_same('2026-01-01 00:00:00', $a['created_at']);
});

test('MediaService::upload: arquivo grande demais lança MediaTooLargeException (é um RuntimeException)', function () {
    mat_boot();
    $tmp = tempnam(sys_get_temp_dir(), 'vk');
    file_put_contents($tmp, "%PDF-1.4\n%fake");
    try {
        (new MediaService())->upload(['error' => UPLOAD_ERR_OK, 'size' => 26 * 1024 * 1024, 'tmp_name' => $tmp, 'name' => 'a.pdf']);
        throw new RuntimeException('esperava exceção');
    } catch (MediaTooLargeException $e) {
        check_same(true, $e instanceof \RuntimeException);
        check_same(true, str_starts_with($e->getMessage(), 'Arquivo muito grande'));
    } finally {
        @unlink($tmp);
    }
});
