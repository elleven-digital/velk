<?php

declare(strict_types=1);

namespace Velk;

/**
 * Minimal mail sender. Uses SMTP when SMTP_HOST/SMTP_USER/SMTP_PASS are set,
 * falls back to PHP's mail() otherwise.
 *
 * No dependencies — talks SMTP directly over a stream socket. Supports both
 * implicit SSL (port 465) and STARTTLS (default port 587).
 */
final class Mailer
{
    private const TIMEOUT = 30;

    public function __construct(
        public readonly ?string $host = null,
        public readonly int $port = 587,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
        public readonly string $from = '',
    ) {}

    public static function fromEnv(): self
    {
        $host = (string) Env::get('SMTP_HOST', '');
        $user = (string) Env::get('SMTP_USER', '');
        $pass = (string) Env::get('SMTP_PASS', '');
        $from = trim((string) Env::get('SMTP_FROM', ''));
        // `noreply@example.com` came in older .env.example files: every
        // server refuses mail from there, so it counts as not set.
        if ($from === '' || self::extractDomain($from) === 'example.com') {
            // Without the `www.`: the domain's SPF record doesn't cover it.
            $from = str_contains($user, '@') ? $user : 'noreply@' . preg_replace('/^www\./i', '', self::siteHost());
        }

        return new self(
            host:     $host !== '' ? $host : null,
            port:     (int) Env::get('SMTP_PORT', 587),
            username: $user !== '' ? $user : null,
            password: $pass !== '' ? $pass : null,
            from:     $from,
        );
    }

    public function isSmtp(): bool
    {
        return $this->host !== null && $this->username !== null && $this->password !== null;
    }

    /**
     * Send a mail. Throws RuntimeException on failure.
     */
    public function send(string $to, string $subject, string $htmlBody, ?string $textBody = null): void
    {
        // It goes inside `RCPT TO:<…>` and the To header.
        if ($to === '' || preg_match('/[\x00-\x1F\x7F<>]/', $to) === 1) {
            throw new \RuntimeException('Invalid recipient address.');
        }
        $textBody ??= self::htmlToText($htmlBody);

        if ($this->isSmtp()) {
            $this->sendSmtp($to, $subject, $htmlBody, $textBody);
            return;
        }

        $this->sendPhpMail($to, $subject, $htmlBody, $textBody);
    }

    // ─────────── SMTP ───────────

    private function sendSmtp(string $to, string $subject, string $html, string $text): void
    {
        $implicitSsl = $this->port === 465;
        $protocol = $implicitSsl ? 'ssl' : 'tcp';
        $endpoint = sprintf('%s://%s:%d', $protocol, $this->host, $this->port);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);

        $socket = @stream_socket_client(
            $endpoint,
            $errno,
            $errstr,
            self::TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket === false) {
            throw new \RuntimeException("SMTP connect failed ({$endpoint}): {$errstr} [{$errno}]");
        }

        stream_set_timeout($socket, self::TIMEOUT);

        try {
            $this->expect($socket, 220);

            $localHost = self::siteHost();
            $this->command($socket, "EHLO {$localHost}");
            $this->expect($socket, 250);

            if (!$implicitSsl) {
                $this->command($socket, 'STARTTLS');
                $this->expect($socket, 220);
                $crypto = stream_socket_enable_crypto(
                    $socket,
                    true,
                    STREAM_CRYPTO_METHOD_TLS_CLIENT
                    | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                    | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
                );
                if ($crypto !== true) {
                    throw new \RuntimeException('STARTTLS upgrade failed.');
                }
                $this->command($socket, "EHLO {$localHost}");
                $this->expect($socket, 250);
            }

            // AUTH LOGIN
            $this->command($socket, 'AUTH LOGIN');
            $this->expect($socket, 334);
            $this->command($socket, base64_encode((string) $this->username));
            $this->expect($socket, 334);
            $this->command($socket, base64_encode((string) $this->password));
            $this->expect($socket, 235);

            $fromAddr = self::extractAddress($this->from);
            $this->command($socket, "MAIL FROM:<{$fromAddr}>");
            $this->expect($socket, 250);

            $this->command($socket, "RCPT TO:<{$to}>");
            $this->expect($socket, [250, 251]);

            $this->command($socket, 'DATA');
            $this->expect($socket, 354);

            [$headers, $body] = $this->buildMessage($subject, $html, $text);
            array_unshift(
                $headers,
                'To: <' . $to . '>',
                'Date: ' . date('r'),
                'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . self::extractDomain($this->from) . '>'
            );
            $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
            // RFC 5321 dot-stuffing
            $message = preg_replace('/^\./m', '..', $message) ?? $message;
            fwrite($socket, $message . ".\r\n");
            $this->expect($socket, 250);

            $this->command($socket, 'QUIT');
            // Don't strictly require 221 — some servers close early.
        } finally {
            @fclose($socket);
        }
    }

    /**
     * The headers both paths share, and the body. Everything is ASCII, in
     * short lines ending in CRLF: servers refuse a line over 998 bytes (a
     * long answer in a form is one) and, more and more, a bare LF.
     *
     * @return array{0: list<string>, 1: string}
     */
    private function buildMessage(string $subject, string $html, string $text): array
    {
        $boundary = bin2hex(random_bytes(16));
        $headers = [
            'From: ' . self::fromHeader($this->from),
            'Subject: ' . self::encodeHeader($subject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative;' . "\r\n" . ' boundary="' . $boundary . '"',
        ];

        $body = '';
        foreach (['text/plain' => $text, 'text/html' => $html] as $type => $content) {
            $body .= "--{$boundary}\r\n"
                . "Content-Type: {$type}; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
                . quoted_printable_encode((string) preg_replace('/\r\n|\r|\n/', "\r\n", $content)) . "\r\n";
        }

        return [$headers, $body . "--{$boundary}--\r\n"];
    }

    private function command($socket, string $cmd): void
    {
        fwrite($socket, $cmd . "\r\n");
    }

    /**
     * @param int|list<int> $expected
     */
    private function expect($socket, int|array $expected): string
    {
        $expected = (array) $expected;
        $response = '';
        while (!feof($socket)) {
            $line = fgets($socket, 515);
            if ($line === false) break;
            $response .= $line;
            // Multi-line responses use '-' at position 3; final line uses ' '.
            if (strlen($line) >= 4 && $line[3] === ' ') break;
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expected, true)) {
            throw new \RuntimeException(
                "SMTP expected " . implode('/', $expected) . ", got: " . trim($response)
            );
        }
        return $response;
    }

    // ─────────── PHP mail() fallback ───────────

    private function sendPhpMail(string $to, string $subject, string $html, string $text): void
    {
        [$headers, $body] = $this->buildMessage($subject, $html, $text);
        // mail() writes the Subject itself.
        $headers = array_filter($headers, static fn(string $h): bool => !str_starts_with($h, 'Subject: '));

        $ok = @mail($to, self::encodeHeader($subject), $body, implode("\r\n", $headers));
        if ($ok !== true) {
            throw new \RuntimeException('PHP mail() returned false. Configure SMTP_* env vars to use SMTP instead.');
        }
    }

    // ─────────── Helpers ───────────

    private static function extractAddress(string $from): string
    {
        if (preg_match('/<([^>]+)>/', $from, $m)) {
            return $m[1];
        }
        return trim($from);
    }

    private static function extractDomain(string $from): string
    {
        $addr = self::extractAddress($from);
        $at = strrpos($addr, '@');
        return $at === false ? 'localhost' : substr($addr, $at + 1);
    }

    /** The site's domain, without the port: APP_URL, or the request's Host. */
    private static function siteHost(): string
    {
        $host = (string) parse_url(app_origin(), PHP_URL_HOST);
        return preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/iD', $host) === 1 ? $host : 'localhost';
    }

    /**
     * `Name <address>` as a header: the name encoded when it has accents,
     * quoted when it has a comma or the like. One already encoded by hand in
     * the .env stays as it is.
     */
    private static function fromHeader(string $from): string
    {
        $from = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $from));
        if (preg_match('/^(.*?)\s*<([^<>]+)>$/', $from, $m) !== 1 || $m[1] === '') {
            return $from;
        }
        $name = preg_match('/^"(.*)"$/', $m[1], $quoted) === 1 ? stripslashes($quoted[1]) : $m[1];
        if (preg_match('/^=\?[\x21-\x7E ]+\?=$/D', $name) !== 1) {
            $name = match (1) {
                preg_match('/[^\x20-\x7E]/', $name) => self::encodeHeader($name),
                preg_match("/^[A-Za-z0-9 !#$%&'*+\/=?^_`{|}~-]+$/D", $name) => $name,
                default => '"' . addcslashes($name, '"\\') . '"',
            };
        }
        return $name . ' <' . $m[2] . '>';
    }

    /** Plain when it is short ASCII; otherwise RFC 2047, folded in short lines. */
    private static function encodeHeader(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        if (strlen($value) <= 200 && !str_contains($value, '=?') && preg_match('/[^\x20-\x7E]/', $value) !== 1) {
            return $value;
        }
        $words = [];
        for ($at = 0; $at < strlen($value); $at += strlen($part)) {
            $part = mb_strcut($value, $at, 39, 'UTF-8');
            if ($part === '') {
                break;
            }
            $words[] = '=?UTF-8?B?' . base64_encode($part) . '?=';
        }
        return implode("\r\n ", $words);
    }

    public static function htmlToText(string $html): string
    {
        $text = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $text = preg_replace('#</(p|div|h[1-6]|li|tr)>#i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n[ \t]+/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        return trim($text);
    }
}
