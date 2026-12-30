<?php

declare(strict_types=1);

namespace Velk;

/**
 * Página HTML standalone (sem tema/admin, que podem estar quebrados durante
 * um upgrade) pros estados de manutenção do auto-migrate e pro banco fora do
 * ar. É DELIBERADAMENTE genérica — detalhe do erro vive no log/flag; só entra
 * aqui o `$detail` que o index.php passa com APP_DEBUG ligado.
 */
final class Maintenance
{
    private const TEXTS = [
        'en' => [
            'updating' => ['Updating…', 'We are finishing an update to this site. Reload in a moment.'],
            'unavailable' => ['Site temporarily unavailable', 'Please try again in a moment.'],
            'failed' => ['Update failed', 'The update could not be completed. Please try again in a moment.'],
        ],
        'pt' => [
            'updating' => ['Atualizando…', 'Estamos finalizando uma atualização do site. Recarregue em instantes.'],
            'unavailable' => ['Site temporariamente indisponível', 'Tente novamente em instantes.'],
            'failed' => ['Atualização falhou', 'Não foi possível concluir a atualização. Tente novamente em instantes.'],
        ],
        'es' => [
            'updating' => ['Actualizando…', 'Estamos terminando una actualización del sitio. Recarga en unos instantes.'],
            'unavailable' => ['Sitio temporalmente no disponible', 'Inténtalo de nuevo en unos instantes.'],
            'failed' => ['La actualización falló', 'No se pudo completar la actualización. Inténtalo de nuevo en unos instantes.'],
        ],
    ];

    /**
     * O primeiro idioma do navegador que temos (en, pt, es); sem nenhum,
     * inglês. Aqui e na página de instalação não há banco nem configuração
     * para perguntar.
     */
    public static function language(): string
    {
        preg_match('/(?:^|,)\s*(en|pt|es)\b/i', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), $m);
        return strtolower($m[1] ?? 'en');
    }

    public static function render(string $mode, string $detail = ''): string
    {
        $updating = $mode === 'updating';
        $lang = self::language();
        [$title, $body] = self::TEXTS[$lang][$mode] ?? self::TEXTS[$lang]['failed'];
        $refresh = $updating ? '<meta http-equiv="refresh" content="3">' : '';

        $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $b = htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
        $d = $detail === '' ? '' : '<p>' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '</p>';

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
{$refresh}
<title>{$t}</title>
<style>
  body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center;
         font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
         background:#f5f5f5; color:#1a1a1a; }
  .card { max-width:420px; padding:40px 32px; text-align:center; background:#fff;
          border-radius:12px; box-shadow:0 1px 3px rgba(0,0,0,.1); }
  h1 { margin:0 0 12px; font-size:20px; }
  p  { margin:0; color:#555; line-height:1.5; }
</style>
</head>
<body>
  <div class="card">
    <h1>{$t}</h1>
    <p>{$b}</p>
    {$d}
  </div>
</body>
</html>
HTML;
    }
}
