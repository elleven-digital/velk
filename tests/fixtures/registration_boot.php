<?php

declare(strict_types=1);

/**
 * Boot compartilhado dos testes de inscrição: App real + SQLite em memória +
 * sessão + i18n stub, no molde de `form_step_boot.php`, com o formulário
 * `workshop` (nome + e-mail obrigatórios) já declarado com `registration`.
 *
 * Vive em `tests/fixtures/` pelo mesmo motivo do boot de etapas: `run.php`
 * só varre `tests/unit/*_test.php` em ordem alfabética, então um helper
 * definido num teste não existiria quando outro, mais cedo no alfabeto,
 * precisasse dele. Quem usa faz `require_once`.
 *
 * O esquema SQLite espelha as colunas da migration `registrations`
 * (`2026_11_16_000001_registrations.php` — tipos de SQLite, mesmas chaves
 * únicas) — se uma coluna mudar lá, muda aqui. `form_submissions` continua
 * existindo porque o mesmo boot serve aos testes que provam que um
 * formulário de inscrição NÃO grava nada lá (e ao formulário comum).
 */

use Velk\App;
use Velk\Config;
use Velk\Database;
use Velk\I18n;
use Velk\MemberAuth;
use Velk\Models\Registration;
use Velk\PublicFormController;
use Velk\RegistrationController;
use Velk\Request;
use Velk\Response;
use Velk\Services\RegistrationMailer;
use Velk\Services\RegistrationService;
use Velk\Session;

require_once dirname(__DIR__, 2) . '/core/helpers.php';

if (!function_exists('reg_boot')) {
    /**
     * @param array<string,mixed> $registration  sobrescreve `forms.workshop.registration`
     * @param array<string,mixed> $extra         chaves extras de `forms.workshop`
     * @param array<string,mixed> $site          chaves extras na raiz do site (ex.: `form_templates`)
     */
    function reg_boot(array $registration = [], array $extra = [], array $site = []): App
    {
        // Estado global de cada teste: relógio real e caixa de e-mails vazia.
        // Um teste que precisa de hora fixa chama reg_now() depois do boot.
        Registration::$clock = null;
        $GLOBALS['reg_mails'] = [];
        // Transporte de captura: nenhum teste de inscrição toca SMTP/mail().
        // Quem precisa de falha instala o seu depois do boot.
        RegistrationMailer::$transport = static function (string $to, string $subject, string $html): void {
            $GLOBALS['reg_mails'][] = ['to' => $to, 'subject' => $subject, 'html' => $html];
        };
        // Limitador por IP liberado: o padrão usa `rate_limit_hits` com SQL
        // do MySQL (DATE_SUB/NOW), que o SQLite não tem. O teste do próprio
        // limitador instala o dele depois do boot.
        RegistrationService::$rateLimiter = static fn(): bool => true;

        // Pasta de tema nova por boot, com os quatro e-mails mínimos: o
        // conteúdo identifica o tipo (KIND) e o link, para os testes
        // extraírem o token sem depender de um tema real.
        $theme = sys_get_temp_dir() . '/velk-reg-theme-' . bin2hex(random_bytes(6));
        mkdir($theme . '/emails/registration', 0777, true);
        foreach (['confirm', 'already', 'confirmed', 'cancelled'] as $kind) {
            file_put_contents(
                "{$theme}/emails/registration/{$kind}.php",
                '<title>' . strtoupper($kind) . ' <?= e($form[\'label\']) ?></title><a href="<?= e($link) ?>">x</a>'
            );
        }
        register_shutdown_function(static function () use ($theme): void {
            foreach (glob($theme . '/emails/registration/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($theme . '/emails/registration');
            @rmdir($theme . '/emails');
            @rmdir($theme);
        });

        $form = array_merge([
            'label' => 'Workshop',
            'fields' => [
                ['name' => 'nome', 'type' => 'text', 'required' => true],
                ['name' => 'email', 'type' => 'email', 'required' => true],
            ],
            'success_message' => 'Recebido.',
            'registration' => ['email_field' => 'email', 'page' => '/workshop'] + $registration,
        ], $extra);

        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'env'))->setValue($config, ['paths' => ['theme' => $theme]]);
        (new ReflectionProperty(Config::class, 'site'))->setValue($config, $site + [
            'forms' => ['workshop' => $form],
            'i18n' => ['enabled' => false, 'default' => 'pt-BR'],
        ]);

        $app = new App($config);
        $app->basePath = '';

        // Pdo\Sqlite (PHP 8.4+) quando existe: o teste da corrida no índice
        // único define uma função SQL, e o `sqliteCreateFunction` do PDO
        // genérico é depreciado na 8.5 (mesmo arranjo de slug_i18n_boot.php).
        $pdo = class_exists(\Pdo\Sqlite::class) ? new \Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec("CREATE TABLE form_submissions (
            id INTEGER PRIMARY KEY AUTOINCREMENT, form_id TEXT NOT NULL, blocked_by TEXT NULL,
            pending_step INTEGER NULL, step_token TEXT NULL, data TEXT NOT NULL,
            ip TEXT NULL, user_agent TEXT NULL, referer TEXT NULL,
            email_status TEXT NULL, email_error TEXT NULL, sent_to TEXT NULL, params TEXT NULL,
            created_at TEXT NOT NULL DEFAULT '2026-01-01 00:00:00'
        )");
        $pdo->exec("CREATE TABLE form_recipients (id INTEGER PRIMARY KEY AUTOINCREMENT, form_id TEXT, email TEXT, name TEXT NULL, created_at TEXT NULL)");
        $pdo->exec("CREATE TABLE form_settings (form_id TEXT PRIMARY KEY, user_data_fields TEXT NULL, conversion_snippet TEXT NULL, updated_at TEXT NULL)");
        $pdo->exec("CREATE TABLE registrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            form_id TEXT NOT NULL, blocked_by TEXT NULL, data TEXT NOT NULL,
            email TEXT NOT NULL, identity_key TEXT NOT NULL,
            member_id INTEGER NULL, status TEXT NOT NULL, active INTEGER NULL,
            seats INTEGER NOT NULL DEFAULT 1, token_hash TEXT NOT NULL, locale TEXT NULL,
            hold_until TEXT NULL, confirmed_at TEXT NULL, cancelled_at TEXT NULL, cancelled_by TEXT NULL,
            person_email_at TEXT NULL, person_email_status TEXT NULL, person_email_error TEXT NULL,
            email_status TEXT NULL, email_error TEXT NULL, sent_to TEXT NULL,
            ip TEXT NULL, user_agent TEXT NULL, referer TEXT NULL, params TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (form_id, identity_key, active),
            UNIQUE (token_hash)
        )");
        // Formulários criados no painel (`2026_11_16_000002_panel_forms.php`).
        $pdo->exec("CREATE TABLE forms (
            id TEXT NOT NULL PRIMARY KEY, template TEXT NOT NULL, label TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE registration_settings (
            form_id TEXT NOT NULL PRIMARY KEY,
            capacity INTEGER NULL, opens_at TEXT NULL, closes_at TEXT NULL,
            closed INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Database::class, 'pdo'))->setValue($db, $pdo);
        $app->db = $db;

        $i18nRef = new ReflectionClass(I18n::class);
        $i18n = $i18nRef->newInstanceWithoutConstructor();
        $i18nRef->getProperty('config')->setValue($i18n, $config);
        $i18nRef->getProperty('activeLanguage')->setValue($i18n, 'pt-BR');
        $i18nRef->getProperty('catalog')->setValue($i18n, []);
        $app->i18n = $i18n;

        $_SESSION = [];
        $app->session = new Session();
        // O envio grava o `member_id` de quem está logado. Sem `member_id` na
        // sessão o MemberAuth responde null sem tocar no banco; o teste do
        // membro cria a tabela `members` e põe o id na sessão.
        $app->memberAuth = new MemberAuth($db, $app->session);
        return $app;
    }
}

if (!function_exists('reg_post')) {
    /**
     * Envia o formulário `workshop`, no molde de `fst_post()`. O IP é fixo
     * (`203.0.113.7`) para o teste do limitador conferir o que recebeu.
     *
     * @param array<string,mixed> $post  campos do formulário (sem _csrf)
     * @param array<string,mixed> $files o $_FILES da requisição
     * @param array<string,mixed> $server sobrescreve o $_SERVER padrão (ex.: outro `HTTP_REFERER`)
     * @return array{status:int, body:array}
     */
    function reg_post(App $app, array $post, bool $json = true, array $files = [], array $server = []): array
    {
        $post['_csrf'] = $app->session->csrfToken();
        $server += [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => 'site.com',
            'HTTP_REFERER' => 'https://site.com/workshop',
            'REMOTE_ADDR' => '203.0.113.7',
        ];
        if ($json) {
            $server['HTTP_ACCEPT'] = 'application/json';
        }
        $req = new Request('POST', '/forms/workshop', [], $post, $files, $server, []);
        $res = (new PublicFormController())->submit($req, ['id' => 'workshop']);
        return [
            'status' => $res->getStatus(),
            'body' => $json ? (array) json_decode($res->getBody(), true) : [],
        ];
    }
}

if (!function_exists('reg_now')) {
    /** Fixa o relógio das inscrições (`'Y-m-d H:i:s'`). */
    function reg_now(string $when): void
    {
        Registration::$clock = static fn(): string => $when;
    }
}

if (!function_exists('reg_i18n')) {
    /**
     * Liga o i18n do site do boot: `pt-BR` padrão (sem prefixo), `en` em
     * `/en` e `es` em `/es` DESLIGADO — o caminho real de `url()`, do
     * `FrontRouter` e do `I18n::isAvailable()`, que leem a tabela
     * `languages`. Fixa também `app.url` (`https://site.com`), para os links
     * absolutos dos e-mails terem uma origem conhecida.
     */
    function reg_i18n(App $app): void
    {
        $site = new ReflectionProperty(Config::class, 'site');
        $values = $site->getValue($app->config);
        $values['i18n'] = ['enabled' => true, 'default' => 'pt-BR', 'default_label' => 'Português'];
        $site->setValue($app->config, $values);

        $env = new ReflectionProperty(Config::class, 'env');
        $envValues = $env->getValue($app->config);
        $envValues['app']['url'] = 'https://site.com';
        $env->setValue($app->config, $envValues);

        $app->db->query('CREATE TABLE languages (code TEXT PRIMARY KEY, label TEXT, url_prefix TEXT NULL,
            sort_order INTEGER, enabled INTEGER, created_at TEXT)');
        $app->db->query("INSERT INTO languages VALUES ('en', 'English', '/en', 1, 1, '2026-01-01')");
        $app->db->query("INSERT INTO languages VALUES ('es', 'Español', '/es', 2, 0, '2026-01-01')");
    }
}

if (!function_exists('reg_mails')) {
    /**
     * Os e-mails capturados pelo transporte de teste instalado em reg_boot().
     *
     * @return list<array<string,mixed>>
     */
    function reg_mails(): array
    {
        return $GLOBALS['reg_mails'] ?? [];
    }
}

if (!function_exists('reg_token_from')) {
    /** O token (64 hex) do primeiro link `/registration/<token>` do HTML. */
    function reg_token_from(string $html): string
    {
        check(preg_match('#/registration/([a-f0-9]{64})#', $html, $m) === 1, 'link com token não encontrado no e-mail');
        return $m[1];
    }
}

if (!function_exists('reg_open')) {
    /**
     * Abre o link do e-mail: `GET /registration/{token}`, direto no
     * controller (como `reg_post` faz com o formulário).
     */
    function reg_open(App $app, string $token): Response
    {
        $req = new Request('GET', '/registration/' . $token, [], [], [], [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'site.com',
        ], []);
        return (new RegistrationController())->open($req, ['token' => $token]);
    }
}

if (!function_exists('reg_act')) {
    /**
     * Aperta um botão da página da inscrição: `POST /registration` com o
     * CSRF da sessão (como `reg_post`), vindo da página do tema.
     *
     * @return array{status:int, body:array, location:?string}
     */
    function reg_act(App $app, string $action, bool $json = true, string $form = 'workshop'): array
    {
        $post = ['_csrf' => $app->session->csrfToken(), 'form' => $form, 'action' => $action];
        $server = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => 'site.com',
            'HTTP_REFERER' => 'https://site.com/workshop',
            'REMOTE_ADDR' => '203.0.113.7',
        ];
        if ($json) {
            $server['HTTP_ACCEPT'] = 'application/json';
        }
        $req = new Request('POST', '/registration', [], $post, [], $server, []);
        $res = (new RegistrationController())->act($req, []);
        return [
            'status' => $res->getStatus(),
            'body' => $json ? (array) json_decode($res->getBody(), true) : [],
            'location' => $res->getHeader('Location'),
        ];
    }
}
