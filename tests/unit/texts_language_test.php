<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Config;
use Velk\Maintenance;
use Velk\Models\FormSubmission;
use Velk\Services\FormLeadEffects;
use Velk\Services\MediaService;
use Velk\Setup;
use Velk\SetupException;

/**
 * Textos que só existiam em português, num CMS com painel em três idiomas:
 * o aviso de contato novo, os erros de envio de mídia, a página de
 * instalação e a de manutenção.
 */

/** O que `$work` devolve para um visitante com este Accept-Language. */
function txl_browser(?string $language, callable $work): string
{
    $before = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
    unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
    if ($language !== null) {
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $language;
    }
    try {
        return (string) $work();
    } finally {
        unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
        if ($before !== null) {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $before;
        }
    }
}

function txl_boot(string $siteLanguage, string $panel = 'en'): Velk\App
{
    $app = sib_boot();
    $app->adminI18n = new \Velk\Admin\I18n(dirname(__DIR__, 2) . '/core/Admin/lang', $panel, 'en');
    $site = new ReflectionProperty(Config::class, 'site');
    $site->setValue($app->config, ['site' => ['name' => 'Joe & Cia'], 'i18n' => ['enabled' => true, 'default' => $siteLanguage]] + $site->getValue($app->config));
    $env = new ReflectionProperty(Config::class, 'env');
    $env->setValue($app->config, ['paths' => ['core' => dirname(__DIR__, 2) . '/core', 'uploads' => sys_get_temp_dir()]] + $env->getValue($app->config));
    return $app;
}

test('aviso de contato: sai no idioma do site, seja qual for o do painel', function () {
    $form = ['label' => 'Contato', 'fields' => [['name' => 'nome', 'label' => 'Nome', 'type' => 'text']]];
    $lead = FormSubmission::fromRow(['id' => 7, 'form_id' => 'contato', 'data' => '{"nome":"Ana"}', 'ip' => '10.0.0.1',
        'referer' => 'https://site.test/x', 'params' => '{"utm_source":"g"}', 'created_at' => '2026-12-30 10:00:00']);
    foreach ([
        'pt-BR' => ['[Joe & Cia] Novo envio em Contato', 'Novo preenchimento', 'Recebido em 30/12/2026 10:00:00', 'Origem', 'Envio automático pelo formulário'],
        'es'    => ['[Joe & Cia] Nuevo envío en Contato', 'Nuevo envío', 'Recibido el 30/12/2026 10:00:00', 'Origen', 'Envío automático del formulario'],
        'en-GB' => ['[Joe & Cia] New submission in Contato', 'New submission', 'Received on 30/12/2026 10:00:00', 'Source', 'Sent automatically by the form'],
        'fr'    => ['[Joe & Cia] New submission in Contato', 'New submission'],
    ] as $language => $texts) {
        $app = txl_boot($language, 'es');
        [$subject, $html] = FormLeadEffects::teamEmail('contato', $form, $lead, ['nome' => 'Ana']);
        check_same(array_shift($texts), $subject, "assunto em {$language}");
        foreach ($texts as $text) {
            check(str_contains($html, $text), "{$language}: {$text}");
        }
        check(str_contains($html, '<html lang="' . (['pt-BR' => 'pt', 'es' => 'es'][$language] ?? 'en') . '"'), $language);
        check_same('es', $app->adminI18n->current(), 'o idioma do painel volta ao que era');
    }
});

test('aviso de contato: um campo de arquivo no assunto vira o nome do arquivo', function () {
    $values = ['nome' => 'Ana', 'cv' => ['_file' => true, 'name' => 'Currículo.pdf', 'path' => 'x/y.pdf'], 'lista' => ['a']];
    check_same('Ana mandou Currículo.pdf ()', FormLeadEffects::interpolate('{{nome}} mandou {{ cv }} ({{lista}})', $values));
    check_same('{{outro}}', FormLeadEffects::interpolate('{{outro}}', $values), 'chave que o formulário não tem');
});

test('mídia: o erro do envio sai no idioma de quem está no painel', function () {
    foreach ([
        'pt' => ['Upload incompleto.', 'O arquivo está vazio.', 'Arquivo muito grande (máximo 25 MB para documentos).', 'Tipo de arquivo não permitido.'],
        'en' => ['The upload was interrupted.', 'The file is empty.', 'File too large (maximum 25 MB for documents).', 'File type not allowed.'],
        'es' => ['La subida se interrumpió.', 'El archivo está vacío.', 'Archivo demasiado grande (máximo 25 MB para documentos).', 'Tipo de archivo no permitido.'],
    ] as $panel => $expected) {
        txl_boot('pt-BR', $panel);
        $pdf = tempnam(sys_get_temp_dir(), 'txl');
        $odd = tempnam(sys_get_temp_dir(), 'txl');
        file_put_contents($pdf, "%PDF-1.4\n%fake");
        file_put_contents($odd, "\x00\x01\x02\x03nada");
        $seen = [];
        foreach ([
            ['error' => UPLOAD_ERR_PARTIAL],
            ['error' => UPLOAD_ERR_OK, 'size' => 0, 'tmp_name' => $pdf, 'name' => 'a.pdf'],
            ['error' => UPLOAD_ERR_OK, 'size' => 26 * 1024 * 1024, 'tmp_name' => $pdf, 'name' => 'a.pdf'],
            ['error' => UPLOAD_ERR_OK, 'size' => 8, 'tmp_name' => $odd, 'name' => 'a.bin'],
        ] as $i => $file) {
            try {
                (new MediaService())->upload($file);
            } catch (RuntimeException $e) {
                $seen[] = $i === 3 ? substr($e->getMessage(), 0, strlen($expected[3])) : $e->getMessage();
            }
        }
        unlink($pdf);
        unlink($odd);
        check_same($expected, $seen, $panel);
    }
});

test('manutenção: a página fala o idioma do navegador; sem pista, inglês', function () {
    foreach ([
        ['pt-BR,pt;q=0.9,en;q=0.8', 'pt', 'Site temporariamente indisponível'],
        ['es-MX,es;q=0.9', 'es', 'Sitio temporalmente no disponible'],
        ['de-ES,de;q=0.9,en;q=0.5', 'en', 'Site temporarily unavailable'],
        ['fr-FR', 'en', 'Site temporarily unavailable'],
        [null, 'en', 'Site temporarily unavailable'],
        ['"><script>', 'en', 'Site temporarily unavailable'],
    ] as [$header, $lang, $title]) {
        $html = txl_browser($header, static fn() => Maintenance::render('unavailable'));
        check(str_contains($html, "<html lang=\"{$lang}\">") && str_contains($html, "<h1>{$title}</h1>"), (string) $header);
    }
});

test('instalação: a página fala o idioma do navegador e aponta o que falta', function () {
    $noTheme = new SetupException('No theme installed.', ['theme' => false, 'database' => true, 'tables' => null, 'users' => null]);
    $noUser = new SetupException('Setup required — x', ['theme' => true, 'database' => true, 'tables' => false, 'users' => false]);
    foreach ([
        'pt' => ['Usuário inicial', 'Falta instalar um tema', 'Adicione estas variáveis ao <code>.env</code> e recarregue'],
        'es' => ['Usuario inicial', 'Falta instalar un tema', 'Añade estas variables al <code>.env</code> y recarga'],
        'en' => ['First user', 'No theme yet', 'Add these variables to <code>.env</code> and reload'],
    ] as $lang => [$user, $theme, $env]) {
        $html = txl_browser($lang, static fn() => Setup::renderRequired($noTheme));
        check(str_contains($html, "<html lang=\"{$lang}\">") && str_contains($html, $user) && str_contains($html, $theme) && !str_contains($html, $env), "sem tema, {$lang}");
        $html = txl_browser($lang, static fn() => Setup::renderRequired($noUser));
        check(!str_contains($html, $theme) && str_contains($html, $env), "sem usuário, {$lang}");
        check(preg_match('/\{[A-Z]+\}/', $html) === 0, 'nenhum marcador sobra');
    }
});
