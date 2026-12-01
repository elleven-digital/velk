<?php

declare(strict_types=1);

namespace Velk\Services;

/**
 * Upload acima do limite da categoria do arquivo. É um RuntimeException (o
 * painel captura \Throwable e mostra a mensagem); a API a distingue para
 * responder 413.
 */
final class MediaTooLargeException extends \RuntimeException
{
}
