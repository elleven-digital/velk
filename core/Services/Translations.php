<?php

declare(strict_types=1);

namespace Velk\Services;

/** Regra única de mesclar traduções por idioma (painel, ItemService, TermService). */
final class Translations
{
    /**
     * Aplica as atualizações por idioma sobre o mapa atual: só os idiomas
     * presentes em `$updates` são tocados; valor grava, null remove o idioma.
     *
     * @param array<string,mixed> $existing
     * @param array<string,mixed|null> $updates
     * @return array<string,mixed>
     */
    public static function merge(array $existing, array $updates): array
    {
        $merged = $existing;
        foreach ($updates as $code => $value) {
            if ($value === null) {
                unset($merged[$code]);
            } else {
                $merged[$code] = $value;
            }
        }
        return $merged;
    }
}
