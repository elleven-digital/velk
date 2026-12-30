<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/photo.php';

use Velk\Services\ImageVariantService;

/**
 * Fotos de verdade: a do celular em pé vem gravada deitada, com uma marca
 * EXIF que manda girar. O navegador obedece à marca no original; a miniatura
 * e as variantes saíam sem ela, deitadas. E a foto grande demais para a
 * memória do PHP derrubava o envio no meio.
 */

/** As cores dos quatro cantos da imagem, na ordem de leitura. */
function pht_corners(string $path): string
{
    $im = imagecreatefromjpeg($path);
    [$w, $h] = [imagesx($im), imagesy($im)];
    $seen = '';
    foreach ([[0.25, 0.25], [0.75, 0.25], [0.25, 0.75], [0.75, 0.75]] as [$fx, $fy]) {
        $at = imagecolorat($im, (int) ($w * $fx), (int) ($h * $fy));
        $best = '';
        $distance = PHP_INT_MAX;
        foreach (PHT_COLORS as $name => $rgb) {
            $d = abs(($at >> 16 & 255) - ($rgb >> 16 & 255)) + abs(($at >> 8 & 255) - ($rgb >> 8 & 255)) + abs(($at & 255) - ($rgb & 255));
            if ($d < $distance) {
                [$best, $distance] = [$name, $d];
            }
        }
        $seen .= $best;
    }
    return $seen . " {$w}x{$h}";
}

function pht_dir(): string
{
    $dir = sys_get_temp_dir() . '/velk-photo-' . bin2hex(random_bytes(6));
    mkdir($dir, 0775, true);
    register_shutdown_function(static function () use ($dir): void {
        foreach (array_merge(glob($dir . '/*/*') ?: [], glob($dir . '/*') ?: []) as $f) {
            is_dir($f) ? @rmdir($f) : @unlink($f);
        }
        @rmdir($dir);
    });
    return $dir;
}

test('foto do celular: a variante sai em pé, como o navegador mostra o original', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = pht_dir();
    // O que o navegador mostra para cada marca (conferido no Chromium).
    $shown = [
        1 => 'rgbw 40x20', 2 => 'grwb 40x20', 3 => 'wbgr 40x20', 4 => 'bwrg 40x20',
        5 => 'rbgw 20x40', 6 => 'brwg 20x40', 7 => 'wgbr 20x40', 8 => 'gwrb 20x40',
    ];
    foreach ($shown as $orientation => $expected) {
        foreach (['MM', 'II'] as $order) {
            pht_photo("{$dir}/a.jpg", $orientation, $order);
            check(ImageVariantService::generate("{$dir}/a.jpg", "{$dir}/v/{$orientation}{$order}.jpg", 40, 40, 'contain'));
            check_same($expected, pht_corners("{$dir}/v/{$orientation}{$order}.jpg"), "marca {$orientation} {$order}");
        }
    }
});

test('foto do celular: a caixa vale para a foto em pé', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = pht_dir();
    pht_photo("{$dir}/a.jpg", 6); // em pé: 40 de largura por 80 de altura
    foreach ([
        'largura 20' => [20, null, 'contain', '20x40'],
        'altura 20'  => [null, 20, 'contain', '10x20'],
        'crop 40x30' => [40, 30, 'crop', '40x30'],
        'cover 20x20' => [20, 20, 'cover', '20x40'],
    ] as $case => [$w, $h, $fit, $size]) {
        check(ImageVariantService::generate("{$dir}/a.jpg", "{$dir}/v/b.jpg", $w, $h, $fit), $case);
        check_same($size, explode(' ', pht_corners("{$dir}/v/b.jpg"))[1], $case);
    }
});

test('foto: a marca é achada depois de outros blocos, e EXIF estragado não atrapalha', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = pht_dir();
    $jfif = "\xFF\xE0" . pack('n', 16) . "JFIF\0\1\1\0\0\1\0\1\0\0";
    pht_photo("{$dir}/a.jpg", 6, 'II', $jfif . "\xFF\xFE" . pack('n', 7) . 'velk!');
    check_same(6, ImageVariantService::orientation("{$dir}/a.jpg"));

    pht_photo("{$dir}/a.jpg", 9);
    check_same(1, ImageVariantService::orientation("{$dir}/a.jpg"), 'marca que não existe');
    $photo = (string) file_get_contents("{$dir}/a.jpg");
    foreach ([24, 30, 40, 44] as $cut) {
        file_put_contents("{$dir}/b.jpg", substr($photo, 0, $cut));
        check_same(1, ImageVariantService::orientation("{$dir}/b.jpg"), "cortado em {$cut}");
    }
    file_put_contents("{$dir}/b.jpg", "\xFF\xD8\xFF\xE1\0\x20Exif\0\0MM\0*\xFF\xFF\xFF\xFF" . str_repeat("\0", 40));
    check_same(1, ImageVariantService::orientation("{$dir}/b.jpg"), 'endereço fora do bloco');
    check_same(1, ImageVariantService::orientation("{$dir}/nao-existe.jpg"));
});

test('foto grande: pede mais memória até 256 MB, e além disso fica sem variante em vez de derrubar o envio', function () {
    $room = new ReflectionMethod(ImageVariantService::class, 'roomFor');
    $mb = 1024 * 1024;
    $before = (string) ini_get('memory_limit');
    try {
        ini_set('memory_limit', '128M');
        check($room->invoke(null, 10 * $mb));
        check_same('128M', ini_get('memory_limit'), 'cabe: não mexe');
        check(!$room->invoke(null, 300 * $mb), 'passa do teto');
        check_same('128M', ini_get('memory_limit'));
        check($room->invoke(null, 190 * $mb), 'uma foto de 48 MP');
        $raised = ini_parse_quantity((string) ini_get('memory_limit'));
        check($raised >= 190 * $mb + memory_get_usage(true) && $raised <= 256 * $mb, "subiu para {$raised}");
        ini_set('memory_limit', '1024M');
        check($room->invoke(null, 600 * $mb), 'o servidor já dá mais que o teto');
        check_same('1024M', ini_get('memory_limit'));
        ini_set('memory_limit', '-1');
        check($room->invoke(null, 5000 * $mb), 'sem limite');
    } finally {
        ini_set('memory_limit', $before);
    }
});

test('variante: troca o arquivo de uma vez, sem deixar metade no lugar', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = pht_dir();
    pht_photo("{$dir}/a.jpg", 1);
    mkdir("{$dir}/v");
    file_put_contents("{$dir}/v/a.jpg", 'a versão antiga, inteira');
    $visitor = fopen("{$dir}/v/a.jpg", 'rb'); // alguém está baixando
    check(ImageVariantService::generate("{$dir}/a.jpg", "{$dir}/v/a.jpg", 40, 40, 'contain'));
    check_same('a versão antiga, inteira', stream_get_contents($visitor));
    check_same('rgbw 40x20', pht_corners("{$dir}/v/a.jpg"));
    check_same(['a.jpg'], array_values(array_diff(scandir("{$dir}/v"), ['.', '..'])), 'nenhum temporário fica');
});
