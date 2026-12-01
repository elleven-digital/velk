<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\Models\Item;

/** O que ItemService::save() devolve: o item relido do banco e os avisos de slug. */
final class ItemSaveResult
{
    /** @param list<array<string,mixed>> $slugConflicts saída de SlugConflicts::forItem() */
    public function __construct(
        public readonly Item $item,
        public readonly array $slugConflicts,
    ) {
    }
}
