<?php

declare(strict_types=1);

use Velk\Services\ImageVariantService;

/**
 * T1 (image-variants): geometria de redimensionamento (contain/cover/crop)
 * + execução GD do ImageVariantService. Os casos abaixo cobrem os 3 modos,
 * downscale-only, caixa com uma dimensão só, os dois ramos do cálculo de
 * aspecto do crop, e os caminhos defensivos (fit desconhecido, sem caixa).
 */

/**
 * dstW/dstH precisam bater exato; srcX/srcY/srcW/srcH (retângulo de
 * origem) toleram ±1px — arredondamento do crop pode variar por
 * implementação sem impacto perceptível (ver brief da Task 1).
 */
if (!function_exists('assertGeom')) {
    function assertGeom(
        int $srcW,
        int $srcH,
        ?int $boxW,
        ?int $boxH,
        string $fit,
        int $expDstW,
        int $expDstH,
        int $expSrcX,
        int $expSrcY,
        int $expSrcW,
        int $expSrcH
    ): void {
        $g = ImageVariantService::targetGeometry($srcW, $srcH, $boxW, $boxH, $fit);
        $ctx = "{$fit} {$srcW}x{$srcH} caixa " . ($boxW ?? '·') . 'x' . ($boxH ?? '·');
        check_same($expDstW, $g['dstW'], "dstW ({$ctx})");
        check_same($expDstH, $g['dstH'], "dstH ({$ctx})");
        check(abs($expSrcX - $g['srcX']) <= 1, "srcX ({$ctx}): esperado ~{$expSrcX}, veio {$g['srcX']}");
        check(abs($expSrcY - $g['srcY']) <= 1, "srcY ({$ctx}): esperado ~{$expSrcY}, veio {$g['srcY']}");
        check(abs($expSrcW - $g['srcW']) <= 1, "srcW ({$ctx}): esperado ~{$expSrcW}, veio {$g['srcW']}");
        check(abs($expSrcH - $g['srcH']) <= 1, "srcH ({$ctx}): esperado ~{$expSrcH}, veio {$g['srcH']}");
    }
}

// --- targetGeometry: os 3 modos, mesma fonte/caixa (1000×1000 → 600×500) ---

test('targetGeometry: contain — cabe inteira dentro da caixa, sem cortar', function () {
    assertGeom(1000, 1000, 600, 500, 'contain', 500, 500, 0, 0, 1000, 1000);
});

test('targetGeometry: cover — cobre a caixa inteira, um lado pode exceder', function () {
    assertGeom(1000, 1000, 600, 500, 'cover', 600, 600, 0, 0, 1000, 1000);
});

test('targetGeometry: crop — corta o centro no aspecto da caixa, depois escala pra caixa exata', function () {
    assertGeom(1000, 1000, 600, 500, 'crop', 600, 500, 0, 83, 1000, 833);
});

// --- downscale-only: nunca upscala ---

test('targetGeometry: downscale-only — contain não amplia fonte menor que a caixa', function () {
    assertGeom(400, 400, 600, 500, 'contain', 400, 400, 0, 0, 400, 400);
});

test('targetGeometry: downscale-only — crop sai no tamanho nativo da região quando ela já é menor que a caixa', function () {
    assertGeom(400, 400, 600, 500, 'crop', 400, 333, 0, 33, 400, 333);
});

// --- uma dimensão só: fit fica moot ---

test('targetGeometry: só boxW informado — escala proporcional só por ela (fit irrelevante)', function () {
    assertGeom(1000, 800, 600, null, 'contain', 600, 480, 0, 0, 1000, 800);
});

test('targetGeometry: só boxH informado — escala proporcional só por ela, simétrico', function () {
    assertGeom(1000, 800, null, 400, 'cover', 500, 400, 0, 0, 1000, 800);
});

// --- thumb global: caixa quadrada numa imagem bem larga ---

test('targetGeometry: thumb — caixa 400×400 numa fonte 2000×1000 (borda mais longa vira 400)', function () {
    assertGeom(2000, 1000, 400, 400, 'contain', 400, 200, 0, 0, 2000, 1000);
});

// --- crop: os dois ramos do cálculo de aspecto + o caso degenerado ---

test('targetGeometry: crop — fonte mais larga que o aspecto da caixa (ramo srcAspect > cropAspect)', function () {
    // 2000x1000 (aspecto 2.0) numa caixa 500x500 (aspecto 1.0): corta as
    // laterais, mantém a altura inteira (o outro ramo do if, não coberto
    // pelos exemplos do brief — ambos eram srcAspect <= cropAspect).
    assertGeom(2000, 1000, 500, 500, 'crop', 500, 500, 500, 0, 1000, 1000);
});

test('targetGeometry: crop — aspecto da fonte igual ao da caixa (sem corte real, só possível downscale)', function () {
    assertGeom(800, 800, 400, 400, 'crop', 400, 400, 0, 0, 800, 800);
});

// --- limites e defensivo ---

test('targetGeometry: ratio exatamente 1.0 (caixa == fonte) não escala', function () {
    assertGeom(600, 500, 600, 500, 'contain', 600, 500, 0, 0, 600, 500);
});

test('targetGeometry: fit desconhecido cai em contain (defensivo — nunca lança)', function () {
    assertGeom(1000, 1000, 600, 500, 'noSuchFit', 500, 500, 0, 0, 1000, 1000);
});

test('targetGeometry: sem caixa nenhuma (boxW e boxH nulos) devolve a fonte inteira, sem escala', function () {
    assertGeom(800, 600, null, null, 'contain', 800, 600, 0, 0, 800, 600);
});

// --- path helpers ---

test('variantPath: monta $uploadsPath/_variants/$variant/$filename', function () {
    check_same(
        '/var/www/storage/uploads/_variants/thumb/foto.jpg',
        ImageVariantService::variantPath('/var/www/storage/uploads', 'thumb', 'foto.jpg')
    );
});

test('variantRelPath: monta _variants/$variant/$filename', function () {
    check_same('_variants/card/foto.jpg', ImageVariantService::variantRelPath('card', 'foto.jpg'));
});

// --- constante + gdAvailable ---

test('THUMB_BOX é 400', function () {
    check_same(400, ImageVariantService::THUMB_BOX);
});

test('gdAvailable: reflete extension_loaded(gd) + imagecreatetruecolor', function () {
    check_same(
        extension_loaded('gd') && function_exists('imagecreatetruecolor'),
        ImageVariantService::gdAvailable()
    );
});

// --- generate(): round-trip GD real ---

if (!function_exists('iv_tmp_dir')) {
    function iv_tmp_dir(): string
    {
        $dir = sys_get_temp_dir() . '/velk-imgvariant-' . uniqid();
        mkdir($dir, 0775, true);
        return $dir;
    }
}

if (!function_exists('iv_rrmdir')) {
    function iv_rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? iv_rrmdir($path) : @unlink($path);
        }
        // Best-effort: no macOS, um xattr de provenance às vezes é gravado
        // no diretório logo após ele ficar vazio, derrubando o primeiro
        // rmdir (ENOTEMPTY transitório). Uma segunda tentativa resolve; se
        // ainda assim falhar, é só litter de /tmp — não afeta o teste.
        if (!@rmdir($dir)) {
            clearstatcache(true, $dir);
            @rmdir($dir);
        }
    }
}

if (!function_exists('iv_make_image')) {
    /** Cria uma imagem sólida de teste no formato pedido. */
    function iv_make_image(string $path, int $w, int $h, int $type): void
    {
        $im = imagecreatetruecolor($w, $h);
        $color = imagecolorallocate($im, 90, 140, 200);
        imagefill($im, 0, 0, $color);
        match ($type) {
            IMAGETYPE_JPEG => imagejpeg($im, $path, 90),
            IMAGETYPE_GIF => imagegif($im, $path),
            IMAGETYPE_WEBP => imagewebp($im, $path, 90),
            IMAGETYPE_BMP => imagebmp($im, $path),
            default => imagepng($im, $path, 9),
        };
    }
}

test('generate: crop produz exatamente 600×500 e contain produz exatamente 500×500 (fonte 1000×1000)', function () {
    if (!ImageVariantService::gdAvailable()) {
        return; // ambiente sem GD — nada a verificar, teste passa vazio.
    }
    $dir = iv_tmp_dir();
    $src = $dir . '/source.png';
    iv_make_image($src, 1000, 1000, IMAGETYPE_PNG);

    // Caminho de destino aninhado, que ainda não existe — cobre a criação
    // recursiva do diretório também.
    $cropOut = $dir . '/_variants/card/source.png';
    check(false === is_dir(dirname($cropOut)), 'pré-condição: diretório de destino ainda não existe');
    check(true === ImageVariantService::generate($src, $cropOut, 600, 500, 'crop'), 'generate() (crop) deveria devolver true');
    check(is_file($cropOut), 'arquivo de saída (crop) deveria existir');
    $cropInfo = getimagesize($cropOut);
    check(is_array($cropInfo), 'getimagesize deveria ler a saída (crop)');
    check_same(600, $cropInfo[0], 'largura da saída (crop)');
    check_same(500, $cropInfo[1], 'altura da saída (crop)');

    $containOut = $dir . '/_variants/thumb/source.png';
    check(true === ImageVariantService::generate($src, $containOut, 500, 500, 'contain'), 'generate() (contain) deveria devolver true');
    $containInfo = getimagesize($containOut);
    check_same(500, $containInfo[0], 'largura da saída (contain)');
    check_same(500, $containInfo[1], 'altura da saída (contain)');

    iv_rrmdir($dir);
});

test('generate: preserva o formato de saída (mesmo tipo da origem) — jpeg/png/gif/webp', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();
    $cases = ['jpg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP];
    foreach ($cases as $ext => $type) {
        if ($type === IMAGETYPE_WEBP && !function_exists('imagewebp')) {
            continue; // build do GD sem suporte a webp — pula, não falha.
        }
        $src = $dir . "/source.{$ext}";
        iv_make_image($src, 300, 200, $type);
        $out = $dir . "/out/source.{$ext}";
        check(true === ImageVariantService::generate($src, $out, 150, 100, 'contain'), "generate() falhou pra {$ext}");
        $info = getimagesize($out);
        check(is_array($info), "getimagesize falhou na saída {$ext}");
        check_same($type, $info[2], "tipo de saída deveria continuar {$ext}");
    }
    iv_rrmdir($dir);
});

test('generate: preserva transparência (alpha) em PNG', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();

    // Fonte totalmente transparente — depois do resize, o canal alpha
    // precisa continuar 127 (totalmente transparente) em todo pixel.
    $transparentSrc = $dir . '/transparent.png';
    $im = imagecreatetruecolor(40, 40);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    $t = imagecolorallocatealpha($im, 0, 0, 0, 127);
    imagefill($im, 0, 0, $t);
    imagepng($im, $transparentSrc, 9);

    $transparentOut = $dir . '/transparent-out.png';
    check(true === ImageVariantService::generate($transparentSrc, $transparentOut, 20, 20, 'contain'));
    $outIm = imagecreatefrompng($transparentOut);
    $rgba = imagecolorat($outIm, 10, 10);
    $alpha = ($rgba >> 24) & 0x7F;
    check_same(127, $alpha, 'pixel deveria continuar totalmente transparente após o resize');

    // Fonte opaca sólida — alpha precisa continuar 0 (opaco) e a cor
    // precisa sobreviver ao resize (campo uniforme: resample de cor sólida
    // é exato, sem blending pra checar).
    $opaqueSrc = $dir . '/opaque.png';
    $im2 = imagecreatetruecolor(40, 40);
    imagealphablending($im2, false);
    imagesavealpha($im2, true);
    $red = imagecolorallocatealpha($im2, 255, 0, 0, 0);
    imagefill($im2, 0, 0, $red);
    imagepng($im2, $opaqueSrc, 9);

    $opaqueOut = $dir . '/opaque-out.png';
    check(true === ImageVariantService::generate($opaqueSrc, $opaqueOut, 20, 20, 'contain'));
    $outIm2 = imagecreatefrompng($opaqueOut);
    $rgba2 = imagecolorat($outIm2, 10, 10);
    check_same(0, ($rgba2 >> 24) & 0x7F, 'pixel opaco deveria continuar com alpha 0 após o resize');
    check_same(255, ($rgba2 >> 16) & 0xFF, 'canal vermelho deveria sobreviver ao resize (campo uniforme)');

    iv_rrmdir($dir);
});

test('generate: preserva transparência (índice único) em GIF', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();

    // Fonte totalmente transparente (cor de índice único marcada via
    // imagecolortransparent, como todo GIF) — depois do resize, a saída
    // precisa continuar com uma cor transparente e o pixel amostrado
    // precisa bater com esse índice.
    //
    // A fonte nasce como imagem de PALETA (imagecreate), não truecolor:
    // gravar um truecolor em GIF passa pelo quantizador do GD, e o libgd
    // ligado ao libimagequant (o do pacote php-gd do Debian/Ubuntu)
    // descarta a cor-chave nessa conversão — a fixture sairia opaca e o
    // teste falharia sem nem exercitar o serviço. Uma paleta vai pro disco
    // como está, em qualquer build; a pré-condição abaixo garante isso.
    $transparentSrc = $dir . '/transparent.gif';
    $im = imagecreate(40, 40);
    $bg = imagecolorallocate($im, 0, 0, 0);
    imagecolortransparent($im, $bg);
    imagefill($im, 0, 0, $bg);
    imagegif($im, $transparentSrc);
    check(imagecolortransparent(imagecreatefromgif($transparentSrc)) >= 0, 'pré-condição: a fixture precisa ser um GIF transparente de verdade');

    $transparentOut = $dir . '/transparent-out.gif';
    check(true === ImageVariantService::generate($transparentSrc, $transparentOut, 20, 20, 'contain'));
    $outIm = imagecreatefromgif($transparentOut);
    $ti = imagecolortransparent($outIm);
    check($ti >= 0, 'saída deveria ter um índice de cor transparente (imagecolortransparent >= 0)');
    $pixel = imagecolorat($outIm, 10, 10);
    check_same($ti, $pixel, 'pixel amostrado deveria bater com o índice transparente após o resize');

    // Caso do mundo real: fundo transparente + conteúdo opaco no meio. O
    // fundo precisa continuar transparente e o conteúdo, opaco e na cor
    // certa — pega tanto "o fundo virou cor sólida" (o que acontecia no
    // libgd com libimagequant) quanto "tudo virou transparente".
    $mixedSrc = $dir . '/mixed.gif';
    $im3 = imagecreate(40, 40);
    $key3 = imagecolorallocate($im3, 0, 255, 0);
    $red3 = imagecolorallocate($im3, 255, 0, 0);
    imagecolortransparent($im3, $key3);
    imagefilledrectangle($im3, 10, 10, 29, 29, $red3);
    imagegif($im3, $mixedSrc);

    $mixedOut = $dir . '/mixed-out.gif';
    check(true === ImageVariantService::generate($mixedSrc, $mixedOut, 20, 20, 'contain'));
    $outIm3 = imagecreatefromgif($mixedOut);
    $ti3 = imagecolortransparent($outIm3);
    check($ti3 >= 0, 'fundo transparente + conteúdo opaco: saída deveria manter o índice transparente');
    check_same($ti3, imagecolorat($outIm3, 0, 0), 'canto (fundo) deveria continuar transparente após o resize');
    $center3 = imagecolorat($outIm3, 10, 10);
    check($center3 !== $ti3, 'centro (conteúdo opaco) não deveria virar transparente');
    $rgb3 = imagecolorsforindex($outIm3, $center3);
    check($rgb3['red'] > 200 && $rgb3['green'] < 60 && $rgb3['blue'] < 60, 'conteúdo opaco deveria continuar predominantemente vermelho após o resize');

    // Fonte opaca sólida, sem cor transparente nenhuma — saída não deveria
    // ganhar transparência do nada, e a cor precisa sobreviver ao resize
    // (campo uniforme: resample de cor sólida é exato o bastante pra não
    // cair perto da cor-chave transparente por acidente).
    $opaqueSrc = $dir . '/opaque.gif';
    $im2 = imagecreatetruecolor(40, 40);
    $red = imagecolorallocate($im2, 255, 0, 0);
    imagefill($im2, 0, 0, $red);
    imagegif($im2, $opaqueSrc);

    $opaqueOut = $dir . '/opaque-out.gif';
    check(true === ImageVariantService::generate($opaqueSrc, $opaqueOut, 20, 20, 'contain'));
    $outIm2 = imagecreatefromgif($opaqueOut);
    check_same(-1, imagecolortransparent($outIm2), 'fonte sem transparência não deveria ganhar cor transparente na saída');
    $rgb2 = imagecolorsforindex($outIm2, imagecolorat($outIm2, 10, 10));
    check($rgb2['red'] > 200 && $rgb2['green'] < 60 && $rgb2['blue'] < 60, 'pixel opaco deveria continuar predominantemente vermelho após o resize');

    iv_rrmdir($dir);
});

test('generate: GIF — conteúdo opaco na cor do índice transparente continua opaco', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();

    // Dois índices de paleta com a MESMA RGB (preto): o 0 é o transparente,
    // o 1 é conteúdo opaco — comum em GIF real (transparente "preto" +
    // contorno preto). A transparência da variante tem que seguir o que era
    // transparente na origem, não a cor: decidir pela cor fazia o quadrado
    // sumir junto com o fundo.
    $sameSrc = $dir . '/same-color.gif';
    $im = imagecreate(40, 40);
    $transparent = imagecolorallocate($im, 0, 0, 0);
    $black = imagecolorallocate($im, 0, 0, 0);
    imagecolortransparent($im, $transparent);
    imagefilledrectangle($im, 10, 10, 29, 29, $black);
    imagegif($im, $sameSrc);
    $srcIm = imagecreatefromgif($sameSrc);
    check_same(imagecolortransparent($srcIm), imagecolorat($srcIm, 0, 0), 'pré-condição: o fundo da fixture é transparente');
    check(imagecolorat($srcIm, 20, 20) !== imagecolortransparent($srcIm), 'pré-condição: o quadrado da fixture é opaco');

    $sameOut = $dir . '/same-color-out.gif';
    check(true === ImageVariantService::generate($sameSrc, $sameOut, 20, 20, 'contain'));
    $outIm = imagecreatefromgif($sameOut);
    $ti = imagecolortransparent($outIm);
    check($ti >= 0, 'saída deveria manter o índice transparente');
    check_same($ti, imagecolorat($outIm, 0, 0), 'fundo deveria continuar transparente');
    $center = imagecolorat($outIm, 10, 10);
    check($center !== $ti, 'conteúdo opaco da mesma cor do índice transparente não deveria virar transparente');
    $rgb = imagecolorsforindex($outIm, $center);
    check($rgb['red'] < 60 && $rgb['green'] < 60 && $rgb['blue'] < 60, 'conteúdo opaco deveria continuar preto');

    // A mesma coisa quando a cor só nasce no resample: metade preta, metade
    // branca, com a fronteira no meio de um pixel de destino — a média dá
    // cinza 128, que é a RGB do índice transparente desta fixture. O pixel
    // é conteúdo 100% opaco e precisa continuar opaco.
    $blendSrc = $dir . '/blend-color.gif';
    $im2 = imagecreate(40, 40);
    $grayKey = imagecolorallocate($im2, 128, 128, 128);
    $black2 = imagecolorallocate($im2, 0, 0, 0);
    $white2 = imagecolorallocate($im2, 255, 255, 255);
    imagecolortransparent($im2, $grayKey);
    imagefilledrectangle($im2, 0, 10, 20, 29, $black2);
    imagefilledrectangle($im2, 21, 10, 39, 29, $white2);
    imagegif($im2, $blendSrc);

    $blendOut = $dir . '/blend-color-out.gif';
    check(true === ImageVariantService::generate($blendSrc, $blendOut, 20, 20, 'contain'));
    $outIm2 = imagecreatefromgif($blendOut);
    $ti2 = imagecolortransparent($outIm2);
    check($ti2 >= 0, 'saída deveria manter o índice transparente');
    check_same($ti2, imagecolorat($outIm2, 0, 0), 'faixa transparente deveria continuar transparente');
    $seam = imagecolorat($outIm2, 10, 10);
    check($seam !== $ti2, 'mistura de conteúdo opaco que cai na cor do índice transparente não deveria virar transparente');
    $rgbSeam = imagecolorsforindex($outIm2, $seam);
    check($rgbSeam['red'] > 100 && $rgbSeam['red'] < 160, 'pixel da fronteira deveria ser o cinza da mistura preto + branco');

    iv_rrmdir($dir);
});

test('generate: GIF — borda parcialmente transparente sai opaca na cor do conteúdo', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();

    // Quadrado vermelho em deslocamento ímpar (11..28) sobre fundo
    // transparente de RGB magenta: reduzindo à metade, os pixels da borda
    // do quadrado cobrem metade conteúdo, metade transparente. GIF não tem
    // alfa parcial, então esse pixel sai opaco — e na cor do conteúdo, sem
    // puxar pra RGB do índice transparente (que é arbitrária e virava um
    // halo roxo aqui).
    $src = $dir . '/edge.gif';
    $im = imagecreate(40, 40);
    $magentaKey = imagecolorallocate($im, 255, 0, 255);
    $red = imagecolorallocate($im, 255, 0, 0);
    imagecolortransparent($im, $magentaKey);
    imagefilledrectangle($im, 11, 11, 28, 28, $red);
    imagegif($im, $src);

    $out = $dir . '/edge-out.gif';
    check(true === ImageVariantService::generate($src, $out, 20, 20, 'contain'));
    $outIm = imagecreatefromgif($out);
    $ti = imagecolortransparent($outIm);
    check($ti >= 0, 'saída deveria manter o índice transparente');
    check_same($ti, imagecolorat($outIm, 4, 10), 'pixel só com fonte transparente deveria continuar transparente');

    // (5,10): borda lateral (50% conteúdo); (5,5): canto (25% conteúdo).
    foreach ([[5, 10], [5, 5]] as [$x, $y]) {
        $edge = imagecolorat($outIm, $x, $y);
        check($edge !== $ti, "pixel de borda ({$x},{$y}) deveria sair opaco");
        $rgb = imagecolorsforindex($outIm, $edge);
        check(
            $rgb['red'] > 200 && $rgb['green'] < 60 && $rgb['blue'] < 60,
            "pixel de borda ({$x},{$y}) deveria ser vermelho puro, sem mistura com a cor do índice transparente; veio ({$rgb['red']},{$rgb['green']},{$rgb['blue']})"
        );
    }

    iv_rrmdir($dir);
});

if (!function_exists('iv_make_gif_frames')) {
    /**
     * Monta um GIF com um quadro sólido por cor de `$colors` (o GD não
     * grava animação): o cabeçalho e a paleta do primeiro quadro, o bloco
     * de repetição NETSCAPE, um comentário com `$comment` e cada imagem
     * com a sua paleta local.
     *
     * @param list<array{0:int,1:int,2:int}> $colors
     */
    function iv_make_gif_frames(string $path, array $colors, string $comment = 'velk'): void
    {
        $frames = [];
        foreach ($colors as $rgb) {
            $im = imagecreate(40, 40);
            imagecolorallocate($im, ...$rgb);
            imagecolorallocate($im, 0, 0, 0);
            ob_start();
            imagegif($im);
            $frames[] = (string) ob_get_clean();
        }

        // Cada quadro do GD: 13 bytes de cabeçalho, paleta de 2 cores (6
        // bytes), o bloco de imagem (0x2C) e o fim (0x3B).
        $gif = 'GIF89a' . substr($frames[0], 6, 13)
            . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00"
            . "\x21\xFE" . chr(strlen($comment)) . $comment . "\x00";
        foreach ($frames as $frame) {
            check_same("\x2C", $frame[19], 'pré-condição: posição do bloco de imagem do GD');
            $gif .= "\x21\xF9\x04\x04\x32\x00\x00\x00"
                . substr($frame, 19, 9) . chr(ord($frame[28]) | 0x80)
                . substr($frame, 13, 6) . substr($frame, 29, -1);
        }
        file_put_contents($path, $gif . "\x3B");
    }
}

test('generate: GIF animado devolve false e não grava nada (o original segue servindo)', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();
    $src = $dir . '/animated.gif';
    iv_make_gif_frames($src, [[255, 0, 0], [0, 0, 255]]);
    check(imagecreatefromgif($src) !== false, 'pré-condição: o GD lê a fixture');
    check_same(true, ImageVariantService::isAnimatedGif($src));

    foreach (['contain', 'cover', 'crop'] as $fit) {
        $out = $dir . "/_variants/{$fit}/animated.gif";
        check_same(false, ImageVariantService::generate($src, $out, 20, 20, $fit), "GIF animado ({$fit})");
        check(!file_exists($out), "GIF animado ({$fit}) não deveria gravar arquivo");
    }

    // Uma variante que já exista não é tocada.
    $existing = $dir . '/existing.gif';
    file_put_contents($existing, 'x');
    check_same(false, ImageVariantService::generate($src, $existing, 20, 20, 'contain'));
    check_same('x', file_get_contents($existing), 'arquivo existente não deveria mudar');

    iv_rrmdir($dir);
});

test('generate: GIF de um quadro só, mesmo com blocos de animação, continua gerando variante', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();

    // Repetição NETSCAPE + controle gráfico + um comentário com bytes que
    // imitam outro quadro: só a estrutura do arquivo diz quantos são.
    $src = $dir . '/single.gif';
    iv_make_gif_frames($src, [[255, 0, 0]], "\x00\x21\xF9\x04\x04\x32\x00\x00\x00\x2C\x00\x00\x00\x00\x28\x00\x28\x00\x00");
    $out = $dir . '/single-out.gif';
    check_same(true, ImageVariantService::generate($src, $out, 20, 20, 'contain'));
    check_same(20, getimagesize($out)[0]);
    check_same(false, ImageVariantService::isAnimatedGif($src));

    // Outro formato ou arquivo inexistente: nunca é animado.
    $png = $dir . '/x.png';
    iv_make_image($png, 20, 20, IMAGETYPE_PNG);
    check_same(false, ImageVariantService::isAnimatedGif($png));
    check_same(false, ImageVariantService::isAnimatedGif($dir . '/nao-existe.gif'));

    // Arquivo cortado no meio: nunca lança, e sem segundo quadro não é animado.
    $bytes = (string) file_get_contents($src);
    for ($len = 13; $len < strlen($bytes); $len += 3) {
        $cut = $dir . '/cut.gif';
        file_put_contents($cut, substr($bytes, 0, $len));
        check(is_bool(ImageVariantService::generate($cut, $dir . '/cut-out.gif', 20, 20, 'contain')));
    }

    iv_rrmdir($dir);
});

test('generate: tipo não suportado (bmp) devolve false, não lança', function () {
    if (!ImageVariantService::gdAvailable()) {
        return;
    }
    $dir = iv_tmp_dir();
    $src = $dir . '/source.bmp';
    iv_make_image($src, 100, 100, IMAGETYPE_BMP);

    $out = $dir . '/out.bmp';
    check(false === ImageVariantService::generate($src, $out, 50, 50, 'contain'), 'bmp não é suportado — deveria devolver false');
    check(false === is_file($out), 'nenhum arquivo deveria ter sido escrito');

    iv_rrmdir($dir);
});

test('generate: fonte inexistente ou ilegível devolve false, sem lançar', function () {
    $dir = iv_tmp_dir();

    check(false === ImageVariantService::generate($dir . '/does-not-exist.jpg', $dir . '/out.jpg', 100, 100, 'contain'));

    $garbage = $dir . '/garbage.jpg';
    file_put_contents($garbage, 'isso não é uma imagem de verdade');
    check(false === ImageVariantService::generate($garbage, $dir . '/out2.jpg', 100, 100, 'contain'));

    iv_rrmdir($dir);
});
