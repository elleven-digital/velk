<?php

declare(strict_types=1);

namespace Velk\Admin\Controllers;

use Velk\Admin\SlugConflicts;
use Velk\FieldRenderer;
use Velk\Models\Page;
use Velk\Request;
use Velk\Response;
use Velk\Services\PageService;
use Velk\Services\ValidationException;

final class PageController extends Controller
{
    public function index(Request $request): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $customTotal = Page::countCustom();
        $pg = \Velk\Paginator::make($request->query['page'] ?? null, $customTotal);

        // O link "Ver" de cada linha monta a cadeia de pais (Page::pageUrl):
        // as linhas de `pages` são lidas uma vez para a lista inteira.
        return Page::withAllRows(fn(): Response => $this->render('pages/index', [
            'pages' => $this->app->config->pages(),
            'customPages' => Page::allCustom($pg['perPage'], $pg['offset']),
            'pageTemplates' => $this->app->config->pageTemplates(),
            'customTotal' => $customTotal,
            'pg' => $pg,
            'pgQuery' => array_diff_key($request->query, ['page' => '']),
        ]));
    }

    public function edit(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $key = (string) ($params['key'] ?? '');

        // Figure out if this is a JSON-defined page or a custom page.
        // JSON keys take precedence — a JSON page always wins over a
        // DB row with the same key (which shouldn't happen but is
        // possible if a JSON page was added later that collides).
        $jsonConfig = $this->app->config->page($key);
        if ($jsonConfig !== null) {
            return $this->editJsonPage($request, $key, $jsonConfig);
        }

        $custom = Page::findByKey($key);
        if ($custom !== null && $custom->isCustom()) {
            return $this->editCustomPage($request, $custom);
        }

        return Response::notFound(__('pages.error_not_found', ['key' => $key]));
    }

    private function editJsonPage(Request $request, string $key, array $config): Response
    {
        $page = Page::findByKey($key);
        // Conflict guard: if a custom page exists with the same key as a
        // JSON page (only possible if site.json was edited after the
        // custom page was created), refuse to treat it as a JSON page —
        // it has its own template + slug + field schema. Tell the user
        // how to resolve it.
        if ($page !== null && $page->isCustom()) {
            $this->app->session->flash('error', __('pages.error_conflict_json', ['key' => $key]));
            return Response::redirect(admin_url('pages'));
        }
        if ($page === null) {
            $page = Page::upsert($key, (string) ($config['label'] ?? $key), []);
        }

        $fieldDefs = $this->app->config->resolveFields($config['fields'] ?? []);
        $seoFields = $this->app->config->seoFields();

        if ($request->isPost()) {
            $csrf = $this->verifyCsrfOrFail($request);
            if ($csrf !== null) return $csrf;

            // A regra de gravação mora no PageService (o mesmo da API): aqui
            // o POST vira `$data` e o erro vira o flash de sempre.
            $allDefs = array_merge($fieldDefs, $seoFields);
            $values = FieldRenderer::collect($allDefs, $request->post['fields'] ?? []);
            $data = ['fields' => $values];

            // i18n Phase 3 — JSON pages have title/url from site.json, but
            // translations live in DB (all translations admin-managed, never
            // in JSON).
            if ($this->app->config->isI18nEnabled()) {
                $data += $this->collectPageTranslationUpdates($request, $allDefs, $values);
            }

            try {
                $result = PageService::updateJson($key, $config, $data);
            } catch (ValidationException $e) {
                $this->app->session->flash('error', $e->getMessage());
                return Response::redirect(admin_url('pages'));
            }

            $this->app->session->flash('success', __('pages.flash_updated'));
            $this->flashSlugConflicts($result->slugConflicts);
            return Response::redirect(admin_url('pages/' . $key));
        }

        return $this->render('pages/edit', [
            'pageKey' => $key,
            'pageConfig' => $config,
            'page' => $page,
            'fieldDefs' => $fieldDefs,
            'seoFields' => $seoFields,
            'isCustom' => false,
            'i18nEnabled' => $this->app->config->isI18nEnabled(),
            'defaultLanguage' => $this->app->config->defaultLanguage(),
            'languages' => $this->app->config->isI18nEnabled()
                ? \Velk\Models\Language::all(onlyEnabled: true)
                : [],
        ]);
    }

    private function editCustomPage(Request $request, Page $page): Response
    {
        $templateKey = (string) $page->template;
        $tpl = $this->app->config->pageTemplate($templateKey);

        // If the page references a template that's no longer in
        // site.json, fall back to an empty field schema so the admin
        // can still see the record and either delete it or fix the
        // template reference by re-saving with a different template.
        $fieldDefs = $this->app->config->resolveFields((array) ($tpl['fields'] ?? []));
        $seoFields = $this->app->config->seoFields();

        $values = [
            'title' => $page->title,
            'slug' => $page->slug ?? $page->key,
            'template' => $templateKey,
            'parent' => $page->parentKey ?? '',
        ];
        $errors = [];

        if ($request->isPost()) {
            $csrf = $this->verifyCsrfOrFail($request);
            if ($csrf !== null) return $csrf;

            $values['title'] = trim((string) ($request->post['title'] ?? ''));
            $values['slug'] = PageService::sanitizeSlug((string) ($request->post['slug'] ?? ''));
            $values['template'] = (string) ($request->post['template'] ?? $templateKey);
            $values['parent'] = trim((string) ($request->post['parent'] ?? ''));

            // A regra de gravação mora no PageService (o mesmo da API). Os
            // campos são coletados contra o template ESCOLHIDO (trocar de
            // template re-coleta contra o schema novo); template inexistente
            // o serviço recusa. Cada erro vai para o campo dele.
            $newTpl = $this->app->config->pageTemplate($values['template']);
            $allDefs = array_merge(
                $this->app->config->resolveFields((array) ($newTpl['fields'] ?? [])),
                $seoFields
            );
            $fieldValues = FieldRenderer::collect($allDefs, $request->post['fields'] ?? []);
            $data = $values + ['fields' => $fieldValues];
            if ($this->app->config->isI18nEnabled()) {
                $data += $this->collectPageTranslationUpdates($request, $allDefs, $fieldValues);
            }

            try {
                $result = PageService::updateCustom($page, $data);
                $this->app->session->flash('success', __('pages.flash_updated'));
                $this->flashSlugConflicts($result->slugConflicts);
                // page_key is stable (decoupled from the slug), so the admin
                // edit URL doesn't change when the slug is renamed.
                return Response::redirect(admin_url('pages/' . $page->key));
            } catch (ValidationException $e) {
                $errors = $e->errors;
            }
        }

        // Synthesize a config dict matching the JSON page format so
        // the edit view can render a consistent header (URL, etc.).
        // The URL uses fullPath (chain of parents) for pages with a parent.
        $currentUrl = Page::fullPath($page->key, $this->app->config);
        $synthConfig = [
            'label' => $values['title'],
            'template' => (string) ($tpl['file'] ?? '—'),
            'url' => $currentUrl,
        ];

        return $this->render('pages/edit', [
            'pageKey' => $page->key,
            'pageConfig' => $synthConfig,
            'page' => $page,
            'fieldDefs' => $fieldDefs,
            'seoFields' => $seoFields,
            'isCustom' => true,
            'values' => $values,
            'errors' => $errors,
            'parentOptions' => $this->parentOptions($page->key),
            'currentUrl' => $currentUrl,
            'pageTemplates' => $this->app->config->pageTemplates(),
            'i18nEnabled' => $this->app->config->isI18nEnabled(),
            'defaultLanguage' => $this->app->config->defaultLanguage(),
            'languages' => $this->app->config->isI18nEnabled()
                ? \Velk\Models\Language::all(onlyEnabled: true)
                : [],
        ]);
    }

    /**
     * Collect the per-language title/slug/fields updates from the POST.
     * Shared by editJsonPage and editCustomPage so the translation-input
     * handling is in one place. Returns the `*_translations` keys PageService
     * takes; the service merges them over the stored translations.
     *
     * MERGE, not replace: only languages actually PRESENT in the POST
     * (array_key_exists on each *_translations[lang] input, not just
     * non-empty) are touched — a language whose panel wasn't submitted
     * (disabled at render time, or a trimmed/tampered form) keeps its
     * existing stored translation instead of being silently wiped. A
     * present-but-empty one is null = remove that language.
     *
     * $defaultValues is the default-language collect() output — needed so
     * translationOverrides can drop no-op booleans (and empty media) that
     * would otherwise shadow the default on read.
     *
     * @param array<string,mixed> $defaultValues
     * @return array{title_translations: array<string,?string>, slug_translations: array<string,?string>, fields_translations: array<string,?array<string,mixed>>}
     */
    private function collectPageTranslationUpdates(Request $request, array $fieldDefs, array $defaultValues): array
    {
        $defaultLang = $this->app->config->defaultLanguage();
        $titleUpdates = [];
        $slugUpdates = [];
        $fieldsUpdates = [];

        $postedTitles = (array) ($request->post['title_translations'] ?? []);
        $postedSlugs  = (array) ($request->post['slug_translations'] ?? []);
        $postedFields = (array) ($request->post['fields_translations'] ?? []);

        foreach (\Velk\Models\Language::all(onlyEnabled: true) as $lang) {
            if ($lang->code === $defaultLang) continue;

            if (array_key_exists($lang->code, $postedTitles)) {
                $t = trim((string) $postedTitles[$lang->code]);
                $titleUpdates[$lang->code] = $t !== '' ? $t : null;
            }

            if (array_key_exists($lang->code, $postedSlugs)) {
                $s = trim((string) $postedSlugs[$lang->code]);
                $slugUpdates[$lang->code] = $s !== '' ? $s : null;
            }

            if (array_key_exists($lang->code, $postedFields)) {
                $f = FieldRenderer::collect($fieldDefs, (array) $postedFields[$lang->code]);
                // Type-aware: only writes what was actually translated —
                // empty booleans/images no longer pollute the fallback (see
                // translationOverrides).
                $f = FieldRenderer::translationOverrides($fieldDefs, $f, $defaultValues);
                $fieldsUpdates[$lang->code] = $f !== [] ? $f : null;
            }
        }

        return [
            'title_translations' => $titleUpdates,
            'slug_translations' => $slugUpdates,
            'fields_translations' => $fieldsUpdates,
        ];
    }

    public function create(Request $request): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $pageTemplates = $this->app->config->pageTemplates();
        if ($pageTemplates === []) {
            $this->app->session->flash('error', __('pages.error_no_templates'));
            return Response::redirect(admin_url('pages'));
        }

        $values = [
            'title' => '',
            'slug' => '',
            // Default to the first declared template, matching the order
            // the user will see in the dropdown.
            'template' => (string) array_key_first($pageTemplates),
            'parent' => '',
        ];
        $errors = [];

        if ($request->isPost()) {
            $csrf = $this->verifyCsrfOrFail($request);
            if ($csrf !== null) return $csrf;

            $values['title'] = trim((string) ($request->post['title'] ?? ''));
            $values['slug'] = PageService::sanitizeSlug((string) ($request->post['slug'] ?? ''));
            $values['template'] = (string) ($request->post['template'] ?? '');
            $values['parent'] = trim((string) ($request->post['parent'] ?? ''));

            // A regra de gravação mora no PageService (o mesmo da API). Slug
            // vazio ele deriva do título; aqui só o deriva para o formulário
            // reaparecer com o slug sugerido quando algum campo falha.
            if ($values['slug'] === '') {
                $values['slug'] = PageService::sanitizeSlug($values['title']);
            }

            try {
                $page = PageService::createCustom(
                    $values['title'],
                    $values['slug'],
                    $values['template'],
                    $values['parent'] === '' ? null : $values['parent']
                );
                $this->app->session->flash('success', __('pages.flash_created'));
                $this->flashSlugConflicts(SlugConflicts::forPage($page->key, $this->app->config));
                // The admin identifier is the page_key (may have a suffix on
                // collision), not the slug — which is now unique only among
                // siblings.
                return Response::redirect(admin_url('pages/' . $page->key));
            } catch (ValidationException $e) {
                $errors = $e->errors;
            }
        }

        return $this->render('pages/new', [
            'pageTemplates' => $pageTemplates,
            'values' => $values,
            'errors' => $errors,
            'parentOptions' => $this->parentOptions(null),
        ]);
    }

    public function delete(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $key = (string) ($params['key'] ?? '');
        $page = Page::findByKey($key);

        if ($page === null || !$page->isCustom()) {
            $this->app->session->flash('error', __('pages.error_only_custom_deletable'));
            return Response::redirect(admin_url('pages'));
        }

        $page->delete();
        $this->app->session->flash('success', __('pages.flash_deleted'));
        return Response::redirect(admin_url('pages'));
    }

    /**
     * Options for the "Parent page" dropdown: all pages (JSON + custom) as
     * page_key => label, except the 404 page, the page itself, and its
     * descendants (when $selfKey is given, i.e. while editing).
     *
     * @return array<string,string>
     */
    private function parentOptions(?string $selfKey): array
    {
        $exclude = [];
        if ($selfKey !== null) {
            $exclude[$selfKey] = true;
            foreach (Page::descendantKeys($selfKey, $this->app->config) as $d) {
                $exclude[$d] = true;
            }
        }
        $notFound = $this->app->config->notFoundPageKey();

        $opts = [];
        foreach ($this->app->config->pages() as $k => $def) {
            $k = (string) $k;
            if ($k === $notFound || isset($exclude[$k])) continue;
            $opts[$k] = (string) ($def['label'] ?? $k);
        }
        foreach (Page::allCustom() as $cp) {
            if (isset($exclude[$cp->key])) continue;
            $opts[$cp->key] = $cp->title;
        }
        return $opts;
    }
}
