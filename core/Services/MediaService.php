<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\App;
use Velk\Models\Media;

final class MediaService
{
    /** mime → extension (only mimes in this map are accepted) */
    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf',
        // Vídeo
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        // Áudio (finfo varia entre audio/x-* e audio/* conforme a versão)
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/ogg' => 'ogg',
        'application/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        // Documentos Office (contêiner zip; ver promoteZipMime)
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        // Compactados
        'application/zip' => 'zip',
    ];

    /**
     * Process a $_FILES entry, validate, persist file + DB row.
     *
     * A global `thumb` variant (see ImageVariantService::THUMB_BOX) is
     * generated right after save, for resizable raster images only
     * (jpeg/png/gif/webp — never SVG). Generation is best-effort and
     * non-fatal: missing GD or any failure just skips the thumb, it never
     * fails the upload. The full-size original is still always served
     * as-is regardless; per-field named variants are handled separately —
     * generated at content-save time by VariantService, with the
     * `media:variants` CLI available to backfill existing media.
     */
    public function upload(array $uploaded): Media
    {
        $error = (int) ($uploaded['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(self::uploadErrorMessage($error));
        }

        $size = (int) ($uploaded['size'] ?? 0);
        if ($size <= 0) {
            throw new \RuntimeException(__raw('media.error_empty'));
        }

        $tmp = (string) ($uploaded['tmp_name'] ?? '');
        if ($tmp === '' || (!is_uploaded_file($tmp) && !is_file($tmp))) {
            throw new \RuntimeException(__raw('media.error_invalid'));
        }

        $mime = self::detectMime($tmp, (string) ($uploaded['name'] ?? 'arquivo'));
        if ($mime === null || !isset(self::ALLOWED_MIMES[$mime])) {
            // When detection fails, surface what each layer saw — this is
            // far more useful than "desconhecido" for diagnosing weird files
            // (HEIC from iPhones, PSD, corrupted images, etc.). The file is
            // already rejected, so there's no information leak.
            $diag = self::diagnoseMime($tmp);
            throw new \RuntimeException(__raw('media.error_type', ['type' => $diag['summary'], 'bytes' => $diag['hex']]));
        }

        // Limite por categoria — o mime precisa vir antes pra saber qual vale.
        $maxSize = self::maxSizeFor($mime);
        if ($size > $maxSize) {
            throw new MediaTooLargeException(__raw('media.error_too_large', [
                'limit' => (string) (int) round($maxSize / 1024 / 1024),
                'category' => match (\Velk\Models\Media::categoryOf($mime)) {
                    'image' => __raw('media.category_image'),
                    'video' => __raw('media.category_video'),
                    'audio' => __raw('media.category_audio'),
                    'archive' => __raw('media.category_archive'),
                    default => __raw('media.category_document'),
                },
            ]));
        }

        // Um script pode mandar o nome fora do UTF-8, ou maior que a coluna:
        // o MySQL recusaria a gravação.
        $originalName = mb_substr(mb_scrub((string) ($uploaded['name'] ?? 'arquivo'), 'UTF-8'), 0, 500);
        $ext = self::ALLOWED_MIMES[$mime];

        $base = preg_replace('/\.[^.]+$/', '', $originalName) ?? $originalName;
        // 200: com o "-1" do nome repetido e a extensão, cabe no limite do disco.
        $base = rtrim(substr(\slugify($base), 0, 200), '-');

        $uploadsPath = App::instance()->config->path('uploads');
        if (!is_dir($uploadsPath)) {
            @mkdir($uploadsPath, 0775, true);
            @chmod($uploadsPath, 0775);
        }
        $filename = $this->uniqueFilename($base . '.' . $ext);
        $destPath = $uploadsPath . '/' . $filename;
        $thumbPath = ImageVariantService::variantPath($uploadsPath, 'thumb', $filename);

        try {
            if (!(is_uploaded_file($tmp) ? move_uploaded_file($tmp, $destPath) : copy($tmp, $destPath))) {
                throw new \RuntimeException(__raw('media.error_save'));
            }

            // Sanitize SVG before any reference reaches the DB.
            //
            // SVG files served with Content-Type: image/svg+xml render as
            // active content in the browser — any <script>, on* event
            // handler, or javascript: URI inside would execute in the site's
            // origin (stored XSS). We strip dangerous elements/attributes
            // server-side so the file on disk is safe to serve. If the SVG
            // can't be parsed (broken XML, malicious payload disguised as
            // SVG), the upload is rejected entirely.
            if ($mime === 'image/svg+xml' && !$this->sanitizeSvg($destPath)) {
                throw new \RuntimeException(__raw('media.error_svg'));
            }

            $width = null;
            $height = null;
            if (str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml') {
                $info = @getimagesize($destPath);
                if (is_array($info)) {
                    [$width, $height] = [(int) $info[0], (int) $info[1]];
                    // Foto gravada deitada: vale a medida de como ela aparece.
                    if ($mime === 'image/jpeg' && ImageVariantService::orientation($destPath) >= 5) {
                        [$width, $height] = [$height, $width];
                    }
                }

                // Thumb global best-effort pra prévia pequena no admin. Nunca
                // derruba o upload: sem GD, ou se não der, o original serve.
                ImageVariantService::generate($destPath, $thumbPath, ImageVariantService::THUMB_BOX, ImageVariantService::THUMB_BOX, 'contain');
            }

            return Media::create([
                'filename' => $filename,
                'original_name' => $originalName,
                'mime' => $mime,
                'size' => $size,
                'width' => $width,
                'height' => $height,
            ]);
        } catch (\Throwable $e) {
            // Sem registro na biblioteca, o arquivo ficaria perdido no disco.
            @unlink($destPath);
            @unlink($thumbPath);
            throw $e;
        }
    }

    /**
     * Grava o alt da mídia. O alt padrão sempre é gravado (vazio vira NULL);
     * `$altTranslations` é o mapa completo por idioma que substitui o atual
     * (idioma vazio sai), e null não mexe nele. Devolve a mídia recarregada.
     *
     * @param array<string,mixed>|null $altTranslations
     */
    public function setAlt(Media $media, ?string $alt, ?array $altTranslations): Media
    {
        // Valida tudo antes de gravar qualquer coisa. alt é VARCHAR(500).
        $alt = TextRules::text('alt', $alt, 500);
        $translations = $altTranslations === null
            ? null
            : TextRules::translations('alt_translations', $altTranslations);

        // As duas gravações valem juntas ou nenhuma (nenhum chamador está
        // dentro de outra transação: Database::transaction não é reentrante).
        App::instance()->db->transaction(function ($db) use ($media, $alt, $translations): void {
            $db->update('media', ['alt' => $alt === '' ? null : $alt], ['id' => $media->id]);
            if ($translations !== null) {
                $media->setAltTranslations(array_filter($translations, fn($v) => $v !== null));
            }
        });

        return Media::find($media->id) ?? $media;
    }

    /**
     * Limite de upload (bytes) por categoria de mídia. O teto REAL de um
     * upload ainda é o menor entre isto e upload_max_filesize/post_max_size
     * do PHP — esses são config de servidor e ficam fora do alcance da app.
     */
    public static function maxSizeMap(): array
    {
        return [
            'image' => 25 * 1024 * 1024,
            'document' => 25 * 1024 * 1024,
            'audio' => 50 * 1024 * 1024,
            'archive' => 100 * 1024 * 1024,
            'video' => 200 * 1024 * 1024,
        ];
    }

    public static function maxSizeFor(string $mime): int
    {
        return self::maxSizeMap()[\Velk\Models\Media::categoryOf($mime)] ?? 25 * 1024 * 1024;
    }

    /**
     * docx/xlsx/pptx são zips; quando a detecção só enxerga o contêiner
     * (application/zip), a extensão do NOME ORIGINAL desempata entre os
     * subtipos de zip permitidos. Nunca destrava tipos fora do zip real —
     * o pior caso é um zip renomeado, que segue sendo um zip inofensivo.
     * Pura — testável sem arquivos.
     */
    public static function promoteZipMime(string $mime, string $originalName): string
    {
        if ($mime !== 'application/zip') {
            return $mime;
        }
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        return match ($ext) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            default => 'application/zip',
        };
    }

    public function delete(Media $media): void
    {
        $uploadsPath = App::instance()->config->path('uploads');

        $original = $uploadsPath . '/' . $media->filename;
        if (is_file($original)) {
            @unlink($original);
        }

        // Remove as variantes geradas (thumb + variantes de campo) desta imagem.
        foreach (glob($uploadsPath . '/_variants/*/' . $media->filename) ?: [] as $variantFile) {
            @unlink($variantFile);
        }

        App::instance()->db->delete('media', ['id' => $media->id]);
    }

    /**
     * Sanitize an SVG file in place. Removes scripts, event handlers,
     * external resource references and other vectors that could turn an
     * uploaded SVG into a stored XSS when rendered in the browser.
     *
     * Returns false if the file can't be parsed as XML, in which case
     * the caller should reject the upload. Returns true after the file
     * has been overwritten with the sanitized version.
     */
    private function sanitizeSvg(string $path): bool
    {
        $content = @file_get_contents($path);
        if (!is_string($content) || $content === '') {
            return false;
        }
        $sanitized = self::sanitizeSvgMarkup($content);
        if ($sanitized === null) {
            return false;
        }
        return @file_put_contents($path, $sanitized) !== false;
    }

    /**
     * Sanitiza markup SVG e devolve a versão segura, ou null se o conteúdo
     * não parsear como XML (o chamador deve rejeitar o upload). Puro — sem
     * I/O, testável isolado.
     *
     * Remove elementos perigosos (case-insensitive — nomes de elemento SVG
     * são case-sensitive no XML, mas viram case-insensitive quando um tema
     * faz INLINE do SVG num documento HTML, onde <SCRIPT> executa), qualquer
     * handler on*, href/xlink:href que is_safe_url() recusa (a exceção é a
     * foto embutida num <image>), animação que troca o href, e style com
     * expression()/javascript:/behavior:. `<style>` só cai com um padrão
     * perigoso dentro. XXE fica fechado: LIBXML_NONET e SEM LIBXML_NOENT; o
     * DOCTYPE e as instruções de processamento (`<?xml-stylesheet`, `<?php`)
     * são removidos.
     */
    public static function sanitizeSvgMarkup(string $content): ?string
    {
        if ($content === '') {
            return null;
        }

        $previousErrors = libxml_use_internal_errors(true);

        $dom = new \DOMDocument();
        // LIBXML_NONET impede fetch de recursos externos no parse; NÃO passamos
        // LIBXML_NOENT, então entidades internas ficam sem expandir (XXE/DoS).
        $loaded = $dom->loadXML($content, LIBXML_NONET);

        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);

        if (!$loaded) {
            return null;
        }

        // 0. Remove o DOCTYPE inteiro — um DOCTYPE com entidades externas
        //    (`<!ENTITY xxe SYSTEM "file://...">`) é vetor mesmo sem expansão.
        if ($dom->doctype !== null) {
            $dom->removeChild($dom->doctype);
        }
        $xpath = new \DOMXPath($dom);
        foreach ($xpath->query('//processing-instruction()') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        // 1. Remove elementos perigosos independentemente de atributos.
        //    `foreignObject` embute HTML arbitrário. A comparação é
        //    case-INSENSITIVE via translate(): local-name() é case-SENSITIVE,
        //    então sem isso <SCRIPT> escaparia. `<style>` NÃO entra aqui — é
        //    preservado (SVGs de design tools trazem CSS interno legítimo) e
        //    só cai fora se o conteúdo tiver padrão perigoso (passo 1b).
        $dangerousTags = [
            'script', 'foreignobject', 'iframe', 'object', 'embed',
            'handler', 'listener', 'set',
        ];
        $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $lower = 'abcdefghijklmnopqrstuvwxyz';
        foreach ($dangerousTags as $tag) {
            $q = "//*[translate(local-name(),'{$upper}','{$lower}')='{$tag}']";
            foreach ($xpath->query($q) ?: [] as $node) {
                if ($node->parentNode !== null) {
                    $node->parentNode->removeChild($node);
                }
            }
        }
        // Uma animação pode escrever no href do elemento onde está — e o valor
        // dela não passa pela checagem do href, abaixo. As outras (opacidade,
        // transformação) são desenho e ficam.
        $animations = "//*[starts-with(translate(local-name(),'{$upper}','{$lower}'),'animate')]";
        foreach ($xpath->query($animations) ?: [] as $node) {
            $target = '';
            foreach ($node->attributes as $attr) {
                if (strtolower($attr->name) === 'attributename') {
                    $target = strtolower(trim($attr->value));
                }
            }
            if ($target === 'href' || str_ends_with($target, ':href')) {
                $node->parentNode?->removeChild($node);
            }
        }

        // 1b. `<style>` fica preservado (CSS legítimo de ícones exportados de
        //     Figma/Illustrator: fill/stroke/…), MAS é removido inteiro se o
        //     conteúdo tiver um vetor conhecido — javascript:/vbscript:/
        //     expression()/behavior:/-moz-binding/@import (fetch externo).
        //     Declarações comuns não casam nada e sobrevivem intactas.
        $cssDanger = ['javascript:', 'vbscript:', 'expression(', 'behavior:', '-moz-binding', '@import'];
        $styleQ = "//*[translate(local-name(),'{$upper}','{$lower}')='style']";
        foreach ($xpath->query($styleQ) ?: [] as $styleEl) {
            $css = self::plainCss($styleEl->textContent);
            foreach ($cssDanger as $needle) {
                if (str_contains($css, $needle)) {
                    if ($styleEl->parentNode !== null) {
                        $styleEl->parentNode->removeChild($styleEl);
                    }
                    break;
                }
            }
        }

        // 2. Percorre os elementos restantes e remove atributos perigosos.
        foreach ($xpath->query('//*') ?: [] as $element) {
            if (!$element instanceof \DOMElement) continue;

            // Snapshot da lista (modificar durante a iteração é UB no DOM).
            $attrs = [];
            foreach ($element->attributes as $attr) {
                $attrs[] = $attr;
            }

            foreach ($attrs as $attr) {
                $localName = strtolower($attr->localName ?? $attr->name);
                $value = trim($attr->value);

                $strip = false;

                // 2a. Qualquer handler de evento (onclick, onload, …).
                if (str_starts_with($localName, 'on')) {
                    $strip = true;
                }

                // 2b. href/xlink:href com esquema de execução de código. A foto
                //     embutida é como o Figma e o Illustrator exportam um
                //     desenho com imagem dentro: num <image> ela só é desenhada.
                if (in_array($localName, ['href', 'xlink:href'], true) && !is_safe_url($value)) {
                    $strip = strtolower($element->localName) !== 'image'
                        || preg_match('#^data:image/(png|jpe?g|gif|webp)[;,]#i', $value) !== 1;
                }

                // 2c. atributo style com padrões de execução de código.
                if ($localName === 'style') {
                    $css = self::plainCss($value);
                    if (
                        str_contains($css, 'javascript:')
                        || str_contains($css, 'expression(')
                        || str_contains($css, 'behavior:')
                    ) {
                        $strip = true;
                    }
                }

                if ($strip) {
                    if ($attr->namespaceURI !== null && $attr->namespaceURI !== '') {
                        $element->removeAttributeNS($attr->namespaceURI, $attr->localName);
                    } else {
                        $element->removeAttribute($attr->name);
                    }
                }
            }
        }

        // 3. Regrava. saveXML() devolve false em falha (muito raro).
        $sanitized = $dom->saveXML();
        return is_string($sanitized) && $sanitized !== '' ? $sanitized : null;
    }

    /**
     * O CSS em minúsculas e com os códigos (`\69` = i) trocados pelas letras,
     * como o navegador o lê: sem isso "@\69mport" passaria pela busca.
     */
    private static function plainCss(string $css): string
    {
        $plain = preg_replace_callback(
            '/\\\\([0-9a-f]{1,6})\s?/i',
            static fn(array $m): string => (string) mb_chr((int) hexdec($m[1]), 'UTF-8'),
            $css
        );
        return strtolower((string) $plain);
    }

    /**
     * Um nome livre na pasta de uploads, já reservado com um arquivo vazio:
     * o iPhone chama toda foto de "image.jpg", e dois envios ao mesmo tempo
     * escolhiam o mesmo nome, um por cima do outro.
     */
    private function uniqueFilename(string $name): string
    {
        $uploadsPath = App::instance()->config->path('uploads');
        $info = pathinfo($name);
        for ($i = 0; ; $i++) {
            $candidate = $i === 0 ? $name : $info['filename'] . '-' . $i . '.' . ($info['extension'] ?? '');
            $path = $uploadsPath . '/' . $candidate;
            if (file_exists($path)) {
                continue;
            }
            $handle = @fopen($path, 'x'); // só cria se ninguém criou antes
            if ($handle !== false) {
                fclose($handle);
                return $candidate;
            }
            clearstatcache(true, $path);
            if (!file_exists($path)) {
                throw new \RuntimeException(__raw('media.error_save'));
            }
        }
    }

    /**
     * Mime real do arquivo: detecção em camadas (ver detectMimeRaw) +
     * promoção zip→OOXML pela extensão do nome original (promoteZipMime).
     *
     * Public: reaproveitado por Velk\Services\FormUploadService (campos de
     * arquivo em formulários públicos) para não duplicar a detecção de MIME
     * aqui implementada. Comportamento inalterado — só a visibilidade.
     */
    public static function detectMime(string $path, string $originalName): ?string
    {
        $mime = self::detectMimeRaw($path);
        return $mime === null ? null : self::promoteZipMime($mime, $originalName);
    }

    /**
     * Detect a file's real MIME type via three layers, in order:
     *   1. `getimagesize()` — gold standard for images, parses real header.
     *   2. Magic-byte sniffing — catches PNG/JPEG/GIF/WebP/PDF/SVG even when
     *      finfo's database is broken.
     *   3. `finfo` extension — last resort.
     *
     * Returns null when nothing recognizes it. The browser-supplied mime type
     * is never trusted (it's user-controlled).
     */
    private static function detectMimeRaw(string $path): ?string
    {
        // 1. getimagesize — works reliably for raster images.
        $info = @getimagesize($path);
        if (is_array($info) && !empty($info['mime'])) {
            return (string) $info['mime'];
        }

        // 2. Magic bytes / signature sniffing.
        $sig = self::sniffMagic($path);
        if ($sig !== null) {
            return $sig;
        }

        // 3. finfo (may return 'text/plain' or 'application/octet-stream' on
        //    some PHP versions for valid binary files; we treat those as
        //    unrecognized).
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = @$finfo->file($path);
            if (is_string($detected) && $detected !== ''
                && !in_array($detected, ['text/plain', 'application/octet-stream'], true)) {
                return $detected;
            }
        }

        return null;
    }

    public static function sniffMagic(string $path): ?string
    {
        $head = @file_get_contents($path, false, null, 0, 32);
        if (!is_string($head) || strlen($head) < 4) {
            return null;
        }

        // PNG
        if (str_starts_with($head, "\x89PNG\r\n\x1a\n")) return 'image/png';
        // JPEG
        if (str_starts_with($head, "\xFF\xD8\xFF"))     return 'image/jpeg';
        // GIF
        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) return 'image/gif';
        // Contêiner RIFF — tipo no offset 8 (WebP imagem, WAVE áudio)
        if (str_starts_with($head, 'RIFF')) {
            $riffType = substr($head, 8, 4);
            if ($riffType === 'WEBP') return 'image/webp';
            if ($riffType === 'WAVE') return 'audio/wav';
        }
        // PDF
        if (str_starts_with($head, '%PDF-')) return 'application/pdf';
        // BMP
        if (str_starts_with($head, 'BM')) return 'image/bmp';
        // ICO
        if (str_starts_with($head, "\x00\x00\x01\x00")) return 'image/x-icon';
        // TIFF (little-endian II*\0  or big-endian MM\0*)
        if (str_starts_with($head, "II*\x00") || str_starts_with($head, "MM\x00*")) return 'image/tiff';
        // MP3 — tag ID3 ou frame-sync MPEG
        if (str_starts_with($head, 'ID3')) return 'audio/mpeg';
        $b2 = substr($head, 0, 2);
        if ($b2 === "\xFF\xFB" || $b2 === "\xFF\xF3" || $b2 === "\xFF\xF2") return 'audio/mpeg';
        // Ogg (áudio)
        if (str_starts_with($head, 'OggS')) return 'audio/ogg';
        // WebM — contêiner EBML; o DocType ("webm") aparece nos primeiros
        // bytes. Matroska (.mkv) usa o mesmo header sem "webm" → segue
        // não-reconhecido (fora da whitelist). Zip (PK) fica de fora daqui
        // de propósito: o finfo distingue docx/xlsx/pptx de zip genérico.
        if (str_starts_with($head, "\x1A\x45\xDF\xA3")) {
            $ebmlHead = @file_get_contents($path, false, null, 0, 4096);
            if (is_string($ebmlHead) && str_contains($ebmlHead, 'webm')) return 'video/webm';
            return null;
        }
        // HEIC / HEIF / AVIF — ISO BMFF: 4-byte big-endian size + 'ftyp' + brand at offset 8
        if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
            $brand = substr($head, 8, 4);
            return match ($brand) {
                'heic', 'heix', 'hevc', 'heim', 'heis', 'heiv', 'mif1', 'msf1' => 'image/heic',
                'avif', 'avis' => 'image/avif',
                'isom', 'iso2', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42',
                'avc1', 'dash', 'mmp4', 'M4V ', 'M4VP' => 'video/mp4',
                'qt  ' => 'video/quicktime',
                'M4A ' => 'audio/mp4',
                // Brand desconhecido: deixa o finfo tentar — o mime final
                // ainda precisa estar na whitelist de qualquer forma.
                default => null,
            };
        }
        // Photoshop PSD
        if (str_starts_with($head, '8BPS')) return 'image/vnd.adobe.photoshop';

        // SVG: <svg ...> or <?xml ... <svg ...>
        $longerHead = @file_get_contents($path, false, null, 0, 2048);
        if (is_string($longerHead)) {
            $trimmed = ltrim($longerHead);
            if (str_starts_with($trimmed, '<svg') ||
                (str_starts_with($trimmed, '<?xml') && str_contains($longerHead, '<svg'))) {
                return 'image/svg+xml';
            }
        }

        return null;
    }

    /**
     * Run all detection methods and report their results, plus the file's
     * first 16 bytes in hex. Used to produce actionable error messages.
     *
     * @return array{summary:string, hex:string}
     */
    private static function diagnoseMime(string $path): array
    {
        $bytes = @file_get_contents($path, false, null, 0, 16) ?: '';
        $size = @filesize($path);

        $img = @getimagesize($path);
        $imgMime = is_array($img) && !empty($img['mime']) ? $img['mime'] : 'fail';

        $magic = self::sniffMagic($path) ?? 'no match';

        $finfoMime = 'fail';
        if (class_exists(\finfo::class)) {
            $f = new \finfo(FILEINFO_MIME_TYPE);
            $detected = @$f->file($path);
            if (is_string($detected) && $detected !== '') {
                $finfoMime = $detected;
            }
        }

        $summary = sprintf(
            'getimagesize=%s, magic=%s, finfo=%s, size=%s',
            $imgMime,
            $magic,
            $finfoMime,
            $size === false ? 'fail' : ($size . ' bytes')
        );

        return [
            'summary' => $summary,
            'hex'     => bin2hex(substr($bytes, 0, 16)),
        ];
    }

    private static function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => __raw('media.error_size'),
            UPLOAD_ERR_PARTIAL => __raw('media.error_partial'),
            UPLOAD_ERR_NO_FILE => __raw('media.error_no_file'),
            UPLOAD_ERR_NO_TMP_DIR => __raw('media.error_no_tmp'),
            UPLOAD_ERR_CANT_WRITE => __raw('media.error_save'),
            UPLOAD_ERR_EXTENSION => __raw('media.error_extension'),
            default => __raw('media.error_unknown'),
        };
    }
}
