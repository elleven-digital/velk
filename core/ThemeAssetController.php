<?php

declare(strict_types=1);

namespace Velk;

/**
 * Arquivos de `/theme/...` quando não é o servidor web que os entrega: o
 * `bin/velk serve` e servidores sem as regras de `.htaccess.example` ou
 * `nginx.conf.example`.
 */
final class ThemeAssetController
{
    private const MAX_AGE = 86400;

    /**
     * O que não é do visitante: pasta ou arquivo oculto, PHP (com qualquer
     * nome que o editor ou o FTP deixem: `functions.php~`, `.php.old`),
     * configuração, dump e log. A mesma lista está em `.htaccess.example` e
     * `nginx.conf.example`; aqui o .json fica de fora (uma animação do tema),
     * menos o site.json.
     */
    private const PRIVATE_FILE = '#(^|/)\.|~$|\.(env|lock|md|log|ini|sql|bak|old|save|tmp|swp|orig|rej|dist|yaml|yml|toml|sh|inc|php\d*|phtml|phps|phar|example)$|\.(php|sql)\.[^/]*$#i';

    public function serve(Request $request, array $params): Response
    {
        $path = (string) ($params['path'] ?? '');
        if ($path === '' || str_contains($path, '..')) {
            return Response::notFound('Invalid theme asset path.');
        }

        $themePath = App::instance()->config->path('theme');
        $file = realpath($themePath . '/' . ltrim($path, '/'));
        $themeReal = realpath($themePath);

        if ($file === false || $themeReal === false || !str_starts_with($file, $themeReal . DIRECTORY_SEPARATOR)) {
            return Response::notFound('Theme asset not found.');
        }
        if (!is_file($file)) {
            return Response::notFound('Theme asset not found.');
        }

        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($themeReal) + 1));
        if ($relative === 'site.json' || preg_match(self::PRIVATE_FILE, $relative) === 1) {
            return Response::notFound('Theme asset not found.');
        }

        if ($request->hasVersion(Response::fileTag($file))) {
            return Response::notModified($file, self::MAX_AGE);
        }
        return Response::file($file, self::mimeFor(strtolower(pathinfo($file, PATHINFO_EXTENSION)), $file), self::MAX_AGE);
    }

    private static function mimeFor(string $ext, string $file): string
    {
        $map = [
            'css' => 'text/css; charset=UTF-8',
            'js' => 'application/javascript; charset=UTF-8',
            'json' => 'application/json; charset=UTF-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            'woff2' => 'font/woff2',
            'woff' => 'font/woff',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            'pdf' => 'application/pdf',
            'mp4' => 'video/mp4',
        ];
        if (isset($map[$ext])) {
            return $map[$ext];
        }
        if (function_exists('mime_content_type')) {
            $detected = mime_content_type($file);
            if (is_string($detected) && $detected !== '') {
                return $detected;
            }
        }
        return 'application/octet-stream';
    }
}
