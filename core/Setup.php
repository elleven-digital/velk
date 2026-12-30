<?php

declare(strict_types=1);

namespace Velk;

final class Setup
{
    /** Os textos da página, no idioma do navegador de quem instala. */
    private const TEXTS = [
        'en' => [
            'title' => 'Setup required',
            'intro' => 'Velk is installed on this server but has not been set up yet.',
            'row_theme' => 'Theme installed (theme/site.json)',
            'row_database' => 'Database reachable',
            'row_tables' => 'Tables created (migrations)',
            'row_users' => 'First user',
            'theme_title' => 'No theme yet',
            'theme_what' => 'The Velk core does not include a theme: each project has its own. A theme is a folder with <code>templates/</code>, <code>partials/</code>, <code>style.css</code> and <code>site.json</code> (the site’s schema).',
            'theme_how' => 'To start, put a theme in <code>theme/</code>:',
            'theme_repo' => 'https://github.com/your-org/your-theme.git',
            'theme_hint' => 'Then reload. Velk reads <code>theme/site.json</code> to find the site’s pages, item types, taxonomies and fields.',
            'option_cli' => 'Option 1 — from the command line',
            'option_env' => 'Option 2 — through .env',
            'env_how' => 'Add these variables to <code>.env</code> and reload:',
            'env_values' => ['you@example.com', 'a-strong-password', 'Your Name'],
            'env_hint' => 'The installation runs by itself on the next visit. These values are only used until the first user exists; after that you can remove them from <code>.env</code>.',
        ],
        'pt' => [
            'title' => 'Falta configurar',
            'intro' => 'O Velk está instalado, mas ainda não foi configurado neste servidor.',
            'row_theme' => 'Tema instalado (theme/site.json)',
            'row_database' => 'Banco de dados acessível',
            'row_tables' => 'Tabelas criadas (migrations)',
            'row_users' => 'Usuário inicial',
            'theme_title' => 'Falta instalar um tema',
            'theme_what' => 'O Velk core não inclui tema. Cada projeto tem o seu próprio — um tema é uma pasta com <code>templates/</code>, <code>partials/</code>, <code>style.css</code> e <code>site.json</code> (o schema do site).',
            'theme_how' => 'Para começar, coloque um tema em <code>theme/</code>:',
            'theme_repo' => 'https://github.com/seu-org/seu-tema.git',
            'theme_hint' => 'Depois que o tema estiver presente, recarregue. O Velk lê <code>theme/site.json</code> para descobrir as páginas, tipos de itens, taxonomias e campos do site.',
            'option_cli' => 'Opção 1 — via CLI',
            'option_env' => 'Opção 2 — pelo .env',
            'env_how' => 'Adicione estas variáveis ao <code>.env</code> e recarregue:',
            'env_values' => ['voce@exemplo.com', 'sua-senha-segura', 'Seu Nome'],
            'env_hint' => 'A instalação roda automaticamente no próximo acesso. As credenciais ficam ativas só até existir o primeiro usuário — depois disso, podem ser removidas do <code>.env</code>.',
        ],
        'es' => [
            'title' => 'Falta configurar',
            'intro' => 'Velk está instalado en este servidor, pero aún no se ha configurado.',
            'row_theme' => 'Tema instalado (theme/site.json)',
            'row_database' => 'Base de datos accesible',
            'row_tables' => 'Tablas creadas (migrations)',
            'row_users' => 'Usuario inicial',
            'theme_title' => 'Falta instalar un tema',
            'theme_what' => 'El core de Velk no incluye tema: cada proyecto tiene el suyo. Un tema es una carpeta con <code>templates/</code>, <code>partials/</code>, <code>style.css</code> y <code>site.json</code> (el schema del sitio).',
            'theme_how' => 'Para empezar, coloca un tema en <code>theme/</code>:',
            'theme_repo' => 'https://github.com/tu-org/tu-tema.git',
            'theme_hint' => 'Después, recarga. Velk lee <code>theme/site.json</code> para saber qué páginas, tipos de ítems, taxonomías y campos tiene el sitio.',
            'option_cli' => 'Opción 1 — por línea de comandos',
            'option_env' => 'Opción 2 — por el .env',
            'env_how' => 'Añade estas variables al <code>.env</code> y recarga:',
            'env_values' => ['tu@ejemplo.com', 'una-contraseña-segura', 'Tu Nombre'],
            'env_hint' => 'La instalación se ejecuta sola en la próxima visita. Estos valores solo se usan hasta que exista el primer usuario; después puedes quitarlos del <code>.env</code>.',
        ],
    ];

    /**
     * Render a setup-required HTML page describing what's missing and how to fix it.
     */
    public static function renderRequired(SetupException $e): string
    {
        $state = $e->state;
        $lang = Maintenance::language();
        $t = self::TEXTS[$lang];
        $cssPath = '/' . trim(($_SERVER['SCRIPT_NAME'] ?? ''), '/');
        // Best-effort guess at base path so the page can load without DB
        $base = '';
        foreach (['/index.php', '/public/index.php'] as $suffix) {
            if (str_ends_with($cssPath, $suffix)) {
                $base = substr($cssPath, 0, -strlen($suffix));
                break;
            }
        }

        $row = function (string $label, ?bool $ok) {
            $status = $ok === true ? 'OK' : ($ok === false ? 'MISSING' : '—');
            $cls = $ok === true ? 'ok' : ($ok === false ? 'missing' : 'na');
            return sprintf(
                '<li class="row row--%s"><span class="row__label">%s</span><span class="row__status">%s</span></li>',
                $cls,
                htmlspecialchars($label, ENT_QUOTES, 'UTF-8'),
                $status
            );
        };

        $message = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');

        $html = <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$t['title']} — Velk</title>
<style>
  *, *::before, *::after { box-sizing: border-box; }
  body { margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif; background: #fff; color: #0a0a0a; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; }
  .panel { width: 100%; max-width: 560px; border: 1px solid #e6e6e8; border-radius: 12px; padding: 32px; box-shadow: 0 8px 24px -4px rgba(0,0,0,0.08); }
  .mark { width: 36px; height: 36px; background: #0a0a0a; color: #fff; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; font-weight: 700; font-size: 16px; letter-spacing: -0.04em; }
  h1 { font-size: 22px; font-weight: 600; letter-spacing: -0.015em; margin: 16px 0 6px; }
  p { color: #5a5a5a; margin: 0 0 16px; line-height: 1.55; }
  ul.checklist { list-style: none; padding: 0; margin: 16px 0 24px; border: 1px solid #e6e6e8; border-radius: 8px; overflow: hidden; }
  ul.checklist li { display: flex; justify-content: space-between; padding: 10px 14px; font-size: 14px; }
  ul.checklist li + li { border-top: 1px solid #e6e6e8; }
  .row__status { font-family: ui-monospace, SFMono-Regular, monospace; font-size: 11px; padding: 2px 8px; border-radius: 999px; border: 1px solid #e6e6e8; font-weight: 500; }
  .row--ok .row__status { background: #0a0a0a; color: #fff; border-color: #0a0a0a; }
  .row--missing .row__status { background: #fff; color: #c4292b; border-color: rgba(196,41,43,.4); }
  .row--na .row__status { color: #8a8a8a; }
  pre { background: #fafafa; border: 1px solid #e6e6e8; border-radius: 6px; padding: 12px 14px; font-family: ui-monospace, SFMono-Regular, monospace; font-size: 12px; overflow-x: auto; margin: 0 0 16px; }
  .error { background: rgba(196,41,43,0.05); border: 1px solid rgba(196,41,43,0.25); color: #c4292b; padding: 10px 14px; border-radius: 6px; font-size: 13px; margin: 0 0 16px; }
  h2 { font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: #5a5a5a; margin: 24px 0 8px; }
  .hint { font-size: 12px; color: #8a8a8a; margin-top: 8px; }
</style>
</head>
<body>
<main class="panel">
  <span class="mark">V</span>
  <h1>{$t['title']}</h1>
  <p>{$t['intro']}</p>

  {ERROR}

  <ul class="checklist">
    {ROWS}
  </ul>

  {INSTRUCTIONS}
</main>
</body>
</html>
HTML;

        $rows = '';
        $rows .= $row($t['row_theme'], $state['theme'] ?? null);
        $rows .= $row($t['row_database'], $state['database'] ?? null);
        $rows .= $row($t['row_tables'], $state['tables'] ?? null);
        $rows .= $row($t['row_users'], $state['users'] ?? null);

        $errorBlock = $message !== '' && !str_contains($message, 'Setup required')
            ? '<div class="error">' . $message . '</div>'
            : '';

        // If the theme is the only thing missing, swap the install instructions
        // for theme-specific guidance.
        $themeMissing = empty($state['theme']);

        return strtr($html, [
            '{ROWS}' => $rows,
            '{ERROR}' => $errorBlock,
            '{INSTRUCTIONS}' => $themeMissing
                ? self::themeInstructions($t)
                : self::installInstructions($t),
        ]);
    }

    /** @param array<string,mixed> $t */
    private static function themeInstructions(array $t): string
    {
        return <<<HTML
<h2>{$t['theme_title']}</h2>
<p style="font-size:13px">{$t['theme_what']}</p>

<p style="font-size:13px;margin-top:16px">{$t['theme_how']}</p>

<pre>git clone {$t['theme_repo']} theme</pre>

<p class="hint">{$t['theme_hint']}</p>
HTML;
    }

    /** @param array<string,mixed> $t */
    private static function installInstructions(array $t): string
    {
        [$email, $password, $name] = $t['env_values'];
        return <<<HTML
<h2>{$t['option_cli']}</h2>
<pre>./bin/velk install</pre>

<h2>{$t['option_env']}</h2>
<p style="font-size:13px">{$t['env_how']}</p>
<pre>INITIAL_USER_EMAIL={$email}
INITIAL_USER_PASSWORD={$password}
INITIAL_USER_NAME="{$name}"</pre>
<p class="hint">{$t['env_hint']}</p>
HTML;
    }
}
