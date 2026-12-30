<?php

declare(strict_types=1);

use Velk\App;
use Velk\Config;
use Velk\Models\Item;
use Velk\Services\ItemService;
use Velk\Services\OrderService;
use Velk\Services\StripeClient;

/**
 * O preço da loja é um só em todos os idiomas.
 *
 * O checkout atende num endereço sem idioma e sempre cobrou o preço do idioma
 * padrão. A aba de tradução, porém, aceitava um preço próprio, e
 * `item_price()` o mostrava na página: o visitante via um valor e pagava
 * outro.
 */

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('spl_boot')) {
    /** Um produto de 219,00 com 99,00 gravado na tradução, como a versão antiga deixava. */
    function spl_boot(string $current): Item
    {
        $app = sib_boot($current);
        $prop = new ReflectionProperty(Config::class, 'site');
        $site = $prop->getValue($app->config);
        $site['item_types']['produto'] = [
            'label' => 'Produtos', 'slug' => 'produtos', 'sellable' => true,
            'fields' => [['name' => 'resumo', 'type' => 'text']],
        ];
        $prop->setValue($app->config, $site);
        $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', 'pt', 'en');
        $id = sib_item('produto', 'moletom');
        $app->db->query('UPDATE items SET fields = ?, fields_translations = ? WHERE id = ?', [
            json_encode(['price' => '219,00', 'resumo' => 'Quente']),
            json_encode(['en' => ['price' => '99,00', 'resumo' => 'Warm']]),
            $id,
        ]);
        return Item::find($id);
    }
}

test('preço da loja: a página mostra o do idioma padrão em qualquer idioma', function () {
    foreach (['pt-BR', 'en'] as $lang) {
        $item = spl_boot($lang);
        check_same(21900, item_price($item)['amount'] ?? null, $lang);
        check_same($lang === 'en' ? 'Warm' : 'Quente', $item->field('resumo'), 'os outros campos seguem o idioma');
    }
});

test('preço da loja: field() e fieldsIn() ignoram um preço traduzido', function () {
    $item = spl_boot('en');
    check_same('219,00', $item->field('price'), 'o tema que imprime o campo direto');
    check_same('219,00', $item->fieldIn('price', 'en'));
    check_same(['price' => '219,00', 'resumo' => 'Warm'], $item->fieldsIn('en'));
});

test('um campo `price` de um tipo que não vende continua traduzível', function () {
    $item = spl_boot('en');
    $prop = new ReflectionProperty(Config::class, 'site');
    $site = $prop->getValue(App::instance()->config);
    unset($site['item_types']['produto']['sellable']);
    $prop->setValue(App::instance()->config, $site);
    check_same('99,00', $item->field('price'));
    check_same('99,00', $item->fieldsIn('en')['price']);
});

test('preço da loja: o carrinho cobra o do idioma padrão em qualquer idioma', function () {
    foreach (['pt-BR', 'en'] as $lang) {
        $item = spl_boot($lang);
        $lines = (new OrderService(new StripeClient('sk_test_x')))->resolveCart([['id' => $item->id, 'qty' => 1]]);
        check_same(21900, $lines[0]['unit_amount'] ?? null, $lang);
    }
});

test('preço da loja: os campos de uma tradução não têm o preço', function () {
    spl_boot('pt-BR');
    $nomes = static fn(array $defs): array => array_column($defs, 'name');
    check_same(['resumo', 'price', 'meta_title', 'meta_description', 'og_image'], $nomes(ItemService::fieldDefs('produto', null)));
    check_same(['resumo', 'meta_title', 'meta_description', 'og_image'], $nomes(ItemService::fieldDefs('produto', null, translated: true)));
});
