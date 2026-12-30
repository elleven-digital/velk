<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/fixtures/slug_i18n_boot.php';
require_once dirname(__DIR__, 2) . '/core/helpers.php';

use Velk\Config;
use Velk\Mailer;

/**
 * A mensagem como sai pelo fio. As regras são do correio, não nossas: linha
 * de no máximo 998 bytes, sempre terminada em CRLF, e cabeçalho só em ASCII.
 * Quebrar uma delas não dá erro aqui: o servidor do outro lado é que recusa
 * (o Exim dos cPanel devolve "message has lines too long"), e o aviso de um
 * contato longo não chegava a ninguém.
 */

/** @return array{0: list<string>, 1: string} os cabeçalhos e o corpo */
function mlr_message(string $from, string $subject, string $html, string $text): array
{
    return (new ReflectionMethod(Mailer::class, 'buildMessage'))->invoke(new Mailer(from: $from), $subject, $html, $text);
}

/** O valor de um cabeçalho, decodificado como um leitor de e-mail faria. */
function mlr_header(array $headers, string $name): string
{
    foreach ($headers as $header) {
        if (str_starts_with($header, $name . ': ')) {
            return (string) iconv_mime_decode(substr($header, strlen($name) + 2), ICONV_MIME_DECODE_STRICT, 'UTF-8');
        }
    }
    return '(sem ' . $name . ')';
}

/** @param array<string,string> $env */
function mlr_from_env(array $env, array $server = []): Mailer
{
    $before = $_SERVER;
    $keys = ['SMTP_HOST', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM'];
    $old = array_intersect_key($_ENV, array_flip($keys));
    foreach ($keys as $key) {
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);
    }
    foreach ($env as $key => $value) {
        $_ENV[$key] = $value;
        putenv("{$key}={$value}");
    }
    $_SERVER = $server + $_SERVER;
    try {
        return Mailer::fromEnv();
    } finally {
        foreach ($keys as $key) {
            unset($_ENV[$key]);
            putenv($key);
        }
        $_ENV = $old + $_ENV;
        foreach ($old as $key => $value) {
            putenv("{$key}={$value}");
        }
        $_SERVER = $before;
    }
}

test('e-mail: nenhuma linha passa do limite nem termina sem CRLF, e o conteúdo chega igual', function () {
    $long = str_repeat('Preciso de um orçamento com urgência = já. ', 400);
    $html = "<p>{$long}</p>\n<p>.ponto no começo</p>\r\n<p>fim</p>";
    $text = "{$long}\n.ponto no começo\n\nfim 😀";
    [$headers, $body] = mlr_message('Site <a@b.co>', 'Oi', $html, $text);
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;

    check(preg_match('/(?<!\r)\n|\r(?!\n)/', $message) === 0, 'só CRLF');
    foreach (explode("\r\n", $message) as $line) {
        check(strlen($line) <= 78, 'linha de ' . strlen($line));
        check(preg_match('/^[\x20-\x7E\t]*$/D', $line) === 1, 'só ASCII: ' . $line);
    }

    preg_match('/boundary="([^"]+)"/', $message, $m);
    $parts = explode('--' . $m[1], $body);
    check_same(4, count($parts), 'texto, HTML e o fim');
    check_same("--\r\n", $parts[3]);
    foreach ([1 => ['text/plain', $text], 2 => ['text/html', $html]] as $i => [$type, $original]) {
        [$head, $content] = explode("\r\n\r\n", $parts[$i], 2);
        check(str_contains($head, "Content-Type: {$type}; charset=UTF-8"), $type);
        check(str_contains($head, 'Content-Transfer-Encoding: quoted-printable'), $type);
        $normal = static fn(string $s): string => str_replace("\r\n", "\n", $s);
        check_same($normal($original), rtrim($normal(quoted_printable_decode($content)), "\n"), $type);
    }
});

test('e-mail: assunto com acento, comprido ou com quebra de linha', function () {
    $subject = 'Inscrição confirmada: Oficina de introdução à marcenaria e à restauração de móveis antigos, 3ª edição';
    [$headers] = mlr_message('a@b.co', $subject, '', '');
    check_same($subject, mlr_header($headers, 'Subject'));
    foreach (explode("\r\n", implode("\r\n", $headers)) as $line) {
        check(strlen($line) <= 76, $line);
    }
    check(in_array('Subject: Novo contato', mlr_message('a@b.co', 'Novo contato', '', '')[0], true), 'só ASCII sai como está');
    check_same('a Bcc: x@y.z b', mlr_header(mlr_message('a@b.co', "a\r\nBcc: x@y.z\nb", '', '')[0], 'Subject'));
    $long = str_repeat('assunto ', 300) . 'fim';
    check_same($long, mlr_header(mlr_message('a@b.co', $long, '', '')[0], 'Subject'), 'ASCII longo é dobrado');
    check_same('=?UTF-8?Q?falso?=', mlr_header(mlr_message('a@b.co', '=?UTF-8?Q?falso?=', '', '')[0], 'Subject'));
});

test('e-mail: o nome de quem envia aceita acento, vírgula e o que já vem codificado', function () {
    $raw = static function (string $from): string {
        foreach (mlr_message($from, 'x', '', '')[0] as $header) {
            if (str_starts_with($header, 'From: ')) {
                return substr($header, 6);
            }
        }
        return '';
    };
    foreach ([
        'Café do João <oi@cafe.co>'        => 'Café do João <oi@cafe.co>',
        '"Café do João" <oi@cafe.co>'      => 'Café do João <oi@cafe.co>',
        'Silva, Costa & Cia. <a@b.co>'     => '"Silva, Costa & Cia." <a@b.co>',
        '"Silva, Costa" <a@b.co>'          => '"Silva, Costa" <a@b.co>',
        'Loja 24h <a@b.co>'                => 'Loja 24h <a@b.co>',
        '=?UTF-8?B?Q2Fmw6k=?= <a@b.co>'    => 'Café <a@b.co>',
        '<a@b.co>'                         => '<a@b.co>',
        'a@b.co'                           => 'a@b.co',
    ] as $from => $shown) {
        check(preg_match('/^[\x20-\x7E]*$/D', $raw($from)) === 1, 'só ASCII: ' . $raw($from));
        check_same($shown, iconv_mime_decode($raw($from), 0, 'UTF-8'), $from);
    }
});

test('e-mail: destinatário com quebra de linha é recusado antes de abrir a conexão', function () {
    // SMTP numa porta fechada desta máquina: se a recusa falhar, o teste
    // acusa sem que nada saia (com o mail(), sairia de verdade).
    $mailer = new Mailer('127.0.0.1', 1, 'u', 'p', 'a@b.test');
    foreach (["a@b.test\r\nRCPT TO:<x@y.test>", "a@b.test>\n", 'a@b.test> <x@y.test', ''] as $to) {
        $error = '';
        try {
            $mailer->send($to, 'x', 'x');
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
        check(str_contains($error, 'Invalid recipient'), 'recusa ' . json_encode($to) . ': ' . $error);
    }
});

test('e-mail: sem SMTP_FROM, o endereço sai do site, sem a porta', function () {
    $app = sib_boot(); // APP_URL = https://site.test
    check_same('noreply@site.test', mlr_from_env([])->from);
    check_same('noreply@site.test', mlr_from_env(['SMTP_FROM' => ''])->from);
    check_same('noreply@site.test', mlr_from_env(['SMTP_FROM' => 'Velk <noreply@example.com>'])->from, 'o exemplo do .env.example não é um endereço');
    check_same('Loja <a@b.co>', mlr_from_env(['SMTP_FROM' => 'Loja <a@b.co>'])->from);
    check_same('site@b.co', mlr_from_env(['SMTP_USER' => 'site@b.co'])->from, 'a conta do SMTP pode enviar por ela mesma');
    check_same('noreply@site.test', mlr_from_env(['SMTP_USER' => 'apikey'])->from);

    (new ReflectionProperty(Config::class, 'env'))->setValue($app->config, ['app' => ['url' => '']]);
    check_same('noreply@localhost', mlr_from_env([], ['HTTP_HOST' => 'localhost:8080'])->from);
    check_same('noreply@site.test', mlr_from_env([], ['HTTP_HOST' => 'www.site.test'])->from, 'o SPF do domínio não vale para o www');
    check_same('noreply@localhost', mlr_from_env([], ['HTTP_HOST' => 'a b<c>'])->from, 'Host inventado');
});
