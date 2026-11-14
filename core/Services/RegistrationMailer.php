<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\App;
use Velk\Mailer;
use Velk\Models\Registration;
use Velk\View;

/**
 * E-mails que a pessoa inscrita recebe, renderizados a partir dos modelos do
 * tema (`theme/emails/<pasta>/<tipo>.php`).
 *
 * Um arquivo por e-mail, com assunto e corpo juntos: o assunto é o `<title>`
 * do próprio modelo, para o tema traduzir os dois com o mesmo `t()` e o
 * cliente editar num lugar só.
 *
 * Este serviço NÃO gira o token: recebe o token em claro e o coloca no link.
 * Decidir quando gerar um novo (reenvio de pendente) é do serviço de
 * inscrição, que é quem sabe se o link anterior ainda deve valer.
 *
 * Nunca lança: o resultado vai para a inscrição (`person_email_status`/
 * `person_email_error` — o e-mail À PESSOA; `email_status` é o aviso à
 * equipe, como em `form_submissions`), visível no painel com "reenviar", e
 * para o log. A tela do visitante não muda por falha de e-mail.
 *
 * O `$values` do modelo são as respostas GRAVADAS na inscrição
 * (`Registration::$data`), nunca o que veio num reenvio: quem digita o
 * e-mail de outra pessoa no formulário não escolhe o que ela recebe.
 */
final class RegistrationMailer
{
    /** Obrigatórios: sem eles o fluxo com confirmação não funciona. */
    public const KINDS_REQUIRED = ['confirm', 'already'];

    /** Opcionais: saem só se o tema tiver o arquivo. */
    public const KINDS_OPTIONAL = ['confirmed', 'cancelled'];

    /**
     * Gancho de envio. `null` = `Mailer::fromEnv()->send(...)`. Os testes
     * instalam um transporte que captura (ou lança) para não tocar SMTP.
     *
     * @var \Closure(string,string,string):void|null
     */
    public static ?\Closure $transport = null;

    /**
     * @param array<string,mixed> $form    bloco do formulário no site.json
     * @param array<string,mixed> $reg     `Config::formRegistration()`
     * @return bool  true = enviado; false = não enviado (opcional ausente ou falha)
     */
    public static function send(
        Registration $r,
        string $kind,
        string $token,
        string $formId,
        array $form,
        array $reg
    ): bool {
        $required = in_array($kind, self::KINDS_REQUIRED, true);
        $optional = in_array($kind, self::KINDS_OPTIONAL, true);
        $app = App::instance();

        // Tipo fora da lista nunca vira caminho de arquivo (o `$kind` entra no
        // nome do arquivo): é erro de chamada, não de tema.
        if (!$required && !$optional) {
            return self::fail($r, $formId, $kind, "unknown e-mail kind '{$kind}'");
        }

        $folder = (string) ($reg['emails'] ?? 'registration');
        $file = "{$kind}.php";
        $path = self::templatePath($reg, $kind);

        if (!is_file($path)) {
            // Opcional ausente é escolha do tema: não envia e não registra
            // nada, para o painel não mostrar falha onde não houve tentativa.
            if ($optional) {
                return false;
            }
            return self::fail($r, $formId, $kind, "e-mail template not found: {$file} (emails/{$folder})");
        }

        // O idioma da inscrição vale só durante a renderização; o `finally`
        // devolve o do request mesmo se o modelo lançar.
        $previous = $app->i18n->current();
        $locale = $r->locale;
        try {
            if ($locale !== null && $locale !== '' && $locale !== $previous) {
                $app->i18n->setCurrent($locale);
            }
            $html = (new View(dirname($path)))->renderFile($path, [
                // `absolute_path_url()`, e NÃO `absolute_url()`: este bloco
                // acabou de pôr o idioma da inscrição no ar, e `url()` o
                // acrescentaria como prefixo (`/en/registration/…`). A rota
                // é uma só, registrada sem idioma (spec, "O que não muda") —
                // o link prefixado daria 404. O idioma vai no redirect do
                // `GET`, para a página do tema, não no link.
                'link' => absolute_path_url('/registration/' . $token),
                'registration' => $r->toArray(),
                'values' => $r->data,
                'form' => $form,
                'site' => (string) ($app->config->site('site.name') ?? ''),
            ]);
        } catch (\Throwable $e) {
            return self::fail($r, $formId, $kind, "{$file}: " . $e->getMessage());
        } finally {
            if ($app->i18n->current() !== $previous) {
                $app->i18n->setCurrent($previous);
            }
        }

        $subject = self::subjectFrom($html, (string) ($form['label'] ?? $formId));

        try {
            $send = self::$transport
                ?? static function (string $to, string $subject, string $html): void {
                    Mailer::fromEnv()->send($to, $subject, $html);
                };
            $send($r->email, $subject, $html);
        } catch (\Throwable $e) {
            return self::fail($r, $formId, $kind, $e->getMessage());
        }

        $r->recordEmail('sent', null);
        return true;
    }

    /**
     * O tema tem o modelo `$kind` na pasta deste formulário?
     *
     * Existe para quem precisa decidir ANTES de mandar — e de girar o token:
     * sem confirmação, o `already.php` é opcional, e o serviço de inscrição só
     * gira o link (matando o anterior) quando há e-mail para levar o novo.
     * Mesmo caminho do `send()`; tipo fora das listas é sempre false (o
     * `$kind` entra no nome do arquivo).
     *
     * @param array<string,mixed> $reg `Config::formRegistration()`
     */
    public static function hasTemplate(array $reg, string $kind): bool
    {
        if (!in_array($kind, self::KINDS_REQUIRED, true) && !in_array($kind, self::KINDS_OPTIONAL, true)) {
            return false;
        }
        return is_file(self::templatePath($reg, $kind));
    }

    /** `theme/emails/<pasta>/<tipo>.php` — um lugar só para `send()` e `hasTemplate()`. */
    private static function templatePath(array $reg, string $kind): string
    {
        $folder = (string) ($reg['emails'] ?? 'registration');
        return rtrim(App::instance()->config->path('theme'), '/') . "/emails/{$folder}/{$kind}.php";
    }

    /**
     * Assunto em texto puro: o `<title>` sem tags, entidades decodificadas e
     * espaços colapsados. Sem `<title>` (ou vazio), usa `$fallback`.
     */
    public static function subjectFrom(string $html, string $fallback): string
    {
        if (preg_match('~<title\b[^>]*>(.*?)</title>~is', $html, $m) === 1) {
            $text = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
            if ($text !== '') {
                return $text;
            }
        }
        return $fallback;
    }

    private static function fail(Registration $r, string $formId, string $kind, string $reason): bool
    {
        error_log("[Velk] registration e-mail '{$kind}' failed (form {$formId}, registration {$r->id}): {$reason}");
        $r->recordEmail('failed', $reason);
        return false;
    }
}
