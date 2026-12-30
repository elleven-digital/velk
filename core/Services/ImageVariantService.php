<?php

declare(strict_types=1);

namespace Velk\Services;

/**
 * Geometria de redimensionamento (contain/cover/crop) + execução via GD.
 *
 * `targetGeometry()` é pura matemática — sem I/O, sem GD — usada tanto por
 * `generate()` quanto pelos testes. `generate()` é quem toca disco/GD e
 * NUNCA lança: qualquer falha (GD ausente, origem ilegível/tipo não
 * suportado, escrita malsucedida) vira `false`. Isso é proposital —
 * variantes de imagem são um recurso best-effort; o original sempre serve
 * de fallback (ver `Media::url()`), então um erro aqui nunca deve
 * derrubar upload/save de conteúdo.
 *
 * Downscale-only em todo lugar: nenhum modo faz upscale além do tamanho
 * original da fonte.
 */
final class ImageVariantService
{
    /** Caixa (px) do thumb global gerado no upload — ver MediaService::upload(). */
    public const THUMB_BOX = 400;

    /**
     * Formatos com canal alpha real (transparência por pixel) — recebem
     * canvas truecolor transparente antes do resample. GIF NÃO entra
     * aqui: não tem canal alpha, só um único índice de cor da paleta
     * marcado como transparente. Gravar um GIF direto de um canvas com
     * alfa, como se o formato tivesse alpha de verdade, perde a
     * transparência — ver `prepGifCanvas()` e `sealGifTransparency()`.
     */
    private const TRUE_ALPHA_TYPES = [IMAGETYPE_PNG, IMAGETYPE_WEBP];

    /**
     * Pixel truecolor "totalmente transparente" do GD: preto com alfa 127
     * (o valor de `imagecolorallocatealpha($im, 0, 0, 0, 127)`). É o
     * preenchimento do canvas de GIF e o que continua nos pixels cujas
     * fontes são todas transparentes — ver `prepGifCanvas()`.
     */
    private const GIF_CLEAR = 0x7F000000;

    /** Até onde `roomFor()` sobe o memory_limit: cabe uma foto de uns 50 MP. */
    private const MEMORY_CAP = 256 * 1024 * 1024;

    /**
     * Calcula o retângulo de origem + tamanho de destino para
     * `imagecopyresampled($dst, $src, 0, 0, srcX, srcY, dstW, dstH, srcW, srcH)`.
     * Pura: só matemática, nenhum I/O.
     *
     * Regras:
     * - Só uma dimensão da caixa setada: escala proporcional só por ela;
     *   o `$fit` não importa (inclusive 'crop', que sem as duas dimensões
     *   vira "essa dimensão + aspecto", sem corte — o validador do schema
     *   avisa sobre isso, ver Task 3).
     * - `contain`: cabe inteira dentro da caixa (ratio = min das duas razões).
     * - `cover`: cobre a caixa inteira, um lado pode exceder (ratio = max).
     * - `crop`: corta o centro da fonte no aspecto da caixa, depois escala
     *   pra caixa exata — sem upscale (se a região cortada já for menor
     *   que a caixa, sai no tamanho nativo da região).
     * - Nenhum modo faz upscale: o ratio é sempre limitado a 1.0.
     * - `$fit` desconhecido cai no mesmo caminho de `contain` — função
     *   pura nunca lança por causa de um valor de `$fit` inválido; quem
     *   garante `contain|cover|crop` é a validação de schema (Task 3).
     *
     * @return array{dstW:int,dstH:int,srcX:int,srcY:int,srcW:int,srcH:int}
     */
    public static function targetGeometry(int $srcW, int $srcH, ?int $boxW, ?int $boxH, string $fit): array
    {
        if ($boxW === null && $boxH === null) {
            // Sem caixa nenhuma: nada a fazer, devolve a fonte inteira.
            return self::scaled($srcW, $srcH, 1.0);
        }

        if ($boxH === null) {
            return self::scaled($srcW, $srcH, min(1.0, $boxW / $srcW));
        }
        if ($boxW === null) {
            return self::scaled($srcW, $srcH, min(1.0, $boxH / $srcH));
        }

        return match ($fit) {
            'cover' => self::scaled($srcW, $srcH, min(1.0, max($boxW / $srcW, $boxH / $srcH))),
            'crop' => self::cropGeometry($srcW, $srcH, $boxW, $boxH),
            default => self::scaled($srcW, $srcH, min(1.0, min($boxW / $srcW, $boxH / $srcH))), // 'contain'
        };
    }

    /** Escala a fonte inteira (sem cortar) por `$r`, já limitado a 1.0 pelo chamador. */
    private static function scaled(int $srcW, int $srcH, float $r): array
    {
        return [
            'dstW' => (int) round($srcW * $r),
            'dstH' => (int) round($srcH * $r),
            'srcX' => 0,
            'srcY' => 0,
            'srcW' => $srcW,
            'srcH' => $srcH,
        ];
    }

    /** Center-crop no aspecto da caixa, depois escala pra caixa (sem upscale). */
    private static function cropGeometry(int $srcW, int $srcH, int $boxW, int $boxH): array
    {
        $cropAspect = $boxW / $boxH;
        $srcAspect = $srcW / $srcH;

        if ($srcAspect > $cropAspect) {
            // Fonte mais "larga" que a caixa: corta as laterais.
            $cW = (int) round($srcH * $cropAspect);
            $cH = $srcH;
        } else {
            // Fonte mais "alta" (ou mesmo aspecto): corta topo/base.
            $cW = $srcW;
            $cH = (int) round($srcW / $cropAspect);
        }

        $srcX = intdiv($srcW - $cW, 2);
        $srcY = intdiv($srcH - $cH, 2);

        if ($cW >= $boxW) {
            $dstW = $boxW;
            $dstH = $boxH;
        } else {
            // Região cortada já é menor que a caixa — sai no tamanho
            // nativo da região (downscale-only, nunca upscale).
            $dstW = $cW;
            $dstH = $cH;
        }

        return ['dstW' => $dstW, 'dstH' => $dstH, 'srcX' => $srcX, 'srcY' => $srcY, 'srcW' => $cW, 'srcH' => $cH];
    }

    /**
     * Gera uma variante em `$destPath` a partir de `$srcPath`, criando o
     * diretório de destino se preciso. Preserva o formato de saída (mesmo
     * tipo da origem). Transparência por formato:
     * - PNG/WebP: canal alpha real, por pixel — preservado com fidelidade
     *   total (canvas truecolor transparente antes do resample).
     * - GIF: só tem um único índice de cor marcado como transparente (sem
     *   canal alpha). Quando a origem tem esse índice, o resultado
     *   continua transparente onde a origem era. Quem decide é o que era
     *   transparente na origem, nunca a cor do pixel: conteúdo opaco com
     *   a mesma RGB do índice transparente continua opaco. Na borda entre
     *   região transparente e opaca, o pixel que mistura as duas sai
     *   opaco, na cor do conteúdo — GIF não tem alfa parcial. GIF sem
     *   transparência sai opaco, sem surpresa. Ver `prepGifCanvas()` e
     *   `sealGifTransparency()`. GIF animado não gera variante (devolve
     *   `false`, sem tocar no destino): o GD só grava um quadro, então o
     *   original segue servindo, com a animação.
     * - JPEG: não tem conceito de transparência — canvas opaco comum. A
     *   foto gravada deitada, com a marca EXIF que manda girar, sai em pé.
     *
     * Nunca lança — qualquer falha (GD ausente, origem ilegível, tipo não
     * suportado, escrita malsucedida) devolve `false`.
     */
    public static function generate(string $srcPath, string $destPath, ?int $boxW, ?int $boxH, string $fit): bool
    {
        if (!self::gdAvailable()) {
            return false;
        }

        try {
            return self::doGenerate($srcPath, $destPath, $boxW, $boxH, $fit);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function doGenerate(string $srcPath, string $destPath, ?int $boxW, ?int $boxH, string $fit): bool
    {
        $info = @getimagesize($srcPath);
        if (!is_array($info) || $info[0] < 1 || $info[1] < 1) {
            return false;
        }
        [$srcW, $srcH, $type] = $info;
        $type = (int) $type;

        // O GD só lê o primeiro quadro: a variante sairia parada.
        if ($type === IMAGETYPE_GIF && self::isAnimatedGif($srcPath)) {
            return false;
        }

        // Foto deitada (5 a 8): a caixa deita junto, e no fim só o resultado,
        // que é pequeno, é girado.
        $orientation = $type === IMAGETYPE_JPEG ? self::orientation($srcPath) : 1;
        if ($orientation >= 5) {
            [$boxW, $boxH] = [$boxH, $boxW];
        }

        $geom = self::targetGeometry((int) $srcW, (int) $srcH, $boxW, $boxH, $fit);
        if ($geom['dstW'] < 1 || $geom['dstH'] < 1) {
            return false;
        }

        // 4 bytes por pixel; o PNG é lido inteiro numa segunda cópia.
        $bytes = $srcW * $srcH * ($type === IMAGETYPE_PNG ? 8 : 4) + $geom['dstW'] * $geom['dstH'] * 8;
        if (!self::roomFor($bytes)) {
            return false;
        }

        $src = self::loadImage($srcPath, $type);
        if ($src === false) {
            return false;
        }

        $dst = @imagecreatetruecolor($geom['dstW'], $geom['dstH']);
        if ($dst === false) {
            return false;
        }

        if (in_array($type, self::TRUE_ALPHA_TYPES, true)) {
            self::prepTrueAlphaCanvas($dst);
        } elseif ($type === IMAGETYPE_GIF) {
            self::prepGifCanvas($src, $dst);
        }
        // JPEG (e qualquer outro tipo aceito no futuro): canvas opaco
        // comum, sem preparo — não existe conceito de transparência.

        $resampled = imagecopyresampled(
            $dst,
            $src,
            0,
            0,
            $geom['srcX'],
            $geom['srcY'],
            $geom['dstW'],
            $geom['dstH'],
            $geom['srcW'],
            $geom['srcH']
        );
        if (!$resampled) {
            return false;
        }

        if ($type === IMAGETYPE_GIF) {
            $dst = self::sealGifTransparency($src, $dst);
            if ($dst === false) {
                return false;
            }
        }

        // imagerotate() gira no sentido anti-horário.
        $angle = [3 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $dst = imagerotate($dst, $angle, 0);
            if ($dst === false) {
                return false;
            }
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($dst, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        @mkdir(dirname($destPath), 0775, true);

        // Nota: sem imagedestroy($src)/imagedestroy($dst) — desde o PHP 8.0
        // GdImage é um objeto comum, contado por referência; a função virou
        // no-op e o PHP 8.5 já marca a chamada como deprecated. $src/$dst
        // são liberados sozinhos ao sair de escopo (todo `return` acima).
        //
        // Grava ao lado e troca de uma vez: quem só confere se o arquivo
        // existe (VariantService) guardaria para sempre uma imagem cortada
        // no meio por falta de tempo ou de disco.
        $tmpPath = $destPath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (self::saveImage($dst, $tmpPath, $type) && (int) @filesize($tmpPath) > 0 && @rename($tmpPath, $destPath)) {
            return true;
        }
        @unlink($tmpPath);
        return false;
    }

    /**
     * A marca EXIF de um JPEG que diz como mostrar a foto: 1 (como está) a
     * 8; de 5 em diante ela está gravada deitada. Sem marca, ou com o EXIF
     * estragado, 1.
     *
     * Lida à mão porque a extensão exif falta em muita hospedagem.
     */
    public static function orientation(string $path): int
    {
        $head = (string) @file_get_contents($path, false, null, 0, 256 * 1024);
        $number = static function (string $format, string $from, int $at): int {
            $size = ctype_upper($format) ? 4 : 2; // N e V têm 4 bytes; n e v, 2
            $bytes = substr($from, $at, $size);
            return strlen($bytes) === $size ? unpack($format, $bytes)[1] : 0;
        };

        // Os blocos do cabeçalho: FF, tipo, tamanho. O EXIF é o APP1 (E1).
        for ($at = 2; substr($head, $at, 1) === "\xFF" && ($size = $number('n', $head, $at + 2)) >= 2; $at += 2 + $size) {
            if (substr($head, $at + 1, 1) !== "\xE1" || substr($head, $at + 4, 6) !== "Exif\0\0") {
                continue;
            }
            $tiff = substr($head, $at + 10, $size - 8);
            [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
            $list = $number($long, $tiff, 4);
            $count = $number($short, $tiff, $list);
            for ($entry = $list + 2; $count > 0; $count--, $entry += 12) {
                if ($number($short, $tiff, $entry) === 0x0112) {
                    $value = $number($short, $tiff, $entry + 8);
                    return $value >= 1 && $value <= 8 ? $value : 1;
                }
            }
            return 1;
        }
        return 1;
    }

    /**
     * Cabem mais `$bytes` na memória do PHP? Se faltar, tenta subir o limite
     * até MEMORY_CAP.
     *
     * O GD que vem com o PHP gasta dessa memória, e estourá-la não é um erro
     * que se possa tratar: o envio morria no meio, com o arquivo no disco e
     * fora da biblioteca. Sem variante, o original serve.
     */
    private static function roomFor(int $bytes): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $needed = memory_get_usage(true) + $bytes + 4 * 1024 * 1024;
        if ($limit <= 0 || $needed <= $limit) {
            return true;
        }
        return $needed <= self::MEMORY_CAP && @ini_set('memory_limit', (string) $needed) !== false;
    }

    /** PNG/WebP: canal alpha real — canvas truecolor totalmente transparente antes do resample. */
    private static function prepTrueAlphaCanvas(\GdImage $dst): void
    {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefill($dst, 0, 0, $transparent);
    }

    /**
     * GIF com índice transparente: prepara o canvas pra reamostrar COM
     * alfa, pra que a transparência da variante seja decidida pelo que
     * era transparente na origem, e não pela cor do pixel.
     *
     * O arquivo GIF não tem canal alpha — a transparência é um único
     * índice da paleta (`imagecolortransparent`). Mas, ao reamostrar, o
     * GD entrega cada pixel de origem desse índice com alfa 127 e pondera
     * as cores pelo alfa. Num canvas preenchido com `GIF_CLEAR` e com
     * blending LIGADO, isso dá:
     * - pixel de destino cujas fontes são todas transparentes: chega com
     *   alfa 127, vira no-op sobre o preenchimento e continua exatamente
     *   `GIF_CLEAR`;
     * - pixel com alguma fonte opaca: fica com a média só das fontes
     *   opacas (a RGB do índice transparente não entra na conta), com
     *   alfa parcial na borda e zero no miolo.
     *
     * Quem leva isso de volta ao modelo de índice único do GIF é
     * `sealGifTransparency()`, depois do resample.
     *
     * Por que não uma cor-chave opaca no canvas (o que este método já
     * fez): aí "transparente" passa a ser "pixel com a RGB da chave", e
     * conteúdo opaco dessa cor — outro índice da paleta com a mesma RGB,
     * ou uma mistura do resample que caia nela — some junto com o fundo.
     * De quebra, a borda puxava pra RGB da chave, que é arbitrária.
     *
     * Origem sem índice transparente: não faz nada — canvas truecolor
     * opaco comum, igual ao caminho do JPEG.
     */
    private static function prepGifCanvas(\GdImage $src, \GdImage $dst): void
    {
        if (imagecolortransparent($src) < 0) {
            return;
        }

        // Preenche com blending desligado (grava o valor bruto, com o
        // alfa) e religa pro resample.
        imagealphablending($dst, false);
        imagefill($dst, 0, 0, self::GIF_CLEAR);
        imagealphablending($dst, true);
    }

    /**
     * GIF, depois do resample: devolve um canvas em que todo pixel é ou a
     * cor-chave com ALFA 127 (transparente) ou totalmente opaco — o que
     * os dois quantizadores do libgd convertem pro mesmo GIF.
     *
     * Por quê: `imagegif()` converte o truecolor em paleta por dentro, e
     * quem decide o índice transparente é o quantizador — que muda
     * conforme o build:
     * - quantizador clássico (libgd sem libimagequant — ex.: o do
     *   Homebrew): compara o pixel inteiro com a cor registrada em
     *   `imagecolortransparent()`;
     * - libimagequant (libgd do Debian/Ubuntu, pacote `php-gd`): ignora a
     *   cor registrada e só enxerga o alfa de cada pixel. Com cor-chave
     *   opaca no canvas, o GIF saía SEM índice transparente — fundo
     *   transparente virava cor sólida.
     * Pixel com a cor registrada E alfa 127 satisfaz os dois; e sem alfa
     * parcial em lugar nenhum, não sobra nada que cada um trate de um
     * jeito.
     *
     * A conversão é um `imagecopymerge()` a 100%, sem laço por pixel em
     * PHP: ele pula os pixels iguais à cor transparente da origem (aqui
     * `GIF_CLEAR`, os que `prepGifCanvas()` deixou intocados) e copia
     * todos os outros só com a RGB, descartando o alfa. O canvas novo
     * nasce inteiro na cor-chave — a RGB do índice transparente da
     * origem, com alfa 127 — e recebe por cima só o conteúdo.
     *
     * Origem sem índice transparente: o canvas volta intocado.
     *
     * @return \GdImage|false
     */
    private static function sealGifTransparency(\GdImage $src, \GdImage $dst): \GdImage|false
    {
        $ti = imagecolortransparent($src);
        if ($ti < 0) {
            return $dst;
        }

        $w = imagesx($dst);
        $h = imagesy($dst);
        $out = @imagecreatetruecolor($w, $h);
        if ($out === false) {
            return false;
        }

        // Blending desligado: o preenchimento e a cópia gravam o valor
        // bruto, em vez de compor sobre o que já está lá.
        imagealphablending($out, false);
        $rgb = imagecolorsforindex($src, $ti);
        $key = imagecolorallocatealpha($out, $rgb['red'], $rgb['green'], $rgb['blue'], 127);
        imagefill($out, 0, 0, $key);
        imagecolortransparent($out, $key);

        imagecolortransparent($dst, self::GIF_CLEAR);

        return imagecopymerge($out, $dst, 0, 0, 0, 0, $w, $h, 100) ? $out : false;
    }

    /**
     * O GIF tem mais de um quadro? Percorre os blocos do arquivo (sem
     * procurar bytes soltos, que também aparecem em comentários e nos
     * dados da imagem) e para no segundo quadro. Arquivo cortado ou
     * malformado conta só os quadros achados até ali; o que não é GIF
     * devolve `false`.
     */
    public static function isAnimatedGif(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }

        try {
            $header = (string) fread($fh, 13);
            if (strlen($header) < 13 || !str_starts_with($header, 'GIF8')) {
                return false;
            }
            self::skipGifPalette($fh, ord($header[10]));

            $frames = 0;
            while (true) {
                switch (fgetc($fh)) {
                    case "\x2C": // imagem: descritor, paleta local, dados
                        if (++$frames > 1) {
                            return true;
                        }
                        $descriptor = (string) fread($fh, 9);
                        if (strlen($descriptor) < 9) {
                            return false;
                        }
                        self::skipGifPalette($fh, ord($descriptor[8]));
                        fgetc($fh); // tamanho inicial do código LZW
                        break;
                    case "\x21": // extensão: rótulo e dados
                        fgetc($fh);
                        break;
                    default: // fim do GIF, do arquivo, ou bloco desconhecido
                        return false;
                }

                // Sub-blocos de dados: um byte de tamanho cada, até o zero.
                while (($size = fgetc($fh)) !== false && $size !== "\x00") {
                    fseek($fh, ord($size), SEEK_CUR);
                }
            }
        } finally {
            fclose($fh);
        }
    }

    /**
     * Pula a paleta que vem depois de um descritor, se os flags disserem que há uma.
     *
     * @param resource $fh
     */
    private static function skipGifPalette($fh, int $flags): void
    {
        if (($flags & 0x80) !== 0) {
            fseek($fh, 3 * (2 << ($flags & 0x07)), SEEK_CUR);
        }
    }

    /** @return \GdImage|false */
    private static function loadImage(string $path, int $type): \GdImage|false
    {
        return match ($type) {
            IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
            IMAGETYPE_PNG => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
            IMAGETYPE_GIF => function_exists('imagecreatefromgif') ? @imagecreatefromgif($path) : false,
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false, // tipo não suportado (ex.: bmp) — mesma whitelist da MediaService.
        };
    }

    private static function saveImage(\GdImage $image, string $destPath, int $type): bool
    {
        return match ($type) {
            IMAGETYPE_JPEG => (bool) @imagejpeg($image, $destPath, 85),
            IMAGETYPE_PNG => (bool) @imagepng($image, $destPath, 9),
            IMAGETYPE_GIF => (bool) @imagegif($image, $destPath),
            IMAGETYPE_WEBP => function_exists('imagewebp') ? (bool) @imagewebp($image, $destPath, 85) : false,
            default => false,
        };
    }

    /** Caminho absoluto em disco: `"$uploadsPath/_variants/$variant/$filename"`. */
    public static function variantPath(string $uploadsPath, string $variant, string $filename): string
    {
        return $uploadsPath . '/_variants/' . $variant . '/' . $filename;
    }

    /** Caminho relativo à pasta de uploads (pra montar URL pública): `"_variants/$variant/$filename"`. */
    public static function variantRelPath(string $variant, string $filename): string
    {
        return '_variants/' . $variant . '/' . $filename;
    }

    public static function gdAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor');
    }
}
