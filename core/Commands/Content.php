<?php

declare(strict_types=1);

namespace Velk\Commands;

use Velk\Api\ApiFieldInput;
use Velk\App;
use Velk\FieldRenderer;
use Velk\Models\Item;
use Velk\Models\Page;
use Velk\RichtextBlocks;
use Velk\Services\ItemService;
use Velk\Services\PageService;
use Velk\Services\TextRules;
use Velk\Services\ValidationException;
use Velk\TemplateResolver;

/**
 * CLI handlers for content:* commands.
 *
 * These exist to give external tools (the velk:ssh-content skill, scripts,
 * import jobs) a stable, scriptable interface to read and write content
 * without driving the admin web UI. Writes go through ItemService and
 * PageService, the same rules the panel and the REST API follow; what differs
 * is on purpose: a taken slug is an error here (no "-2"), and a field that
 * site.json doesn't declare is kept.
 *
 * Output format:
 *   Every method takes $format ('text'|'json'). 'text' is human-friendly for
 *   one-off CLI inspection. 'json' is the machine-readable wire format —
 *   one JSON object on stdout, no decorations, no log spam — designed for
 *   parsing by callers.
 *
 * On error: a CommandError. bin/velk prints it: 'text' to stderr, exiting
 *   non-zero; 'json' as {"ok": false, "error": "...", "details": [...]} on
 *   stdout, exiting 0, so callers can parse errors uniformly.
 */
final class Content
{
    // ─────────────────────────────────────────────────────────────────────
    // Public entrypoints — items
    // ─────────────────────────────────────────────────────────────────────

    public static function itemTypes(App $app, string $format): void
    {
        $types = $app->config->itemTypes();
        $rows = [];
        foreach ($types as $type => $def) {
            $rows[] = [
                'type'     => (string) $type,
                'label'    => (string) ($def['label'] ?? $type),
                'has_page' => (bool) ($def['has_page'] ?? true),
                'slug'     => (string) ($def['slug'] ?? $type),
                'template' => $def['template'] ?? null,
            ];
        }
        self::emit($format, ['ok' => true, 'types' => $rows], function () use ($rows) {
            if ($rows === []) { echo "No item types defined in site.json.\n"; return; }
            foreach ($rows as $r) {
                printf("%-20s %s%s\n", $r['type'], $r['label'], $r['has_page'] ? '' : '  (embed-only)');
            }
        });
    }

    public static function itemSchema(App $app, string $type, string $format): void
    {
        $def = $app->config->itemType($type);
        if ($def === null) {
            self::fail("Unknown item type: {$type}", self::knownTypes($app));
        }
        $label = (string) ($def['label'] ?? $type);
        $fields = ItemService::fieldDefs($type, null);
        $perTemplate = TemplateResolver::fieldsMode($def) === 'per_template';
        $templates = [];
        foreach (TemplateResolver::options($def) as $key => $name) {
            $templates[$key] = [
                'label'  => $name,
                'fields' => $perTemplate ? $app->config->resolveFields(TemplateResolver::fieldsFor($def, (string) $key)) : [],
            ];
        }
        self::emit($format, [
            'ok'       => true,
            'type'     => $type,
            'label'    => $label,
            'has_page' => (bool) ($def['has_page'] ?? true),
            'slug'     => (string) ($def['slug'] ?? $type),
            'fields'   => $fields,
        ] + ($templates !== [] ? ['templates' => $templates] : []), function () use ($type, $label, $fields, $templates) {
            echo "Type: {$type}  ({$label})\n";
            if ($templates !== []) {
                echo 'Templates (required): ' . implode(', ', array_keys($templates)) . "\n";
            }
            echo "Fields:\n";
            self::printFields($fields);
            foreach ($templates as $key => $template) {
                if ($template['fields'] === []) continue;
                echo "Fields of the template {$key}:\n";
                self::printFields($template['fields']);
            }
        });
    }

    public static function itemList(
        App $app,
        string $type,
        ?string $status,
        ?string $search,
        int $limit,
        string $format
    ): void {
        if ($app->config->itemType($type) === null) {
            self::fail("Unknown item type: {$type}", self::knownTypes($app));
        }
        $items = Item::listAdmin($type, $status, $search);
        // Cap the list locally; we don't need SQL-level limits here (and we don't
        // want to break its signature for a CLI nicety).
        $items = array_slice($items, 0, max(1, $limit));

        $rows = array_map(fn(Item $i) => [
            'id'           => $i->id,
            'slug'         => $i->slug,
            'title'        => $i->title,
            'status'       => $i->status,
            'published_at' => $i->publishedAt,
            'updated_at'   => $i->updatedAt,
        ], $items);

        self::emit($format, ['ok' => true, 'type' => $type, 'count' => count($rows), 'items' => $rows], function () use ($rows) {
            if ($rows === []) { echo "No items.\n"; return; }
            printf("%-6s %-30s %-12s %s\n", 'ID', 'SLUG', 'STATUS', 'TITLE');
            foreach ($rows as $r) {
                printf("%-6d %-30s %-12s %s\n", $r['id'], $r['slug'], $r['status'], $r['title']);
            }
        });
    }

    public static function itemGet(App $app, string $type, string $slugOrId, string $format): void
    {
        $item = self::resolveItem($type, $slugOrId);
        if ($item === null) {
            self::fail("Item not found: {$type}/{$slugOrId}");
        }
        $payload = self::serializeItem($item);
        self::emit($format, ['ok' => true, 'item' => $payload], function () use ($payload) {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        });
    }

    public static function itemCreate(
        App $app,
        string $type,
        string $jsonInput,
        bool $dryRun,
        string $format
    ): void {
        $def = $app->config->itemType($type);
        if ($def === null) {
            self::fail("Unknown item type: {$type}", self::knownTypes($app));
        }
        $input = self::parseJson($jsonInput);

        // Required: title (always). Slug auto-generated if missing.
        $title = self::text('title', $input['title'] ?? null);
        if ($title === '') {
            self::fail("Field 'title' is required to create an item.");
        }
        $slug = self::text('slug', $input['slug'] ?? null);
        $slug = self::slugify($slug !== '' ? $slug : $title);
        if (ItemService::slugTaken($type, $slug, null, null)) {
            self::fail("Slug already exists for type '{$type}': {$slug}. Pass a different 'slug' in the JSON.");
        }

        $status   = self::status($input['status'] ?? 'draft');
        $template = self::template($def, $input['template'] ?? null);

        // Validate fields against schema. Unknown fields are kept (forward-
        // compat with site.json evolution); known fields get type-checked.
        $rawFields = self::fields($input);
        $errors    = [...self::validateFields(ItemService::fieldDefs($type, $template), $rawFields), ...self::blockMarkerErrors($rawFields)];
        if ($errors !== []) {
            self::fail("Validation failed", $errors);
        }

        if ($dryRun) {
            self::emit($format, [
                'ok'       => true,
                'dry_run'  => true,
                'preview'  => [
                    'type'   => $type,
                    'slug'   => $slug,
                    'title'  => $title,
                    'status' => $status,
                    'fields' => $rawFields,
                ],
            ], function () use ($type, $slug, $title, $status) {
                echo "[dry-run] Would create {$type}/{$slug}  title='{$title}'  status={$status}\n";
            });
            return;
        }

        $item = self::rule(static fn() => ItemService::save($type, null, [
            'title'    => $title,
            'slug'     => $slug,
            'template' => $template,
            'status'   => $status,
            'fields'   => $rawFields,
        ]))->item;

        $payload = self::serializeItem($item);
        self::emit($format, ['ok' => true, 'item' => $payload], function () use ($item) {
            echo "Created {$item->type}/{$item->slug}  (id={$item->id})\n";
        });
    }

    public static function itemUpdate(
        App $app,
        string $type,
        string $slugOrId,
        string $jsonInput,
        bool $dryRun,
        string $format
    ): void {
        $def = $app->config->itemType($type);
        if ($def === null) {
            self::fail("Unknown item type: {$type}", self::knownTypes($app));
        }
        $item = self::resolveItem($type, $slugOrId);
        if ($item === null) {
            self::fail("Item not found: {$type}/{$slugOrId}");
        }
        $input = self::parseJson($jsonInput);

        // Partial update — every key is optional. Validate types if provided.
        $update   = [];
        $template = $item->template;

        if (array_key_exists('title', $input)) {
            $update['title'] = self::text('title', $input['title']);
            if ($update['title'] === '') {
                self::fail("Field 'title' can't be empty.");
            }
        }
        if (array_key_exists('slug', $input)) {
            $newSlug = self::slugify(self::text('slug', $input['slug']));
            // Don't conflict with a sibling's slug.
            $parentId = $app->config->isItemTypeHierarchical($type) ? $item->parentId : null;
            if (ItemService::slugTaken($type, $newSlug, $item->id, $parentId)) {
                self::fail("Slug already in use by another item: {$newSlug}");
            }
            $update['slug'] = $newSlug;
        }
        if (array_key_exists('template', $input)) {
            $template = $update['template'] = self::template($def, $input['template']);
        }
        if (array_key_exists('status', $input)) {
            $update['status'] = self::status($input['status']);
        }
        if (array_key_exists('fields', $input)) {
            // Field updates merge with existing — partial field updates are
            // common ("just change the body"). To replace the whole fields
            // map, callers should pass the complete object.
            $incoming  = self::fields($input);
            $newFields = array_replace($item->fields, $incoming);
            $errors    = [
                ...self::validateFields(ItemService::fieldDefs($type, $template), $newFields, array_keys($incoming)),
                ...self::blockMarkerErrors($incoming),
            ];
            if ($errors !== []) {
                self::fail("Validation failed", $errors);
            }
            $update['fields'] = $newFields;
        }

        if ($update === []) {
            self::fail("Nothing to update — input had no recognized keys.");
        }

        if ($dryRun) {
            self::emit($format, [
                'ok'       => true,
                'dry_run'  => true,
                'preview'  => $update,
            ], function () use ($item, $update) {
                echo "[dry-run] Would update {$item->type}/{$item->slug}: " . json_encode(array_keys($update)) . "\n";
            });
            return;
        }

        $item = self::rule(static fn() => ItemService::save($type, $item, $update))->item;
        $payload = self::serializeItem($item);
        self::emit($format, ['ok' => true, 'item' => $payload], function () use ($item) {
            echo "Updated {$item->type}/{$item->slug}  (id={$item->id})\n";
        });
    }

    public static function itemPublish(App $app, string $type, string $slugOrId, string $format): void
    {
        // Implemented as an itemUpdate with status=published. Keeping a thin
        // wrapper so the verb maps directly to the conceptual action and the
        // skill doesn't have to construct status-update JSON for the common
        // case.
        self::itemUpdate($app, $type, $slugOrId, json_encode(['status' => 'published']), false, $format);
    }

    public static function itemUnpublish(App $app, string $type, string $slugOrId, string $format): void
    {
        self::itemUpdate($app, $type, $slugOrId, json_encode(['status' => 'draft']), false, $format);
    }

    public static function itemDelete(
        App $app,
        string $type,
        string $slugOrId,
        bool $confirmed,
        string $format
    ): void {
        $item = self::resolveItem($type, $slugOrId);
        if ($item === null) {
            self::fail("Item not found: {$type}/{$slugOrId}");
        }
        if (!$confirmed) {
            self::fail(
                "Refusing to delete without confirmation. Pass --confirm to proceed.",
                ['hint' => 'This is destructive — the item is removed from the items table.']
            );
        }
        $snapshot = self::serializeItem($item);
        $item->delete();
        self::emit($format, ['ok' => true, 'deleted' => $snapshot], function () use ($snapshot) {
            echo "Deleted {$snapshot['type']}/{$snapshot['slug']}  (id={$snapshot['id']})\n";
        });
    }

    // ─────────────────────────────────────────────────────────────────────
    // Public entrypoints — pages
    // ─────────────────────────────────────────────────────────────────────

    public static function pageList(App $app, string $format): void
    {
        $configured = $app->config->pages();
        $pages = Page::all();
        $byKey = [];
        foreach ($pages as $p) { $byKey[$p->key] = $p; }

        $rows = [];
        foreach ($configured as $key => $def) {
            $existing = $byKey[(string) $key] ?? null;
            $rows[] = [
                'key'        => (string) $key,
                'label'      => (string) ($def['label'] ?? $key),
                'template'   => (string) ($def['template'] ?? ''),
                'in_db'      => $existing !== null,
                'updated_at' => $existing?->updatedAt,
            ];
        }
        self::emit($format, ['ok' => true, 'pages' => $rows], function () use ($rows) {
            if ($rows === []) { echo "No pages defined in site.json.\n"; return; }
            printf("%-15s %-30s %-10s %s\n", 'KEY', 'LABEL', 'IN DB', 'TEMPLATE');
            foreach ($rows as $r) {
                printf("%-15s %-30s %-10s %s\n",
                    $r['key'], $r['label'], $r['in_db'] ? 'yes' : 'no', $r['template']);
            }
        });
    }

    public static function pageSchema(App $app, string $key, string $format): void
    {
        $def = $app->config->page($key);
        if ($def === null) {
            self::fail("Unknown page key: {$key}", self::knownPages($app));
        }
        // Pages always have a public URL → SEO fields auto-attached.
        $fields = self::pageFields($app, $def);
        self::emit($format, [
            'ok'       => true,
            'key'      => $key,
            'label'    => (string) ($def['label'] ?? $key),
            'template' => (string) ($def['template'] ?? ''),
            'fields'   => $fields,
        ], function () use ($key, $def, $fields) {
            echo "Page: {$key}  (" . ($def['label'] ?? $key) . ")\n";
            echo "Fields:\n";
            self::printFields($fields);
        });
    }

    public static function pageGet(App $app, string $key, string $format): void
    {
        $def = $app->config->page($key);
        if ($def === null) {
            self::fail("Unknown page key: {$key}", self::knownPages($app));
        }
        $page = Page::findByKey($key);
        $payload = [
            'key'        => $key,
            'label'      => (string) ($def['label'] ?? $key),
            'template'   => (string) ($def['template'] ?? ''),
            'in_db'      => $page !== null,
            'fields'     => $page?->fields ?? [],
            'updated_at' => $page?->updatedAt,
        ];
        self::emit($format, ['ok' => true, 'page' => $payload], function () use ($payload) {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        });
    }

    public static function pageUpdate(
        App $app,
        string $key,
        string $jsonInput,
        bool $dryRun,
        string $format
    ): void {
        $def = $app->config->page($key);
        if ($def === null) {
            self::fail("Unknown page key: {$key}", self::knownPages($app));
        }
        $input = self::parseJson($jsonInput);

        $newFields = self::fields($input);
        if ($newFields === [] && !array_key_exists('title', $input)) {
            self::fail("Nothing to update — pass {\"fields\": {...}} or {\"title\": \"...\"}.");
        }

        $schemaFields = self::pageFields($app, $def);
        $existing     = Page::findByKey($key);
        if ($existing !== null && $existing->isCustom()) {
            self::fail(__raw('pages.error_conflict_json', ['key' => $key]));
        }
        $merged       = array_replace($existing?->fields ?? [], $newFields);
        $errors       = [...self::validateFields($schemaFields, $merged, array_keys($newFields)), ...self::blockMarkerErrors($newFields)];
        if ($errors !== []) {
            self::fail("Validation failed", $errors);
        }

        $title = self::text('title', $input['title'] ?? null);
        if ($title === '') {
            $title = (string) ($existing?->title ?? $def['label'] ?? $key);
        }

        if ($dryRun) {
            self::emit($format, [
                'ok'      => true,
                'dry_run' => true,
                'preview' => ['key' => $key, 'title' => $title, 'fields_changed' => array_keys($newFields)],
            ], function () use ($key, $newFields) {
                echo "[dry-run] Would update page '{$key}': fields=" . json_encode(array_keys($newFields)) . "\n";
            });
            return;
        }

        $page = self::rule(static fn() => PageService::updateJson($key, ['label' => $title] + $def, ['fields' => $merged]))->page;
        self::emit($format, ['ok' => true, 'page' => [
            'key'        => $key,
            'title'      => $page->title,
            'fields'     => $page->fields,
            'updated_at' => $page->updatedAt,
        ]], function () use ($key) {
            echo "Updated page '{$key}'.\n";
        });
    }

    // ─────────────────────────────────────────────────────────────────────
    // Internal helpers
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Resolve a slug-or-numeric-id reference to an Item. Numeric inputs are
     * treated as IDs; everything else as a slug. This is convenient for the
     * CLI ("velk content:get posts 42" or "velk content:get posts hello-world")
     * but it does mean a slug like "42" would be mistaken for an ID — site
     * conventions discourage purely-numeric slugs anyway.
     *
     * In a hierarchical type two items may share a slug under different
     * parents: guessing would edit or delete the wrong one, so it asks for
     * the id.
     */
    private static function resolveItem(string $type, string $slugOrId): ?Item
    {
        if (ctype_digit($slugOrId)) {
            $found = Item::find((int) $slugOrId);
            if ($found !== null && $found->type === $type) return $found;
        }
        $ids = array_map('intval', array_column(App::instance()->db->fetchAll(
            'SELECT id FROM items WHERE type = ? AND slug = ? ORDER BY id',
            [$type, $slugOrId]
        ), 'id'));
        if (count($ids) > 1) {
            self::fail("More than one {$type} has the slug '{$slugOrId}'. Use the id.", ['ids' => $ids]);
        }
        return $ids === [] ? null : Item::find($ids[0]);
    }

    /** Runs a rule of the write services; what it refuses is this command's error. */
    private static function rule(callable $rule): mixed
    {
        try {
            return $rule();
        } catch (ValidationException $e) {
            self::fail('Validation failed', array_map(
                static fn(string $key, string $message): string => "Field '{$key}': {$message}",
                array_keys($e->errors),
                $e->errors
            ));
        }
    }

    /** A short text (title, slug), trimmed; null is ''. */
    private static function text(string $key, mixed $value): string
    {
        return self::rule(static fn(): string => TextRules::text($key, $value));
    }

    private static function status(mixed $status): string
    {
        if (!in_array($status, ItemService::STATUSES, true)) {
            self::fail("Invalid status. Use 'draft' or 'published'.");
        }
        return $status;
    }

    /** The template key: one of the type's `templates`, or null when it has a single template. */
    private static function template(array $def, mixed $template): ?string
    {
        $options = TemplateResolver::options($def);
        if ($options === []) {
            return null;
        }
        if (!is_string($template) || !isset($options[$template])) {
            self::fail("Field 'template' is required for this type. Use one of: " . implode(', ', array_keys($options)) . '.');
        }
        return $template;
    }

    /** @return array<string,mixed> */
    private static function fields(array $input): array
    {
        $fields = $input['fields'] ?? [];
        if (!ApiFieldInput::isObject($fields)) {
            self::fail("'fields' must be an object: {\"fields\": {\"name\": value}}.");
        }
        return $fields;
    }

    /** The fields that hold a value, those inside groups and tabs included. */
    private static function printFields(array $fields): void
    {
        foreach (ApiFieldInput::leaves($fields) as $name => $f) {
            $req = !empty($f['required']) ? ' (required)' : '';
            printf("  %-25s %-12s %s%s\n", $name, $f['type'] ?? 'text', $f['label'] ?? $name, $req);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function serializeItem(Item $i): array
    {
        return [
            'id'           => $i->id,
            'type'         => $i->type,
            'slug'         => $i->slug,
            'title'        => $i->title,
            'template'     => $i->template,
            'status'       => $i->status,
            'fields'       => $i->fields,
            'published_at' => $i->publishedAt,
            'created_at'   => $i->createdAt,
            'updated_at'   => $i->updatedAt,
        ];
    }

    /**
     * The fields of a site.json page, with {group: "X"} resolved against
     * field_groups, plus the SEO set. This mirrors what the admin does when
     * rendering forms.
     *
     * @return list<array<string,mixed>>
     */
    private static function pageFields(App $app, array $def): array
    {
        return array_merge($app->config->resolveFields((array) ($def['fields'] ?? [])), $app->config->seoFields());
    }

    /**
     * Sanity-check field values against the resolved schema. Returns a list
     * of error strings (empty = OK).
     *
     * Validation philosophy: we're permissive on purpose. The admin enforces
     * tighter rules at form-render time; this layer is for programmatic
     * writes where the caller already knows the schema. We catch the bigs
     * (missing required, blatantly wrong types) and let everything else
     * through. Unknown keys are allowed so site.json can grow without
     * breaking integrations.
     *
     * `$only`: on an update, the names that came in. What was already stored
     * can't block a change to another field.
     */
    private static function validateFields(array $schema, array $values, ?array $only = null): array
    {
        $errors = [];
        $byName = ApiFieldInput::leaves($schema);
        if ($only !== null) {
            $byName = array_intersect_key($byName, array_flip($only));
        }

        // Required check. A field hidden by `show_if` isn't asked for.
        foreach ($byName as $name => $field) {
            if (empty($field['required']) || !FieldRenderer::matchesShowIf($field, $values)) continue;
            if (!array_key_exists($name, $values) || self::isEmptyValue($values[$name], (string) ($field['type'] ?? 'text'))) {
                $errors[] = "Field '{$name}' is required.";
            }
        }

        // Type sanity check
        foreach ($values as $name => $value) {
            $field = $byName[(string) $name] ?? null;
            if ($field === null) continue; // unknown fields allowed
            $type = (string) ($field['type'] ?? 'text');
            if (!self::valueMatchesType($value, $type)) {
                $errors[] = "Field '{$name}' has wrong type for '{$type}'.";
            }
        }
        return $errors;
    }

    /**
     * Marcadores de bloco que o editor do painel não conseguiria mostrar (ver
     * RichtextBlocks::markerProblems), em qualquer texto do que chegou —
     * inclusive dentro de repetidores e layouts. Só o que chega: um marcador
     * antigo já gravado não trava a atualização de outro campo.
     *
     * @return list<string>
     */
    private static function blockMarkerErrors(array $incoming): array
    {
        $errors = [];
        foreach ($incoming as $name => $value) {
            $texts = [];
            $wrapped = [$value];
            array_walk_recursive($wrapped, static function ($leaf) use (&$texts): void {
                if (is_string($leaf) && str_contains($leaf, 'data-velk-block')) $texts[] = $leaf;
            });
            foreach ($texts as $html) {
                foreach (RichtextBlocks::markerProblems($html) as $problem) {
                    $errors[] = "Field '{$name}': {$problem}";
                }
            }
        }
        return $errors;
    }

    private static function valueMatchesType(mixed $value, string $type): bool
    {
        // Null is always allowed (means "not set").
        if ($value === null) return true;
        return match ($type) {
            'text', 'textarea', 'richtext', 'url', 'email', 'select', 'color' => is_string($value),
            // I15: image/file hold a media id — not a URL. Accept the positive
            // int (JSON number, e.g. {"thumbnail":12}), the positive numeric
            // string (how the admin form stores a picked media) and the
            // field's own "no media" (see isEmptyValue).
            'image', 'file' => self::isEmptyValue($value, $type)
                || (is_int($value) && $value > 0)
                || (is_string($value) && ctype_digit($value)),
            'number'  => is_numeric($value),
            'boolean', 'checkbox', 'toggle' => is_bool($value) || $value === 0 || $value === 1 || $value === '0' || $value === '1',
            'repeater', 'list', 'gallery', 'flexible' => is_array($value),
            default   => true, // unknown types: don't reject
        };
    }

    /**
     * "Not set", per field type. The admin saves whatever its form posts,
     * unvalidated, and the updates validate the stored fields together with
     * the incoming ones — so this has to recognize every empty the admin
     * writes. For image/file that is "0" (media never picked: the hidden
     * input is rendered with value="0") and "" (right after the Remove
     * button), not just null. Zero is only empty there: a text "0" or a
     * number 0 is content.
     */
    private static function isEmptyValue(mixed $value, string $type): bool
    {
        if ($value === null || $value === '') return true;
        return in_array($type, ['image', 'file'], true) && ($value === '0' || $value === 0);
    }

    private static function slugify(string $s): string
    {
        $slug = _velk_slug($s);
        return $slug === '' ? 'item-' . substr((string) time(), -6) : $slug;
    }

    /** Decode a JSON input string. */
    private static function parseJson(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            self::fail("Invalid JSON input: " . (json_last_error_msg() ?: 'expected an object'));
        }
        return $decoded;
    }

    private static function knownTypes(App $app): array
    {
        return ['known_types' => array_keys($app->config->itemTypes())];
    }

    private static function knownPages(App $app): array
    {
        return ['known_pages' => array_keys($app->config->pages())];
    }

    /**
     * Emit success output. JSON path emits the structured payload; text path
     * runs the provided closure for human-friendly output.
     */
    private static function emit(string $format, array $jsonPayload, callable $textRenderer): void
    {
        if ($format === 'json') {
            echo json_encode($jsonPayload, JSON_UNESCAPED_UNICODE) . "\n";
            return;
        }
        $textRenderer();
    }

    /** Emit failure: bin/velk prints it, in the requested format. */
    private static function fail(string $message, array $details = []): never
    {
        throw new CommandError($message, $details);
    }
}
