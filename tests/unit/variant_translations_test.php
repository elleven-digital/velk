<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__) . '/fixtures/photo.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Config;
use Velk\Services\ImageVariantService;
use Velk\Services\ItemService;
use Velk\Services\PageService;
use Velk\Services\TermService;

/**
 * A imagem trocada só na versão em inglês também precisa das variantes
 * (`image_url($foto, 'card')`): sem elas a página traduzida servia o
 * original, com o peso da foto inteira.
 */
test('variantes: a imagem escolhida numa tradução também ganha as suas, ao salvar', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $app = sib_boot();
    $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'en', 'en');
    $uploads = sys_get_temp_dir() . '/velk-vtr-' . bin2hex(random_bytes(6));
    mkdir($uploads, 0775, true);
    register_shutdown_function(static function () use ($uploads): void {
        foreach (['/_variants/card/*', '/_variants/*', '/_variants', '/*', ''] as $level) {
            foreach (glob($uploads . $level) ?: [] as $f) {
                is_dir($f) ? @rmdir($f) : @unlink($f);
            }
        }
    });
    $fields = [['name' => 'foto', 'type' => 'image', 'variants' => [['name' => 'card', 'width' => 20]]]];
    $site = new ReflectionProperty(Config::class, 'site');
    $values = $site->getValue($app->config);
    $values['item_types']['post']['fields'] = $fields;
    $values['taxonomies']['categoria']['fields'] = $fields;
    $values['pages']['sobre']['fields'] = $fields;
    $site->setValue($app->config, $values);
    $env = new ReflectionProperty(Config::class, 'env');
    $env->setValue($app->config, ['paths' => ['uploads' => $uploads]] + $env->getValue($app->config));
    $app->db->query('CREATE TABLE media (id INTEGER PRIMARY KEY, filename TEXT, original_name TEXT, mime TEXT, size INTEGER,
        width INTEGER, height INTEGER, alt TEXT, alt_translations TEXT, meta TEXT, created_at TEXT)');
    foreach (range(1, 6) as $id) {
        pht_photo("{$uploads}/{$id}.jpg", 1);
        $app->db->insert('media', ['id' => $id, 'filename' => "{$id}.jpg", 'original_name' => 'x', 'mime' => 'image/jpeg', 'size' => 1, 'created_at' => '2026-01-01']);
    }
    $made = static fn(int $id): bool => is_file("{$uploads}/_variants/card/{$id}.jpg");

    ItemService::save('post', null, ['title' => 'A', 'fields' => ['foto' => 1], 'title_translations' => ['en' => 'A'], 'fields_translations' => ['en' => ['foto' => 2], 'es' => null]]);
    check($made(1) && $made(2), 'item');
    TermService::save('categoria', null, ['name' => 'A', 'name_translations' => ['en' => 'A'], 'fields_translations' => ['en' => ['foto' => 3]]]);
    check($made(3), 'termo, só com a tradução');
    PageService::updateJson('sobre', $values['pages']['sobre'], ['fields' => ['foto' => 4], 'title_translations' => ['en' => 'About'], 'fields_translations' => ['en' => ['foto' => 5]]]);
    check($made(4) && $made(5), 'página');
    check(!$made(6), 'quem ninguém escolheu fica como está');
});
