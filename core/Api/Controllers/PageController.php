<?php

declare(strict_types=1);

namespace Velk\Api\Controllers;

use Velk\Admin\SlugConflicts;
use Velk\Api\ApiContext;
use Velk\Api\ApiError;
use Velk\Api\ApiFieldInput;
use Velk\Api\ApiInput;
use Velk\Api\ApiPermissions;
use Velk\Api\ApiResponse;
use Velk\Api\ApiTranslations;
use Velk\Api\Presenter;
use Velk\App;
use Velk\Config;
use Velk\Models\Page;
use Velk\Response;
use Velk\Services\PageService;

/**
 * `/pages` e `/pages/{key}`. A regra de gravação é a do PageService (a mesma
 * do painel). Há dois tipos de página: a do site.json (só campos, SEO e
 * traduções se editam; título, endereço, template e pai vêm do tema) e a
 * personalizada, criada pela API ou pelo painel.
 *
 * Ler nunca grava: uma página do site.json que ainda não tem linha no banco
 * sai com `fields` vazios, sem criar a linha.
 */
final class PageController
{
    /** Chaves que o GET devolve e a escrita ignora (ida e volta). */
    private const READ_ONLY = ['key', 'custom', 'url', 'updated_at'];

    /** Também ignoradas numa página do site.json: vêm do tema. */
    private const JSON_READ_ONLY = ['title', 'slug', 'template', 'parent'];

    private const WRITABLE = ['title', 'slug', 'template', 'parent', 'fields', 'seo', 'translations'];

    /** Páginas do site.json (menos a de 404, que não tem endereço) e depois as personalizadas. */
    public static function index(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('pages', ApiPermissions::READ);
        $config = App::instance()->config;

        $jsonKeys = [];
        foreach (array_keys($config->pages()) as $key) {
            if ((string) $key !== $config->notFoundPageKey()) {
                $jsonKeys[] = (string) $key;
            }
        }
        $page = $ctx->request->page();
        $perPage = $ctx->request->perPage();
        $offset = ($page - 1) * $perPage;
        $total = count($jsonKeys) + Page::countCustom();

        $rows = Page::withAllRows(static function () use ($jsonKeys, $config, $offset, $perPage): array {
            $rows = [];
            foreach (array_slice($jsonKeys, $offset, $perPage) as $key) {
                $rows[] = Presenter::page($key, Page::findByKey($key), $config, false);
            }
            $left = $perPage - count($rows);
            if ($left > 0) {
                foreach (Page::allCustom($left, max(0, $offset - count($jsonKeys))) as $custom) {
                    $rows[] = Presenter::page($custom->key, $custom, $config, false);
                }
            }
            return $rows;
        });
        return ApiResponse::list($rows, $page, $perPage, $total);
    }

    public static function show(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('pages', ApiPermissions::READ);
        [$key, $row] = self::find($params);
        return ApiResponse::data(Presenter::page($key, $row, App::instance()->config));
    }

    public static function create(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('pages', ApiPermissions::WRITE);
        $config = App::instance()->config;
        $body = $ctx->request->json();
        $errors = [];
        $warnings = [];

        ApiInput::rejectUnknown($body, array_merge(self::READ_ONLY, self::WRITABLE), $errors);

        // O serviço tem parâmetros string: valor de outro tipo seria TypeError.
        $title = self::text($body, 'title', false, $errors);
        $slug = self::text($body, 'slug', true, $errors);
        $template = self::text($body, 'template', false, $errors);
        $parent = self::text($body, 'parent', true, $errors);
        foreach (['title', 'template'] as $required) {
            if (!array_key_exists($required, $body)) {
                $errors[$required] = __raw('api.field.required');
            }
        }

        $data = [];
        $hasContent = array_key_exists('fields', $body) || array_key_exists('seo', $body) || array_key_exists('translations', $body);
        $templateDef = $template !== null ? $config->pageTemplate(trim($template)) : null;
        if ($template !== null && $templateDef === null) {
            $errors['template'] = __raw('pages.error_choose_valid_template');
        }
        if ($templateDef !== null && !isset($errors['template'])) {
            $defs = $config->resolveFields((array) ($templateDef['fields'] ?? []));
            $data = self::content($config, $body, $defs, null, true, false, $errors, $warnings);
        }

        if ($errors !== []) {
            throw ApiError::validation($errors);
        }

        $page = PageService::createCustom((string) $title, (string) ($slug ?? ''), (string) $template, $parent);
        $conflicts = null;
        if ($hasContent) {
            try {
                $result = PageService::updateCustom($page, $data);
            } catch (\Throwable $e) {
                // Sem metade de um POST: a página criada some.
                $page->delete();
                throw $e;
            }
            $page = $result->page;
            $conflicts = $result->slugConflicts;
        }
        $conflicts ??= SlugConflicts::forPage($page->key, $config);
        array_push($warnings, ...Presenter::slugConflictWarnings($conflicts));

        return ApiResponse::data(Presenter::page($page->key, $page, $config), 201, $warnings);
    }

    public static function update(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('pages', ApiPermissions::WRITE);
        [$key, $row] = self::find($params);
        $config = App::instance()->config;
        $body = $ctx->request->json();

        $result = $config->page($key) !== null
            ? self::updateJson($config, $key, $row, $body)
            : self::updateCustom($config, $row, $body);
        [$saved, $conflicts, $warnings] = $result;
        array_push($warnings, ...Presenter::slugConflictWarnings($conflicts));

        return ApiResponse::data(Presenter::page($key, $saved, $config), 200, $warnings);
    }

    public static function delete(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('pages', ApiPermissions::DELETE);
        [$key, $row] = self::find($params);
        if (App::instance()->config->page($key) !== null || $row === null) {
            throw ApiError::notDeletable();
        }
        $row->delete();
        return ApiResponse::noContent();
    }

    /**
     * A página da rota: a do site.json (a linha pode não existir) ou a
     * personalizada; senão 404. A chave do site.json vence, como no painel.
     *
     * @param array<string,string> $params
     * @return array{0: string, 1: ?Page}
     */
    private static function find(array $params): array
    {
        $key = (string) ($params['key'] ?? '');
        $row = Page::findByKey($key);
        if (App::instance()->config->page($key) !== null) {
            return [$key, $row];
        }
        if ($row === null || !$row->isCustom()) {
            throw ApiError::notFound();
        }
        return [$row->key, $row];
    }

    /**
     * PATCH numa página do site.json: só `fields`, `seo` e `translations`
     * valem; título, endereço, template e pai são ignorados.
     *
     * @param array<string,mixed> $body
     * @return array{0: Page, 1: list<array<string,mixed>>, 2: list<array<string,mixed>>}
     */
    private static function updateJson(Config $config, string $key, ?Page $row, array $body): array
    {
        $errors = [];
        $warnings = [];
        ApiInput::rejectUnknown($body, array_merge(self::READ_ONLY, self::JSON_READ_ONLY, self::WRITABLE), $errors);
        $defs = $config->resolveFields((array) ($config->page($key)['fields'] ?? []));
        $data = self::content($config, $body, $defs, $row, false, false, $errors, $warnings);
        if ($errors !== []) {
            throw ApiError::validation($errors);
        }
        $result = PageService::updateJson($key, (array) $config->page($key), $data);
        return [$result->page, $result->slugConflicts, $warnings];
    }

    /**
     * PATCH numa página personalizada. Chave ausente mantém o valor; valor
     * idêntico ao gravado não é checado de novo (o GET mandado de volta
     * inteiro não muda a página nem dá 422). Trocar de template valida os
     * campos contra as defs do novo e regrava o conjunto (o que o novo não
     * declara some).
     *
     * @param array<string,mixed> $body
     * @return array{0: Page, 1: list<array<string,mixed>>, 2: list<array<string,mixed>>}
     */
    private static function updateCustom(Config $config, Page $page, array $body): array
    {
        $errors = [];
        $warnings = [];
        ApiInput::rejectUnknown($body, array_merge(self::READ_ONLY, self::WRITABLE), $errors);

        $data = [];
        $stored = ['title' => $page->title, 'slug' => $page->slug ?? $page->key, 'template' => $page->template, 'parent' => $page->parentKey];
        foreach ($stored as $name => $current) {
            if (!array_key_exists($name, $body)) {
                continue;
            }
            $value = $body[$name];
            if (!ApiInput::isText($value, $name === 'parent' || $name === 'slug')) {
                $errors[$name] = __raw('validation.not_text');
            } else {
                if ($name === 'template' && is_string($value)) {
                    $value = trim($value);
                }
                if ($name === 'slug' && $value === null) {
                    // Como no POST (e nos itens e termos): null deriva do
                    // título, o enviado ou o gravado. Nada que vire slug é o
                    // erro de slug do serviço.
                    $title = is_string($body['title'] ?? null) ? $body['title'] : (string) $page->title;
                    $value = PageService::sanitizeSlug($title);
                }
                if ($value !== $current) {
                    $data[$name] = $value ?? '';
                }
            }
        }

        $template = (string) $page->template;
        $switch = false;
        if (isset($data['template'])) {
            $template = $data['template'];
            $switch = true;
            if ($config->pageTemplate($template) === null) {
                $errors['template'] = __raw('pages.error_invalid_template');
            }
        } elseif (!isset($errors['template']) && $config->pageTemplate($template) === null
            && (array_key_exists('fields', $body) || array_key_exists('seo', $body) || ($body['translations'] ?? []) !== [])) {
            // Sem um template válido não se sabe quais campos a página tem:
            // gravá-los apagaria todos (o painel também recusa).
            $errors['template'] = __raw('pages.error_invalid_template');
        }

        if (!isset($errors['template'])) {
            $defs = $config->resolveFields((array) ($config->pageTemplate($template)['fields'] ?? []));
            $data += self::content($config, $body, $defs, $page, false, $switch, $errors, $warnings);
        }
        if ($errors !== []) {
            throw ApiError::validation($errors);
        }

        $result = PageService::updateCustom($page, $data);
        return [$result->page, $result->slugConflicts, $warnings];
    }

    /**
     * `fields`, `seo` e `translations` do corpo convertidos no `$data` do
     * serviço (`fields`, `*_translations`); os erros e avisos vão para os
     * arrays por referência. `$switch` é a troca de template: regrava os
     * campos mesmo sem `fields` no corpo e mantém o campo igual nos dois
     * templates (ApiInput::carryOver), mais o SEO. `$creating` exige os
     * `required`.
     *
     * @param array<string,mixed>       $body
     * @param list<array<string,mixed>> $contentDefs os campos do template ou do site.json, sem os de SEO
     * @param array<string,string>      $errors
     * @param list<array<string,mixed>> $warnings
     * @return array<string,mixed>
     */
    private static function content(Config $config, array $body, array $contentDefs, ?Page $page, bool $creating, bool $switch, array &$errors, array &$warnings): array
    {
        [$content, $seo] = Presenter::splitSeo(array_merge($contentDefs, $config->seoFields()), $config);
        $existing = $page?->fields ?? [];
        $data = [];

        $contentExisting = $existing;
        $packs = $page?->fieldsTranslations ?? [];
        if ($switch) {
            $old = $config->pageTemplate((string) $page->template);
            $oldDefs = $old !== null ? $config->resolveFields((array) ($old['fields'] ?? [])) : null;
            $contentExisting = ApiInput::carryOver($existing, $oldDefs, $content, $warnings, $body['fields'] ?? []);
            $packs = ApiInput::carryOverPacks($packs, $oldDefs, $content, $seo);
        }

        $values = null;
        if ($creating || $switch || array_key_exists('fields', $body) || array_key_exists('seo', $body)) {
            // Ausente = nada muda ali; presente tem de ser objeto (null também é erro).
            $results = [
                ApiFieldInput::normalize($content, array_key_exists('fields', $body) ? $body['fields'] : [], $contentExisting, $creating, 'fields'),
                ApiFieldInput::normalize($seo, array_key_exists('seo', $body) ? $body['seo'] : [], $existing, $creating, 'seo'),
            ];
            $values = [];
            foreach ($results as $result) {
                $values += $result['values'];
                $errors += $result['errors'];
                array_push($warnings, ...$result['warnings']);
            }
            // O conjunto inteiro, como no painel: o que o site.json não
            // declara mais sai.
            $data['fields'] = $values;
        }

        if (array_key_exists('translations', $body)) {
            $result = ApiTranslations::updates(
                $body['translations'],
                $packs,
                array_merge($content, $seo),
                $values ?? $existing
            );
            $errors += $result['errors'];
            array_push($warnings, ...$result['warnings']);
            $data += ApiInput::translationData($result);
        }
        if ($switch) {
            $updates = ApiInput::packUpdates($page->fieldsTranslations, $packs, $data['fields_translations'] ?? []);
            if ($updates !== []) {
                $data['fields_translations'] = $updates;
            }
        }
        return $data;
    }

    /**
     * Um texto do corpo, ou null se ausente (ou null, quando `$nullable`).
     * Outro tipo é erro de validação.
     *
     * @param array<string,mixed>  $body
     * @param array<string,string> $errors
     */
    private static function text(array $body, string $name, bool $nullable, array &$errors): ?string
    {
        if (!array_key_exists($name, $body)) {
            return null;
        }
        $value = $body[$name];
        if (!ApiInput::isText($value, $nullable)) {
            $errors[$name] = __raw('validation.not_text');
        }
        return is_string($value) ? $value : null;
    }
}
