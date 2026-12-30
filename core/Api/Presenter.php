<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\App;
use Velk\Config;
use Velk\FieldRenderer;
use Velk\Models\FormSubmission;
use Velk\Models\Item;
use Velk\Models\Language;
use Velk\Models\Option;
use Velk\Models\Page;
use Velk\Models\Registration;
use Velk\Models\Term;
use Velk\Services\ItemService;
use Velk\TemplateResolver;

/**
 * O formato JSON dos registros na API, o mesmo na leitura e na escrita: o
 * cliente faz GET, muda o que quer e manda o objeto de volta num PATCH.
 *
 * Por isso os valores saem como estão gravados (o ApiFieldInput aceita sem
 * checar um valor idêntico ao gravado) e só com as chaves que a escrita
 * aceita: campo que o site.json não declara mais fica de fora, senão a volta
 * daria 422 "campo desconhecido".
 */
final class Presenter
{
    /** @var ?\WeakMap<App, list<string>> */
    private static ?\WeakMap $languages = null;

    /** Esquece os idiomas lidos; o ApiKernel chama a cada requisição. */
    public static function resetCache(): void
    {
        self::$languages = null;
    }

    /**
     * Uma página. `$row` é a linha do banco (null numa página do site.json
     * que ainda não foi gravada: sai com `fields` vazios, e nada é gravado).
     * Página do site.json: título, template e pai vêm do JSON (são só
     * leitura na API); personalizada: da linha. `$detail` false é a forma da
     * lista, sem `fields`, `seo` e `translations`.
     *
     * @return array<string,mixed>
     */
    public static function page(string $key, ?Page $row, Config $c, bool $detail = true): array
    {
        $json = $c->page($key);
        if ($json !== null) {
            // Uma linha personalizada com a chave de uma página do site.json
            // é conflito: a página é a do JSON (como no painel).
            $row = $row !== null && $row->isCustom() ? null : $row;
            $custom = false;
            $title = (string) ($json['label'] ?? $key);
            $template = isset($json['template']) ? (string) $json['template'] : null;
            $slug = trim(Page::pagePath($key, $json), '/');
            $parent = isset($json['parent']) ? (string) $json['parent'] : null;
            $defs = $c->resolveFields((array) ($json['fields'] ?? []));
        } else {
            $custom = true;
            $title = $row?->title ?? $key;
            $template = $row?->template;
            $slug = (string) ($row?->slug ?? $key);
            $parent = $row?->parentKey;
            $defs = $c->resolveFields((array) ($c->pageTemplate((string) $template)['fields'] ?? []));
        }
        [$content, $seo] = self::splitSeo(array_merge($defs, $c->seoFields()), $c);

        $out = [
            'key' => $key,
            'title' => $title,
            'custom' => $custom,
            'template' => $template,
            'slug' => $slug,
            'parent' => $parent,
        ];
        if ($detail) {
            $values = $row?->fields ?? [];
            $out['fields'] = self::object(self::stored($values, $content));
            $out['seo'] = self::object(self::stored($values, $seo));
            $out['translations'] = self::translations(
                $c,
                $row?->titleTranslations ?? [],
                $row?->slugTranslations ?? [],
                $row?->fieldsTranslations ?? [],
                array_merge($content, $seo)
            );
        }
        $out['url'] = absolute_path_url(Page::fullPath($key, $c));
        $out['updated_at'] = $row?->updatedAt;
        return $out;
    }

    /**
     * Um item: `fields` sem os campos de SEO, `seo` só em tipo com página,
     * `terms` por taxonomia do tipo, `translations` por idioma ativo,
     * `url` absoluta (null sem página).
     *
     * @return array<string,mixed>
     */
    public static function item(Item $i, Config $c): array
    {
        $def = $c->itemType($i->type) ?? [];
        $hasPage = ($def['has_page'] ?? true) !== false;
        [$content, $seo] = self::splitSeo(ItemService::fieldDefs($i->type, $i->template), $c);

        $out = [
            'id' => $i->id,
            'type' => $i->type,
            'title' => $i->title,
            'slug' => $i->slug,
            'status' => $i->status,
            'published_at' => $i->publishedAt,
            'template' => $i->template,
            'parent_id' => $i->parentId,
            'fields' => self::object(self::stored($i->fields, $content)),
        ];
        if ($hasPage) {
            $out['seo'] = self::object(self::stored($i->fields, $seo));
        }

        $terms = [];
        foreach ((array) ($def['taxonomies'] ?? []) as $taxonomy) {
            $terms[(string) $taxonomy] = [];
        }
        foreach ($i->terms() as $term) {
            if (isset($terms[$term->taxonomy])) {
                $terms[$term->taxonomy][] = $term->id;
            }
        }
        foreach ($terms as &$ids) {
            sort($ids);
        }
        unset($ids);
        $out['terms'] = self::object($terms);

        $out['translations'] = self::translations(
            $c,
            $i->titleTranslations,
            $i->slugTranslations,
            $i->fieldsTranslations,
            ItemService::fieldDefs($i->type, $i->template, translated: true)
        );
        // url() já traz o caminho base e o prefixo do idioma: falta só a
        // origem (absolute_path_url() somaria o caminho base de novo).
        $out['url'] = $hasPage ? app_origin() . $i->url() : null;
        $out['sort_order'] = $i->sortOrder;
        $out['created_at'] = $i->createdAt;
        $out['updated_at'] = $i->updatedAt;
        return $out;
    }

    /**
     * Um termo: `fields` pelos campos do template (taxonomia sem template usa
     * os da taxonomia), `translations` por idioma ativo (`name`, `slug`,
     * `fields`), `url` absoluta (null em taxonomia sem página). `parent_id`
     * é sempre null numa taxonomia plana.
     *
     * @return array<string,mixed>
     */
    public static function term(Term $t, Config $c): array
    {
        $def = $c->taxonomy($t->taxonomy) ?? [];
        $defs = $c->resolveFields(TemplateResolver::fieldsFor($def, $t->template));
        $hasPage = ($def['has_page'] ?? true) !== false;

        return [
            'id' => $t->id,
            'taxonomy' => $t->taxonomy,
            'name' => $t->name,
            'slug' => $t->slug,
            'template' => $t->template,
            // Um pai que sobrou de quando a taxonomia era hierárquica não sai.
            'parent_id' => $c->isTaxonomyHierarchical($t->taxonomy) ? $t->parentId : null,
            'fields' => self::object(self::stored($t->fields, $defs)),
            'translations' => self::translations($c, $t->nameTranslations, $t->slugTranslations, $t->fieldsTranslations, $defs, 'name'),
            // Term::url() já traz o caminho base e o prefixo do idioma.
            'url' => $hasPage ? app_origin() . $t->url() : null,
            'sort_order' => $t->sortOrder,
        ];
    }

    /**
     * Um grupo de opções do site.json: `{group, label, fields, translations}`.
     * `translations` é `{idioma: {fields}}` (grupo `translatable: false` ou
     * site sem i18n sai `{}`).
     *
     * @return array<string,mixed>
     */
    public static function option(string $group, Config $c): array
    {
        $def = $c->optionGroup($group) ?? [];
        $defs = $c->resolveFields((array) ($def['fields'] ?? []));
        $label = (string) ($def['label'] ?? '');

        $translations = [];
        if ($c->isI18nEnabled() && ($def['translatable'] ?? true) !== false) {
            $default = $c->defaultLanguage();
            $saved = Option::getTranslations($group);
            foreach (self::languageCodes() as $code) {
                $pack = self::stored(is_array($saved[$code] ?? null) ? $saved[$code] : [], $defs);
                if ($code !== $default && $pack !== []) {
                    $translations[$code] = ['fields' => self::object($pack)];
                }
            }
        }

        return [
            'group' => $group,
            'label' => $label !== '' ? $label : $group,
            'fields' => self::object(self::stored(Option::getGroup($group), $defs)),
            'translations' => self::object($translations),
        ];
    }

    /**
     * As defs separadas em campos de conteúdo e de SEO, pelo nome dos
     * campos de SEO (Config::seoFields): na API eles vêm em `seo`, no banco
     * ficam no mesmo `fields`.
     *
     * @param list<array<string,mixed>> $defs
     * @return array{0: list<array<string,mixed>>, 1: list<array<string,mixed>>}
     */
    public static function splitSeo(array $defs, Config $c): array
    {
        $seoNames = array_keys(ApiFieldInput::leaves($c->seoFields()));
        $content = [];
        $seo = [];
        foreach ($defs as $def) {
            if (is_array($def) && in_array(FieldRenderer::nameOf($def), $seoNames, true)) {
                $seo[] = $def;
            } else {
                $content[] = $def;
            }
        }
        return [$content, $seo];
    }

    /**
     * `{idioma: {title, slug, fields}}` com os idiomas ativos que têm alguma
     * tradução. Idioma desligado fica de fora: mandado de volta, daria 422.
     * O `fields` de um idioma traz também os de SEO traduzidos (o
     * ApiTranslations recebe todas as defs do registro).
     *
     * @param array<string,mixed>         $titles
     * @param array<string,mixed>         $slugs
     * @param array<string,mixed>         $fields idioma => pacote de campos
     * @param list<array<string,mixed>>   $defs   todos os campos do registro
     * @param string                      $titleKey `title`, ou `name` nos termos
     * @return array<string,mixed>|\stdClass
     */
    public static function translations(Config $c, array $titles, array $slugs, array $fields, array $defs, string $titleKey = 'title'): array|\stdClass
    {
        $out = [];
        if ($c->isI18nEnabled()) {
            $default = $c->defaultLanguage();
            foreach (self::languageCodes() as $code) {
                if ($code === $default) {
                    continue;
                }
                $title = self::text($titles[$code] ?? null);
                $slug = self::text($slugs[$code] ?? null);
                $pack = self::stored(is_array($fields[$code] ?? null) ? $fields[$code] : [], $defs);
                if ($title === null && $slug === null && $pack === []) {
                    continue;
                }
                $out[$code] = [$titleKey => $title, 'slug' => $slug, 'fields' => self::object($pack)];
            }
        }
        return self::object($out);
    }

    /**
     * Os avisos `slug_conflict` de uma lista do SlugConflicts, com a mesma
     * mensagem que o painel mostra no flash. O endereço sai absoluto, como
     * a `url` do registro.
     *
     * @param list<array{language: string, label: string, url: string, lost: bool, others: list<string>}> $conflicts
     * @return list<array<string,mixed>>
     */
    public static function slugConflictWarnings(array $conflicts): array
    {
        $out = [];
        foreach ($conflicts as $c) {
            $url = app_origin() . $c['url'];
            $out[] = [
                'code' => 'slug_conflict',
                'field' => 'slug',
                'message' => __raw($c['lost'] ? 'slugs.conflict_lost' : 'slugs.conflict_taken', [
                    'language' => $c['label'],
                    'url' => $url,
                    'others' => implode('”, “', $c['others']),
                ]),
                'language' => $c['language'],
                'url' => $url,
                'lost' => $c['lost'],
                'others' => $c['others'],
            ];
        }
        return $out;
    }

    /**
     * O aviso `slug_adjusted` quando o slug gravado não é o pedido (o serviço
     * pôs o sufixo `-2`, `-3`… porque o pedido estava em uso); senão nenhum.
     *
     * @return list<array<string,mixed>>
     */
    public static function slugAdjustedWarnings(string $requested, string $saved): array
    {
        if ($requested === $saved) {
            return [];
        }
        return [[
            'code' => 'slug_adjusted',
            'field' => 'slug',
            'message' => __raw('api.warning.slug_adjusted', ['requested' => $requested, 'slug' => $saved]),
            'requested' => $requested,
            'slug' => $saved,
        ]];
    }

    /**
     * Mapa vazio sai `{}` no JSON (array vazio sairia `[]`, uma lista).
     *
     * @param array<mixed> $map
     * @return array<mixed>|\stdClass
     */
    public static function object(array $map): array|\stdClass
    {
        return $map === [] ? new \stdClass() : $map;
    }

    /**
     * Os valores gravados dos campos declarados nas defs, na forma gravada.
     * Campo sem valor gravado fica de fora (não vira null: um `required`
     * mandado de volta como null daria 422).
     *
     * @param array<string,mixed>       $values
     * @param list<array<string,mixed>> $defs
     * @return array<string,mixed>
     */
    private static function stored(array $values, array $defs): array
    {
        return array_intersect_key($values, ApiFieldInput::leaves($defs));
    }

    /**
     * Os códigos dos idiomas ativos, lidos uma vez por App (uma requisição):
     * uma lista de 100 itens não faz 100 consultas iguais.
     *
     * @return list<string>
     */
    private static function languageCodes(): array
    {
        self::$languages ??= new \WeakMap();
        $app = App::instance();
        return self::$languages[$app] ??= array_map(
            static fn(Language $language): string => $language->code,
            Language::all(onlyEnabled: true)
        );
    }

    /**
     * Um envio de formulário de mensagem. Cada arquivo em `values` vira
     * `{name, mime, size, url}`, com a `url` da rota de download da API.
     *
     * @return array<string,mixed>
     */
    public static function submission(FormSubmission $s): array
    {
        return [
            'id' => $s->id,
            'form_id' => $s->formId,
            'created_at' => $s->createdAt,
            'spam' => $s->blockedBy !== null,
            'complete' => $s->pendingStep === null,
            'email_status' => $s->emailStatus,
            'ip' => $s->ip,
            'user_agent' => $s->userAgent,
            'referer' => $s->referer,
            'params' => self::object($s->params),
            'values' => self::object(self::leadValues($s->data, $s->formId, 'submissions', $s->id)),
        ];
    }

    /**
     * Uma inscrição: o `toArray()` do modelo (o formato público) mais
     * `spam`, com a mesma troca de arquivos em `values`.
     *
     * @return array<string,mixed>
     */
    public static function registration(Registration $r): array
    {
        $out = $r->toArray();
        $out['spam'] = $r->blockedBy !== null;
        $out['values'] = self::object(self::leadValues($r->data, $r->formId, 'registrations', $r->id));
        return $out;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function leadValues(array $data, string $formId, string $kind, int $id): array
    {
        foreach ($data as $field => $value) {
            if (is_array($value) && !empty($value['_file'])) {
                $data[$field] = [
                    'name' => (string) ($value['name'] ?? ''),
                    'mime' => (string) ($value['mime'] ?? ''),
                    'size' => (int) ($value['size'] ?? 0),
                    'url' => absolute_path_url('/api/v1/forms/' . rawurlencode($formId) . "/{$kind}/{$id}/files/" . rawurlencode((string) $field)),
                ];
            }
        }
        return $data;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
