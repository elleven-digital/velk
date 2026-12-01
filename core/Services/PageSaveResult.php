<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\Models\Page;

/** O que PageService::updateCustom() e updateJson() devolvem: a página relida do banco e os avisos de slug. */
final class PageSaveResult
{
    /** @param list<array<string,mixed>> $slugConflicts saída de SlugConflicts::forPage() */
    public function __construct(
        public readonly Page $page,
        public readonly array $slugConflicts,
    ) {
    }
}
