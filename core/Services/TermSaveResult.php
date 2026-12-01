<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\Models\Term;

/** O que TermService::save() devolve: o termo relido do banco e os avisos de slug. */
final class TermSaveResult
{
    /** @param list<array<string,mixed>> $slugConflicts saída de SlugConflicts::forTerm() */
    public function __construct(
        public readonly Term $term,
        public readonly array $slugConflicts,
    ) {
    }
}
