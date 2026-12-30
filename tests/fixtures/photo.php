<?php

declare(strict_types=1);

/** Fotos de mentira, com a marca EXIF de orientação que o celular grava. */

const PHT_COLORS = ['r' => 0xE00000, 'g' => 0x00B000, 'b' => 0x0000E0, 'w' => 0xFFFFFF];

/** JPEG de 80x40 com um quadrante de cada cor (r g / b w) e a marca de orientação dada. */
function pht_photo(string $path, int $orientation, string $order = 'MM', string $before = ''): void
{
    $im = imagecreatetruecolor(80, 40);
    foreach (['r' => [0, 0], 'g' => [40, 0], 'b' => [0, 20], 'w' => [40, 20]] as $color => [$x, $y]) {
        imagefilledrectangle($im, $x, $y, $x + 39, $y + 19, PHT_COLORS[$color]);
    }
    imagejpeg($im, $path, 95);
    $u16 = $order === 'MM' ? 'n' : 'v';
    $u32 = $order === 'MM' ? 'N' : 'V';
    $tiff = $order . pack($u16, 42) . pack($u32, 8) . pack($u16, 2)
        . pack($u16 . $u16 . $u32 . $u16 . 'x2', 0x0100, 3, 1, 80)
        . pack($u16 . $u16 . $u32 . $u16 . 'x2', 0x0112, 3, 1, $orientation)
        . pack($u32, 0);
    $exif = "Exif\0\0" . $tiff;
    $jpeg = (string) file_get_contents($path);
    file_put_contents($path, "\xFF\xD8" . $before . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
}
