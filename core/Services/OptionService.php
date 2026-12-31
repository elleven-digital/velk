<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\App;
use Velk\Models\Option;

/** A regra de gravação de um grupo de opções (painel e API). */
final class OptionService
{
    /**
     * Grava o grupo `$key`. `$values` são os valores completos e já coletados
     * do grupo. `$translationUpdates` é por idioma: um mapa de campos grava,
     * null remove o idioma; `$activeUpdates` liga e desliga a tradução. Só os
     * idiomas presentes são tocados. Grupo com `translatable: false`, ou site
     * sem i18n, ignora as traduções.
     *
     * @param array<string,mixed> $values
     * @param array<string,mixed|null> $translationUpdates
     * @param array<string,bool|null> $activeUpdates
     */
    public static function save(string $key, array $values, array $translationUpdates, array $activeUpdates = []): void
    {
        $config = App::instance()->config;
        $pageDef = $config->optionGroup($key);
        if ($pageDef === null) {
            throw new ValidationException(['key' => __('options.error_not_found', ['key' => $key])]);
        }

        $fieldDefs = $config->resolveFields((array) ($pageDef['fields'] ?? []));
        VariantService::ensureForFields($fieldDefs, $values, $translationUpdates);

        App::instance()->db->transaction(static function () use ($config, $pageDef, $key, $values, $translationUpdates, $activeUpdates): void {
            Option::setGroup($key, $values);

            // Um grupo `translatable: false` (o de assinaturas) não grava traduções.
            if ($config->isI18nEnabled() && ($pageDef['translatable'] ?? true) !== false) {
                $maps = Translations::merged(
                    ['fields' => Option::getTranslations($key), 'active_translations' => Option::getActiveTranslations($key)],
                    ['fields' => $translationUpdates, 'active_translations' => $activeUpdates]
                );
                Option::setTranslations($key, $maps['fields'], $maps['active_translations']);
            }
        });
    }
}
