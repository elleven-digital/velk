<?php

declare(strict_types=1);

namespace Velk\Api;

/**
 * Erro que a API devolve ao cliente. `errorCode` é um identificador fixo em
 * inglês (o cliente decide por ele); a mensagem sai do catálogo do painel, no
 * idioma `admin.locale`. O ApiKernel converte em resposta com ApiResponse.
 */
final class ApiError extends \RuntimeException
{
    /** O `code` do JSON (o `$code` da Exception é int e não pode ser redeclarado). */
    public readonly string $errorCode;

    /**
     * @param array<string, string> $fields  erros por campo (422)
     * @param ?int $retryAfter  segundos, vira `Retry-After` (429, 503)
     * @param list<string> $allow  métodos aceitos, vira `Allow` (405)
     */
    public function __construct(
        public readonly int $status,
        string $code,
        string $message,
        public readonly array $fields = [],
        public readonly ?int $retryAfter = null,
        public readonly array $allow = [],
    ) {
        parent::__construct($message);
        $this->errorCode = $code;
    }

    public static function notFound(): self
    {
        return new self(404, 'not_found', __raw('api.error.not_found'));
    }

    /** Rota de envios num formulário de inscrições (ou o inverso): 404 com a rota certa na mensagem. */
    public static function wrongFormKind(bool $registrations): self
    {
        return new self(404, 'not_found', __raw($registrations ? 'api.error.use_registrations' : 'api.error.use_submissions'));
    }

    public static function forbidden(): self
    {
        return new self(403, 'forbidden', __raw('api.error.forbidden'));
    }

    /** Sem token, token errado e token expirado: a mesma resposta nos três. */
    public static function unauthorized(): self
    {
        return new self(401, 'invalid_token', __raw('api.error.invalid_token'));
    }

    /** @param array<string, string> $fields */
    public static function validation(array $fields): self
    {
        return new self(422, 'validation_failed', __raw('api.error.validation_failed'), $fields);
    }

    /** Página do site.json: existe no tema, não se exclui pela API. */
    public static function notDeletable(): self
    {
        return new self(422, 'not_deletable', __raw('api.error.not_deletable'));
    }

    /** @param list<string> $allow */
    public static function methodNotAllowed(array $allow = []): self
    {
        return new self(405, 'method_not_allowed', __raw('api.error.method_not_allowed'), allow: $allow);
    }

    /** `$message`: a do MediaService, que diz o limite daquele tipo de arquivo. */
    public static function tooLarge(?string $message = null): self
    {
        return new self(413, 'too_large', $message ?? __raw('api.error.too_large'));
    }

    /** Upload sem o campo `file` (ou com ele vazio). */
    public static function noFile(): self
    {
        return new self(422, 'no_file', __raw('media.error_no_file'));
    }

    /** Upload recusado: `$message` é a do MediaService. */
    public static function uploadFailed(string $message): self
    {
        return new self(422, 'upload_failed', $message);
    }

    public static function invalidJson(): self
    {
        return new self(422, 'invalid_json', __raw('api.error.invalid_json'));
    }

    public static function tooManyAttempts(int $retryAfter): self
    {
        return new self(429, 'too_many_attempts', __raw('api.error.too_many_attempts'), retryAfter: $retryAfter);
    }

    public static function httpsRequired(): self
    {
        return new self(403, 'https_required', __raw('api.error.https_required'));
    }

    /** Mensagem genérica: o detalhe da exceção fica só no error_log. */
    public static function serverError(): self
    {
        return new self(500, 'server_error', __raw('api.error.server_error'));
    }

    public static function maintenance(?int $retryAfter = null): self
    {
        return new self(503, 'maintenance', __raw('api.error.maintenance'), retryAfter: $retryAfter);
    }
}
