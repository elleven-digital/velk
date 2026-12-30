<?php

declare(strict_types=1);

namespace Velk\Commands;

/**
 * O que um comando de conteúdo recusou. Quem mostra é o bin/velk, no formato
 * pedido: texto na stderr com saída 1, ou `{"ok": false, …}` no stdout.
 */
final class CommandError extends \RuntimeException
{
    /** @param array<int|string,mixed> $details */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
