<?php

declare(strict_types=1);

namespace Velk\Admin\Controllers;

use Velk\FieldRenderer;
use Velk\Models\Option;
use Velk\Request;
use Velk\Response;
use Velk\Services\OptionService;

final class OptionController extends Controller
{
    public function edit(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $key = (string) ($params['key'] ?? '');
        // Look up theme-defined options first, fall back to built-ins
        // (e.g. the global tracking/scripts page that ships with core).
        $pageDef = $this->app->config->optionGroup($key);
        if ($pageDef === null) {
            return Response::notFound(__('options.error_not_found', ['key' => $key]));
        }

        $fieldDefs = $this->app->config->resolveFields((array) ($pageDef['fields'] ?? []));
        $values = Option::getGroup($key);
        $translations = Option::getTranslations($key);
        // Um grupo com `translatable: false` (o de assinaturas) não tem abas de
        // idioma nem grava traduções: quem o lê só usa o idioma padrão.
        $i18n = $this->app->config->isI18nEnabled() && ($pageDef['translatable'] ?? true) !== false;

        if ($request->isPost()) {
            $csrf = $this->verifyCsrfOrFail($request);
            if ($csrf !== null) return $csrf;

            $newValues = FieldRenderer::collect($fieldDefs, $request->post['fields'] ?? []);
            $posted = $this->postedTranslations($request, $fieldDefs, null);
            OptionService::save($key, $newValues, $posted['fields_translations'], $posted['active_translations']);

            $this->app->session->flash('success', __('options.flash_saved'));
            return Response::redirect(admin_url('options/' . $key));
        }

        return $this->render('options/edit', [
            'key'       => $key,
            'pageDef'   => $pageDef,
            'fieldDefs' => $fieldDefs,
            'values'    => $values,
            'translations' => $translations,
            'i18nEnabled' => $i18n,
            'defaultLanguage' => $this->app->config->defaultLanguage(),
            'languages' => $i18n
                ? \Velk\Models\Language::all(onlyEnabled: true)
                : [],
        ]);
    }
}
