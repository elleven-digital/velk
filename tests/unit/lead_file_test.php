<?php

declare(strict_types=1);

use Velk\Services\LeadFile;

/**
 * LeadFile::response: o download de um arquivo de lead. `null` onde o painel
 * responde 404 (campo que não é arquivo, caminho que não resolve).
 */

new \Velk\App(new \Velk\Config(dirname(__DIR__, 2)));

test('LeadFile::response: devolve null para campo ausente, não-arquivo e caminho que não resolve', function () {
    check_same(null, LeadFile::response([], 'anexo'));
    check_same(null, LeadFile::response(['anexo' => 'texto'], 'anexo'));
    check_same(null, LeadFile::response(['anexo' => ['path' => 'x.pdf']], 'anexo'));
    check_same(null, LeadFile::response(['anexo' => ['_file' => true]], 'anexo'));
    check_same(null, LeadFile::response(['anexo' => ['_file' => true, 'path' => '../config/env.php']], 'anexo'));
    check_same(null, LeadFile::response(['anexo' => ['_file' => true, 'path' => 'nao/existe.pdf']], 'anexo'));
});

test('LeadFile::response: arquivo gravado vira download privado com o nome seguro', function () {
    $base = \Velk\App::instance()->config->path('form_uploads');
    $dir = $base . '/lead-file-test';
    @mkdir($dir, 0775, true);
    file_put_contents($dir . '/a.pdf', '%PDF-1.4 x');
    try {
        $r = LeadFile::response(
            ['anexo' => ['_file' => true, 'path' => 'lead-file-test/a.pdf', 'mime' => 'application/pdf', 'name' => "Currículo\"\r\n.pdf"]],
            'anexo'
        );
        check($r !== null, 'esperava uma resposta');
        check_same('application/pdf', $r->getHeader('Content-Type'));
        check_same('10', $r->getHeader('Content-Length'));
        check_same('private, no-store', $r->getHeader('Cache-Control'));
        check_same(
            'attachment; filename="Currículo.pdf"; filename*=UTF-8\'\'' . rawurlencode("Currículo\"\r\n.pdf"),
            $r->getHeader('Content-Disposition')
        );
    } finally {
        @unlink($dir . '/a.pdf');
        @rmdir($dir);
    }
});
