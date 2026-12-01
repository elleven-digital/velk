<?php

declare(strict_types=1);

namespace Velk\Api\Controllers;

use Velk\Api\ApiContext;
use Velk\Api\ApiPermissions;
use Velk\Api\ApiResponse;
use Velk\Api\Presenter;
use Velk\App;
use Velk\Config;
use Velk\Models\Language;
use Velk\Response;
use Velk\TemplateResolver;

/**
 * `GET /schema`: a estrutura do site que o token alcança, para quem chega de
 * fora saber o que mandar. Legível por qualquer token válido; cada área só
 * aparece se o token pode lê-la, com as ações concedidas e os campos
 * (as definições do site.json, com os `{"group": ...}` expandidos).
 */
final class SchemaController
{
    /** Grupo de área (ApiPermissions::areas) => chave do bloco na resposta. */
    private const BLOCKS = [
        'items' => 'item_types',
        'pages' => 'pages',
        'media' => 'media',
        'terms' => 'taxonomies',
        'options' => 'options',
        'forms' => 'forms',
    ];

    public static function show(ApiContext $ctx, array $params): Response
    {
        $config = App::instance()->config;
        $out = ['api_version' => 1, 'i18n' => self::i18n($config)];

        foreach (ApiPermissions::areas($config) as $area => $info) {
            $actions = array_values(array_filter(
                $info['actions'],
                static fn(string $action): bool => ApiPermissions::allows($ctx->token->permissions, $area, $action)
            ));
            if (!in_array(ApiPermissions::READ, $actions, true)) {
                continue;
            }
            $base = ['label' => $info['label'], 'actions' => $actions];
            $key = explode(':', $area, 2)[1] ?? '';
            $block = self::BLOCKS[$info['group']];

            switch ($info['group']) {
                case 'items':
                    $out[$block][$key] = $base + self::itemType($config, $key);
                    break;
                case 'terms':
                    $out[$block][$key] = $base + self::taxonomy($config, $key);
                    break;
                case 'options':
                    $out[$block][$key] = $base + ['fields' => $config->resolveFields((array) ($config->optionGroup($key)['fields'] ?? []))];
                    break;
                case 'forms':
                    $form = (array) (((array) $config->site('forms', []))[$key] ?? []);
                    $out[$block][$key] = $base + [
                        'registration' => $config->formHasRegistration($key),
                        'fields' => $config->resolveFields((array) ($form['fields'] ?? [])),
                    ];
                    break;
                case 'pages':
                    $out[$block] = $base + self::pages($config);
                    break;
                default: // media
                    $out[$block] = $base;
            }
        }

        return ApiResponse::data($out);
    }

    /** @return array{enabled: bool, default: string, languages: list<array{code: string, label: string}>} */
    private static function i18n(Config $config): array
    {
        $languages = [];
        if ($config->isI18nEnabled()) {
            foreach (Language::all(onlyEnabled: true) as $language) {
                $languages[] = ['code' => $language->code, 'label' => $language->label];
            }
        }
        return [
            'enabled' => $config->isI18nEnabled(),
            'default' => $config->defaultLanguage(),
            'languages' => $languages,
        ];
    }

    /**
     * Os campos que um item aceita em `fields` são os do tipo mais os do
     * template escolhido. `seo` só em tipo com página.
     *
     * @return array<string,mixed>
     */
    private static function itemType(Config $config, string $type): array
    {
        $def = $config->itemType($type) ?? [];
        $hasPage = ($def['has_page'] ?? true) !== false;
        $out = [
            'has_page' => $hasPage,
            'hierarchical' => $config->isItemTypeHierarchical($type),
            'taxonomies' => array_values(array_map('strval', (array) ($def['taxonomies'] ?? []))),
        ] + self::templated($config, $def);
        if (($def['sellable'] ?? false) === true) {
            $out['fields'] = array_merge($out['fields'], $config->saleFields());
        }
        if ($hasPage) {
            $out['seo'] = $config->seoFields();
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function taxonomy(Config $config, string $taxonomy): array
    {
        $def = $config->taxonomy($taxonomy) ?? [];
        return ['hierarchical' => $config->isTaxonomyHierarchical($taxonomy)] + self::templated($config, $def);
    }

    /**
     * `fields` do tipo (ou taxonomia) e, no modo `list`, os `templates` com
     * os campos de cada um. Com campos por template os do tipo ficam vazios;
     * com campos globais os do template ficam vazios.
     *
     * @param array<string,mixed> $def
     * @return array<string,mixed>
     */
    private static function templated(Config $config, array $def): array
    {
        $out = ['fields' => $config->resolveFields(TemplateResolver::fieldsFor($def, null))];
        if (TemplateResolver::mode($def) === 'list') {
            $perTemplate = TemplateResolver::fieldsMode($def) === 'per_template';
            $templates = [];
            foreach (TemplateResolver::options($def) as $key => $label) {
                $templates[$key] = [
                    'label' => $label,
                    'fields' => $perTemplate ? $config->resolveFields(TemplateResolver::fieldsFor($def, $key)) : [],
                ];
            }
            $out['templates'] = Presenter::object($templates);
        }
        return $out;
    }

    /**
     * As páginas do site.json com os campos de cada uma, os templates das
     * páginas personalizadas e os campos de SEO, que toda página tem.
     *
     * @return array<string,mixed>
     */
    private static function pages(Config $config): array
    {
        $pages = [];
        foreach ($config->pages() as $key => $def) {
            $def = (array) $def;
            $pages[(string) $key] = [
                'label' => (string) ($def['label'] ?? $key),
                'fields' => $config->resolveFields((array) ($def['fields'] ?? [])),
            ];
        }
        $templates = [];
        foreach ($config->pageTemplates() as $key => $def) {
            $def = (array) $def;
            $templates[(string) $key] = [
                'label' => (string) ($def['label'] ?? $key),
                'fields' => $config->resolveFields((array) ($def['fields'] ?? [])),
            ];
        }
        return [
            'pages' => Presenter::object($pages),
            'page_templates' => Presenter::object($templates),
            'seo' => $config->seoFields(),
        ];
    }
}
