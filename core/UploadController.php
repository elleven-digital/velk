<?php

declare(strict_types=1);

namespace Velk;

final class UploadController
{
    private const MAX_AGE = 2592000;

    /**
     * A resposta de um GET/HEAD em /uploads/..., ou null se o pedido é outro.
     * Roda antes do banco e da sessão (App::register()): só pode depender do
     * Config.
     */
    public static function respond(Request $request): ?Response
    {
        if (!$request->isGet() && !$request->isHead()) {
            return null;
        }
        if (!preg_match('#^/uploads/(?P<path>.+)$#', $request->path, $m)) {
            return null;
        }
        return (new self())->serve($request, ['path' => $m['path']]);
    }

    public function serve(Request $request, array $params): Response
    {
        $path = (string) ($params['path'] ?? '');
        if ($path === '' || str_contains($path, '..')) {
            return Response::notFound();
        }

        $uploadsPath = App::instance()->config->path('uploads');

        // Serves both originals and generated variants — variants live
        // under `_variants/<name>/<file>` inside the uploads directory, so
        // the same route and containment check cover both. The path must
        // resolve inside the uploads directory; symlinks pointing outside
        // are blocked via realpath comparison.
        $file = realpath($uploadsPath . '/' . $path);
        $uploadsReal = realpath($uploadsPath);
        if ($file === false || $uploadsReal === false || !str_starts_with($file, $uploadsReal . DIRECTORY_SEPARATOR)) {
            return Response::notFound();
        }
        if (!is_file($file)) {
            return Response::notFound();
        }
        // A biblioteca de mídia nunca grava .php, nem `x.php.jpg`; se um
        // apareceu aqui (FTP, invasão), o fonte dele não é conteúdo público.
        if (preg_match('/\.(?:php\d*|phtml|phps|phar)(?:\.|$)/i', basename($file)) === 1) {
            return Response::notFound();
        }

        return $this->serveFile($request, $file);
    }

    /**
     * Range único "bytes=a-b" | "bytes=a-" | "bytes=-n".
     * null  → sem/ignorável (serve 200 completo — a RFC permite ignorar);
     * array → [start, end] válidos (206);
     * false → sintaticamente ok mas fora do arquivo (416).
     * Pura — testável isolada.
     */
    public static function parseRange(?string $header, int $fileSize): null|array|false
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m)) {
            return null; // lixo, multi-range, unidade desconhecida
        }
        [, $rawStart, $rawEnd] = $m;
        if ($rawStart === '' && $rawEnd === '') {
            return null;
        }

        if ($rawStart === '') {
            // Sufixo: últimos N bytes.
            $n = (int) $rawEnd;
            if ($n <= 0 || $fileSize <= 0) {
                return false;
            }
            return [max(0, $fileSize - $n), $fileSize - 1];
        }

        $start = (int) $rawStart;
        if ($start >= $fileSize) {
            return false;
        }
        $end = $rawEnd === '' ? $fileSize - 1 : (int) $rawEnd;
        if ($end < $start) {
            return null;
        }
        return [$start, min($end, $fileSize - 1)];
    }

    private function serveFile(Request $request, string $file): Response
    {
        if ($request->hasVersion(Response::fileTag($file))) {
            return Response::notModified($file, self::MAX_AGE);
        }

        $mime = function_exists('mime_content_type')
            ? (mime_content_type($file) ?: 'application/octet-stream')
            : 'application/octet-stream';
        $size = (int) filesize($file);

        // Vídeo faz seek, e o Safari exige Range. `If-Range` pede a parte só
        // se o arquivo ainda for o mesmo; mudou, vai inteiro.
        $ifRange = (string) ($request->headers['if-range'] ?? '');
        $range = $ifRange === '' || $ifRange === Response::fileTag($file)
            ? self::parseRange($request->headers['range'] ?? null, $size)
            : null;

        if ($range === false) {
            $res = (new Response())->status(416)->header('Content-Range', "bytes */{$size}");
        } else {
            $res = Response::file($file, $mime, self::MAX_AGE, $range);
            if ($range !== null) {
                $res->status(206)->header('Content-Range', "bytes {$range[0]}-{$range[1]}/{$size}");
            }
        }
        $res->header('Accept-Ranges', 'bytes');

        // SVG é o único upload que o navegador EXECUTA quando aberto direto
        // pela URL: é XML com <script>, handlers e href de esquema. O
        // MediaService sanitiza no upload (DOM, não regex), mas sanitizador
        // de SVG é uma corrida contra vetores novos, e este header é a rede
        // por baixo dela: `sandbox` bloqueia script e dá ao documento uma
        // origem opaca, então mesmo um vetor que escape não alcança cookies
        // nem o DOM do site. Não afeta <img src="..."> — imagem não executa
        // script de qualquer jeito, e CSP de resposta não se aplica a ela.
        if ($mime === 'image/svg+xml') {
            $res->header('Content-Security-Policy', 'sandbox');
        }
        return $res;
    }
}
