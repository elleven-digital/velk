<?php

declare(strict_types=1);

namespace Velk\Api\Controllers;

use Velk\Api\ApiContext;
use Velk\Api\ApiError;
use Velk\Api\ApiFieldInput;
use Velk\Api\ApiInput;
use Velk\Api\ApiPermissions;
use Velk\Api\ApiResponse;
use Velk\Api\ApiTranslations;
use Velk\Api\Presenter;
use Velk\App;
use Velk\Models\Term;
use Velk\Response;
use Velk\Services\TermService;
use Velk\TemplateResolver;

/**
 * `/terms/{taxonomy}` e `/terms/{taxonomy}/{id}`. A regra de gravação é a do
 * TermService (a mesma do painel). Termo não se exclui pela API: sem rota
 * DELETE, o roteador responde 405.
 *
 * Taxonomia inexistente é 404 antes de olhar a permissão: a área
 * `terms:{taxonomia}` nem existe.
 */
final class TermController
{
    /** Chaves que o GET devolve e a escrita ignora (ida e volta). */
    private const READ_ONLY = ['id', 'taxonomy', 'url', 'sort_order'];

    private const WRITABLE = ['name', 'slug', 'template', 'parent_id', 'fields', 'translations'];

    public static function index(ApiContext $ctx, array $params): Response
    {
        $taxonomy = self::area($ctx, $params, ApiPermissions::READ);
        $extra = self::filters($ctx->request->request->query);

        $page = $ctx->request->page();
        $perPage = $ctx->request->perPage();
        $total = Term::count($taxonomy, $extra);
        $terms = Term::all($taxonomy, $perPage, ($page - 1) * $perPage, $extra);

        $config = App::instance()->config;
        $rows = array_map(static fn(Term $term): array => Presenter::term($term, $config), $terms);
        return ApiResponse::list($rows, $page, $perPage, $total);
    }

    public static function show(ApiContext $ctx, array $params): Response
    {
        $taxonomy = self::area($ctx, $params, ApiPermissions::READ);
        return ApiResponse::data(Presenter::term(self::find($taxonomy, $params), App::instance()->config));
    }

    public static function create(ApiContext $ctx, array $params): Response
    {
        $taxonomy = self::area($ctx, $params, ApiPermissions::WRITE);
        return self::save($ctx, $taxonomy, null);
    }

    public static function update(ApiContext $ctx, array $params): Response
    {
        $taxonomy = self::area($ctx, $params, ApiPermissions::WRITE);
        return self::save($ctx, $taxonomy, self::find($taxonomy, $params));
    }

    /** A taxonomia da rota: 404 se não existe, 403 se o token não tem a ação. */
    private static function area(ApiContext $ctx, array $params, string $action): string
    {
        $taxonomy = (string) ($params['taxonomy'] ?? '');
        if (App::instance()->config->taxonomy($taxonomy) === null) {
            throw ApiError::notFound();
        }
        $ctx->requirePermission("terms:{$taxonomy}", $action);
        return $taxonomy;
    }

    /** O termo da rota, da taxonomia da rota; senão 404. */
    private static function find(string $taxonomy, array $params): Term
    {
        $term = Term::find((int) ($params['id'] ?? 0));
        if ($term === null || $term->taxonomy !== $taxonomy) {
            throw ApiError::notFound();
        }
        return $term;
    }

    /**
     * POST (`$term` null) e PATCH. Checa o corpo inteiro e junta os erros;
     * só chama o serviço se não houver nenhum. Num PATCH, chave ausente
     * mantém o valor, e um valor idêntico ao gravado não é checado de novo
     * (o GET mandado de volta inteiro não muda o termo nem dá 422).
     */
    private static function save(ApiContext $ctx, string $taxonomy, ?Term $term): Response
    {
        $config = App::instance()->config;
        $def = $config->taxonomy($taxonomy) ?? [];
        $creating = $term === null;
        $body = $ctx->request->json();
        $errors = [];
        $warnings = [];
        $data = self::topLevel($taxonomy, $body, $term, $errors);

        // Template: as defs dos campos dependem dele. No modo list tem de
        // existir (o serviço também confere); fora dele o termo não guarda
        // template e o valor enviado é ignorado.
        $mode = TemplateResolver::mode($def);
        $template = $mode === 'list' ? $term?->template : null;
        $templateGiven = $mode === 'list' && array_key_exists('template', $data);
        if ($mode !== 'list') {
            unset($data['template']);
        } elseif ($templateGiven) {
            $template = $data['template'] !== null && trim($data['template']) !== '' ? trim($data['template']) : null;
        }
        // Com campos por template, sem um template válido não se sabe quais
        // campos o termo tem: gravá-los apagaria todos (o painel também recusa).
        $perTemplate = $mode === 'list' && TemplateResolver::fieldsMode($def) === 'per_template';
        $writesFields = array_key_exists('fields', $body) || ($body['translations'] ?? []) !== [];
        if ($mode === 'list' && ($creating || $templateGiven || ($perTemplate && $writesFields)) && !isset($errors['template'])
            && ($template === null || !isset(TemplateResolver::options($def)[$template]))) {
            $errors['template'] = __raw('terms.error_choose_template');
        }
        // site.json inválido (só parte dos templates com `fields`): gravar os
        // campos apagaria todos, e trocar o template deixaria os do antigo.
        if (!$creating && ($writesFields || $templateGiven) && TemplateResolver::hasMixedFields($def)) {
            $errors['template'] = __raw('api.template.mixed_fields');
        }
        $templateOk = !isset($errors['template']);

        $defs = $config->resolveFields(TemplateResolver::fieldsFor($def, $template));
        $existing = $term?->fields ?? [];

        // Na troca de template com campos por template fica o campo igual nos
        // dois (ApiInput::carryOver). Os campos são regravados mesmo sem
        // `fields` no corpo, para os valores do template antigo não
        // sobreviverem.
        $switch = !$creating && $templateGiven && $perTemplate && $template !== $term->template;
        $contentExisting = $existing;
        $packs = $term?->fieldsTranslations ?? [];
        if ($switch && $templateOk) {
            $oldDefs = isset(TemplateResolver::options($def)[(string) $term->template])
                ? $config->resolveFields(TemplateResolver::fieldsFor($def, $term->template))
                : null;
            $contentExisting = ApiInput::carryOver($existing, $oldDefs, $defs, $warnings, $body['fields'] ?? []);
            $packs = ApiInput::carryOverPacks($packs, $oldDefs, $defs, []);
        }

        $values = null;
        if ($templateOk && ($creating || $switch || array_key_exists('fields', $body))) {
            // Ausente = nada muda ali; presente tem de ser objeto (null também é erro).
            $result = ApiFieldInput::normalize($defs, array_key_exists('fields', $body) ? $body['fields'] : [], $contentExisting, $creating, 'fields');
            $values = $result['values'];
            $errors += $result['errors'];
            array_push($warnings, ...$result['warnings']);
            // O conjunto inteiro, como no painel: o que o site.json não
            // declara mais sai.
            $data['fields'] = $values;
        }

        if ($templateOk && array_key_exists('translations', $body)) {
            $result = ApiTranslations::updates(
                $body['translations'],
                ['fields' => $packs] + ApiTranslations::stored($term),
                $defs,
                $values ?? $existing,
                'name'
            );
            $errors += $result['errors'];
            array_push($warnings, ...$result['warnings']);
            $data += ApiInput::translationData($result, 'name');
        }
        if ($switch && $templateOk) {
            $updates = ApiInput::packUpdates($term->fieldsTranslations, $packs, $data['fields_translations'] ?? []);
            if ($updates !== []) {
                $data['fields_translations'] = $updates;
            }
        }

        if ($errors !== []) {
            throw ApiError::validation($errors);
        }

        $saved = TermService::save($taxonomy, $term, $data);
        $requested = ApiInput::requestedSlug($data, 'name', $term?->name, $term?->slug);
        array_push($warnings, ...Presenter::slugAdjustedWarnings($requested, $saved->term->slug));
        array_push($warnings, ...Presenter::slugConflictWarnings($saved->slugConflicts));

        return ApiResponse::data(Presenter::term($saved->term, $config), $creating ? 201 : 200, $warnings);
    }

    /**
     * As chaves de topo do corpo: as só de leitura são ignoradas, as
     * desconhecidas são erro, e nome, slug, template e pai têm o tipo checado
     * (valor torto aqui seria TypeError no serviço). Num PATCH, valor
     * idêntico ao gravado não entra no `$data`.
     *
     * @param array<string,mixed>  $body
     * @param array<string,string> $errors
     * @return array<string,mixed> o `$data` do TermService, sem campos e traduções
     */
    private static function topLevel(string $taxonomy, array $body, ?Term $term, array &$errors): array
    {
        $creating = $term === null;
        $data = [];

        ApiInput::rejectUnknown($body, array_merge(self::READ_ONLY, self::WRITABLE), $errors);

        // Texto; slug e template aceitam null (slug null = derivar do nome).
        $current = ['name' => $term?->name, 'slug' => $term?->slug, 'template' => $term?->template];
        foreach ($current as $key => $stored) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $value = $body[$key];
            if (!ApiInput::isText($value, $key === 'slug' || $key === 'template')) {
                $errors[$key] = __raw('validation.not_text');
            } elseif ($creating || $value !== $stored) {
                $data[$key] = $key === 'slug' && $value === null ? '' : $value;
            }
        }
        if ($creating && !array_key_exists('name', $body)) {
            $errors['name'] = __raw('api.field.required');
        }

        if (array_key_exists('parent_id', $body)) {
            $parent = $body['parent_id'];
            if ($parent !== null && !(is_int($parent) && $parent > 0)) {
                $errors['parent_id'] = __raw('api.field.not_id');
            } elseif (!App::instance()->config->isTaxonomyHierarchical($taxonomy)) {
                // Taxonomia plana não tem pai (null volta no GET, e é aceito).
                if ($parent !== null) {
                    $errors['parent_id'] = __raw('api.field.unknown');
                }
            } elseif ($creating || $parent !== $term->parentId) {
                $data['parent_id'] = $parent;
            }
        }

        return $data;
    }

    /**
     * O filtro `parent` da lista (id ou `root`) no formato `[cláusulas,
     * parâmetros]` do Term::all(). Valor inválido é 422.
     *
     * @param array<string,mixed> $query
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private static function filters(array $query): array
    {
        $clauses = [];
        $params = [];
        if (array_key_exists('parent', $query)) {
            $parent = $query['parent'];
            if ($parent === 'root') {
                $clauses[] = 'parent_id IS NULL';
            } elseif (ApiInput::isId($parent)) {
                $clauses[] = 'parent_id = ?';
                $params[] = (int) $parent;
            } else {
                throw ApiError::validation(['parent' => __raw('api.query.invalid_term_parent')]);
            }
        }
        return [$clauses, $params];
    }
}
