<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\Admin\SlugConflicts;
use Velk\App;
use Velk\Models\Term;
use Velk\TemplateResolver;

/**
 * A regra de gravação de um termo, a mesma para o painel e para a API: o
 * controller (ou o endpoint) só traduz a requisição em `$data` e o resultado
 * em resposta.
 *
 * `$data` traz só o que muda. Num termo existente, chave ausente = mantém o
 * valor atual (é disso que o PATCH parcial da API depende). Valida tudo antes
 * de escrever, na ordem do painel, e para no primeiro erro.
 */
final class TermService
{
    /**
     * Cria (`$term` null) ou edita um termo da taxonomia `$taxonomy`.
     *
     * Chaves de `$data`, todas opcionais:
     * - `name`, `slug` (`''` = derivar do nome), `template`, `parent_id` (só
     *   em taxonomia hierárquica; fora dela é ignorado e toda gravação zera
     *   o pai, como o painel sempre fez);
     * - `fields`: os valores já coletados dos campos do template; substitui o
     *   conjunto inteiro;
     * - `name_translations`, `slug_translations`, `fields_translations`:
     *   atualizações por idioma, valor ou null para remover o idioma.
     *
     * Num termo novo, `name` é obrigatório.
     *
     * @throws ValidationException
     */
    public static function save(string $taxonomy, ?Term $term, array $data): TermSaveResult
    {
        $app = App::instance();
        $config = $app->config->taxonomy($taxonomy);
        if ($config === null) {
            throw new \InvalidArgumentException("Taxonomia '{$taxonomy}' não encontrada.");
        }
        if ($term !== null && $term->taxonomy !== $taxonomy) {
            throw new \InvalidArgumentException("O termo {$term->id} não é da taxonomia '{$taxonomy}'.");
        }
        $isNew = $term === null;
        $mode = TemplateResolver::mode($config);

        // 1. Template: no modo list é obrigatório e a chave tem de existir.
        //    Fora dele o termo não guarda template.
        $template = $term?->template;
        if (array_key_exists('template', $data)) {
            $template = TextRules::text('template', $data['template']);
            $template = $mode === 'list' ? $template : '';
            $template = $template !== '' ? $template : null;
        }
        if ($mode === 'list' && ($isNew || array_key_exists('template', $data))) {
            if ($template === null || !isset(TemplateResolver::options($config)[$template])) {
                throw new ValidationException(['template' => __('terms.error_choose_template')]);
            }
        }

        // 2. Pai: só em taxonomia hierárquica. Vem antes do slug, que é único
        //    entre irmãos.
        $hierarchical = $app->config->isTaxonomyHierarchical($taxonomy);
        $parentId = $hierarchical ? $term?->parentId : null;
        $parentGiven = $hierarchical && array_key_exists('parent_id', $data);
        if ($parentGiven) {
            $parentId = $data['parent_id'] === null || $data['parent_id'] === '' ? null : (int) $data['parent_id'];
            $error = self::parentError($taxonomy, $parentId, $term?->id);
            if ($error !== null) {
                throw new ValidationException(['parent_id' => $error]);
            }
        }

        // 3. Nome.
        $name = $term?->name;
        if (array_key_exists('name', $data) || $isNew) {
            $name = TextRules::text('name', $data['name'] ?? null);
            if ($name === '') {
                throw new ValidationException(['name' => __('terms.error_name_required')]);
            }
        }

        // Tudo validado: monta o que vai para o banco.
        $payload = [];
        if (array_key_exists('name', $data) || $isNew) {
            $payload['name'] = $name;
        }
        if (array_key_exists('template', $data) || $isNew) {
            $payload['template'] = $template;
        }
        // Taxonomia plana não tem pai: toda gravação o zera (um pai que sobrou
        // de quando ela era hierárquica sai aqui, como no painel de antes).
        if ($parentGiven || $isNew || !$hierarchical) {
            $payload['parent_id'] = $parentId;
        }

        // Slug: refeito quando vem, quando o termo é novo ou quando o pai muda
        // (o slug atual pode colidir com um irmão novo). Fora disso fica.
        $parentChanged = ($parentGiven || !$hierarchical) && $parentId !== $term?->parentId;
        if (array_key_exists('slug', $data) || $isNew || $parentChanged) {
            $slug = array_key_exists('slug', $data) ? TextRules::text('slug', $data['slug']) : (string) $term?->slug;
            if ($slug === '') {
                $slug = (string) $name;
            }
            $unique = self::uniqueSlug($taxonomy, slugify($slug), $term?->id, $parentId);
            TextRules::length('slug', $unique);
            $payload['slug'] = $unique;
        }

        $defs = $app->config->resolveFields(TemplateResolver::fieldsFor($config, $template));
        VariantService::ensureForFields($defs, (array) ($data['fields'] ?? []), (array) ($data['fields_translations'] ?? []));
        if (array_key_exists('fields', $data)) {
            $payload['fields'] = (array) $data['fields'];
        }

        foreach (['name_translations' => 'nameTranslations', 'slug_translations' => 'slugTranslations', 'fields_translations' => 'fieldsTranslations'] as $key => $property) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $updates = (array) $data[$key];
            if ($key !== 'fields_translations') {
                $updates = TextRules::translations($key, $updates);
            }
            if ($key === 'slug_translations') {
                // null remove o idioma; o resto grava o que o slugify devolver,
                // como o painel sempre fez.
                foreach ($updates as $code => $value) {
                    $updates[$code] = $value === null ? null : slugify($value);
                }
            }
            $payload[$key] = Translations::merge($term?->{$property} ?? [], $updates);
        }

        $id = $app->db->transaction(function () use ($taxonomy, $term, $payload): int {
            if ($term === null) {
                $payload['taxonomy'] = $taxonomy;
                // Termo novo entra no fim, para não bagunçar ordem curada. Só
                // ao criar: editar não empurra o termo para o fim.
                if (Term::manualOrder($taxonomy)) {
                    $payload['sort_order'] = Term::nextSortOrder($taxonomy);
                }
                return Term::create($payload)->id;
            }
            $term->save($payload);
            return $term->id;
        });

        $saved = Term::find($id) ?? throw new \RuntimeException('Termo sumiu depois de gravado.');
        return new TermSaveResult($saved, SlugConflicts::forTerm($saved));
    }

    /**
     * O pai tem de existir, ser da mesma taxonomia e não ser o próprio termo
     * nem um descendente dele (ciclo). null = raiz, sempre vale.
     */
    private static function parentError(string $taxonomy, ?int $parentId, ?int $selfId): ?string
    {
        if ($parentId === null) return null;

        $parent = Term::find($parentId);
        if ($parent === null || $parent->taxonomy !== $taxonomy) {
            return __('terms.error_invalid_parent');
        }
        if ($selfId !== null) {
            if ($parentId === $selfId) {
                return __('terms.error_self_parent');
            }
            if (in_array($parentId, Term::descendantIds($selfId), true)) {
                return __('terms.error_parent_cycle');
            }
        }
        return null;
    }

    /**
     * Slug único entre IRMÃOS (mesma taxonomia e mesmo pai), com sufixo -2,
     * -3… na colisão. Em taxonomia não hierárquica o pai é null e a
     * unicidade vale entre os termos-raiz.
     */
    private static function uniqueSlug(string $taxonomy, string $slug, ?int $excludeId, ?int $parentId): string
    {
        $db = App::instance()->db;
        $base = $slug;
        $counter = 1;
        while (true) {
            $parentCond = $parentId === null ? 'parent_id IS NULL' : 'parent_id = ?';
            $sql = "SELECT id FROM terms WHERE taxonomy = ? AND {$parentCond} AND slug = ?";
            $params = $parentId === null ? [$taxonomy, $slug] : [$taxonomy, $parentId, $slug];
            if ($excludeId !== null) {
                $sql .= ' AND id <> ?';
                $params[] = $excludeId;
            }
            if ($db->fetch($sql . ' LIMIT 1', $params) === null) {
                return $slug;
            }
            $counter++;
            $slug = $base . '-' . $counter;
        }
    }
}
