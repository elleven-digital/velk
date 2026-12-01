<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\Response;

/** O download de um arquivo enviado com um lead (envio de formulário ou inscrição). */
final class LeadFile
{
    /**
     * A resposta de download do arquivo do campo `$field` das respostas
     * `$data` de um lead (o formato de `LeadFields`). `null` quando o campo
     * não é um arquivo gravado ou o caminho não passa pelo `absolutePath`
     * (o chamador responde 404). O caminho vem sempre da linha gravada.
     *
     * @param array<string,mixed> $data
     */
    public static function response(array $data, string $field): ?Response
    {
        $meta = $data[$field] ?? null;
        if (!is_array($meta) || empty($meta['_file']) || !isset($meta['path'])) {
            return null;
        }

        $abs = FormUploadService::absolutePath((string) $meta['path']);
        if ($abs === null) {
            return null;
        }

        $mime = (string) ($meta['mime'] ?? 'application/octet-stream');
        $originalName = (string) ($meta['name'] ?? basename($abs));
        // CR/LF e aspas fora do nome — evita injeção de header via um nome
        // de arquivo malicioso. filename* (RFC 5987) cobre acentos (comuns
        // em nomes pt-BR, ex. "Currículo.pdf") pros navegadores modernos;
        // filename= plano fica como fallback pros que não leem filename*.
        $safeName = str_replace(['"', "\r", "\n"], '', $originalName);

        return (new Response())
            ->header('Content-Type', $mime)
            ->header(
                'Content-Disposition',
                'attachment; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($originalName)
            )
            ->header('Content-Length', (string) filesize($abs))
            // Conteúdo privado enviado por um visitante anônimo (pode ser
            // PII — currículo, documento) — nunca cacheado por proxy/CDN.
            ->header('Cache-Control', 'private, no-store')
            ->stream(function () use ($abs): void {
                readfile($abs);
            });
    }
}
