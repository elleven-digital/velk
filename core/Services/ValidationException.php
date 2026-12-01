<?php

declare(strict_types=1);

namespace Velk\Services;

/**
 * Dado recusado por um serviço de gravação (ItemService e os que vierem).
 *
 * `errors` é chave → mensagem, a chave no formato do dado de entrada
 * (`title`, `parent_id`, `terms.categoria`). O painel mostra a primeira
 * mensagem num flash; a API devolve o mapa inteiro num 422.
 */
final class ValidationException extends \RuntimeException
{
    /** @param array<string,string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct((string) (reset($errors) ?: ''));
    }
}
