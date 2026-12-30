<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\Admin\SlugConflicts;
use Velk\App;
use Velk\Models\Language;
use Velk\Models\Page;
use Velk\RootAddress;

/**
 * A regra de gravação de página, a mesma para o painel e para a API: o
 * controller (ou o endpoint) só traduz a requisição em `$data` e o resultado
 * em resposta.
 *
 * Numa página existente, chave ausente em `$data` = mantém o valor atual (é
 * disso que o PATCH parcial da API depende). Valida tudo antes de escrever e
 * junta os erros por campo, porque a tela de página personalizada mostra um
 * erro em cada campo.
 */
final class PageService
{
    /** Tamanho das colunas de `pages`: slug e parent_key VARCHAR(200), template VARCHAR(100). */
    private const SLUG_MAX = 200;
    private const TEMPLATE_MAX = 100;
    private const PARENT_MAX = 200;

    /**
     * Converte um texto em slug de URL: translitera acentos quando o iconv
     * existe, minúsculas, o que não for a-z0-9 vira um hífen só, sem hífen
     * nas pontas. Mesma abordagem do slugify() do Content.
     */
    public static function sanitizeSlug(string $s): string
    {
        $s = trim($s);
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($converted) && $converted !== '') {
                $s = $converted;
            }
        }
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        return trim($s, '-');
    }

    /**
     * Cria uma página personalizada. `$slug` vazio deriva do título;
     * `$parentKey` null ou '' = raiz.
     *
     * @throws ValidationException com as chaves `title`, `slug`, `template`, `parent`
     */
    public static function createCustom(string $title, string $slug, string $template, ?string $parentKey): Page
    {
        $config = App::instance()->config;
        $errors = [];

        $title = self::attempt($errors, fn() => TextRules::text('title', $title));
        if ($title === '') {
            $errors['title'] = __('pages.error_title_required');
        }

        $slugOk = true;
        $slug = self::attempt($errors, fn() => TextRules::text('slug', $slug, self::SLUG_MAX));
        if ($slug !== null) {
            $slug = self::sanitizeSlug($slug);
            if ($slug === '' && $title !== null) {
                // Vazio depois de sanitizado: tenta derivar do título.
                $slug = self::sanitizeSlug($title);
                if ($slug === '') {
                    $errors['slug'] = __('pages.error_slug_required_chars');
                }
            }
        }
        if ($slug !== null && !isset($errors['slug'])) {
            $slugOk = self::attempt($errors, fn() => TextRules::length('slug', $slug, self::SLUG_MAX) ?? true) === true;
        }

        $template = self::attempt($errors, fn() => TextRules::text('template', $template, self::TEMPLATE_MAX));
        if ($template !== null && !isset($config->pageTemplates()[$template])) {
            $errors['template'] = __('pages.error_choose_valid_template');
        }

        $parent = self::attempt($errors, fn() => TextRules::text('parent', $parentKey, self::PARENT_MAX));
        if ($parent !== null) {
            $error = self::parentError($parent, null);
            if ($error !== null) {
                $errors['parent'] = $error;
            }
        }

        if ($slug !== null && $slug !== '' && $slugOk && $parent !== null && !isset($errors['slug'])) {
            $error = self::slugError($slug, null, $parent);
            if ($error !== null) {
                $errors['slug'] = $error;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return Page::createCustom($slug, $title, $template, [], $parent === '' ? null : $parent);
    }

    /**
     * Edita uma página personalizada.
     *
     * Chaves de `$data`, todas opcionais (ausente = mantém):
     * - `title`, `slug`, `template`, `parent` (page_key do pai, `''` = raiz);
     * - `fields`: valores já coletados dos campos do template; substitui o
     *   conjunto inteiro;
     * - `title_translations`, `slug_translations`, `fields_translations`:
     *   atualizações por idioma, valor ou null para remover o idioma.
     *
     * @throws ValidationException com as chaves `title`, `slug`, `template`, `parent`
     */
    public static function updateCustom(Page $page, array $data): PageSaveResult
    {
        if (!$page->isCustom()) {
            throw new \InvalidArgumentException("A página '{$page->key}' não é personalizada.");
        }
        $config = App::instance()->config;
        $errors = [];

        // Template: a chave tem de existir no site.json. Trocar de template
        // vale; os campos que o novo não tem somem no collect.
        $template = (string) $page->template;
        if (array_key_exists('template', $data)) {
            $given = self::attempt($errors, fn() => TextRules::text('template', $data['template'], self::TEMPLATE_MAX));
            if ($given !== null) {
                $template = $given;
                if ($config->pageTemplate($template) === null) {
                    $errors['template'] = __('pages.error_invalid_template');
                }
            }
        }

        $title = $page->title;
        if (array_key_exists('title', $data)) {
            $given = self::attempt($errors, fn() => TextRules::text('title', $data['title']));
            if ($given === '') {
                $errors['title'] = __('pages.error_title_required');
            }
            $title = $given ?? $title;
        }

        $parent = (string) $page->parentKey;
        $parentOk = true;
        if (array_key_exists('parent', $data)) {
            $given = self::attempt($errors, fn() => TextRules::text('parent', $data['parent'], self::PARENT_MAX));
            $parentOk = $given !== null;
            if ($given !== null) {
                $error = self::parentError($given, $page->key);
                if ($error !== null) {
                    $errors['parent'] = $error;
                }
                $parent = $given;
            }
        }

        $slug = (string) ($page->slug ?? $page->key);
        $slugGiven = false;
        if (array_key_exists('slug', $data)) {
            $given = self::attempt($errors, fn() => TextRules::text('slug', $data['slug'], self::SLUG_MAX));
            if ($given !== null) {
                $slugGiven = true;
                $slug = self::sanitizeSlug($given);
                if ($slug === '') {
                    $errors['slug'] = __('pages.error_slug_required');
                } else {
                    self::attempt($errors, fn() => TextRules::length('slug', $slug, self::SLUG_MAX));
                }
            }
        }

        // O slug é único entre irmãos: refaz a checagem quando ele vem e
        // quando o pai muda (o slug atual pode colidir com um irmão novo).
        $parentChanged = $parentOk && $parent !== (string) $page->parentKey;
        if (($slugGiven || $parentChanged) && $parentOk && !isset($errors['slug'])) {
            $error = self::slugError($slug, $page->id, $parent);
            if ($error !== null) {
                $errors['slug'] = $error;
            }
        }

        $maps = self::attempt($errors, fn() => self::translationMaps($page, $data));

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $fields = $page->fields;
        if (array_key_exists('fields', $data)) {
            $fields = (array) $data['fields'];
            $defs = self::fieldDefs((array) ($config->pageTemplate($template)['fields'] ?? []));
            VariantService::ensureForFields($defs, $fields);
        }

        $saved = $page->saveCustom($title, $slug, $template, $fields, $parent === '' ? null : $parent, $maps ?? []);
        return new PageSaveResult($saved, SlugConflicts::forPage($saved->key, $config));
    }

    /**
     * Grava uma página definida no site.json: título e URL vêm do JSON, o
     * banco guarda campos e traduções. Cria a linha se ainda não existe.
     * Quem só lê a página não passa por aqui, então ler não grava nada.
     *
     * `$data`, todas opcionais: `fields` (valores já coletados; substitui o
     * conjunto inteiro; ausente mantém) e as três `*_translations`.
     *
     * @param array<string,mixed> $config a definição da página no site.json
     * @throws ValidationException com a chave `key` se existe página personalizada com a mesma chave
     */
    public static function updateJson(string $key, array $config, array $data): PageSaveResult
    {
        $app = App::instance();
        $existing = Page::findByKey($key);
        // Uma página personalizada com a chave de uma página do site.json só
        // existe se o site.json ganhou a página depois. Ela tem template,
        // slug e campos próprios: não vale tratá-la como página JSON.
        if ($existing !== null && $existing->isCustom()) {
            throw new ValidationException(['key' => __('pages.error_conflict_json', ['key' => $key])]);
        }

        $maps = self::translationMaps($existing, $data);

        $fields = $existing?->fields ?? [];
        if (array_key_exists('fields', $data)) {
            $fields = (array) $data['fields'];
            $defs = self::fieldDefs((array) ($config['fields'] ?? []));
            VariantService::ensureForFields($defs, $fields);
        }

        $label = (string) ($config['label'] ?? $key);
        $app->db->transaction(function () use ($key, $label, $fields, $maps): void {
            $row = Page::upsert($key, $label, $fields);
            if ($maps !== []) {
                $row->saveTranslations(
                    $maps['title_translations'] ?? $row->titleTranslations,
                    $maps['slug_translations'] ?? $row->slugTranslations,
                    $maps['fields_translations'] ?? $row->fieldsTranslations
                );
            }
        });

        $saved = Page::findByKey($key) ?? throw new \RuntimeException('Página sumiu depois de gravada.');
        return new PageSaveResult($saved, SlugConflicts::forPage($key, $app->config));
    }

    /**
     * Definições dos campos de uma página: as do template mais os de SEO.
     *
     * @param array<int,array<string,mixed>> $fields
     * @return array<int,array<string,mixed>>
     */
    private static function fieldDefs(array $fields): array
    {
        $config = App::instance()->config;
        return array_merge($config->resolveFields($fields), $config->seoFields());
    }

    /**
     * Traduções mescladas sobre as atuais, só das chaves presentes em
     * `$data`. Título e slug passam pelas guardas de texto; o slug vira slug
     * de URL; vazio remove o idioma (a aba vazia é "sem tradução").
     *
     * @return array<string,array<string,mixed>> chave de `$data` → mapa completo
     */
    private static function translationMaps(?Page $existing, array $data): array
    {
        $maps = [];
        $properties = ['title_translations' => 'titleTranslations', 'slug_translations' => 'slugTranslations', 'fields_translations' => 'fieldsTranslations'];
        foreach ($properties as $key => $property) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $updates = (array) $data[$key];
            if ($key !== 'fields_translations') {
                $updates = TextRules::translations($key, $updates);
                foreach ($updates as $code => $value) {
                    if ($value !== null && $key === 'slug_translations') {
                        $value = self::sanitizeSlug($value);
                    }
                    $updates[$code] = $value === '' ? null : $value;
                }
            }
            $maps[$key] = Translations::merge($existing?->{$property} ?? [], $updates);
        }
        return $maps;
    }

    /**
     * Roda `$guard` e, se lançar ValidationException, soma os erros em
     * `$errors` e devolve null: assim o serviço junta os erros de todos os
     * campos antes de lançar.
     *
     * @param array<string,string> $errors
     */
    private static function attempt(array &$errors, callable $guard): mixed
    {
        try {
            return $guard();
        } catch (ValidationException $e) {
            $errors += $e->errors;
            return null;
        }
    }

    /**
     * Valida o slug: formato, único entre irmãos (mesmo pai), URL completa
     * livre de páginas do site.json e, na raiz, livre dos prefixos de tipos,
     * taxonomias e (com a API ligada) de `api`. `$excludeId` pula a própria
     * linha da página. Devolve a mensagem de erro ou null.
     */
    private static function slugError(string $slug, ?int $excludeId, string $parentKey): ?string
    {
        $config = App::instance()->config;
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            return __('pages.error_slug_invalid_chars');
        }

        // 1. Colisão entre custom SIBLINGS (mesmo pai): a URL seria idêntica.
        foreach (Page::siblingsWithSlug($parentKey, $slug) as $sibling) {
            if ($sibling->id !== $excludeId) {
                return __('pages.error_slug_sibling_exists', ['slug' => $slug]);
            }
        }

        // 2. Colisão da URL COMPLETA com uma página do site.json.
        $parentPath = $parentKey === '' ? '' : rtrim(Page::fullPath($parentKey, $config), '/');
        $newPath = $parentPath . '/' . $slug;
        foreach ($config->pages() as $jsonKey => $jsonPage) {
            if (Page::fullPath((string) $jsonKey, $config) === $newPath) {
                return __('pages.error_url_used_by_json', ['url' => $newPath]);
            }
        }

        // 3. Na raiz, o primeiro segmento da URL é dividido com os tipos, as
        //    taxonomias, o motor (`/api` só com a API ligada), as pastas do
        //    projeto e os prefixos de idioma.
        if ($parentKey === '') {
            foreach ($config->itemTypes() as $type => $def) {
                if (trim((string) ($def['slug'] ?? $type), '/') === $slug) {
                    return __('pages.error_slug_used_by_type', ['slug' => $slug, 'type' => $type]);
                }
            }
            foreach ($config->taxonomies() as $tax => $def) {
                if (trim((string) ($def['slug'] ?? $tax), '/') === $slug) {
                    return __('pages.error_slug_used_by_taxonomy', ['slug' => $slug, 'tax' => $tax]);
                }
            }
            if ($slug === 'api' && $config->isApiEnabled()) {
                return __('pages.error_slug_reserved_api');
            }
            if (RootAddress::isSystem($slug, $config)) {
                return __('pages.error_slug_reserved', ['slug' => $slug]);
            }
            $language = $config->isI18nEnabled() ? Language::findByPrefix('/' . $slug) : null;
            if ($language !== null) {
                return __('pages.error_slug_used_by_language', ['slug' => $slug, 'lang' => $language->label]);
            }
        }

        return null;
    }

    /**
     * O pai tem de existir (JSON ou personalizada) e não pode ser a própria
     * página nem um descendente dela (ciclo). '' = raiz, sempre vale.
     */
    private static function parentError(string $parentKey, ?string $selfKey): ?string
    {
        if ($parentKey === '') return null;
        $config = App::instance()->config;

        if ($config->page($parentKey) === null) {
            $parent = Page::findByKey($parentKey);
            if ($parent === null || !$parent->isCustom()) {
                return __('pages.error_invalid_parent');
            }
        }

        if ($selfKey !== null) {
            if ($parentKey === $selfKey) {
                return __('pages.error_self_parent');
            }
            if (in_array($parentKey, Page::descendantKeys($selfKey, $config), true)) {
                return __('pages.error_parent_cycle');
            }
        }
        return null;
    }
}
