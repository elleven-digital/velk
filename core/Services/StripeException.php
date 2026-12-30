<?php

declare(strict_types=1);

namespace Velk\Services;

/**
 * Pedido que o Stripe recusou. A mensagem é a dele, para o log; o código e o
 * parâmetro são o que o motor consulta para decidir o que fazer.
 *
 * https://docs.stripe.com/error-codes
 */
final class StripeException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $stripeCode = '',
        public readonly string $param = '',
    ) {
        parent::__construct($message);
    }
}
