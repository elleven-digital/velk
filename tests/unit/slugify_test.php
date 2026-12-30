<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Commands\Content;
use Velk\Services\PageService;

/**
 * Um endereço sai igual venha de onde vier: item, termo, página, API, linha
 * de comando ou o painel (o admin.js). As páginas e a CLI usavam o iconv, que
 * depende do servidor: "São Paulo" virava "s-ao-paulo" no macOS e
 * "s-o-paulo" no Linux.
 */
const SLUGS = [
    'São Paulo'             => 'sao-paulo',
    'Política de Devolução' => 'politica-de-devolucao',
    'l’été à la mer'        => 'l-ete-a-la-mer',
    'Straße'                => 'strasse',
    'Łódź'                  => 'lodz',
    'København'             => 'kobenhavn',
    'Smørrebrød & Æbler'    => 'smorrebrod-aebler',
    'ŠIBENIK'               => 'sibenik',
    'İstanbul ılık'         => 'istanbul-ilik',
    "Sa\u{0303}o Joa\u{0303}o" => 'sao-joao',
    '  --Já--  '            => 'ja',
    'IMG_0001 (2)'          => 'img-0001-2',
];

test('slug: letra acentuada vira a letra, em todo lugar', function () {
    $cli = new ReflectionMethod(Content::class, 'slugify');
    foreach (SLUGS as $text => $slug) {
        check_same($slug, slugify($text), "slugify: {$text}");
        check_same($slug, PageService::sanitizeSlug($text), "página: {$text}");
        check_same($slug, $cli->invoke(null, $text), "CLI: {$text}");
    }
});

test('slug: o que não tem letra latina cai no padrão de cada um', function () {
    foreach (['日本語', '😀', '---', '', "\xff\xfe"] as $text) {
        check_same('item', slugify($text));
        check_same('', PageService::sanitizeSlug($text), 'a página avisa que falta o endereço');
    }
});

test('slug: o painel escreve o mesmo que o servidor gravaria', function () {
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/core/Admin/assets/js/admin.js');
    foreach (['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th', 'ı' => 'i', 'ħ' => 'h', 'ŧ' => 't', 'ŋ' => 'n'] as $letter => $ascii) {
        check(str_contains($js, "{$letter}: '{$ascii}'"), "admin.js: {$letter} → {$ascii}");
        check_same($ascii, slugify($letter), $letter);
    }
});
