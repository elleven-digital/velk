# Velk — Agent Instructions

This file is the contract between Velk and AI coding agents (Claude Code,
GPT engineers, etc). Read it before touching anything in this project.

> **Do NOT confuse with the company:** the product is **Velk**; the
> company/org is **Elleven Digital** (`elleven-digital`, `@elleven.digital`).
> "Elleven" is not the product name — never rename it.

## What Velk is

A minimalist, schema-driven CMS designed for AI-driven workflows:

- **Pure PHP 8.2+**, no Composer required, runs on any cheap shared hosting.
- **MySQL** storage. Custom fields are stored as JSON columns (not the
  `wp_postmeta` pattern).
- **`site.json` is the source of truth** for the site's structure: pages, item
  types, taxonomies, custom fields. The admin panel is generated from it.
- **Templates are pure PHP** with helper functions. No DSL, no build step.
- **No magic from WordPress**: no hooks/filters, no plugins, no core
  content/thumbnail fields. Title, slug and publish date are the only built-ins;
  everything else is a custom field.

## Repo layout

```
core/                      Engine. Do not edit unless extending the platform.
  Bootstrap.php            Boot entry
  App.php                  Service container
  Config.php               site.json + env loader
  Database.php             PDO wrapper
  Router.php               URL routing
  FrontRouter.php          Public site routing
  helpers.php              Global helpers used by templates
  Models/                  Page, Item, Term, Media, User
  FieldRenderer.php        Renders form inputs + collects POST values
  Admin/                   Admin panel (controllers, views, CSS, JS)
  Migrator.php             Migration runner
config/
  env.php                  Reads env vars into the app config array. Engine
                           code — edit `.env`, not this file.
migrations/                Versioned SQL migrations (timestamped files; removed after install)
storage/uploads/           Uploaded media (served at /uploads/...)
storage/cache/             HTML cache (future)
storage/logs/              Logs
theme/                     Project theme — a SEPARATE package, like WordPress.
                           Not part of Velk core (gitignored). Each project
                           drops its own theme here.
  site.json                Schema: pages, item types, taxonomies, fields.
                           Lives WITH the theme because it's part of the theme.
  style.css                Theme stylesheet
  templates/               Page, single, taxonomy templates
  partials/                header.php, footer.php, etc.
    richtext/              Partials of the richtext blocks (see Richtext blocks)
index.php                  Single front controller (project root)
.htaccess                  URL rewriting + blocks for internal dirs
.htaccess.example          Template the Installer copies into .htaccess
.env                       Environment vars (DB creds, APP_URL, ADMIN_LOCALE,
                           etc.) — gitignored. Copy from .env.example and
                           edit THIS file — never config/env.php.
.env.example               Template copied into .env (see Installer/CLI install).
robots.txt                 Crawler instructions (per-project, gitignored)
robots.txt.example         Template the Installer copies into robots.txt
bin/velk                   CLI tool
```

## The flow when building a site

1. Edit `theme/site.json` — define pages, item types, taxonomies, fields.
2. Run `./bin/velk schema:validate` to verify the JSON.
3. Run `./bin/velk page:sync` to seed page records into the DB.
4. Run `./bin/velk migrate` if any new migration files were added.
5. Create or edit templates in `theme/templates/` — these are referenced
   **by file name** from `site.json`. Never associate templates by slug.
6. Use the admin panel to create items and edit page content.

## site.json — the core schema

```json
{
  "site": {
    "name": "...",
    "language": "pt-BR"
  },
  // Note: the canonical site URL is NOT declared here. The theme is
  // project-neutral; deployment URL goes in `.env` as `APP_URL` and is
  // read by Sitemap, absolute_url(), and any other code that needs the
  // canonical origin.

  "field_groups": {
    "contato": {
      "label": "Contato",
      "fields": [
        {"name": "telefone", "type": "text", "label": "Telefone"},
        {"name": "email", "type": "email", "label": "Email"},
        {"name": "endereco", "type": "text", "label": "Endereço"}
      ]
    }
  },

  // `image` / `gallery` fields may declare a `variants` array to get
  // extra sized versions generated automatically (write-time, never
  // lazy) — see "Image variants" in Helpers for the full schema:
  // {"name": "foto", "type": "image", "label": "Foto",
  //  "variants": [{"name": "card", "width": 600, "height": 500, "fit": "crop"}]}

  "pages": {
    "home": {
      "label": "Home",
      "template": "page-home.php",
      "url": "/",                      // optional, defaults to "/" for "home", "/{key}" otherwise
      "fields": [ ... ]
    }
  },

  // Page templates available for admin-created pages (the "+ Criar página"
  // button in /admin/pages). Each entry registers a template the editor
  // can pick when creating an extra page beyond the structural ones
  // above. The page lives in the DB (not in this JSON) and its URL is
  // `/{slug}` where slug is set in the admin.
  "page_templates": {
    "landing": {
      "label": "Landing page",
      "file":  "page-landing.php",     // file under theme/templates/
      "fields": [
        {"name": "headline", "type": "text"},
        {"name": "blocks",   "type": "flexible", "layouts": { /* ... */ }}
      ]
    }
  },

  "item_types": {
    "post": {
      "label": "Posts",
      "label_singular": "Post",
      "slug": "blog",                  // URL prefix (e.g., /blog/{item-slug})
      "taxonomies": ["categoria", "tag"],
      "manual_order": false,           // optional, default false. Curated
                                       // drag order instead of newest-first —
                                       // see "Manual ordering" below.
      // `templates` is a MAP (key => {label, file}), not a list. Declare
      // EITHER `template` (single file, all items) OR `templates` (named
      // choices the editor picks per item) — never both; schema:validate
      // rejects the combination.
      "templates": {
        "destaque": {"label": "Post destacado", "file": "single-post-destaque.php"}
      },
      "fields": [
        {"name": "thumbnail", "type": "image", "label": "Imagem destacada"},
        {"name": "content", "type": "richtext", "label": "Conteúdo"},
        {"group": "contato"}
      ]
    }
  },

  "taxonomies": {
    "categoria": {
      "label": "Categorias",
      "label_singular": "Categoria",
      "slug": "categoria",
      "hierarchical": true,
      "has_page": true,                // optional, default true. When false:
                                       //   - /<slug>/<term> returns 404
                                       //   - terms still exist in admin
                                       //     and can be assigned to items
                                       //   - sitemap skips entirely
                                       //   - Term::url() returns ''
                                       // Mirror of the same flag on item_types.
      "manual_order": false,           // optional, default false. Curated
                                       // drag order instead of alphabetical —
                                       // see "Manual ordering" below.
      "template": "taxonomy-categoria.php"
    }
  },

  // Forms the theme renders by hand (see "Forms"), and templates the client
  // uses to create more forms in the panel (see "Form templates").
  "forms":          { "contato": { "label": "Contato", "fields": [ /* ... */ ] } },
  "form_templates": { "inscricao-evento": { "label": "Inscrição em evento",
                                            "partial": "forms/inscricao-evento",
                                            "fields": [ /* ... */ ] } }
}
```

### Rules of site.json

- **Templates are linked by file name only**, not by slug. If you change an
  item's slug, the template still works because the binding is in the JSON.
- **Custom item templates** (e.g., a special "destaque" layout for a single
  post) are listed under `item_types.{type}.templates` as a MAP (`key: {label,
  file}`, not a list). The user picks one in the admin panel when
  creating/editing the item.
- **No standard `content` or `thumbnail`.** If you want them, declare them
  as custom fields. This is intentional — every site decides what fields
  matter to it.
- **Field groups** are reusable. Reference them with `{"group": "contato"}` inside
  any `fields` array; they are inlined at render time.
- **`not_found_page`** (top-level key, sibling of `pages`) — the key of a
  `pages` entry to render (with its own template, status 404) as the
  front-end 404 page. Optional; omit for the engine's generic 404.
- **`security.csp`** (top-level `security` key) — the public site's Content
  Security Policy: the mode, and the domains the theme's templates load and
  its forms post to. See
  [Content Security Policy](#content-security-policy-public-site).
- **`richtext_blocks`** (top-level key) — content blocks the theme declares
  for the richtext editor (big numbers, a testimonial, a video), each with the
  file of its partial in `theme/partials/richtext/`. A richtext field lists
  the ones it accepts in its own `blocks`. See
  [Richtext blocks](#richtext-blocks).

### Built-in SEO fields

Velk automatically attaches a built-in SEO/social block — `meta_title`
(text), `meta_description` (textarea), `og_image` (image) — to **every
page** and to **every item type with `has_page: true`** (the default;
see `Config::seoFields()`). The admin renders it as its own "SEO &
compartilhamento" section, separate from whatever fields you declare, so
editors always find it in the same place. Taxonomies do NOT get this
block — `has_page` on a taxonomy only controls whether term archive pages
exist, unrelated to SEO.

**Do NOT declare your own SEO / meta / Open Graph / share-image fields.**
A custom `seo` field group, or fields like `meta_title` / `meta_description`
/ `og_image` / `share_image`, duplicate the built-in block — editors end up
with two "title" or two "image" inputs that do the same thing.

In the theme, read the built-in fields exactly like any other field —
there's no separate SEO-only helper:

```php
<?= e(field('meta_title')) ?>
<?= e(field('meta_description')) ?>
<?php $ogImage = image_url(field('og_image')); ?>
```

(Separately, `the_canonical()` and `the_hreflangs()` — see i18n Phase 2 —
render canonical/alternate `<link>` tags. They're unrelated to this block,
but often sit next to it in `<head>`.)

### Available field types

| Type | Description |
|------|-------------|
| `text` | Single-line text input |
| `textarea` | Multi-line plain text |
| `richtext` | TipTap WYSIWYG (HTML output) — formatting, headings, lists, quote (`<blockquote>`), link, image, **inline code, code block, and simple tables**. Quote and table styling on the front is the theme's job. Optional `blocks`: the theme blocks the author can insert in the text — see [Richtext blocks](#richtext-blocks). |
| `image` | Reference to a media library entry. Stored as **integer ID**, not URL. |
| `gallery` | Ordered list of media references with drag-and-drop reorder. Stored as **array of integer IDs**. |
| `file` | Reference to ANY media library entry (mirrors `image`, without the image-only restriction — video, audio, documents, archives). Stored as **integer media ID**. Optional `accept` (array of category strings: `image`, `video`, `audio`, `document`, `archive`) limits which categories the picker shows. Resolve with `file_url($id)` or `media($id)` for metadata (name, mime, size). |
| `select` | Dropdown — define `options` as `{value: label}` |
| `boolean` | Checkbox (true/false). `inline_label` is the text beside the box (default: "Yes") |
| `number` | Numeric input, decimals included. Stored as a JSON number (`19.9`), or `null` when empty |
| `email`, `url`, `date` | HTML5 input variants |
| `repeater` | Repeating group of subfields. Define `fields` array on the field. Optional `title_field` names a subfield to label each collapsed row instead of `ITEM 01` — see below. |
| `flexible` | Like a repeater, but each row picks a layout (named group of fields) from a predefined set. Define `layouts: {key: {label, fields}}` on the field. Each saved row carries `_layout` so the theme can switch on it. Modeled after ACF Pro's Flexible Content. |
| `link` | Composite link: optional `title` + `url` + an "abrir em nova aba" checkbox. Stored as `{title, url, new_tab}` (or `null` when the URL is blank). The URL is required *semantically* (blank ⇒ empty link), **not** via HTML `required` — so an empty optional link never blocks a page save. The address may be complete (`https://…`), `mailto:`, `tel:`, or one of the site's own, starting with `/`, `#` or `?`; the field refuses the rest (`exemplo.com` without `https://`, `javascript:`). Render in the theme with `link_tag(field('cta'))`. |
| `item` | Reference to another item, picked via an inline searchable combobox. Define `item_type` on the field (the target type slug from `item_types`); the menu offers only **published** items of that type. Stored as the target item's **integer id** (or `null` when empty), exactly like `image`. Resolve in the theme with `item(field('produto_destaque'))`, which returns an `Item` (or `null` if missing/deleted). |
| `form` | A form **created in the panel** from a `form_templates` entry, picked via the same searchable combobox. Optional `form_template` limits the menu to forms of that template. Stored as the form's **string id** (or `null`). Forms declared in `site.json → forms` are not offered — the theme renders those by hand. Render in the theme with `form_render(field('formulario'))`. See [Form templates](#form-templates-forms-created-in-the-panel). |
| *(option)* `filterable` | Any `select`, `boolean`, `date`, `number` or `item` field of an **item type** can add `"filterable": true` (default `false`) to appear in the admin item list's **Filtros** panel. Not in repeaters/flexible fields, and not on pages, options or taxonomies. See [Filters on the item list](#filters-on-the-item-list). |
| *(option)* `translatable` | `"translatable": false` on a field of an **item type, taxonomy, page, page template or option group** makes it the same in every language (a photo, a date, a phone number): it shows only in the default language's tab, and every language reads it from there. On a `repeater` or `flexible` it goes on the whole list. See [Active translation](#active-translation). |
| `group` | **Organizational only** — a collapsible box around fields in the admin UI. Define `label` + `fields` array. Starts COLLAPSED by default (same policy as repeater/flexible rows); pass `"open": true` to start expanded. Children are stored FLAT, exactly as if declared outside the group — `field('title')` in the theme works the same whether `title` sits inside a group or not, and removing the group wrapper from site.json later changes nothing about saved data. Works inside repeater/flexible rows too. |
| `tabs` | **Organizational only** — a tab strip over field sets in the admin UI. Define `tabs: [{label, fields}, ...]`. Same flat-storage contract as `group`: all tabs share the surrounding scope (so two tabs can't both declare a field named `title` — `schema:validate` flags it), and the theme reads values by field name as usual. |

Field common options: `name` (required), `label`, `help`, `required`,
`placeholder`. Repeaters: `fields` (array of subfield defs). Galleries
work like `image` — `field('name')` returns an array of media IDs; pass
each through `image_url($id)` in the theme to render. Flexible
content: `field('name')` returns a list of dicts each with `_layout` +
the saved subfield values; iterate and switch on `_layout` to render.

**What `required` does.** In the panel, the save stops while a required
`text`, `textarea`, `select`, `number`, `email`, `url` or `date` is empty. On
the other types it only shows the `*`: there, the REST API and the content
commands are the ones that enforce it. A language tab is asked only while its
translation is active, and a field hidden by `show_if` never is.

**`show_if` — conditional fields.** Any field can declare a condition against
a **sibling** in the same scope:

```json
{ "name": "tem_cta", "type": "boolean", "label": "Tem CTA" },
{ "name": "cta_url", "type": "url", "required": true,
  "show_if": { "field": "tem_cta", "equals": true } },
{ "name": "coords",  "type": "text",
  "show_if": { "field": "tipo", "in": ["mapa", "video"] } }
```

Two operators, `equals` and `in` — enough for the real cases (a checkbox
gating a block, a select choosing a branch) without turning site.json into an
expression language.

- **Comparison is loose on purpose.** A `boolean` arrives as a real bool from
  JSON but as `"1"`/`""` from a raw POST, and a numeric `select` comes back a
  string. Strict comparison would break `"equals": true` in the single most
  common case.
- **Hidden drops `required`.** A required field the user can't see blocks
  submit with nothing on screen to explain it; the attribute returns when the
  field reappears.
- **Scope is the flat values array**: siblings, plus anything inside a
  `group`/`tabs` (transparent to storage). A repeater row is its own scope —
  a row's field can't depend on something outside the row, and
  `schema:validate` rejects it.
- **Values of hidden fields are still saved.** Hidden is not deleted, so
  toggling back and forth doesn't lose what was typed.
- **In a language tab, the condition reads that tab's own answer.** When the
  field it depends on is the same in every language (`"translatable": false`),
  it reads the default language's.
- A malformed condition leaves the field **visible** — disappearing from a
  config typo is worse than one extra field, and `schema:validate` catches the
  typo anyway (unknown target, self-reference, missing or duplicated operator).

The initial state is rendered server-side; `admin.js` only keeps it in sync as
the editor types, so nothing flashes and a JS error elsewhere doesn't leave the
form showing everything.

**`title_field` — labelling repeater rows.** Collapsed rows read `ITEM 01`,
`ITEM 02` by default, which turns a list of ten into an index of nothing.
Point `title_field` at a subfield and the row shows that value instead:

```json
{ "name": "links", "type": "repeater", "label": "Links principais",
  "title_field": "rotulo",
  "fields": [
    { "name": "rotulo",  "type": "text", "label": "Rótulo" },
    { "name": "destino", "type": "link", "label": "Destino" }
  ]
}
```

- **Which types work**: `text`, `email`, `url`, `tel`, `number`, `textarea`,
  `select`, `link` — the ones whose value already *is* the text a human would
  read. `image`/`gallery`/`file` store ids or metadata, `boolean` doesn't
  distinguish one row from another, `richtext` is markup, and `item` is an id
  that only becomes text with a DB lookup. `schema:validate` rejects the rest
  by name and lists what's allowed.
- **`select` shows the option's label**, not the stored value —
  `{"br": "Brasil"}` renders `Brasil`.
- **`link` shows the title, falling back to the URL** when the title is
  blank. A bare URL still identifies the row better than `ITEM 03`.
- **Empty value falls back to the number.** That's a CSS counter
  (`.repeater__row-title:empty::before`), so it keeps renumbering itself on
  drag-reorder and delete with no JS involved — the reason the server writes
  an *empty* span rather than `Item 3` when there's nothing to show.
- The subfield may live inside a `group` or `tabs`; those are transparent to
  storage, so the lookup descends into them.
- The label is rendered server-side and kept in sync by `admin.js` as the
  editor types, so it survives a JS error elsewhere on the page.

Only `repeater` takes this. `flexible` rows are already labelled by their
layout name.

**Flexible content example:**

```json
{
  "name": "blocks",
  "type": "flexible",
  "label": "Conteúdo",
  "layouts": {
    "hero":     { "label": "Hero",         "fields": [ {"name": "title", "type": "text"}, {"name": "image", "type": "image"} ] },
    "two_cols": { "label": "Duas colunas", "fields": [ {"name": "left",  "type": "richtext"}, {"name": "right", "type": "richtext"} ] },
    "cta":      { "label": "CTA",          "fields": [ {"name": "label", "type": "text"}, {"name": "url",   "type": "url"} ] }
  }
}
```

The key `_layout` is reserved — don't use it as a subfield name. Saved
rows look like `[{"_layout": "hero", "title": "...", "image": 12}, ...]`.

**Group / tabs example (organizational containers):**

```json
[
  {
    "type": "group",
    "label": "Hero",
    "fields": [
      {"name": "hero_title", "type": "text",  "label": "Título"},
      {"name": "hero_image", "type": "image", "label": "Imagem"}
    ]
  },
  {
    "type": "tabs",
    "tabs": [
      {"label": "Conteúdo", "fields": [ {"name": "body", "type": "richtext"} ]},
      {"label": "Contato",  "fields": [ {"name": "telefone", "type": "text"} ]}
    ]
  }
]
```

Storage stays flat: the example above saves `{"hero_title": ..., "hero_image": ...,
"body": ..., "telefone": ...}` — the containers never appear as storage keys.
In templates, read the values exactly like ungrouped fields: `field('hero_title')`.

## Templates

### Resolution order

1. **Pages (structural, from `pages`)**: `template` from `site.json` → fallback `page.php`.
2. **Pages (admin-created, from `page_templates`)**: the `file` of the chosen
   `page_templates` entry → fallback `page.php`. URL is `/{slug}` set in the admin.
3. **Items single**: the item type declares either `template` (single file,
   all items) or `templates` (a map of named custom templates the editor
   picks per item) — never both; `schema:validate` rejects the combination.
   In list mode, an item without a matching template key falls back
   straight to `single.php`.
   When neither the declared file nor its fallback (`page.php`,
   `single.php`, `taxonomy.php`) exists in `theme/templates/`, that URL is
   a 404 (never an error page), and `schema:validate` lists it under
   "Warnings:" — the site.json is still valid.
4. **Item archives**: intentionally **not a route**. `/{item-type-slug}`
   alone always 404s — item-type archives were built, then deliberately
   removed (a closed design decision, not open work). See "URL
   conventions" for the supported alternative.
5. **Taxonomy archives**: taxonomy's `template` from `site.json` → fallback `taxonomy.php`.

**Never associate templates by slug.** Always reference template files in
`site.json`. Slugs change; bindings shouldn't break.

### Template skeleton

Every template should follow this pattern:

```php
<?php /** @var \Velk\TemplateContext $item */ ?>
<?php
\with_context($item, function () {
    get_header();
    ?>
    <article>
        <h1><?= e(the_title()) ?></h1>
        <div><?= field('content') /* trusted HTML from TipTap */ ?></div>
    </article>
    <?php
    get_footer();
});
?>
```

**Two ways to read a record, both first-class.** The ambient helpers are the
default and what most themes use. The same values are reachable straight off
the object, with no `with_context()` at all:

```php
<?php foreach (items('post') as $post): ?>
    <a href="<?= e($post->url()) ?>"><?= e($post->title()) ?></a>
    <p><?= e($post->field('resumo')) ?></p>
<?php endforeach; ?>
```

`Item`, `Page` and `Term` all expose `field()`, `url()` and a title accessor
(`title()`; `name()` on `Term`). **They resolve the active request language**,
delegating to `fieldIn()`/`titleIn()`: the translation's value when the record
has an [active translation](#active-translation) in that language, the default
language's otherwise.

Pick by situation rather than taste: the ambient form keeps templates terse and
lets a `partial()` read the record without it being threaded through; the object
form is explicit about which record it reads, which is what you want in
`functions.php`, in a webhook handler, or anywhere the value is computed rather
than printed. `field()` returns its default *silently* when there's no ambient
context, so code far from a template is safer explicit.

Wrapping in `\with_context($context, fn ...)` is what makes `field()`,
`the_title()`, etc. work without passing the record around.

### Template variables

The template receives a single variable depending on its type:

| Template type | Variable | What |
|---------------|----------|------|
| `page-*.php` | `$page` | `TemplateContext`, `$page->record` is `Page` |
| `single-*.php` | `$item` | `TemplateContext`, `$item->record` is `Item` |
| `taxonomy-*.php` | `$term` | `TemplateContext`, `$term->record` is `Term`, `$term->records` is `list<Item>` |

There is no `archive-*.php` convention / `$archive` variable — item-type
archives were removed by design; see "URL conventions".

## Helpers

All helpers are in `core/helpers.php` and globally available in templates.

### Output

- `e($value)` — **escape-by-default**. Use ALL the time:
  `<?= e($value) ?>`. The only exception: trusted HTML (TipTap richtext output,
  which is HTML on purpose). Comment when you skip escaping.
- `csp_nonce()` — the page's nonce, for every `<script>` in the theme:
  `<script nonce="<?= csp_nonce() ?>">`. See
  [Content Security Policy](#content-security-policy-public-site).
- `csp_nonce_scripts($html)` — adds the page's nonce to every `<script` in a
  piece of trusted third-party HTML (an embed pasted by the editor).
- `richtext($html)` — a richtext field's HTML with the theme's blocks
  rendered: `<?= richtext(field('content')) /* trusted */ ?>`. See
  [Richtext blocks](#richtext-blocks).
- `json_script($id, $data)` — data for the page's JavaScript, as
  `<script type="application/json" id="…">`, which the browser stores and
  never runs. Read it with `JSON.parse(document.getElementById(id).textContent)`.
  `<`, `>`, `&` and quotes are escaped, so a `</script>` inside a value can't
  close the block. Themes can use it too.
- `dd(...$values)` — debug dump and exit.

### Context

- `current_context()` — current `TemplateContext` if any
- `with_context($context, fn() => ...)` — push a context for a block
- `field($name, $default = null)` — read a custom field from current context
- `the_title()` — title from current context
- `the_slug()` — slug from current context
- `the_url()` — URL from current context

### Items / Terms

- `items($type, $args = [])` — query items. Args: `limit`, `offset`, `status`,
  `term`, `order`. Default status = `published`. Items with the same date keep
  the same order from one page of the list to the next.
- `terms($taxonomy)` — all terms in a taxonomy.
- `the_terms($taxonomy)` — terms attached to current item.
- `item($id)` — resolve an `item`-field value (an integer id) to the `Item`
  model, or `null` when empty/missing/deleted. Idiom: `<?php $p = item(field('produto_destaque')); ?>`
  then `<?php if ($p): ?>…<?= e($p->title) ?>…<?php endif; ?>`. Check `$p->status`
  if you want to hide items that are no longer published.
- `form_render($id)` — render a `form`-field value (the id of a form created in
  the panel) with its template's `partial`. Renders nothing for an empty id, a
  deleted form or a `site.json` form. See
  [Form templates](#form-templates-forms-created-in-the-panel).
- `form_page_field()` — hidden `_page` input with the current page path; goes
  inside a registration form's `<form>` so the confirmation link returns to
  this page. `registration()`, `registration_state()`, `registration_url()`
  and `registration_status()` are described under
  [Registrations](#registrations).

### Manual ordering

By default items come out newest-first (`published_at DESC`) and terms come
out alphabetically. That's right for a blog and wrong for a showcase — a
product grid, a team page, a FAQ. Set `manual_order` to get a curated order
you drag in the panel instead:

```json
"item_types": { "produto":   { "manual_order": true, … } },
"taxonomies": { "categoria": { "manual_order": true, … } }
```

**The theme changes nothing.** `items('produto')` and `terms('categoria')`
start returning the panel order on their own, through the same helpers a
theme already calls.

**`the_terms()` doesn't inherit this.** It calls `Item::terms()` — a
separate, per-item join query — which still hardcodes `ORDER BY t.name ASC`
and never checks `Term::manualOrder()`. Turn on `manual_order` for
`categoria` and the category badges on an item page keep printing
alphabetically, even though `terms('categoria')` and the panel listing both
show the curated order.

**An explicit `order` still wins**, exactly as it always has. `items()`
keeps accepting `['order' => 'title ASC']`, and a template that already
passes one keeps getting exactly that order, flag or no flag:

```php
items('service', ['order' => 'published_at ASC, created_at ASC'])
```

Turning on `manual_order` for `service` does **not** change what this
template shows — an explicit request has always beaten the type's default,
and the manual order only ever becomes that default. This is correct (a box
ticked in the admin shouldn't silently override a template's own request),
but it's also the first thing anyone enabling the flag will report as "the
drag doesn't do anything." The fix lives in the template: drop the `order`
key so the type's default — now the manual one — takes over. `terms()` never
took an `order` argument to begin with, so this caveat only applies to
`items()`.

Turning the flag on does **not** reshuffle the site: the first time the
panel list opens, the order already on screen is written into the
`sort_order` column, and you drag from there.

Three limits worth knowing:

- **The list is still paginated at 50.** Dragging moves a row **within its
  page** — you cannot drag from page 3 to the top.
- **On the items listing, search and the status filter stay usable while
  dragging**, because reordering only permutes the `sort_order` values the
  visible rows already held. A row hidden by the filter, sitting between
  two you moved, stays exactly where it was. The terms listing has no
  search or status filter to begin with, so this bullet doesn't apply
  there.
- **A taxonomy archive page (`/categoria/valor`) only gets manual order when
  exactly one item type declares that taxonomy, and that type has the flag.**
  A taxonomy shared by two or more types keeps date order there instead —
  each type keeps its own `sort_order` sequence starting at 1, and
  interleaving two unrelated sequences wouldn't mean anything. The
  taxonomy's own panel listing is unaffected either way; this limit is
  specific to the front-end archive page. There's also no theme-side escape
  hatch here the way `items()` has one: `Item::byTerm()` takes only a term
  id and a limit, no `order` argument, and its one caller in `FrontRouter`
  doesn't pass one — a theme can't force a different order on this page,
  flag or no flag.

Types and taxonomies without the flag always come out in the same **order**
as before. Whether `byTerm()` runs the same **queries** is conditional,
though: it skips the extra `SELECT taxonomy FROM terms` lookup only when no
item type anywhere in `site.json` has `manual_order` on. Turn it on for even
one unrelated type, and every taxonomy archive page — including one for a
taxonomy whose owning type never set the flag — pays for that one extra
query. The order returned doesn't change; only the query count does.

### URLs / media

All URL helpers automatically prepend the install **base path** (the URL prefix
when Velk is mounted in a subdirectory like `/velk/`). So every internal link
keeps working whether the site is at `https://site.com/` or
`https://site.com/velk/`.

- `url($path = '/')` — root-relative URL for an internal route. Includes base
  path. Use this for navigation links, never hardcode `/sobre`.
- `absolute_url($path = '/')` — full scheme + host URL. Reads `app.url` from
  env. Use for canonical tags, og:url, sitemap.
- `admin_url($path = '/')` — admin URL with the configured admin prefix.
- `asset($path)` — root-relative asset URL (CSS, JS, images at the project
  root or under `theme/...`, plus engine-served paths like `uploads/...`).
- `base_path()` — the prefix itself (for raw concatenation if needed).
- `image_url($value, $size = 'full')` — resolve an image-field value to a URL.
  Accepts: **integer media id** (canonical), absolute URL, root-relative path,
  bare filename, or arrays. Returns `''` when the media is missing/deleted.
  `$size` names an image **variant** (`'thumb'`, or any name declared in a
  field's `variants` — see "Image variants" below) and only matters when
  `$value` resolves to a media id. Pure existence check: if that variant
  was generated and its file is still on disk, its URL comes back;
  otherwise this falls back to the URL of the **original** file — never a
  404. `'full'` (the default) always returns the original. Raw URLs,
  root-relative paths, and bare filenames pass through unaffected by `$size`.
- `file_url($value)` — resolve a `file`-field value (media id) to a URL.
  Alias of `image_url($value)` — same input handling, works for any media
  type, not just images.
- `image_alt($value, $fallback = '')` — alt text saved on the media record.
  i18n-aware: when the active language differs from default and the media
  has an `alt_translations` entry for it, returns the translated alt.
  Falls back to the default alt, then to `$fallback`, then to `''`.
- `media($id)` — return the `Media` model for that id (or `null`). Useful when
  you need width/height, mime, etc.
- `link_tag($link, $text = null, $attrs = [])` — render a `link`-field value as a
  safe `<a>`. `$link` is the saved `{title, url, new_tab}` array (or `null`);
  returns `''` when there's no URL. Adds `target="_blank" rel="noopener noreferrer"`
  when `new_tab` is set. Link text defaults to `$text`, then the saved `title`,
  then the URL. Extra `$attrs` (e.g. `['class' => 'btn']`) become escaped
  attributes. Everything is escaped with `e()`. Idiom: `<?= link_tag(field('cta')) ?>`.

**Image field idiom** — `field('image_field')` returns the raw value (an
integer id). Always go through `image_url()` and check the result is non-empty
before rendering, so deleted media doesn't produce broken `<img>` tags:

```php
<?php $src = image_url(field('thumbnail')); ?>
<?php if ($src !== ''): ?>
    <img src="<?= e($src) ?>" alt="<?= e(image_alt(field('thumbnail'))) ?>">
<?php endif; ?>
```

### Image variants

Every uploaded raster image (jpeg/png/gif/webp — never svg or an animated
gif, see below) gets a global **`thumb`** variant generated at upload time: a
400px box, `contain` fit, downscale-only. It's what the admin uses for media previews, and themes
can request it too: `image_url($id, 'thumb')`. The name `thumb` is
reserved — a field can't declare its own variant called `thumb`
(`schema:validate` rejects it).

Fields can declare their own sized variants. Any `image` or `gallery`
field may carry a `variants` array:

```json
{
  "name": "foto",
  "type": "image",
  "label": "Foto",
  "variants": [
    {"name": "card",   "width": 600,  "height": 500, "fit": "crop"},
    {"name": "wide",   "width": 1200,                "fit": "contain"},
    {"name": "banner",                "height": 400, "fit": "cover"}
  ]
}
```

- `name` — lowercase slug (`^[a-z0-9][a-z0-9-]*$`); becomes a directory
  under `storage/uploads/_variants/`. **Site-global label**: the same
  name must mean the same `{width, height, fit}` everywhere it's
  declared — `schema:validate` errors on conflicting redeclarations.
- `width` / `height` — the target box, either or both. Exact size for
  `crop`; max size for `contain`/`cover`.
- `fit` (default `contain`):
  - `contain` — scales by the SMALLER ratio; the whole image fits inside
    the box ("caber"). A 1000×1000 source in a 600×500 box → 500×500.
  - `cover` — scales by the LARGER ratio; the image covers the box, one
    side may exceed it ("ocupar"). Same source → 600×600.
  - `crop` — like `cover`, then center-crops to EXACTLY `width`×`height`
    (requires both). Same source → 600×500.
  - All three preserve aspect ratio and never upscale past the source.

SVG uploads are exempt from all of this — they're already scalable, so
`variants` on an SVG-backed field are never generated; `image_url()` just
returns the SVG itself regardless of `$size`.

Animated GIFs (more than one frame) are exempt too, `thumb` included: GD only
reads the first frame, so a variant would come out frozen. `image_url()`
returns the original, animated but at full size and uncropped, so size the
`<img>` in CSS (`object-fit: cover` where the layout expects a crop). A
single-frame GIF gets variants and keeps its transparency — GIF has no partial
alpha, so a half-transparent edge pixel comes out opaque in the content's
color.

**A phone photo comes out upright.** Phones store the picture lying down plus
a mark saying how to turn it (EXIF orientation). Variants follow the mark, and
the library keeps the width and height as the photo appears.

**A photo too big for PHP's memory has no variants.** For that one job Velk
raises `memory_limit`, up to 256 MB (a photo of some 50 megapixels). Past
that, or where the host doesn't let it change the limit, the upload works all
the same and `image_url()` returns the original.

**Generation is write-time, never lazy.** The thumb is generated at
upload; field variants are generated when content is saved (page, item,
option, term) — never on demand at render/URL time (that was the failure
mode of the older, removed design). Both paths are idempotent (an
existing variant file is left alone) and non-fatal (missing GD, or any
GD error, just skips generation — the original stays servable).
At-save generation walks the WHOLE field tree, in every language, so
`image`/`gallery` fields nested inside `group`, `tabs`, `repeater` or
`flexible` (at any depth) and an image changed only in a translation get
their variants just like top-level ones. The panel, the REST API and the
content commands all do it. Member fields can
declare `variants` too — the registry and
`schema:validate` treat them like any other image/gallery field — but
member saves never trigger generation; those images only get variants
from the CLI backfill.

**Resolution is pure** — `image_url($value, $size = 'full')` and
`Media::url($variant = 'full')` just check disk: variant file exists →
its URL; missing → the ORIGINAL's URL. Never a 404, never triggers
generation. `'full'` (default) always returns the original.

**CLI:** `bin/velk media:variants [--regen]` backfills the thumb + every
declared variant for every image, whether or not some content uses it, so it
also covers member photos and content saved before the variant existed.
`--regen` rebuilds files that already exist (use after changing a
variant's dimensions, or to turn upright the phone photos sent before v3.12.0)
and deletes the variants an animated GIF still has from
an older version; without it, animated GIFs just count as skipped. Run it
after upgrading an existing site to a version with this feature, or after editing `variants` in `site.json`.

### Forms (admin only)

- `csrf_token()`, `csrf_field()` — CSRF protection. **Always include
  `<?= csrf_field() ?>` in admin forms.**

### Layout

- `get_header()`, `get_footer()` — include `theme/partials/header.php` /
  `footer.php`.
- `partial($name, $data = [])` — include `theme/partials/{name}.php`.
- `tracking_head()`, `tracking_body_start()`, `tracking_body_end()` — echo
  raw tracking/analytics snippets (GTM, Meta Pixel, chat widgets) pasted by
  an admin into the built-in "Scripts & rastreamento" options group. Call
  at the standard placement points (just before `</head>`, right after
  `<body ...>`, just before `</body>`). Output is intentionally unescaped —
  admins paste provider-supplied HTML/JS as-is; the only change is the page's
  nonce added to each `<script>` (see
  [Content Security Policy](#content-security-policy-public-site)). No-op
  when the option is empty.
  When the theme declares `consent.categories`, these same three helpers apply
  the consent gate — see "Consent-gated scripts" below. No theme change needed
  either way.

### Misc

- `slugify($string)` — turn a string into a slug.
- `config($key)` / `site($key)` — config access via dot notation.

## Database

Tables (see `migrations/` for full schema — that folder is removed by the install skill after applying, but remains the source of truth in the repo):

- `users` — admin users
- `pages` — one row per `pages.{key}` from `site.json`
- `items` — every post/case/etc. `fields` is JSON.
- `terms` — taxonomy terms. `fields` is JSON.
- `item_term` — N:N relation
- `media` — uploaded files
- `settings` — key/value JSON store
- `migrations` — applied migration log

**`fields` columns are JSON.** Items and terms have native MySQL JSON columns
that hold all custom field values. To query inside JSON, use MySQL's
`->>'$.field_name'` operator.

**The same read runs once per request.** `$db->remember($key, fn() => …)`
keeps the answer until the next write to any table: a page that needs the same
language, photo or address dozens of times makes one query. Use it for a small
read that repeats, with a key that names what was read and its parameters.
Inside a transaction it always reads again, and so does everything after
someone takes the raw connection with `$db->pdo()`, since Velk can't see what
is written through it: in `theme/functions.php`, use `$db->query()`.

**A list doesn't need the content.** `Page::outline($key)`,
`Item::titles($type)` and `Item::countsByType()` read only what a link, a menu
or a picker shows; `Page::findByKey()` and `items()` bring every field. The
titles that come this way are the default language's.

**Dates follow `APP_TIMEZONE`.** The connection's clock is set to the site's
time zone, so a date filled by MySQL (`NOW()`, a `created_at` default) and one
filled by PHP agree.

**On MySQL 8.0.20+ the connection asks for a 4 MB `sort_buffer_size`.** From
that version on, an `ORDER BY` carries the whole row, and one record with more
content than the default 256 KB breaks the whole list. MariaDB and MySQL 5.7
sort without it and keep the server's setting.

**`$db->transaction()` doesn't nest.** Code that may already be inside one asks
`$db->inTransaction()` first.

## CLI commands

```
./bin/velk migrate                       Run pending migrations
./bin/velk migrate:status                Show pending migrations
./bin/velk user:create <email> <pw> <nm> Create a new admin user
./bin/velk page:sync                     Seed page records from site.json
./bin/velk schema:validate               Validate site.json (exit 1 on issues; "Warnings:" never fail)
./bin/velk serve [port]                  Start built-in dev server (default 8080)
./bin/velk i18n:scan                     Scan theme+core for t() calls, register in the i18n catalog
./bin/velk i18n:scan-admin               Lint __() usage in core/Admin against lang/{en,pt,es}.php (CI gate)
./bin/velk form:export <form-id>         A form's submissions (registrations, on a registration form) as CSV on stdout
./bin/velk cleanup:spam-submissions      Drop blocked (spam) submissions and registrations older than --days=30
./bin/velk cleanup:registrations         Drop cancelled / never-confirmed registrations older than --days=30
./bin/velk csp:check                     What strict CSP would block in the theme, plus security.csp in site.json
```

`form:export` writes the same file as the **Export** block on the form's
admin screen: approved, completed submissions only (never spam, never a
multi-step lead still in progress), newest first, semicolon-separated, with a
UTF-8 BOM so Excel reads accents. By default the file has the form's fields
only; `--cols=name,email,@meta,@params` picks the columns — field names from
`site.json`, plus `@meta` (id, date, IP, browser, referrer, email status,
recipients) and `@params` (the UTM and click-ID columns); an unknown column is
an error. `--from=YYYY-MM-DD` and
`--to=YYYY-MM-DD` bound the period, `--sep=,` switches to commas, `--no-bom`
drops the BOM. For a form with [`registration`](#registrations) the rows are
its registrations (it writes nothing to `form_submissions`): only confirmed
ones by default, with the three status columns (`@registration`) in the
default set; `--pending` includes the pending ones, and cancelled or blocked
ones never come (`cleanup:registrations --days=30`, also above, is the
retention command for the same data). Errors go to
stderr, so stdout is only ever the file —
`./bin/velk form:export contact > leads.csv` — and any exit but 0 means the
file is incomplete: 1 for a bad flag, an unknown form, or a failure
mid-export (a missing table, a lost connection, a write refused by a full
disk — `Export failed: …`); 2 when the database can't be reached at all,
which stops `bin/velk` before the command runs (`Setup error: …`). The one
difference from the panel's file is the metadata column headers: the panel
writes them in the logged-in user's admin language, the command in
`admin.locale` (it has no session).

There's also a content-management CLI for scripting item/page edits without
the admin UI: `item:types`, `item:list`, `item:get`, `item:create`,
`item:update`, `item:publish`, `item:unpublish`, `item:delete`, `page:list`,
`page:schema`, `page:get`, `page:update`. Most support `--format=json`,
`--dry-run`, and `--json-stdin` (read the `--json` payload from stdin,
avoiding shell-quoting issues). Run `./bin/velk --help` for the full list
with flags.

They write by the panel's rules (same services: length of texts, templates,
parents, image variants), and what's wrong comes back as a message naming the
field. What to know when scripting them:

- A type with `templates` needs `template` on `item:create`. `item:schema
  <type>` lists the templates, each with its own fields.
- An update checks only the fields that came: an old blank `required` field
  doesn't block a change to another one.
- A slug taken by a sibling is an error (no `-2`), and a slug that exists
  under two parents asks for the id.
- A field `site.json` doesn't declare is kept, so check the names against
  `item:schema` or `page:schema`.
- With `--format=json`, every answer is one JSON object on stdout, errors
  included (`{"ok": false, "error": "…", "details": […]}`, exit 0). In text,
  an error goes to stderr and exits 1.

### Auto-migrate on web boot

An installed Velk site automatically applies pending migrations on the first web request after an upgrade. This lets no-shell hosts (shared hosting without SSH) upgrade by simply uploading the new engine files — no CLI step required.

Concurrent requests are serialized with a native MySQL `GET_LOCK` so only one request runs the migration at a time.

**When the database can't be reached**, a site that has already run shows
"Site temporariamente indisponível" (503, `Retry-After`), never the setup
screen; the error goes to the PHP log, and to the page with `APP_DEBUG=true`.
"Has already run" is the file `storage/cache/installed`, written on the first
good boot: delete it to see the setup screen again.

**`AUTO_MIGRATE`** (`.env`) — enabled by default; set `AUTO_MIGRATE=false` to disable and manage migrations manually via `bin/velk migrate`. Then run it right after uploading the new files: until it runs, pages can answer with an error 500. The command doesn't load the theme's `functions.php`, so nothing the theme does while loading can stop it.

**What the visitor may see during an upgrade** (in English, Portuguese or
Spanish, by the browser's language; so do the page above and the setup screen):

- **"Atualizando…"** — another request is already applying migrations; the page auto-refreshes in a few seconds.
- **"Atualização falhou"** — a migration failed. The page is intentionally generic (no stack trace shown to the public).

**Recovery from a failed migration:**

The detail (which migration + the error message) is written to `storage/cache/migration-error.json` and `storage/logs/migration.log` — readable via FTP or a file manager. After investigating and fixing the issue, run `bin/velk migrate` (via CLI or cron) — it applies any remaining migrations and clears the failure flag, restoring the site. Note: migrations are **not transactional** (DDL auto-commits in MySQL), so a partially-applied migration may need manual cleanup in the database before a safe retry.

## URL conventions

These paths are relative to the install — if Velk is mounted at `/velk/`, prepend
that prefix.

- `/` → home page (the page with key `home` in `site.json`, or with `url: "/"`)
- `/{page-key}` → other pages (or use explicit `url` in the page def)
- `/{item-type-slug}/{item-slug}` → single item
- `/{taxonomy-slug}/{term-slug}` → taxonomy term archive
- `/admin` → admin panel
- `/uploads/...` → media files. Images, PDF and video come straight from
  `storage/uploads/` when the server config has the rule (`.htaccess.example`,
  `nginx.conf.example`); everything else, and any site with an older
  `.htaccess`, goes through `UploadController::respond()`, called by
  `App::register()` **before the database, the session and
  `theme/functions.php`**. Keep it that way: shared hosts cap new MySQL
  connections per second, and a page asks for dozens of images at once.
  For the same reason `Database` retries only a refusal for excess of
  connections (`Database::isConnectionLimit()`), and nothing in the boot
  opens a second one.
- `/theme/...` → theme assets (CSS, JS, images)
- `POST /forms/{id}` → form submit; `GET /registration/{64-hex token}` and
  `POST /registration` → registration link and buttons. Only these are taken:
  any other `/registration/...` address stays with the site. Member and store
  routes are matched first, so don't put one at `/registration` on a site
  with registrations — `schema:validate` refuses it.

**`/{item-type-slug}` alone is not a route** (no automatic "archive"/list
view). This was built once and intentionally removed — a closed design
decision, not open work: to expose a list like `/blog`, declare a regular
`pages` entry (its own key, template, and URL) whose template lists items
itself with `items($type)`, exactly like any other page. Don't propose
re-adding `archive_template` / an automatic archive route unless asked to
revisit that decision.

All routes respond to **GET and HEAD** (HEAD mirrors GET's status/headers,
body omitted) — not GET-only.

**Hierarchical item types/taxonomies** (`"hierarchical": true` on the
`item_types.{type}` or `taxonomies.{tax}` def) nest via
`/{type-slug}/{parent-slug}/{child-slug}/...`, matched level by level.
Structural pages nest the same way via a `"parent": "<other-page-key>"` key
in their `site.json` def; admin-created custom pages get a parent picker in
the admin UI. In all three cases slugs only need to be unique among siblings.

### Subdirectory installs

Velk detects its base path automatically from `$_SERVER['SCRIPT_NAME']`. For
hosts where autodetect fails, set `APP_BASE_PATH` in `.env`:

```
APP_BASE_PATH=/velk
```

(Leave empty/unset to autodetect, or set to an empty string to force a root
install. This lives in `.env`, not `config/env.php` — that file just reads
the variable via `Env::get('APP_BASE_PATH', null)`.)

When writing templates, **always** go through helpers (`url()`, `asset()`,
`admin_url()`, `image_url()`, `Item::url()`, `Term::url()`,
`Page::pageUrl()`). These all prepend the base path. Never hardcode root
paths like `/blog` — they break in subdirectory installs.

## Security

- **Always escape** with `e()`. The only allowed unescaped output is trusted
  HTML (TipTap richtext output). Mark these explicitly:
  `<?= field('content') /* trusted */ ?>`.
  With the [REST API](#rest-api) on, a token with `write` edits fields too:
  only `richtext` is cleaned on the way in, so an unescaped non-richtext
  field accepts active HTML from whoever holds such a token.
- **CSRF protection** via `csrf_field()` is enforced on all admin POST routes.
  A failed check (`Controller::verifyCsrfOrFail()`) is almost always a session
  that died with the form open, so it reads as "session expired", not as an
  attack: a script request (`X-Requested-With`, `Accept: application/json`,
  or `Sec-Fetch-Dest: empty` — a plain `fetch` sends no X-Requested-With, and
  following a redirect would hand it an HTML page with 200) gets JSON 403; a
  form posted inside an iframe (`Sec-Fetch-Dest: iframe`, the block window)
  gets a short page there; a normal POST is redirected (303) with
  `error_code: session_expired` flashed and a fresh token — to the login when
  nobody is signed in, to the Referer when it is the site's own
  (`Request::refererSameHost()`), to the dashboard otherwise (the login would
  bounce a signed-in user there and lose the flash). The flash is a code,
  worded by `Controller::flashErrorText()` in the language of the screen that
  shows it.
- **The admin runs with a CSP that has no `'unsafe-inline'` in `script-src`**
  (`Controller::ADMIN_CSP`), so a script injected through an escaping bug
  doesn't execute. Admin views never carry executable inline JavaScript: no
  inline `<script>` (a `json_script()` data block or a `text/template` isn't
  executable), no `on…=` attribute, no `javascript:` link. Behavior goes in
  `core/Admin/assets/js/admin.js` (`data-autosubmit` for a filter that submits
  on change), and data the page hands to it goes in a data block via
  `json_script()` — the JS translations live in `layout/_js_i18n.php`.
  `tests/unit/admin_csp_script_test.php` scans the admin views and
  `FieldRenderer` for inline scripts and handlers. `style-src` keeps
  `'unsafe-inline'`. `form-action 'self'`: an admin form only posts to the
  site, so an injected fake login can't send a password off-site (form-action
  doesn't fall back to `default-src`; a future admin flow that hands off to
  another origin — a payment provider, OAuth — needs that origin in the
  policy, since the browser checks the redirect after the POST too; a gateway
  in front of the admin — Cloudflare Access, an OAuth proxy — that answers an
  expired session's POST with a redirect to its own login gets that redirect
  refused, and the click looks like a no-op until a reload). Behind Cloudflare
  with JavaScript detections on, the admin's console shows Cloudflare's
  injected inline script refused: nothing is enforced unless a WAF rule uses
  `cf.bot_management.js_detection.passed` — keep the admin path out of such a
  rule.
- **The admin asks not to be indexed.** Every response under the admin prefix
  carries `X-Robots-Tag: noindex, nofollow` (`AdminRouter::noIndex()`), and
  the admin layouts add `<meta name="robots" content="noindex, nofollow">`.
  Don't list the admin in `robots.txt`: `Disallow` only stops the visit, so
  a crawler that obeys it never sees the `noindex`, and `robots.txt` is
  public — it would give away an admin path that was changed.
- **The public site's CSP comes from `site.json`** (`security.csp`, read by
  `Velk\PublicCsp`), see
  [Content Security Policy](#content-security-policy-public-site).
- **PDO with prepared statements** throughout. No string interpolation in SQL.
- **Set `APP_URL` in `.env` on every public site.** Without it, a link in an
  e-mail (new password, registration) takes its host from the request, and
  whoever asks for someone else's new password can forge that header. The
  dashboard warns administrators while it is empty.
- **An editor is trusted with code.** The two panel roles differ only in who
  manages users and API tokens: an editor also edits the tracking scripts
  (`/admin/scripts`, printed as they are on every page) and the HTML of a
  richtext. Don't give the role to someone who shouldn't run code on the site.
- Sensitive files (`config/env.php`, `*.json`, `*.md`, `*.lock`, `.env`,
  `.example`, dumps, logs), the copies an editor or an FTP client leaves
  behind (`functions.php~`, `functions.php.old`, `x.phtml`) and internal
  directories (`core/`, `config/`, `migrations/`, `storage/`, `bin/`,
  `vendor/`, plus all PHP files inside `theme/`) are blocked by the root
  `.htaccess`. The same list is in `nginx.conf.example` and, for servers with
  neither, in `ThemeAssetController` — change the three together
  (`private_files_test.php` holds them to one list). An existing site keeps
  its own `.htaccess` on an upgrade.

## Richtext blocks

A theme can declare its own content blocks — big numbers, a testimonial, a
video — for the author to drop between the paragraphs of a `richtext` field.
A block is structured data filled in a form; its HTML belongs to the theme.

**Declare the block** once, at the top level of `site.json`, and list it on
each richtext field that accepts it. A field accepts none by default:

```json
"richtext_blocks": {
  "bignumbers": {
    "label": "Big numbers",
    "file":  "bignumbers.php",
    "fields": [
      { "name": "itens", "type": "repeater", "label": "Números", "title_field": "rotulo", "fields": [
        { "name": "valor",  "type": "text", "label": "Número" },
        { "name": "rotulo", "type": "text", "label": "Rótulo" }
      ] }
    ]
  }
}
```

```json
{ "name": "content", "type": "richtext", "label": "Conteúdo", "blocks": ["bignumbers"] }
```

- The key is lowercase letters, digits and `_`, starting with a letter. It
  goes into the stored HTML.
- `label`, `file` and a non-empty `fields` list are required. Any field type
  works: `image`, `gallery`, `repeater`, `flexible`, `{"group": "…"}`
  includes.
- `file` is the partial that renders the block, like a template's `file`: a
  file name only (`.php` optional), always in `theme/partials/richtext/`. The
  binding is the declaration, never the key — `"file": "numeros.php"` works
  for the key `bignumbers`.
- A top-level field of a block becomes a variable in its partial, so its name
  has to be a valid PHP variable name (`cta_label`, not `cta-label`).
  Repeater subfields are array keys and take any name.
- No block inside a block: a richtext field of a block can't list `blocks`.

**Write the partial**, `theme/partials/richtext/bignumbers.php` — the `file`
declared above. It receives each field of the block as a variable, like
`partial()`:

```php
<div class="bignumbers">
    <?php foreach ($itens as $n): ?>
        <div class="bignumbers__item">
            <strong><?= e($n['valor']) ?></strong>
            <span><?= e($n['rotulo']) ?></span>
        </div>
    <?php endforeach; ?>
</div>
```

A field missing from an old post arrives empty — `null` for a text, `false`
for a boolean, an empty list for a repeater, at any depth —, so the partial
doesn't break when the block, or a repeater inside it, gains a field later.
A text can therefore be `null`: print it with `e()`, and cast it with
`(string)` before a string function. The CSS is the theme's: the engine
injects none. The block prints inside the container where the theme prints the
text, so it inherits that container's styles.

**Print the field through `richtext()`:**

```php
<?= richtext(field('content')) /* trusted */ ?>
```

Without the helper the block never shows, and nothing breaks: what is stored
is a marker, an empty tag. A block that can't be printed — not declared, no
partial, broken data — prints nothing; with `APP_DEBUG=true` the reason goes
to the PHP error log. A value that isn't a string (old data of a field that
changed type) prints nothing too.

A partial that prints a `<script>` or an `<iframe>` (a video embed) follows
the site's [Content Security Policy](#content-security-policy-public-site)
like any template. In `strict`, a script needs `csp_nonce()`. An `<iframe>`
needs nothing, unless the site already restricts frames with
`security.csp.allow.frame`: then the embed's domain has to be in that list.

**In the admin**, the toolbar of such a field gains a **+ Blocks** button. It
opens a row below the toolbar with the blocks the field accepts — a row
even when there is only one, so the author sees what goes in; picking one
opens a window with that block's fields, and saving puts a card in the text
where the cursor is. The card shows the block's name and a one-line summary,
not the site's look, between a drag grip on the left and **Edit** and **×**
on the right — the same grip and × as a repeater row. The whole card drags
(the grip only says so); × removes the block from the text without asking,
and Ctrl+Z brings it back. The block window is an iframe; its image,
gallery and file fields — and the image button of a rich text inside it —
open the media library over the whole panel, not inside the window
(`openMediaPicker()` in `admin.js` opens it in the topmost admin window and
hands the pick back to the field).

- A block only lives at the top level of the text: between paragraphs, never
  inside a list, a quote or a table. With the cursor in a list, inserting a
  block splits the list in two; in a table or an image caption, the card goes
  right after it.
- A stored block that the field no longer accepts, or that left `site.json`,
  stays in the text as "unavailable". It can be moved — dragged, or cut and
  pasted in the same field — or deleted with its ×; the editor never drops it
  on its own.
  "Unavailable" is about the editor only: on the site, `richtext()` still
  prints a block that is declared in `richtext_blocks`, whatever the field
  lists.
- A marker the block window can't show — `data-velk-data` that isn't a JSON
  object, or content inside the tag (written outside the admin) — becomes a
  card without **Edit** that says its data can't be read. Saving the text
  keeps its `data-velk-data` as it was and what was inside the tag (as the
  browser reads it); other attributes on the tag are dropped. A marker that
  comes in by pasting enters empty — content inside it, from another page,
  never reaches the text.
- Pasting a block only works into a field that lists it, or that already had
  that block when the text was opened.

**What is stored**, for content written outside the admin (the CLI, an
agent). The field is still one HTML string, and the block is an empty `<div>`
with two attributes:

```html
<p>Before.</p>
<div data-velk-block="bignumbers" data-velk-data='{"itens":[{"valor":"120+","rotulo":"Clientes ativos"}]}'></div>
<p>After.</p>
```

`data-velk-data` is a JSON object with the block's field values, in the shape
the admin stores for any form (an image is its media id). The editor writes
the attribute with double quotes and HTML entities; single quotes, as above,
read the same. Inside the attribute, write `&` as `&amp;` and the quote that
delimits it as an entity (`&#39;` or `&quot;`). Keep the tag empty and at the
top level of the text. `item:create`, `item:update` and `page:update` refuse a
marker whose `data-velk-data` isn't a JSON object, whose tag can't be read (a
raw apostrophe inside a single-quoted value ends it), or that has content
inside, and say which field and block.

Image variants for a block's images are generated when the block is saved in
the admin window. For a block written outside it, run
`bin/velk media:variants`.

`schema:validate` checks the declaration: block keys, `label`, `file` and
`fields`, that the declared file exists, every `blocks` list, and — once some
field lists a block — that some theme file calls `richtext()`.

## Content Security Policy (public site)

The core sends the public site a Content Security Policy declared in
`site.json` (`security.csp`), next to the theme: what the site loads from
elsewhere — its embeds, where its forms post — is the theme's knowledge, and
the policy travels with it between environments. Only the report collector
(`CSP_REPORT_URI`) stays in `.env`, since it differs per environment. The
admin keeps its own policy; a response that already carries one (the SVG
under `/uploads`), a policy the theme sent with `header()` and anything that
isn't HTML are left alone — with a theme policy in place the core sends none,
so `security.csp` has no effect until the theme drops it. No mode sets
`default-src`: whatever isn't listed stays unrestricted.

```json
"security": { "csp": {
    "mode": "strict",
    "frame_ancestors": ["https://partner.example.com"],
    "allow": {
        "frame": ["https://www.youtube.com", "https://www.google.com"],
        "form": ["https://*.list-manage.com"]
    }
} }
```

| `mode` | Header |
|---|---|
| `open` (default, and with no block) | `frame-ancestors 'self' …; base-uri 'self'; upgrade-insecure-requests` — breaks nothing, restricts no script |
| `strict` | `script-src 'nonce-…' 'strict-dynamic'`, `object-src 'none'`, `base-uri`, `form-action`, `frame-ancestors`, the domain lists below |
| `report` | the `open` policy, enforced, plus the `strict` policy as `Content-Security-Policy-Report-Only`: no script is blocked, the browser reports what strict would block |
| `off` | none |

`upgrade-insecure-requests` goes out only over HTTPS, and never in the
Report-Only header, where browsers ignore it. An unknown mode falls back to
`open`, and an invalid source is dropped. Both go to the PHP error log. In
`open` and `off` the log gets only what changes the site in those modes: a
block that isn't an object, an unknown key or a wrong mode in
`security.csp`, `frame_ancestors`, an old variable in `.env`. So an error in
a list doesn't fill the log on every page. `csp:check` reports every
problem in the block and in `.env`; `schema:validate`, the ones in
`site.json`, plus a block in the wrong place (`security.mode`, a top-level
`csp`) — which neither the runtime nor `csp:check` sees: its first line then
shows the mode as `open`.

**Strict mode runs only the scripts that carry the page's nonce.** The core
adds it to everything it prints — `form_honeypot()`, `form_captcha()`, the
consent runtime, the scripts registered in the admin (inside the base64 of
the deferred ones too) and the conversion events. The theme adds it to
every `<script>` in its templates, `src=` ones included:

```php
<script nonce="<?= csp_nonce() ?>" src="<?= e(asset('js/app.js')) ?>" defer></script>
<script nonce="<?= csp_nonce() ?>">initMenu();</script>
```

What those scripts load afterwards inherits the trust (`'strict-dynamic'`):
the tags GTM fires, the scripts the marketing team pastes in the admin. So
nobody has to list GTM's domains, and there is no script list. Third-party
HTML the theme prints from a field (an Instagram embed with its own
`<script>`) goes through `csp_nonce_scripts($html)`, which adds the nonce to
every `<script` in it that has none — only for content the editor is trusted
to paste.

What no nonce unlocks: `on…=` attributes (`onclick`, `onload`) and
`javascript:` links — use a listener in a script file —, `eval()` /
`new Function()` unless `"allow_eval": true` (GTM custom JavaScript
variables and Alpine.js need it), and `<object>` / `<embed>`. Browsers older
than `'strict-dynamic'` support (Safari before 15.4) run the page's own
scripts and drop what they load. Run `./bin/velk csp:check` before turning
strict on: it lists every `<script>` without a nonce, `on…=` and
`javascript:` in the theme's templates, a
`<meta http-equiv="Content-Security-Policy">` in them (it would apply
together with the core's), a `header('Content-Security-Policy…')` in the
theme's PHP (the core then sends no policy of its own), a
`<form action="https://…">` (or a button's `formaction`) to another site
that nothing allows (see below), `eval` in the theme's JS (a warning), a
problem in `security.csp` (an unknown mode or key, an invalid source) and an
old CSP variable left in `.env` — exit 1 when there is an error. It reads
`APP_URL`, so a form whose full address is the site's own isn't mistaken for
another site. The admin's *Scripts & tracking* screen warns in `strict` and
`report`.

**Where a form may send** (`form-action`) is always part of the strict
policy, like `base-uri` — enforced in `strict`, reported in `report`: to the
site itself, so an injected fake form (a member login, say) can't send what
the visitor types elsewhere. Two things widen it, and they add up:

- `security.csp.allow.form` — the destinations the site's forms post to (a
  newsletter form posting straight to an e-mail provider);
- the core itself: with subscriptions or the store on,
  `https://checkout.stripe.com` (and `https://billing.stripe.com` for the
  member portal). Those buttons post to the site, which redirects to Stripe,
  and the browser applies `form-action` to that redirect too.

Chrome checks **every redirect after a form is sent**, not only the form's
`action` (engines have differed here; list the destinations either way). So
besides Stripe, anything the site answers a form with a redirect to another
site is refused in strict: a `member_require_plan()` fallback pointing at an
external checkout, a `member_require()` login URL on another site, a route
the theme registers, a Stripe custom domain for Checkout or the portal —
list those in `security.csp.allow.form`. The same goes for a form pasted in
the admin or built by a script. `csp:check` reads templates as text, so it
can't see what PHP answers with or builds (an `action` printed from an
option included): these show up in the browser. The violation names the
address the form was sent to, not the redirect's destination — a violation
naming the site's own `/member/login` or `/forms/…` means the answer
redirected somewhere not allowed. In `report` the redirect goes through and
the new page replaces the old one, so read it through `CSP_REPORT_URI` or
with DevTools' *Preserve log*.

`open` sends no `form-action`.

**Scripts a CDN inserts at the edge** never pass through Velk, and `csp:check`
can't see them. Cloudflare puts the page's nonce, read from the header, on the
scripts of its JavaScript detections; a script a CDN inserts without it is
blocked in strict — check Cloudflare's Email Address Obfuscation
(`email-decode.min.js`), which decodes the e-mail addresses on the page. Run
`report` first and read what the browser reports.

**Domain lists** (`security.csp.allow`; CSP syntax: `https:`, `'self'`, or a
host with optional scheme, `*.`, port and path), for a site that wants
control over third parties. They apply in `strict` and `report`. A declared
list restricts its resource to the site itself and the list; absent, empty
or with every entry invalid (each one is reported), the resource stays free
(`["'self'"]` allows only the site):

| Key | Directive |
|---|---|
| `allow.connect` | `connect-src 'self' <list>` |
| `allow.img` | `img-src 'self' data: <list>` |
| `allow.frame` | `frame-src 'self' <list>` |
| `allow.form` | adds to `form-action 'self'`, which strict always sends (above) |

A declared list also gets what the core's own features load: with Turnstile
configured, `https://challenges.cloudflare.com` joins `allow.frame` (the
captcha widget is an iframe; its script carries the nonce), so declaring the
list never breaks the forms. The rest of the block:

| Key | |
|---|---|
| `frame_ancestors` | who may put the site in an iframe, besides itself (every mode) |
| `allow_eval` | `true` adds `'unsafe-eval'` to the strict `script-src` |
| `CSP_REPORT_URI` (`.env`) | one `https://` URL that receives violation reports (`strict`, `report`) |

**Up to v3.8.3 the policy came from `.env`** (`CSP_MODE`, `CSP_ALLOW_EVAL`,
`CSP_FRAME_ANCESTORS`, `CSP_SCRIPT_SRC`, `CSP_CONNECT_SRC`, `CSP_IMG_SRC`,
`CSP_FRAME_SRC`, `CSP_FORM_ACTION`). Those variables are no longer read.
Until the block is in `site.json`, a site that set them changes in any mode:
`strict` and `report` fall back to `open`, `off` starts sending the `open`
header, and the `CSP_FRAME_ANCESTORS` domains can no longer frame the site.
While one of them is set to something other than the old default (`open`,
`0`, empty), the PHP error log names it and its new place on every page, and
`csp:check` reports it. A site that used `CSP_SCRIPT_SRC` loses its host
restriction on scripts, and a same-origin script inserted without the nonce
or one written with `document.write` — which the list's `'self'` and hosts
let through — is now blocked: write the block with `"mode": "report"`, read
the reports after the upgrade, then set `"mode": "strict"`.

**A conversion snippet run by the theme** (the `event.snippet` of an AJAX
form submission) runs by creating a script element — never `eval`, which
strict blocks — and gets the nonce copied from the page. Read it with the
`nonce` property: browsers hide the attribute, so `getAttribute('nonce')`
returns an empty string.

```js
// At load time: document.currentScript is null inside a callback and in modules.
var NONCE = (document.currentScript || document.querySelector('script[nonce]') || {}).nonce || '';
// …in the submit handler, after the JSON arrives:
if (json.event && json.event.snippet) {
    var s = document.createElement('script');
    s.nonce = NONCE;
    s.text = json.event.snippet;
    document.body.appendChild(s);
}
```

**The nonce and the edge cache.** With `CACHE_TTL` above 0 a page nobody
wrote a session for is cached at the edge (see
[Sessions and edge caching](#sessions-and-edge-caching)), header and body
together: nothing breaks, but every visitor gets the same nonce until the
copy expires, so a script injected into the page could reuse it — the nonce
must be unique per response. **Don't turn on `strict` and `CACHE_TTL` together.**
A site that needs both has its edge replace the nonce on every response (a
Cloudflare Worker, for example); that's hosting configuration, not the core's.

## Do / Don't

**Do**

- Edit `site.json` to add fields, types, taxonomies.
- Use `e()` everywhere except trusted rich-text HTML.
- Create new template files and bind them in `site.json`.
- Use the helpers — they hide details and stay stable.
- When adding a custom item template, also register it in
  `item_types.{type}.templates` so the admin can pick it.
- Run `schema:validate` after editing `site.json`.

**Don't**

- Don't bind templates to slugs. Slugs are content; templates are code.
- Don't add hooks/filters or plugin systems. Extensibility goes through
  `theme/functions.php` (load-time only) and explicit helpers.
- Don't introduce a `content` or `thumbnail` "default field." Declare them as
  custom fields if needed.
- Don't write SQL with string interpolation. Use prepared statements.
- Don't bypass the FieldRenderer when creating custom field UIs without
  understanding how `collect()` will read them back.
- Don't put PHP files inside `theme/` and expect them to be web-accessible.
  Only static files are served via `/theme/...`.
- Don't write a visitor-facing sentence in engine code. Return a code and let
  the theme phrase it — see
  [Messages](#messages-the-engine-returns-codes-the-theme-writes-the-words).
  The one exception is a form's `success_message`, which is theme copy from
  `site.json`, not engine copy.

## Common tasks

### "Add a new section to the home page"

1. Open `theme/site.json`. Find `pages.home.fields`. Add the new field:
   ```json
   {"name": "testimonial", "type": "richtext", "label": "Depoimento"}
   ```
2. The admin form regenerates automatically. No code change needed in admin.
3. Edit `theme/templates/page-home.php` to render the value:
   ```php
   <?= field('testimonial') /* trusted */ ?>
   ```

### "Add a new item type 'service'"

1. In `site.json`, under `item_types`, add:
   ```json
   "service": {
     "label": "Serviços",
     "label_singular": "Serviço",
     "slug": "servicos",
     "template": "single-service.php",
     "fields": [
       {"name": "icon", "type": "text", "label": "Ícone"},
       {"name": "description", "type": "richtext", "label": "Descrição"}
     ]
   }
   ```
2. Create `theme/templates/single-service.php`.
3. Run `./bin/velk schema:validate`.
4. The sidebar in admin now shows "Serviços" automatically.

### "Add a custom template for a specific item"

1. Create the template file, e.g., `theme/templates/single-post-destaque.php`.
2. Register it under the item type's `templates` (a MAP, keyed by the
   template's identifier — not a list):
   ```json
   "templates": {
     "destaque": {"label": "Destaque", "file": "single-post-destaque.php"}
   }
   ```
3. In the admin item editor, a "Template" dropdown appears, letting the
   editor pick "Destaque" for that specific item.

### "Add a reusable field group to multiple types"

1. Define the group under `field_groups.contato`.
2. Reference it inside any item type / page fields with `{"group": "contato"}`.
3. The fields are inlined in the admin form.

(SEO specifically is already built-in — see "Built-in SEO fields" above —
so you don't need a field group for it.)

## Bulk actions on the item list

The admin item list (`/admin/items/{type}`) shows a checkbox on every row; the
actions bar appears as soon as at least one row is ticked, and its **Ações…**
menu offers
**Alterar status** (publish or draft; publishing fills `published_at` only
where it is empty), one **Atribuir {taxonomy}** entry per taxonomy of the type
that has terms (**Adicionar** keeps the existing terms, **Editar** resets the
item to exactly the checked ones, and with none checked clears that taxonomy
after a confirmation), and **Excluir**. Each action is a native `<dialog>`.
The server side is `POST /admin/items/{type}/bulk` with `action` =
`status` | `terms` | `delete`, handled by `core/Services/ItemBulkService.php`:
status and terms are all-or-nothing in one transaction, ids from another type
are ignored, an invalid taxonomy or term id changes nothing, term changes
leave `updated_at` alone, and the status action warns about translated-slug
conflicts the way the single-item save does. The selection is the page on
screen, capped at 200. The old `bulk-delete` route still works.

## Filters on the item list

Next to the status filter, the item list has a **Filtros** button that opens a
panel (in the same GET form as the search, so every filter lives in the URL
and survives pagination and bulk actions). It always offers:

- one select per **taxonomy** of the type (with terms). In a hierarchical
  taxonomy a parent also brings the items of all its descendants;
- **Criado em** and **Atualizado em**, each a from/to date range (whole days).

Custom fields join the panel only when the theme opts in, field by field, with
`"filterable": true` (default `false`). Only closed-value types can be
filterable — free text can't:

| Type | Filter |
|------|--------|
| `select` | one of the field's `options` |
| `boolean` | Yes / No (No also matches items that never saved the field) |
| `date` | from/to range |
| `number` | min/max range (items without a value are left out) |
| `item` | one of the items of its `item_type` |

```json
{ "name": "modalidade", "type": "select", "label": "Modalidade", "filterable": true,
  "options": { "online": "Online", "presencial": "Presencial" } }
```

Fields inside a `group` or `tabs` can be filterable; fields inside a
`repeater` or `flexible` can't (their value is a list). With per-template
fields, the filterable fields of every template are offered. All filters
combine with AND. The URL parameters are `tax[<taxonomy>]=<term id>`,
`created_from`/`created_to`/`updated_from`/`updated_to` (`YYYY-MM-DD`),
`f[<field>]=<value>`, `f[<field>][from|to]` and `f[<field>][min|max]`;
anything that doesn't match the schema is ignored (`core/Admin/ItemFilters.php`).
Values are read from the default-language `fields` column, with no index —
fine for the hundreds to few thousands of items a site has.
Number and date ranges leave out items whose field was saved blank. With
per-template fields, a `select` declared in several templates offers the
options of all of them, and boolean "No" also matches items whose template
doesn't have the field. `schema:validate` rejects `filterable` on a
non-filterable type, inside a repeater/flexible, outside item types, or as
anything but a boolean.

## Media library

The library lives at `/admin/media`. It supports:

- Upload (drop files or click) — POST `/admin/media/upload`, JSON response.
  Accepted types, with a size limit per category (`MediaService::maxSizeMap()`):
  images (jpeg, png, gif, webp, svg) and documents (pdf, docx, xlsx, pptx)
  up to 25 MB, audio (mp3, m4a, ogg, wav) up to 50 MB, zip up to 100 MB,
  video (mp4, webm, mov) up to 200 MB. PHP's `upload_max_filesize` and
  `post_max_size` still cap every upload.
- Detail panel: alt text edit, copy URL, delete.
- Picker mode (`/admin/media?picker=1`) — embed-layout view used inside an
  iframe modal opened by image fields. Selecting an item calls
  `window.parent.__velkPickerCallback(data)` which the image field registers
  before opening the modal.
- Search, on the library and in the picker — `?q=` matches the file name (the
  original one the grid shows, and the one stored on disk) and the alt text
  of the default language, word by word: every word (up to 5) has to appear
  in one of those fields, in any order. `%` and `_` are literal. It runs on the server
  (`Media::listFiltered()` / `countFiltered()`), so it reaches the whole
  library, not just the open page, and combines with the picker's `accept`
  filter and with the pagination. `admin.js` re-runs it as the user types
  (250 ms after the last key) and swaps only `[data-media-results]`; the box
  is a plain GET form, so Enter works without JavaScript. Alt translations
  are not searched.

### Storage layout

```
storage/uploads/
├── {filename}.{ext}              original, always served for 'full'
└── _variants/
    └── {variant-name}/
        └── {filename}.{ext}      thumb + declared per-field variants
```

Image variants (`thumb`, generated at upload; per-field variants
declared in `site.json`, generated at content save) live under
`_variants/<name>/`, one directory per variant name, mirroring the
original filenames. Deleting a media deletes its variant files too. See
"Image variants" in Helpers for the full schema and `image_url()` for
resolution.

Filenames use a slugified version of the original name (`Foo Bar.JPG` →
`foo-bar.jpg`). Collisions get `-1`, `-2`, … suffix.

## Options pages

Site-wide global fields — like contact info, footer texts, social links —
declared in `theme/site.json → options`. Each entry becomes a sidebar link
in the admin and a fields-only edit form (no slugs, no URLs, no list view).
Inspired by ACF Options Pages.

### Schema

```json
"options": {
  "contato": {
    "label": "Contato",
    "description": "Informações de contato exibidas no rodapé.",
    "fields": [
      { "name": "address", "type": "textarea", "label": "Endereço" },
      { "name": "phone",   "type": "text",     "label": "Telefone" },
      { "name": "email",   "type": "email",    "label": "Email" },
      { "name": "social",  "type": "repeater", "label": "Redes sociais", "fields": [
        { "name": "network", "type": "text", "label": "Rede" },
        { "name": "url",     "type": "url",  "label": "URL" }
      ]}
    ]
  }
}
```

Field types are the same set used by item types and pages (text, textarea,
richtext, image, select, boolean, repeater, etc.). Field groups (`{"group": "contato"}`)
work too.

### Reading values in templates

```php
<?= e(option('contato.email')) ?>
<?= e(option('contato.phone')) ?>

<?php foreach ((option('contato.social') ?? []) as $social): ?>
    <a href="<?= e($social['url']) ?>"><?= e($social['network']) ?></a>
<?php endforeach; ?>

<?php $footer = options('rodape'); ?>
<?= e($footer['tagline'] ?? '') ?>
```

- `option($path, $default = null)` — dot path access. First segment is the
  options page key, rest navigates the JSON. Works with nested fields,
  groups, and repeater rows: `option('contato.social.0.url')`.
- `options($key)` — full values array for one options page, in the active
  language: the translation's when it is [active](#active-translation), the
  default language's otherwise. `options('contato')['email']` and
  `option('contato.email')` always agree.

### Storage

One row in the `settings` table per options page (`setting_key = "options.{key}"`,
`value` = JSON of all fields). Reads are cached in-process, so calling
`option()` 50 times in a template runs one query.

## Forms

Forms are declared in `theme/site.json → forms` and rendered manually in
templates. The connection is the form ID.

### Schema

```json
"forms": {
  "contato": {
    "label": "Contato",
    "subject": "Novo contato pelo site: {{name}}",
    "success_message": "Mensagem enviada — em breve entramos em contato.",
    "fields": [
      { "name": "name",    "type": "text",     "label": "Nome",     "required": true },
      { "name": "email",   "type": "email",    "label": "Email",    "required": true },
      { "name": "phone",   "type": "tel",      "label": "Telefone" },
      { "name": "message", "type": "textarea", "label": "Mensagem", "required": true }
    ]
  }
}
```

Field types: `text`, `email`, `tel`, `url`, `number`, `textarea`, `checkbox`,
`hidden`, `select`, `file`. Each field also accepts `required` and `maxlength`
(`file` doesn't use `maxlength` — see below).

The `subject` template supports `{{field_name}}` placeholders that get
substituted with the submitted values.

### `preview_field` and `preview_subtitle_field` — what labels a submission in the admin list

The submissions list at `/admin/forms/{id}` shows one collapsed card per
entry. `preview_field` names which field supplies that label:

```json
"forms": {
  "contato": {
    "preview_field": "email",
    "preview_subtitle_field": "empresa",
    "fields": [ ... ]
  }
}
```

Omit it and the label falls back to **the first non-empty text value**. That
default works by accident of ordering — submissions are stored in field
declaration order, so "the first filled text field" is usually the name.
Which is exactly why the key exists: nobody building a form could guess that
rule, and reordering fields for layout reasons silently changed the list.

The named field still falls back when it holds nothing usable — an optional
field left blank, or a `file` field (those store a metadata array, not a
string). A worse label beats an empty card. A field name that doesn't exist
in the form is a **config error**, not a runtime one: `schema:validate`
rejects it and lists the valid names, because at runtime it would just fall
back and look like the setting was ignored.

Labels are trimmed and cut to 60 characters (by character, not byte).

`preview_subtitle_field` names a second field for the card's second line,
before the date: `ACME · 22/08/2026 13:19`. Unlike the label it has **no
fallback**. Left out, or blank on a given submission, the line is just the
date, because falling back to "the first text" would repeat the title under
itself. `schema:validate` checks it like `preview_field`. The card no longer
shows the IP; it's still in the export's metadata columns.

### File fields

```json
{ "name": "curriculo", "type": "file", "label": "Currículo",
  "accept": ["pdf", "docx"], "max_size": 5, "required": true }
```

- `accept`: list of allowed extensions, a subset of the built-in whitelist
  (`pdf`, `jpg`, `png`, `webp`, `gif`, `docx`, `xlsx`, `pptx`, `zip` — no
  video, no audio; this is deliberately narrower than the media library's
  whitelist because the upload is anonymous). Omitted = the whole whitelist.
- **`svg` requires explicit opt-in**: it is only accepted when the field
  declares `"accept": ["svg", ...]`. SVG is executable XML and the uploader
  here is anonymous, so it is never accepted by default — a form that didn't
  ask for it can't receive one by accident. When opted in, the file is
  sanitized (same sanitizer as the media library) and, like every form
  upload, only ever served as an authenticated `attachment` download.
- `max_size`: megabytes. Omitted = 10 MB. This is the field's own ceiling —
  the real max is still whichever is smaller between this and the server's
  `post_max_size`/`upload_max_filesize`.
- **v1 supports one file per field** — no multiple selection.
- MIME is detected from the real file bytes (magic bytes + finfo), never
  trusted from the browser-supplied type. SVGs are sanitized the same way
  the media library sanitizes them (scripts/handlers/`javascript:` stripped)
  and rejected outright if they don't parse. And when served back through
  `/uploads/`, an SVG carries `Content-Security-Policy: sandbox` — the net
  under the sanitizer, since sanitizing SVG is a race against new vectors.
  Scripts are blocked and the document gets an opaque origin, so a vector
  that slipped through could not reach cookies or the site's DOM. `<img>`
  usage is unaffected.

**Files uploaded through a `file` field do NOT go into the media library.**
No `Media` row is created, they never show up in `/admin/media`, and
`file_url()`/`media()` don't resolve them. They're stored separately at
`storage/form-uploads/YYYY/MM/<random-token>.<ext>` — private by
construction (same `.htaccess`/nginx deny-list as the rest of `storage/`) —
and only reachable by an authenticated admin via the download link shown in
`/admin/forms/{id}`.

On a successful upload, `submission.data[<field>]` holds a metadata array
instead of a string — same convention as the flexible field's `_layout`
marker:

```php
['_file' => true, 'path' => '2026/07/ab12…cd.pdf', 'name' => 'curriculo.pdf',
 'size' => 123456, 'mime' => 'application/pdf']
```

`path` is an internal, private, opaque reference — never build a public URL
from it. If a field isn't `required` and the visitor sends no file, the key
is simply absent from `data` (no empty-string placeholder, since a file
input has nothing meaningful to prefill on a validation error either).

### Multi-step forms

`forms.<id>.steps` partitions the declared fields into steps. Each step is
saved as it is submitted: the first creates the lead, the rest update **the
same** lead until the last one closes it.

```json
"orcamento": {
  "label": "Orçamento",
  "steps": [
    ["name", "email", "consent"],
    ["cep", "address", "city"],
    ["budget", "message"]
  ],
  "step_webhook": "sync_partial_lead",
  "fields": [ … every field, exactly as before … ]
}
```

`steps` lists **field names**, not field definitions: `fields` stays the single
source of type, validation and `preview_field`, and the stored `data` stays a
flat `{field: value}` map with no notion of a step. The presence of `steps`
**is** the "this form allows steps" switch; there is no separate flag.
`schema:validate` requires an exact partition: every name must exist in
`fields`, and every field must appear in exactly one step — and it rejects
`step_webhook` declared on a form with no `steps` at all.

**Run `./bin/velk schema:validate` after every edit to `steps`.** It is the
only gate on the exact-partition rule, it does not run on its own, and a
malformed declaration costs more than one rejected submission: at runtime
`steps` that does not parse degrades **silently** to "this form has no steps"
— a stray string, a step that is not a list, an empty step, all of them. New
visitors then post the whole form at once against a template still rendering
a wizard, and leads already in progress stay in the panel only because the
completion filter falls back to "any in-progress row exists" (see "In the
panel" below). The command turns all of that into one legible error.

**Nothing keeps the template honest about that partition.** There is no theme
helper for it — `form_url()`, `form_status()`, `form_honeypot()` and
`form_captcha()` are the entire helper surface for forms, and the
`Config::formStepFields()` method that reads `steps` back is internal to the
engine. So the markup that decides which inputs render on which step is the
theme author's own, copied by hand from the same partition `site.json` already
declares — and `schema:validate` cannot see that copy, because it isn't part
of the schema. On the server, `submit()` narrows `fields` down to the current
step's names before validating, and `validate()` builds `$values` by walking
only that narrowed list: **any field the template posted on the wrong step is
silently absent from `$values` — not an error, not a warning, just gone.** A
field that belongs to the current step but is missing from the markup is the
other half: it is still walked, so it stores a blank, or fails `required` for a
value the visitor never got asked for. Move a field from step 2 to step 1 in `site.json`
and forget to move its `<input>` in the template, and one of two things
happens: an optional field just stops being collected, or a field that is now
required on an earlier step fails there every time, for a value the visitor
already typed on the later step the stale template still shows it on.
Reorganising `steps` is genuinely two lines of `site.json` — no stored lead
changes, no migration — but only for what the server stores; the template has
to move with it, by hand, or the two silently disagree about where a field
lives.

**That is what produces `incomplete_lead`, and the theme has to handle it
going backwards.** Before closing a lead the engine re-checks every required
field against the *accumulated* data, not just the step that arrived; the
names that are still missing come back in `errors`. Two things get a form
there: reorganising `steps` while a lead is already in progress (it was
collected under the old partition and the new one asks for more), and a
required field that ended up in **no** step at all — `schema:validate` catches
the second, and only if you run it. The trap is that this arrives on the
**final** step, and the fields it names are not on that screen. Redrawing the
final step with the errors attached shows the visitor nothing she can act on;
the theme has to send her **back** to the step that owns those field names. A
stepped form that ignores this code strands her on the last step, refused
every time she presses submit, with no visible reason — and each refused
attempt with a `file` field on that step uploads and discards the file again.
If the same lead can also be closed by another tab, `form_completed` is the
answer she gets instead; that one means the lead really is done.

**Steps require AJAX.** An intermediate step submitted as a plain POST is
refused with `ajax_required`, because in redirect mode the theme has no way to
receive the token for the next step. This is the one Velk form feature that
does not work without JavaScript — a wizard is an interactive widget, and it is
opt-in per form.

**The protocol.** Two plumbing fields alongside `_csrf` and `_hp`: `_step`
(1-based) and `_step_token` (absent on step 1). A successful intermediate step
answers:

```js
{ status: "success", code: "step_saved",
  step: 1, next_step: 2, total_steps: 3, token: "…" }
```

Send that `token` back as `_step_token` on the next step. The final step
answers exactly what a single-step form always answered — `submitted`, the
`message` from `site.json`, and `event` — so nothing downstream changes.

**`_step` is required on every step that carries a token**, and leaving it out
is `invalid_step`, not step 1. Without a token, a missing `_step` still means
step 1 — that is the only step that can start a lead. With one, guessing was
worse than refusing: a POST carrying step 2's fields but no `_step`, against a
lead sitting at step 2, used to merge into **step 1** — the engine validated
step 1's fields against step 2's body, so a required field on step 1 produced
`validation_failed` naming fields the visitor had already filled in, and a
fully optional step 1 had its real answers overwritten with blanks.

**A token only works in the session that issued it.** `resolveStep()` checks
this before it even looks for a matching lead, on every branch that carries a
token — not only when the lead can't be found. A made-up token and someone
else's leaked token fail exactly the same way, with `invalid_token`: the
engine doesn't distinguish "never existed" from "not yours." The scope is the
session, not the tab — several tabs of the same browser session each get their
own token — but a different browser, device, or logged-out/incognito session
never will. Don't hand the token somewhere it could cross that boundary
(logged server-side, pasted into a support ticket).

**That "several tabs" promise has a ceiling.** A session remembers only the
last `STEP_TOKENS_MAX = 10` tokens per form; past that, issuing a new one
silently evicts the oldest. The 11th concurrent tab of the *same* form in the
*same* session pushes tab 1's token out — tab 1's next submit gets
`invalid_token` even though its lead is still sitting open in the database,
`pending_step` and all. It takes eleven concurrent in-progress tabs of one
form in one session to get there; accepted as the cheaper problem than a
session that grows without bound.

**A session that dies mid-flow strands the lead the same way.** CSRF is
checked before any step logic runs, so a lost or expired session on step 2
answers `session_expired` — nothing step-aware, the same code a single-step
form would give. The visitor has no way to know their step-1 data is still a
row in `form_submissions` with a `pending_step` that nothing will ever advance
again; only `cleanup:incomplete-submissions` (below) or a manual delete in the
panel reaches it.

**What happens when.**

| | when |
|---|---|
| row written | **every** step |
| `params` (UTM, click ids), `ip`, `user_agent`, `referer` | first step only, never overwritten — the attribution is the first touch |
| `step_webhook` | **every** step, final one included |
| `webhook` | final step only; `$values` is still just that step's fields — see below |
| e-mail to recipients | final step only |
| `velk_form_success` | final step only |
| honeypot, Turnstile | **only while the lead's row doesn't exist yet** |

Honeypot and Turnstile run only on the request that **creates** the row —
`resolveStep()`'s `action === 'create'`, which is not the same test as "step
number is 1" even though the two usually coincide. Going back to fix step 1 on
a lead that already reached step 2 resolves as a `merge`, same as any other
back-edit, and is deliberately **not** re-filtered (see "Going back a step"
below) — re-running the antispam there would mean discarding a real edit to a
real lead, not screening a fresh submission. Once the row exists it may hold a
genuine lead, and the honeypot has known false positives (Chrome autofill,
password managers); at that point the only options would be marking a valid
lead as spam or silently dropping the visitor's correction, and both destroy
good data because of the visitor's browser, not anything they did. A bot that
reaches step 2 already passed both filters and holds an unguessable token —
all it can do from there is pollute its own lead. Turnstile has a second,
independent reason: its token is valid for a single verification, so it could
not run on every step even if that were desirable.

**`step_webhook` takes a handler the same shape as [`webhook`](#webhook)
below** — string for one function, list for several, called in order, same
signature:

```php
function sync_partial_lead(string $formId, array $values, array $context): void
```

**Both webhook keys get four extra `$context` keys**, appended after the six
that already existed (`submission_id`, `ip`, `user_agent`, `referer`,
`params`, `created_at` — see "Webhook" below) — `step`, `total_steps`,
`completed` and `data`, the accumulated lead. Purely additive: a handler
written before this feature existed doesn't notice.

That split matters for `$values` too, and it's easy to get backwards.
`step_webhook`'s `$values` — on every step, the final one included — is only
the fields that JUST arrived; `$context['data']` is where the rest of the lead
lives. **`webhook` follows the same rule on the final step**: its `$values` is
still only that last step's fields, not the whole lead, even though it fires
at the same moment the visitor "finishes" the form. The notification e-mail
and the conversion event's `user_data` are different on purpose — both get the
**whole merged lead**, because the site owner reading the e-mail, and Google
matching a conversion against an email or phone that may have been typed on
step 1, both need the full picture, not whichever fragment arrived last. A
`webhook` handler that assumes it receives the same shape as the e-mail will
work on a single-step form and quietly drop data on a stepped one.

`completed` is not derivable from `step === total_steps` — it's
`resolveStep()`'s decision, not an equality check. Proof: shorten `steps` from
3 to 2 while a lead sits pending at step 3, then have the visitor resubmit
step 2 — it arrives as `step: 2`, `total_steps: 2` (equal!), and still
completes nothing, because that lead's own pointer is still 3. On a form
without `steps` the four keys are always `1`, `1`, `true` and `$values`.

**On the final step, `webhook` and `step_webhook` fire together**, with
identical `$context` and identical `$values`. A handler hung on both keys in
`site.json` runs twice for that submission. A `step_webhook` handler that
wants only the intermediate steps should check `$context['completed']` rather
than assume it is never called on the last one.

**A finished lead is closed.** Any step arriving after the final one is refused
with `form_completed`, and the token dies with the lead. The e-mail already
went out and the conversion already fired; letting a late step rewrite the data
would leave the panel and the CRM disagreeing with what was e-mailed. Two final
steps that genuinely overlap — a double-click on a slow connection — resolve
the same way: closing the lead is `UPDATE … WHERE id = ? AND pending_step IS
NOT NULL`, so the database picks a winner and the loser gets `form_completed`
without a second e-mail, conversion or `webhook`.

**Marking a lead spam kills its token, and only its token.** The admin panel's
`markSpam()` clears `step_token` in the same update that sets `blocked_by`, so
a visitor still mid-flow who posts the next step gets `form_completed`,
indistinguishable from a lead that finished normally. `pending_step` is kept
deliberately: it is the only record of how far the lead got, **Not spam** has
no way to invent it back, and a recovered false positive that came back
labelled "finished" would count in the badge, show no step marker, and sit
outside `cleanup:incomplete-submissions` forever despite never having produced
an e-mail or a conversion. So a blocked row can be incomplete — the spam view
asks for every completion state rather than assuming otherwise, and
`cleanup:incomplete-submissions` skips blocked rows, leaving them to
`cleanup:spam-submissions`, the one command that honours `keep_spam` retention.

**Going back a step** is allowed: re-submitting an earlier step overwrites
those fields and does not move the pointer. The server does not hand the
accumulated values back — in AJAX they are still on screen. `step_webhook`
still fires on this resubmission — its gate is "this form has steps", not
"this step is new" — so a CRM sync handler runs again with the corrected
fields. A `step_webhook` handler needs to tolerate being called more than
once for the same lead; this is the case that does it. If the step carries a
`file` field and the visitor picks a **different** file, the previous upload is
deleted from `storage/form-uploads/` as the merge lands — leaving it would
strand a CV or a photo ID that no row references and no cleanup command can
reach. Re-submitting the step **without** choosing a file again keeps the
stored one: an empty file input is absent from the merge, not an empty value.

**In the panel**, a lead in progress is marked `step 2 of 4` — the translated
`forms.step_of` string, shipped in en/es/pt. The submissions
list gains a completion filter (finished only, by default). It appears for
forms declaring `steps` **or** for any form that still holds an in-progress
row — the second half matters, and for the same reason the **Spam** link
keeps showing old spam after `keep_spam` is switched off. `steps` that stops
parsing degrades to "no steps" silently (see `schema:validate` above), and
without that fallback the filter would vanish, a hand-written
`?completeness=all` would be forced back to the default, and every panel query
would carry `AND pending_step IS NULL` — hiding the name, e-mail and phone
already collected from people who never finished, and hiding them from the
delete button along with it. The filter is never offered in the spam view,
which reads every completion state instead. Both counts outside the list follow
the finished-only rule — the Forms list's own submission column and the sidebar
navigation badge count finished leads only, so neither promises a number the
list then fails to show.

**Personal data collected before consent.** If the consent checkbox lives on a
later step, step 1 has already stored a name, an e-mail and a phone number from
someone who never accepted anything. That is a decision for whoever builds the
form — put the checkbox on step 1 if it matters. And unfinished leads
accumulate with nothing to cap them: a `step_token` has no TTL, and nothing
ages it out on its own. `bin/velk cleanup:incomplete-submissions --days=30`
drops incomplete leads — and, with them, their tokens — and like its three
siblings **nothing runs on its own**: schedule it, or delete stragglers by
hand in the panel. A site that never schedules it keeps every abandoned
partial lead, personal data included, indefinitely.

### HTML template

Theme dev writes the markup. Use `form_url($id)` for the action and
`csrf_field()` + `form_honeypot()` + `form_captcha()` for spam protection.
`form_status($id)` returns the flash result of the previous submission
(success/error + field errors when validation fails). It reports **codes,
not sentences** — see [Messages: the engine returns codes](#messages-the-engine-returns-codes-the-theme-writes-the-words)
below. `theme_message()` / `theme_field_error()` in the examples are the
theme's own mapping functions, not engine helpers.

### Anti-bot: honeypot, and optionally Turnstile

`form_honeypot()` ships on every form and costs nothing: a hidden field bots
tend to fill. A caught bot gets a **fake success** on purpose — telling it
otherwise just teaches the author to work around the trap. Nothing is stored
and no conversion event fires.

Since v3.7.5 the helper also emits a small script that **empties the field in
the browser**, because the honeypot alone was rejecting real people: Chrome
ignores `autocomplete="off"` for profile filling and classifies a meaningless
field like `_hp` by its position in the form, and password managers write
straight into the DOM. Anyone running a real browser now passes; a bot posting
raw HTTP that filled the field still gets caught, which was the only case the
honeypot actually caught. The script needs nothing from the theme, carries no
styling, and is emitted once per request however many forms the page has.

**Render it away from the real fields** — after them, just before the submit
button, not as the form's first input. Chrome's positional heuristic is what
made a top-of-form honeypot get autofilled as if it were the name field.

The fake success goes through the same `successPayload()` as the real one, so
the `success_message` matches too — otherwise comparing the two responses
would reveal the trap. The absence of `event` still distinguishes them, and
that is accepted: matching it would mean firing a fake conversion into the
client's analytics to hide a trap from a bot.

#### Keeping what the anti-spam rejected

Both checks reject real people sometimes. A password manager or browser
autofill fills the hidden field; Turnstile fails on a blocked-JS browser or a
bad connection. Either way the lead used to vanish with nobody knowing there
had been a person on the other side.

Set `keep_spam` on a form and the rejected submission is stored instead of
discarded, flagged with `blocked_by` (`'honeypot'` or `'turnstile'`):

```json
"forms": {
  "contato": {
    "keep_spam": true,
    "fields": [ ... ]
  }
}
```

A **Spam** link then appears on that form's screen in the admin, next to the
submission count. Absent the flag, nothing is stored and no link appears —
exactly the behaviour from before the feature existed.

What does NOT happen for a rejected submission: no email, no conversion
event, no webhook. That is structural rather than a check — all three live
after `FormSubmission::create()` in the normal flow, and both anti-spam
branches return well before reaching it. The honeypot also keeps lying: the
response is unchanged, so the bot still cannot tell it was caught.

Uploaded files are never stored for a rejected submission, only the declared
filename. Keeping a file from someone the anti-spam rejected means letting a
bot write to the server's disk, which is what it wanted.

A blocked submission that turns out to be a real person gets a **Not spam**
button in its detail panel. It clears `blocked_by` and the submission joins
the normal list — no separate "recovered" list, because once you say it is not
spam it is a lead like any other.

Recovering does **not** fire the notification email or the webhook. They would
run weeks after the submission, and a lead reaching the CRM dated today with
three-week-old content confuses more than it helps. Whoever recovers it is
looking at it on screen; forwarding is their call.

There is deliberately no reverse (mark as spam): to get a submission out of
the list there is already delete, and a second path that merely hides it would
create two places to look for the same thing.

Two things to weigh before turning it on:

- **Volume.** A form under attack writes thousands of rows a day. Schedule
  `php bin/velk cleanup:spam-submissions --days=30` (it only touches
  `blocked_by IS NOT NULL`, in `form_submissions` and — the spam of a
  [registration](#registrations) form — in `registrations`; approved leads
  are never deleted by age).
- **Data protection.** You are retaining personal data belonging to people
  the system classified as bots, without their knowledge. Under LGPD/GDPR
  the retention window is the point, not a disk-space nicety. Per-form and
  off by default for that reason.

`form_captcha()` adds Cloudflare Turnstile, and it turns on **purely by the
presence of both keys** in `.env` — the same way the store lights up when
`STRIPE_SECRET_KEY` exists:

```
TURNSTILE_SITE_KEY="0x4AAA..."
TURNSTILE_SECRET_KEY="0x4AAA..."
```

With no keys, `form_captcha()` returns an empty string, so a theme can print
it unconditionally and each site decides. No theme JavaScript is needed: the
Cloudflare script renders the widget and injects the token into a hidden
field itself, so a plain POST — or a `fetch()` with `FormData` — carries it
along. Widget mode (Managed / Non-interactive / Invisible) is chosen in the
Cloudflare dashboard, not here; and the domain does **not** need to use
Cloudflare DNS, only to be listed as a hostname on the widget.

Turnstile rather than reCAPTCHA for a reason that isn't taste: reCAPTCHA
ships data to Google, sets cookies, and Google uses it for its own purposes,
which makes every form a third-party disclosure and therefore an LGPD
consent question — and a captcha that only runs after a cookie banner is
accepted is a captcha that doesn't protect. Cloudflare states Turnstile
isn't used for advertising and doesn't rely on tracking cookies.

Two behaviours worth knowing, both deliberate:

- **A rejected captcha is an honest error**, unlike the honeypot's lie. Real
  humans fail sometimes (blocked JS, flaky network), and answering "sent!"
  to someone who didn't send loses the lead with nobody noticing.
- **Verification fails OPEN.** If Cloudflare can't be reached (timeout, DNS,
  outage), the submission goes through and a line lands in the error log.
  The honeypot still runs, and losing real leads during someone else's
  outage costs more than letting some spam through for a few minutes. A
  token that is missing or actually *rejected* is still turned away — that's
  an answer from the provider, not the absence of one.

> **A form with ANY `file` field needs `enctype="multipart/form-data"` on
> the `<form>` tag.** Without it, the browser silently sends the field as
> empty — no error, no console warning, the file simply never arrives. This
> is the single most common mistake when adding file uploads to a theme.

```php
<?php $r = form_status('contato'); ?>

<?php if ($r && $r['status'] === 'success'): ?>
    <p class="success"><?= e(theme_message($r, 'Enviado!')) ?></p>
<?php endif; ?>

<form action="<?= e(form_url('contato')) ?>" method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <?= form_captcha() ?>

    <input type="text" name="name" value="<?= e($r['values']['name'] ?? '') ?>" required>
    <?php if (isset($r['errors']['name'])): ?>
        <small class="error"><?= e(theme_field_error($r['errors']['name'])) ?></small>
    <?php endif; ?>

    <input type="file" name="curriculo">
    <?php if (isset($r['errors']['curriculo'])): ?>
        <small class="error"><?= e($r['errors']['curriculo']) ?></small>
    <?php endif; ?>
    <!-- ... -->

    <?= form_honeypot() ?><!-- depois dos campos reais, nunca antes -->
    <button type="submit">Enviar</button>
</form>
```

`enctype="multipart/form-data"` is harmless to add even on forms with no
file field today — safe to always include if you want one convention for
every form template.

**Marking spam by hand** (v3.7.6). With `keep_spam` on, each submission in the
inbox gets a discreet **"É spam"** link next to Delete. It writes
`blocked_by = 'manual'` — a third origin alongside `honeypot` and `turnstile` —
and moves the row to the spam list, where the existing "Não é spam" button
brings it back.

The point is that deleting **destroys** the lead while marking preserves it,
and the spam list becomes the record of what the automatic filters let
through. Marking is reversible in one click, so it asks for no confirmation,
unlike Delete.

For a [stepped](#multi-step-forms) form, "preserves it" includes the step the
lead had reached. Marking clears the `step_token`, so a visitor mid-flow can no
longer push data into a blocked row, but leaves `pending_step` alone — **Not
spam** then hands the lead back still in progress rather than relabelling it
finished, which is a claim nothing could take back.

Two limits worth knowing. The link needs `keep_spam` actually **on** — it does
not appear merely because old spam exists (that case only keeps the "Spam"
link visible so already-collected personal data stays deletable). And an
already-blocked row is never overwritten: a `honeypot` catch stays `honeypot`,
because the origin is the thing the spam list exists to record.

The e-mail already went out and the conversion event already fired, at submit
time. Marking spam afterwards undoes neither, and is not meant to — those are
effects that already happened in the world.

### Submission lifecycle

1. POST `/forms/{id}` validates CSRF, honeypot, Turnstile, and field rules.
2. The submission is saved to `form_submissions` (DB column `data` is JSON).
   A form with [`registration`](#registrations) takes its own path from here:
   it saves a registration to `registrations` instead, and never writes here.
3. The configured recipients (set in `/admin/forms/{id}`) receive an email
   with all submitted values formatted as a table. Its texts follow
   `i18n.default` in `site.json` (Portuguese when the site doesn't declare it,
   English when it's a language other than English, Portuguese or Spanish).
4. The user is redirected back to the referrer; theme reads the result via
   `form_status($id)` to render success / error.

If email fails (no recipients, SMTP error), the submission is still saved —
the failure is recorded in `email_status` / `email_error` columns and visible
in the admin.

**This is the single-step path** — every form without `steps`, and whichever
request *closes* one that has them. Creating a stepped lead does not follow it:
step 1 writes the row and returns `step_saved` without emailing or
redirecting. An intermediate step is
shorter: CSRF still gates it, but honeypot and Turnstile already ran (only
the row's creation sees them), only that step's own fields get validated,
nothing is emailed, and it answers `step_saved` over JSON instead of a
redirect — plain-POSTing an intermediate step is refused outright
(`ajax_required`), since there is no page render left to carry the next token
back. See [Multi-step forms](#multi-step-forms).

### Attribution (tracking parameters)

`Velk\Params` captures where a visitor came from — UTM **and** ad click IDs,
one concept — from the query string of any GET request, and persists it to
the **session** so it survives navigation: land on the landing page, submit
the form two pages later, the attribution is still there.

Everything lands in a single `params JSON NULL` column on `form_submissions`
(NULL when nothing was captured), **no index**. It is never queried by
`WHERE` or `GROUP BY`: UTM is an input for analytics tools — whoever builds a
link with `utm_campaign` reads it in GA4 or Ads, not in a list of twenty
submissions — and a click ID is unique per click, so grouping by one means
nothing. The admin shows the parameters on each submission and offers no
filter for them.

Adding a parameter — a new ad platform, a `utm_id` — is one entry in
`Params::WHITELIST` and nothing else. No migration, because the storage is
JSON.

**The whitelist is closed and the loop walks IT, never the query string.**
Capturing an arbitrary parameter would be an unlimited write vector (anyone
can bloat the table through a URL) and an LGPD problem: URLs sometimes carry
PII by accident (`?cpf=...`), and that must never be persisted just because
it appeared in a query string. Arbitrary capture is structurally impossible,
not a check someone could forget. Each value is capped at 255 chars.

**Last-touch applies per group, not globally.** UTM answers "which campaign"
(written by marketing) and a click ID answers "which click" (generated by the
platform) — they arrive together or apart and have independent lifetimes. So
arriving with `?gclid=x` and no UTM replaces the click ID and *leaves the
UTM intact*; a single global last-touch would wipe the campaign and leave a
lead with a click ID and no origin. Within a group, replacement is total and
never merges: no "Monday's gclid plus Friday's fbclid", because double
attribution is wrong attribution.

Themes read the current set with `tracking_params()`, which returns only the
keys actually captured (`[]` on a direct visit).

The whole point of capturing a click ID is **offline conversion import**:
handing it, as-is, to whatever CRM or integration runs in
`forms.<id>.webhook` (below) so that tool can report back to the ad platform
("this specific click turned into a sale"), which is what lets Google
Ads/Meta/etc. optimize bidding for actual conversions instead of just
clicks. Velk only captures and hands off the ID — running the import itself
is always external to Velk.

### Webhook

`forms.<id>.webhook` calls a theme function AFTER the submission is saved
and emailed — string for one handler, list for several (called in order):

```json
"webhook": "send_to_crm"
"webhook": ["send_to_crm", "notify_slack"]
```

The handler lives in `theme/functions.php`:

```php
function send_to_crm(string $formId, array $values, array $context): void
```

`$values` is the validated submitted fields — of the current step only, on a
form declaring [`steps`](#multi-step-forms), even on the final step that
closes the lead; that section says where the merged lead goes instead.
`$context` = `submission_id` (`null` on a form with
[`registration`](#registrations), which writes no submission — the
`registration` key carries the id there),
`ip`, `user_agent`, `referer`, `params` (associative array, whitelist keys
with a value only — see "Attribution" above; `[]` when none
were captured), `created_at`, and then `step`, `total_steps`, `completed`
and `data` (the accumulated lead), also detailed there. Those four are always
present — on a form without `steps` they are `1`, `1`, `true` and the same
array as `$values`, so don't use their presence to detect a stepped form. A missing function or a handler that throws is
caught and logged (`error_log`) — never breaks the submission.

A `file` field's entry in `$values` is the metadata array described in
"File fields" above (`_file`, `path`, `name`, `size`, `mime`), not a string —
a handler that forwards `$values` as-is to an external API (CRM, Slack) should
account for that shape. `path` is a private, internal reference; it is NOT a
URL and resolves to nothing outside the app.

### Registrations

A form that declares `registration` collects **registrations** instead of
submissions: one seat-holder per e-mail, with a limit of seats, an opening and
closing date, an e-mail the person must confirm, and a link they keep to come
back and cancel. It's for events, workshops, classes — anything where "the
same e-mail twice", "more people than chairs" and "is this address really
theirs?" matter. A plain form can't answer any of those.

It is not a second form engine: fields, validation, honeypot, Turnstile,
attribution, webhook, conversion event and the admin screen are the form's
own. What changes is where the lead lives — **a registration form writes only
to `registrations`, never to `form_submissions`**. The registration row holds
what the person wrote, where they came from, and their place in the event
with its status. A form without `registration` behaves byte for byte as
before.

#### Tables and shared code

Four tables, and no link between a submission and a registration:

| Table | What it holds |
|---|---|
| `form_submissions` | the leads of message forms (unchanged) |
| `form_settings` | per-form configuration — conversion mapping and snippet; for both kinds of form |
| `registrations` | the registrations: answers (`data`), tracking (`ip`, `user_agent`, `referer`, `params`), the team notification (`email_status`, `email_error`, `sent_to`), spam (`blocked_by`), and the registration's own state (`status`, `hold_until`, `confirmed_at`, `cancelled_at`, the token hash, the e-mail to the person in `person_email_at`/`person_email_status`/`person_email_error`) |
| `registration_settings` | the operation of each registration form, keyed by `form_id`: seat limit, opening and closing dates, manual close/pause |

The columns the two lead tables share have the **same name and meaning** in
both (`form_id`, `blocked_by`, `data`, `ip`, `user_agent`, `referer`,
`params`, `email_status`/`email_error`/`sent_to`, `created_at`). That is what
lets the common part live in **code**, not in a table: the interface
`Velk\Models\Lead` (`markEmail()`, `deleteWithFiles()`, `adminPath()`) and the
trait `Velk\Models\LeadFields` (the shared properties, their hydration, the
team-notification write and the removal of uploaded files), both implemented
by `FormSubmission` and `Registration`. Whatever only needs "a lead" — the
"a lead arrived" effects (`FormLeadEffects`: team e-mail, webhook, conversion
event), the CSV, the team e-mail template, the panel card — takes a `Lead`;
whatever needs to know which one asks `instanceof`.

```json
"forms": {
  "workshop-dezembro": {
    "label": "Workshop de dezembro",
    "subject": "Nova inscrição: {{nome}}",
    "success_message": "Quase lá! Confira seu e-mail para confirmar.",
    "fields": [
      { "name": "nome",  "type": "text",  "label": "Nome",   "required": true },
      { "name": "email", "type": "email", "label": "E-mail", "required": true }
    ],
    "registration": {
      "email_field": "email",
      "page": "/workshop-dezembro",
      "confirm": true,
      "confirm_hours": 24,
      "emails": "inscricao",
      "webhook": "sync_inscricao"
    }
  }
}
```

The presence of `registration` is the switch — there is no separate flag
(same logic as `steps`).

| Key | Required | Default | What it is |
|---|---|---|---|
| `email_field` | yes | — | The field that identifies the person. Must be `type: email` and `required: true`. At most 255 characters (the column): a longer address answers `validation_failed` with `max_length` (`max` 255) on that field. |
| `page` | yes | — | Path of the theme page that shows the registration — where the e-mail link lands. Starts with `/`. Built with `url($page, <language of the registration>)`. |
| `confirm` | no | `true` | `true`: the registration is born **pending** and only counts once the person confirms by the link. `false`: born **confirmed**. Boolean, unquoted. |
| `confirm_hours` | no | `24` | How many hours a pending registration holds its seat. Integer ≥ 1. |
| `emails` | no | `"registration"` | Folder of the e-mail templates under `theme/emails/`. **Lowercase** letters, digits, `_` and `-` only — anything else (an uppercase letter included) silently falls back to the default folder `registration` (`schema:validate` flags it). Several forms may share one folder. |
| `webhook` | no | — | Function (or list) in `theme/functions.php` called on every status change. Same signature as the form's `webhook`. |

`schema:validate` checks all of it: the field exists and is a required
e-mail, `page` starts with `/`, the types above, the templates that are
mandatory exist in the folder, and `registration` **together with `steps` is
an error** (a stepped lead has no confirmed e-mail until its last step — the
v1 refuses the combination). An unknown key inside `registration` is only a
warning, to catch a typo without breaking a deploy. **In production a
`registration` whose `email_field` or `page` is broken (or that comes with
`steps`, or isn't an object) silently degrades to a plain form** (the engine
refuses to guess a seat out of garbage, and logs once per request). An invalid
`confirm`, `confirm_hours` or `emails` doesn't: it silently falls back to its
default (`true`, `24`, `registration`). Either way, run `schema:validate` —
don't rely on the site "just working".

**Operation is not in `site.json`.** The seat limit and the registration
period (manual open/closed, or automatic by start and end date with a
temporary pause) are the client's decisions, change while the event is
running, and live in the panel (see "Registrations in the panel" below).
Until the client sets anything, registrations are open with no limit.

#### The flow

`POST /forms/{id}` as always — CSRF, honeypot, Turnstile and field validation
come first and are unchanged. Then, for a form with `registration`:

1. **Is it open?** Open means: past the opening date (if any), not past the
   closing date (if any), not closed by hand, and a seat is free (if there's
   a limit). If not, the response is an error with the reason —
   `registration_not_open`, `registration_closed` or `registration_full` — and
   **nothing is saved**. The response is the same for everyone, including
   someone already registered (anything else would reveal who is). One quiet
   exception: if the e-mail has a **confirmed** registration, the
   `already.php` e-mail still goes out, so the person who lost their e-mail
   can get the link back and cancel exactly when seats are contested. A
   **pending** one that still **holds its seat** gets `confirm.php` again (new
   link) — the seat is hers, and a valid hold always confirms; the hold is not
   renewed (closing doesn't undo a hold, nor extend it). A pending one without
   a hold gets nothing. The 5-minute resend window applies to both.
2. **Is there an active registration (pending or confirmed) for this e-mail
   in this form?** The e-mail is compared trimmed and lowercase —
   `" Ana@X.dev "` and `ana@x.dev` are the same person; dots and `+` are kept
   (different addresses).
   - **No:** the registration is created — with the answers and the tracking
     on the row itself, pending with `confirm: true`, confirmed with `false`.
     Nothing is written to `form_submissions`. With confirmation, the
     `confirm.php` e-mail goes out.
   - **Yes, pending:** nothing new is saved. The `confirm.php` e-mail goes out
     again with a **new link**, and the seat hold is renewed (if a seat is
     free, or if the person still held one). What the person typed the first
     time is **not** overwritten — whoever types someone else's e-mail doesn't
     get to choose what that person receives.
   - **Yes, confirmed:** nothing new is saved. The `already.php` e-mail ("you're
     already registered") goes out with the link.
3. **The response.** With `confirm: true` it is **always** `check_email`
   (`status: success`, plus the form's `success_message` as `message`) for a
   new e-mail, a pending one, a confirmed one — and for the honeypot's fake
   success. No `event` is sent (the conversion fires on confirmation). That
   sameness is the point: a response that differed would turn the form into
   an "is this e-mail registered?" oracle. With **`confirm: false` the screen
   does reveal**: a new registration answers `registration_confirmed` (with the `event`, the
   same code the page shows after confirming),
   an already-registered e-mail answers the error `already_registered`. It's
   the price of turning confirmation off; choose it knowingly.

**Resend is rate limited.** At most one e-mail per registration every
**5 minutes** (300 s); inside the window the submit answers as usual and
sends nothing, and the previous link stays valid. And the form is limited
**per IP**: 100 submits per 60 minutes, per IP and form. With confirmation
every submit with a new e-mail makes the *site* send mail to an arbitrary
address, so without a cap the form is a spam cannon with the client's domain
as sender. The cap is loose on purpose: an event's audience often sits behind
one IP (the venue's Wi-Fi, a company NAT, a carrier's CGNAT). Over the limit:
error `rate_limited` with `params.minutes` (always the whole 60-minute
window). Honeypot and Turnstile stay recommended.

**Concurrency.** Checking the seat, checking the identity and creating the
registration happen in one transaction that locks the form's row in
`registration_settings` (created beforehand if missing): two submits for
the last seat — one gets in, the other gets `registration_full`. Two submits
of the same e-mail at once — the database's unique index holds, and the loser
follows the "already exists" path. E-mails and webhooks leave only after the
commit, never inside it.

#### The link and the registration page

```
e-mail ──► GET /registration/{token}
             │  valid: stores the token in the session (per form)
             └► redirects to url(page, language of the registration)
                  │  the theme calls registration('workshop-dezembro')
                  │  and shows the status + the right button
                  └► <form method="post" action="/registration">
                       _csrf, form=workshop-dezembro, action=confirm|cancel
                       └► the engine acts, stores a code and goes back
```

- **The URLs `GET /registration/{token}` and `POST /registration` are fixed
  for good. Never change them, never add a language, a slug or the form id
  to them.** The link is in people's mailboxes forever. That is why it is
  short and independent of language, of the theme page and even of the form
  id: only the token.
- **The link only opens; a button confirms.** Corporate e-mail scanners open
  links by themselves. If opening confirmed, a robot would confirm on behalf
  of people who never asked — and with someone else's e-mail it could hold
  seats. The button needs a person in a browser (and the CSRF token proves the
  click came from your page).
- **The token never stays in the theme page's URL.** The `GET` stores it in the
  session and redirects, so it can't leak to analytics or through `Referer`.
  The session keeps one token **per form**, so one browser can open links of
  two events.
- **Token format.** 64 lowercase hex characters (32 random bytes). Anything
  else — short, uppercase, with a slash, unknown — is a **404** without
  touching the database. The 404 is the **theme's** (`not_found_page`, the
  same page as any missing URL, status 404) — whoever lands there clicked an
  old link in an e-mail and needs the site around them. The database stores
  only `sha256` of it, so a leaked dump is not access to anyone's
  registration. Cancelled registrations still open (the theme shows
  "cancelled"). If the form lost its `registration` (see "Coexistence"), the
  link answers 404.
- **The token rotates.** Since the engine never keeps the token in clear, any
  time it has to send a link without having the token at hand (a resend by the
  form; a resend, a confirm by hand or a cancel from the panel) it **generates
  a new one**: the new link works, **the previous ones stop**. When the person
  is on the page with the token in the session (just confirmed), the
  `confirmed.php` and `cancelled.php` e-mails reuse that same token without
  rotating. Consequence for themes: `registration()` returns `null` once the
  link in this browser has been rotated — show "open the link in your latest
  e-mail".
- **Actions** on `POST /registration` (fields `_csrf`, `form`, `action`):
  - `confirm`: pending → confirmed. A still-valid hold **always** confirms,
    even if registrations filled up or closed meanwhile (the seat was already
    hers — closing blocks new registrations, it doesn't undo a hold). Without
    a hold (expired, or none) it confirms only if registrations are open and
    there is a free seat.
  - `cancel`: pending or confirmed → cancelled. Frees the seat **and** the
    e-mail, at any time. There is no undo: to come back, the person submits the
    form again.
  - An `action` other than these is a theme bug and answers 404.
- **The response.** A code goes into a flash read by `registration_status()`
  and the browser is redirected back to the page (the `Referer`, only when it
  is on the same host; otherwise the registration page). With
  `Accept: application/json` the answer is JSON like the forms' (`200`, or
  `422` for `status: error`) — the same `{ status, code, event? }` shape.
  A lost session (another browser, cleared cookies) is
  `registration_not_found`, never a 500 — the page should say "open the link
  in your e-mail again".

#### Theme helpers

The form keeps using `form_url()`, `csrf_field()`, `form_honeypot()`,
`form_captcha()` and `form_status()` — exactly as any form. Four helpers are new
and belong to the registration page:

```php
registration_state('workshop-dezembro')
// ['open' => true, 'code' => null, 'limit' => 120, 'taken' => 87,
//  'remaining' => 33, 'opens_at' => null, 'closes_at' => '2026-12-01 23:59:00']
// code: null | 'registration_not_open' | 'registration_closed' | 'registration_full'
// limit and remaining: null when there is no limit
// taken counts SEATS of confirmed + pending-with-a-valid-hold registrations

registration('workshop-dezembro')
// the registration opened by the link in THIS session, or null
// ['id' => 412, 'status' => 'pending', 'holds_seat' => true,
//  'email' => 'ana@x.dev', 'seats' => 1, 'values' => [...],
//  'created_at' => '…', 'confirmed_at' => null, 'cancelled_at' => null]
// status: 'pending' | 'confirmed' | 'cancelled'. Never the token.
// holds_seat: does a pending one still hold its seat? (without it, confirming
//             depends on a free seat)

registration_url()      // the buttons' action: POST /registration
registration_status()   // reads AND clears the last code of POST /registration
                        // ['status' => 'success'|'info'|'error', 'code' => '…'] or null
```

The names and return shape are part of the contract; they don't change.
Dates are strings in the site time zone (`APP_TIMEZONE`), format
`Y-m-d H:i:s`. Codes are in `docs/messages.md`.

A complete page template (the page at `/workshop-dezembro` — the same path as
`registration.page`; `tema_texto()` is the message-code mapper from
`docs/messages.md`):

```php
<?php
$id     = 'workshop-dezembro';
$state  = registration_state($id);
$reg    = registration($id);          // set when they came from the e-mail link
$status = form_status($id);           // the form's answer (check_email, errors…)
$action = registration_status();      // the buttons' answer (read once)
?>
<h1>Workshop de dezembro</h1>

<?php if ($state['limit'] !== null): ?>
  <p><?= e((string) $state['remaining']) ?> de <?= e((string) $state['limit']) ?> vagas</p>
<?php endif ?>

<?php if ($action): ?>
  <p class="msg msg--<?= e($action['status']) ?>"><?= e(tema_texto($action)) ?></p>
<?php endif ?>

<?php if ($reg): ?>
  <?php // The person opened the e-mail link: show where their registration stands. ?>
  <p><?= e($reg['email']) ?> — <?= e($reg['status']) ?></p>

  <?php if ($reg['status'] !== 'cancelled'): ?>
    <form method="post" action="<?= e(registration_url()) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="form" value="<?= e($id) ?>">
      <?php if ($reg['status'] === 'pending'): ?>
        <button name="action" value="confirm">Confirmar inscrição</button>
      <?php endif ?>
      <button name="action" value="cancel">Cancelar inscrição</button>
    </form>
  <?php endif ?>

<?php else: ?>
  <?php if ($status): ?>
    <p class="msg msg--<?= e($status['status']) ?>"><?= e(tema_texto($status)) ?></p>
  <?php endif ?>

  <?php if ($state['open']): ?>
    <form method="post" action="<?= e(form_url($id)) ?>">
      <?= csrf_field() ?>
      <?= form_honeypot() ?>
      <input name="nome"  required>
      <input name="email" type="email" required>
      <button>Quero me inscrever</button>
    </form>
  <?php else: ?>
    <?php // closed / full / not open yet — `code` says which ?>
    <p><?= e(tema_texto(['code' => $state['code']])) ?></p>
  <?php endif ?>
<?php endif ?>
```

Two things to keep in mind when writing the page. First, **show the form only
when `$state['open']`**, but still map `registration_*` codes in `form_status()`:
the state can change between rendering and submitting. Second, a visitor with
the link in the session sees the registration block **instead of** the form
(as above) or **besides** it — both are fine; the engine only cares that the
buttons post `form` and `action`.

#### E-mails to the person

Templates live in `theme/emails/<emails>/` (default folder `registration`):

| File | When | Required |
|---|---|---|
| `confirm.php` | new pending registration; resend to a pending one (also when full or closed, if it still holds its seat) | with `confirm: true` |
| `already.php` | a submit from someone already confirmed (also when full or closed) | with `confirm: true` |
| `confirmed.php` | the registration was just confirmed — by the person, or by hand in the panel (or born confirmed, with `confirm: false`) | no — sent only if the file exists |
| `cancelled.php` | cancelled by the person or from the panel | no — sent only if the file exists |

With `confirm: false` **no** template is required (`schema:validate` doesn't
ask for any); the ones that exist are used — `already.php` becomes optional
and is sent to a confirmed e-mail that registers again.

- **The subject is the template's `<title>`.** One file per e-mail, subject
  and body together, translatable with the same `t()`. The engine takes the
  `<title>` out, strips tags, decodes entities and collapses spaces to make a
  plain-text subject. No `<title>` (or an empty one): the subject is the form's
  `label`.
- **Variables:** `$link` (absolute URL of the registration link —
  `/registration/{token}`, never with a language prefix: the language goes in
  the redirect to the page), `$registration` (the same array as the
  `registration()` helper), `$values` (what the person submitted), `$form`
  (the form's `site.json` block, including `label`), `$site` (the site name).
- **Language:** rendered in the language the person registered in (stored on
  the registration), then the request's language is restored.
- **Failure to send** is recorded on the registration (`person_email_status`,
  `person_email_error` — `email_status`/`email_error` are the team
  notification, as on a submission), shown in the panel with a **Resend**
  action, and logged. The
  visitor's screen doesn't change. **A required template missing in
  production** is the same: the registration is created, the e-mail is a
  failure in the panel and the error goes to the log (`schema:validate` would
  have warned you).
- E-mails to the person **don't go out** from "mark as spam" or "delete" in
  the panel (a bot or a deleted registration shouldn't get mail). "Confirm by
  hand" does send `confirmed.php` and cancelling from the panel does send
  `cancelled.php` (each only if the file exists, with a new link) — the person
  needs to know where they stand, and that e-mail carries the link to cancel.

A minimal `confirm.php`:

```php
<?php /** @var string $link @var array $values @var string $site */ ?>
<title><?= e(t('Confirme sua inscrição')) ?></title>
<p><?= e(t('Olá')) ?>, <?= e($values['nome'] ?? '') ?>.</p>
<p><a href="<?= e($link) ?>"><?= e(t('Confirmar minha inscrição')) ?></a></p>
```

#### Effects: what fires, and when

The rule: **the "a lead arrived" effects leave when the registration becomes
confirmed**, not when the form is sent. With `confirm: false` the two happen
at the same instant and nothing changes from a plain form.

| Effect | `confirm: true` | `confirm: false` |
|---|---|---|
| Registration saved in `registrations` (nothing in `form_submissions`) | on submit (only for a new e-mail) | on submit (only for a new one) |
| E-mail to the team (the panel's recipients) | when the **person** confirms | on submit |
| The form's `webhook` | when the **person** confirms | on submit |
| `velk_form_success` (conversion) | when the **person** confirms, on the theme page | on submit |
| `registration.webhook` | on every status change | on every status change |
| E-mail to the person | see the table above | `confirmed.php`, if the file exists |

**Why the conversion is on confirmation**, not on submit: (1) the `event` in a
submit response would appear only for a new e-mail, and the screen would reveal
who is already registered — which is exactly what confirmation exists to hide;
(2) only real registrations count. The cost: someone who confirms on another
device (opened the e-mail on the phone) loses browser-side attribution. The
**first-touch** attribution stays recorded on the registration (`params`,
click ids) and travels in the event and in the webhooks — which is the path
for offline-conversion import.

The conversion event has the same shape as a message form's (`form_id`,
`submission_id`, `params` of the registration, `user_data` from the panel
mapping), with two differences that only exist on a registration form:
**`submission_id` is `null`** (there is no submission) and **`registration_id`**
follows it. A message form's event keeps exactly its four keys. On
`POST /registration` in redirect mode it goes into the queue and fires in the
theme page's `tracking_head()`; in AJAX it comes in the body, with the same
`_event=queue` option as the forms.

**Panel actions are not a conversion** (there is no browser of the person).
"Confirm by hand" fires the form's `webhook` and `registration.webhook` and
sends the person `confirmed.php` (if the file exists), but not the team e-mail
(the team did it). Cancelling from the panel fires `registration.webhook` and
sends `cancelled.php`. Cancelling by the person
does **not** fire the form's `webhook` (that one is "a lead arrived").

The form's own `webhook` also receives the same `registration` key in its
`$context` when it fires through a registration (see below), with
`submission_id` `null` — one function can serve both.

**`registration.webhook`** has the same signature as a form's `webhook`, so a
function can serve both:

```php
function sync_inscricao(string $formId, array $values, array $context): void
```

- `$values`: the answers stored on the registration when it was created (not
  of the request in progress — a resend never rewrites them).
- `$context`: the usual keys (`submission_id` — **always `null`** here, there
  is no submission —, `ip`, `user_agent`, `referer`, `params`, `created_at`
  of the registration, `step`, `total_steps`, `completed`, `data` — here `1`,
  `1`, `true`, the same array as `$values`) **plus `registration`**:
  `id`, `status`, `previous_status` (`null` on creation), `email`, `seats`,
  `created_at`, `confirmed_at`, `cancelled_at`, `cancelled_by`
  (`self` | `admin`), `member_id`, `by` (`visitor` | `admin`). **Never the
  token.**
- Called on creation (pending or confirmed), on confirmation and on
  cancellation — including the silent cancellations of "mark as spam" and
  "delete" in the panel. A missing function or one that throws is logged and
  **never** breaks the flow, like the form's `webhook`. The cleanup command
  calls no webhook (see below).

#### Registrations in the panel

On `/admin/forms/{id}`, only for forms with `registration`:

- **Operation group ("Registrations")**, collapsed like Conversion and Export,
  with the current state (open, full, closed, not open yet) as a badge in its
  title and "87 confirmed · 5 pending · 28 seats left" inside. Two questions:
  - **Seats** — a **Limited seats** checkbox; ticked, it reveals the number
    (a whole number from 1 up). Unticked = no limit. Lowering the limit below
    what is taken cancels no one, it only closes to new people.
  - **Registration period** — **manual control** (one checkbox,
    **Registrations open**) or **automatic control** (start and/or end, as
    `datetime-local` inputs in the site time zone, plus a **temporary pause**
    that keeps registrations closed while ticked, even inside the period).
    The end stays open until the **end of that minute** (open at `23:59:30`,
    closed at `00:00:00`). Automatic needs at least one date, and the start
    must be before the end.

  The mode is not a column: automatic means having a date
  (`RegistrationSettings::isScheduled()`), and saving in manual clears the
  dates. `closed` is the unticked "Registrations open" in manual and the
  pause in automatic — for `state()` both are the same "closed". Show/hide
  uses the same `data-show-if` as conditional content fields.
- **List.** The cards are the registrations themselves (rows of
  `registrations`; the screen doesn't read `form_submissions` at all), each
  with its status (pending, confirmed, cancelled) and, for pending ones,
  whether the hold expired or there's no seat held. Filter
  `?registration=active|confirmed|pending|cancelled|all`; the default
  (`active`) is **confirmed and pending**, and an unknown value falls back to
  it. The query parameter is `registration=` (internally it is the `status`
  key of `Registration::filterWhere()`). Date filters and pagination are the
  same as a message form's.
- **Per-registration actions** (all POST, on
  `/admin/forms/{id}/registrations/{rid}/…`):
  - **Cancel** (`cancel`) — like the person's cancel, with `cancelled_by = admin`.
  - **Resend e-mail** (`resend`) — `confirm.php` for a pending one,
    `already.php` for a confirmed one. Rotates the token. For a pending one it
    renews the hold if there's a seat; without a seat the e-mail still goes
    out and confirming will depend on a seat being free. The button shows only
    when there is a template to send: with `confirm: false` the templates are
    optional, so a confirmed registration without `already.php` (or a pending
    one without `confirm.php`) has no button.
  - **Confirm by hand** (`confirm`, pending) — goes through the same seat and
    opening check, under the same lock: "a seat too many" is impossible from
    the panel too. A valid hold always confirms. Refused, the panel says why
    ("no seats left: raise the limit" / "registrations are closed"). **To put
    someone over the limit, raise the limit.** Confirmed, the person gets
    `confirmed.php` (if the file exists) with a new link.
  - **Delete** (`delete`) — deletes the registration and its uploaded files.
    If it was active it counts as a panel cancellation first
    (`registration.webhook` with `cancelled`, no e-mail to the person).
  - **Mark as spam** (`spam`, only with `keep_spam` on, as on a message form)
    — acts on the registration itself: an active one is cancelled first
    (`cancelled_by = admin`, `registration.webhook` with `cancelled`, no
    e-mail to the person, the seat and the e-mail are released), its token
    rotates (the link already in the person's mailbox stops opening), and
    then it is blocked (`blocked_by = 'manual'`).
  - **Not spam** (`not-spam`, in the spam list) — see below.
  - A `file` field downloads from
    `GET /admin/forms/{id}/registrations/{rid}/file/{field}`.

  The `submissions/{sid}` routes answer 404 on a form with `registration`,
  and the `registrations/{rid}` routes answer 404 on a form without it — each
  kind of lead has its own routes, and `Lead::adminPath()` gives each card its
  base URL.
- **Spam.** With `keep_spam`, what the honeypot or Turnstile rejected on a
  registration form is stored as a **blocked registration** (`blocked_by`
  `honeypot`/`turnstile`) with the answers as they came, the tracking, and the
  e-mail as typed (or empty): pending, `active` NULL and no hold, so it holds
  no seat, no identity, and never counts — no e-mail, webhook or conversion,
  and its token is never sent. Every status query, count, list, export and
  age cleanup filters `blocked_by IS NULL`; the **Spam** link
  (`?spam=1`) lists the blocked ones and counts them, as on a message form.
  **Not spam** brings one back as a **pending registration with no seat
  held** (`hold_until` NULL: it doesn't take a seat behind anyone's back), with
  the identity recomputed from the e-mail field of its answers, and sends
  nothing — like any "not spam", recovering fires nothing. The team then uses
  *Resend e-mail* (the first link) or *Confirm by hand*. **It can also leave
  the registration in spam**: when the e-mail in its answers isn't a valid
  address, or the person already has an active registration on this form,
  the row stays blocked and the panel's message says which of the two it
  was.
- **CSV.** The same export as a message form's (`GET /admin/forms/{id}/export`,
  `./bin/velk form:export <id>`), read from `registrations` with
  `Registration::exportRows()`. It adds three columns —
  `registration_status`, `registration_confirmed_at`,
  `registration_cancelled_at`, read from the registration itself — which are
  part of the **default** column set (a list of registrants without the
  status doesn't say who confirmed) and have their own group key
  `@registration` in `cols[]`/`--cols`; `@meta` and `@params` are the
  registration's own tracking. **By default only confirmed registrations are
  exported**; `pending=1` in the URL (a checkbox in the panel block) or
  `--pending` on the command includes the pending ones. Cancelled and blocked
  ones are never exported (they left the list of registrants, or never were
  on it) — `Registration::exportQuery()` enforces it, whoever calls.
- **Counts** in the forms list and in the sidebar: for a form with
  `registration` they count **confirmed registrations**.

#### Cleanup and LGPD

```
./bin/velk cleanup:registrations --days=30
./bin/velk cleanup:spam-submissions --days=30
```

`cleanup:registrations` (`Registration::cleanup()`) deletes registrations
**cancelled** more than N days ago and **pending** ones untouched for more
than N days (`updated_at`, so a registration recovered from spam or re-sent
its link starts counting again) that hold no live seat (N ≥ 1, default 30),
with their uploaded files.
**Confirmed registrations are never deleted by age** — they are the record of
the event — and **blocked ones are not its business** (spam has its own
retention, below). It calls no webhook: it is data retention, not a status
change (cancellations were already announced). It covers every form at once,
including forms that no longer declare `registration`.

`cleanup:spam-submissions` deletes, with the same `--days`, the blocked
submissions **and** the blocked registrations (`Registration::cleanupBlocked()`:
`blocked_by IS NOT NULL` and blocked more than N days ago — counted from
`updated_at`, so a registration marked as spam by mistake gets the full N days
to be undone —, whatever the status, with their files), and prints one line for each:

```
Removed 3 blocked submissions older than 30 days.
Removed 1 blocked registration older than 30 days.
```

Like every `cleanup:*`, nothing runs by itself — the site schedules them
(`0 3 * * * cd /var/www/<project> && php bin/velk cleanup:registrations`).

With confirmation turned on, the site **keeps for some time the data of people
who never confirmed** (the address of a stranger who typed someone else's
e-mail, for instance). `cleanup:registrations` is the deadline — say so in the
site's privacy policy and schedule it.

#### Coexistence with the rest

- **A form without `registration`:** nothing changes.
- **Turning `registration` on in a form that already has submissions:** the old
  submissions **do not become registrations** (no data migration, no
  conversion command). They stay in `form_submissions`, out of the panel's
  sight while the form is a registration form (its screen lists
  registrations only); counts and seats start from zero. Recommendation:
  **a new form per event** — or export and delete the old submissions first.
- **Removing `registration` from the form, or deleting/renaming the form:** the
  registrations stay in `registrations`; the form goes back to being a plain
  form and its screen lists `form_submissions` again, so the registrations are
  no longer reachable from the panel (their routes answer 404) and
  `GET /registration/{token}` answers 404. The two cleanup commands still
  cover them. (Renaming a form id already orphans its submissions; with
  registrations it's the same.)
- **Changing `email_field` or `confirm` with registrations in place:** the
  existing ones don't change (the stored identity still counts; pending ones can
  still confirm by their link). It applies to new ones.
- **`steps`:** forbidden together with `registration` (`schema:validate` error).
- **Honeypot:** the same fake success as the real one (`check_email` with
  confirmation, `registration_confirmed` without). **Turnstile:** an honest
  refusal, as on any form. Without `keep_spam` nothing is stored, anywhere;
  with it, a blocked registration (see "Spam" above).
- **Members:** if a member is signed in at submit time their `member_id` is
  stored; **no v1 rule uses it** — the identity is still the e-mail, so the same
  person doesn't get two registrations for being or not being signed in.
- **Languages:** the registration stores the language of the page the form
  was on — the language prefix of the `_page` field (`form_page_field()`) or,
  without it, of the `Referer` (same host only), when it is an enabled
  language; anything else (no prefix, unknown, disabled, another host,
  a `?lang=` preview) is the default language. The e-mails and the page URL use
  it.

### Admin

`/admin/forms` lists the message forms with submission counts, and
`/admin/forms?type=registrations` the forms with `registration` (count =
confirmed registrations). The sidebar mirrors the split: one **Formulários**
nav group with two parent links, **Formulários** and **Inscrições**, each
followed by its forms (counts appear on each form, not on the parent link); a
site with only one kind shows only that link, and `/admin/forms` opens on
whichever kind exists (`FormController::indexType()`). A `form_templates`
entry of a kind also makes its link appear, even with no form yet. `/admin/forms/{id}`
manages recipients (add/remove inline) and shows every submission with full
data, IP, timestamp, and email status — on a form with `registration`, every
registration instead (rows of `registrations`, same card; see
"Registrations in the panel"). Tracking parameters (when captured)
are shown in the same expanded detail, in one section — no filter, see
"Attribution" above. A `file`
field's value renders as a download link (name + human-readable size) —
`GET /admin/forms/{id}/submissions/{sid}/file/{field}` (on a registration
form, `GET /admin/forms/{id}/registrations/{rid}/file/{field}`),
authenticated, 404 on anything that doesn't resolve exactly to that lead's
stored file. Deleting a submission or a registration also deletes its
uploaded file(s) from disk.

An **Export** block downloads the approved, completed submissions as CSV (on
a registration form, the registrations — see "Registrations in the panel") —
`GET /admin/forms/{id}/export`, authenticated, the same file as
`./bin/velk form:export` (see "CLI commands"). The query string is the whole
choice, so the URL is a reusable saved export, and it survives a login
redirect: `cols[]=<field>` per form field, `cols[]=@meta` and
`cols[]=@params` for the metadata and tracking groups (no `cols` at all =
the form's fields, the same default the block's checkboxes start with — the
two groups come unchecked; an unknown column is dropped, so a saved link survives a
renamed field as long as one of its columns still exists — with none left it
is the no-columns error, not an empty file), `date_from`/`date_to`
(`YYYY-MM-DD`, an invalid one is ignored) and `sep=;` or `sep=,`. The
block's form always sends `p=1`, so submitting it with every column
unchecked is an error instead of a bare link that exports everything. Not
shown in the spam view.

### AJAX submission

Send `Accept: application/json` and the controller answers with a JSON body
instead of the flash-and-redirect flow. `200` on success, `422` on a real
failure, so a theme can branch on the status alone:

```js
const r = await fetch(form.action, {
  method: 'POST',
  headers: { 'Accept': 'application/json' },
  body: new FormData(form),          // multipart, so file fields work
}).then(r => r.json());
// { status, code, message?, errors?, values?, event? }
```

`errors` and `values` carry the same shape the session flash would have, for
redrawing client-side. Purely additive — a plain `<form>` POST sends no such
header and behaves exactly as before.

**A [stepped](#multi-step-forms) form sends two more fields and gets four
back.** Send
`_step` (1-based) and, from the second step on, `_step_token` — the `token`
the previous step returned.

`_step` is the theme's own markup, one hidden input per step's `<form>`, and
it is **not optional once a token is in play** — a POST that carries
`_step_token` without `_step` is refused with `invalid_step` rather than
guessed at as step 1:

```html
<input type="hidden" name="_step" value="2">
```

`_step_token` is the one the JS sets, because only the previous response knows
its value:

```js
const url = step1Form.action;        // same endpoint for every step

let r = await fetch(url, {
  method: 'POST',
  headers: { 'Accept': 'application/json' },
  body: new FormData(step1Form),     // _csrf, _hp, step 1's fields, `_step: "1"`
}).then(r => r.json());
// { status: "success", code: "step_saved", step: 1, next_step: 2, total_steps: 3, token: "…" }

const fd = new FormData(step2Form);  // _csrf, step 2's fields, and the
                                     // hidden `_step` input shown above
fd.set('_step_token', r.token);      // `_hp` is only checked when the row is created
r = await fetch(url, {
  method: 'POST',
  headers: { 'Accept': 'application/json' },
  body: fd,
}).then(r => r.json());
// intermediate step: same step_saved shape — and the SAME token, which
//                     lives until the lead closes; it never rotates
// final step:        { status: "success", code: "submitted", message?, event? }
```

**Don't call `fetch()` without that header.** `fetch` follows the 302, the
fetched page renders server-side and consumes the flash (`form_status()` does
get + forget), and the message — plus any conversion event — evaporates with
no error anywhere.

**Navigating to a thank-you page?** Send `_event=queue` with the POST. By
default the conversion event rides in the response body and the theme pushes
it — but pushing and navigating in the same instant races the unload, and a
custom GTM tag can lose the request silently. With that field the engine
**queues** the event instead and omits it from the body; the next page fires it
through `tracking_head()`, which every theme already calls. One or the other,
never both, so "exactly once" still holds. Works for any AJAX form, stepped or
not, and for member registration (`velk_signup_success`) too.

The queue is not indefinite: a queued entry expires after
`ClientEvents::TTL_SECONDS` (600 seconds, 10 minutes) and is silently dropped
past that, never fired. Ample for the POST→redirect bridge this exists for,
not a promise that survives a thank-you page the visitor is slow to reach.

### Form templates (forms created in the panel)

The client can create pages (`page_templates`) and items in the panel, but a
form in `forms` exists only if the developer writes it. `form_templates` closes
that gap: the developer declares a template, and the client creates as many
forms from it as they need — "Workshop de março", "Workshop de abril" — giving
**only the name**. Fields, messages and the registration mode come from the
template; recipients, conversion and (for registrations) seats and period stay
per form in the panel, as for any form.

```json
"form_templates": {
  "inscricao-evento": {
    "label": "Inscrição em evento",
    "partial": "forms/inscricao-evento",
    "subject": "Nova inscrição: {{nome}}",
    "success_message": "Quase lá! Confira seu e-mail.",
    "preview_field": "nome",
    "fields": [
      { "name": "nome",  "type": "text",  "label": "Nome",   "required": true },
      { "name": "email", "type": "email", "label": "E-mail", "required": true }
    ],
    "registration": { "email_field": "email", "confirm": true }
  }
},
"page_templates": {
  "evento": {
    "label": "Página de evento",
    "file": "page-evento.php",
    "fields": [
      { "name": "formulario", "type": "form", "label": "Formulário", "form_template": "inscricao-evento" }
    ]
  }
}
```

- A template takes **every key a form in `forms` takes** (`fields`, `subject`,
  `success_message`, `preview_field`, `preview_subtitle_field`, `steps`,
  `step_webhook`, `webhook`, `keep_spam`, `registration`), plus two required
  ones: `label` (the template's name in the panel) and `partial` (the file in
  `theme/partials/` that renders **any** form of this template).
- `registration.page` is **not allowed** in a template. Each form lives on a
  page the client created, and the same form may sit on several pages, so the
  confirmation link returns to **the page the person signed up from**. Put
  `<?= form_page_field() ?>` inside the partial's `<form>`: it posts the
  current page path as `_page`, which is stored with the registration. Without
  it the engine falls back to the Referer (same site only — `www.` and the
  `APP_URL` host count as the same site — path only, no query), which privacy
  extensions and proxies may strip; with neither, the link goes to the home
  page in the registration's language, which has no Confirm button. On these
  forms the registration's `referer` (CSV, webhook, team e-mail) is the page
  path, not a full URL, when `_page` was sent.
- The panel shows **"+ Criar formulário"** on the forms index tab of the
  template's type (Formulários or Inscrições). The tab and its sidebar group
  show up as soon as a template of that type exists, even with no form yet.
- The form's **id** comes from the name (`slugify()`, at most 100 characters)
  and **never changes**, not even when the form is renamed. It gets `-2`,
  `-3`… when the slug is taken: by a `site.json` form, by another panel form,
  by any id that still has data (`form_submissions`, `registrations`,
  `form_settings`, `registration_settings`, `form_recipients`), or by a
  reserved route name (`new`, `create`). A new form never inherits someone
  else's submissions, registrations or links.
- **Deleting** a panel form (on its screen; the confirmation shows the counts)
  removes the form, all its submissions or registrations with their files,
  its settings and recipients. No webhook, no e-mail. Pages pointing at it
  simply stop rendering it. With no data left, the id is **free again**: a
  new form with the same name gets the same id, and a page that still points
  at it starts rendering the new form. `site.json` forms can't be renamed or deleted in
  the panel.
- The theme renders the form with `form_render($id)`, which includes the
  template's `partial` with `$form_id` (string) and `$form` (the definition,
  with the client's name as `label`). Inside the partial, use the usual
  helpers with `$form_id`: `form_url($form_id)`, `form_status($form_id)`,
  `registration($form_id)`, `registration_state($form_id)`, plus
  `form_page_field()` inside the `<form>`. An empty id, a
  deleted form or a `site.json` form renders nothing.

```php
<?php // theme/templates/page-evento.php
form_render(field('formulario'));
```

How it works: the table `forms` holds only `id`, `template` and `label`. On
boot, `Config::mergePanelForms()` merges each row into `site['forms']` as
"the template definition + this name", so submit, panel, registrations, CSV
export, CLI and sidebar see a panel form exactly like a `site.json` one.
`Config::staticForms()` still returns only the `site.json` forms.

`schema:validate` checks each template with the form rules (plus `label`,
`partial` and the `page` ban), a missing partial (warning), and a `form`
field whose `form_template` isn't declared. It also reads the database: a
`site.json` form whose id is already a panel form's is an **error** (their
data would mix — rename the `site.json` one), and a panel form whose template
was removed from `site.json` is a **warning** (it is hidden from the panel and
the site; its data stays in the database).

## Messages: the engine returns codes, the theme writes the words

The core never picks the words a visitor reads. It reports **what happened** —
a code, plus whatever data only it knows — and the theme decides how to say it.

```php
// what the engine returns
['status' => 'error', 'code' => 'rate_limited', 'params' => ['minutes' => 15]]

// what the theme does with it (theme/functions.php)
'rate_limited' => 'Muitas tentativas. Tente de novo em {minutes} minuto(s).',
```

**Why it works this way.** The engine's own source strings were English, and
the only way to change them was the translation screen — which
`ThemeStringController` hides on single-language sites. A Portuguese site had
no way out. Worse, field errors and upload failures were
hardcoded Portuguese literals that never went through `t()` at all: invisible
to `i18n:scan`, invisible to the panel, and the most-read messages in the whole
system. Codes fix all of it: no English to translate, nothing hidden from the
scanner, and the wording lives entirely in the theme — where the editorial
decision belongs.

**Payload shape:**

```php
[
  'status' => 'success' | 'error' | 'info' | 'two_factor',
  'code'   => 'submitted',
  'params' => ['minutes' => 15],        // only when the sentence needs data
  'errors' => ['bio' => ['code' => 'max_length', 'params' => ['max' => 200]]],
  'values' => ['email' => 'x@y.com'],
]
```

`status` is for branching (box colour, `if (!res.ok)`); `code` is for choosing
the sentence. In JSON, `error` answers 422 and everything else 200.

**The one surviving sentence.** A form's `success_message` in `site.json` still
arrives as `message`. That is not the engine having an opinion — it is the
theme sending its own, written by whoever built the site, and it goes through
`t()` like any theme string. Absent, there is no text at all: the theme gets
`submitted` and decides.

Codes reach the theme through `form_status($id)`, `member_status()`,
`store_status()`, and the JSON body on AJAX submits.

**Mapping them.** Put the map in `theme/functions.php` (loaded at boot).
[`docs/messages.md`](docs/messages.md) has a copy-pasteable skeleton. A theme
need not cover every code, but always pass a generic fallback — without one an
unmapped code renders as `invalid_credentials` on the visitor's screen.

**The full vocabulary is in [`docs/messages.md`](docs/messages.md)** — every
code, its params, and when it fires. Read it before adding a message anywhere
in the core: a new visitor-facing sentence in engine code is a regression, and
a silent one, since nothing breaks when it happens.

## Sessions and edge caching

The session starts **on demand**, not on every request. It opens when the
request already carries the session cookie (there is something to read) or on
the first write. A page nobody reads from or writes to emits **no
`Set-Cookie`** — which is what makes it cacheable at the edge, since a CDN
won't store a response that sets a cookie, and rightly so: the cached copy
would carry one visitor's session id and hand it to everyone after.

`Response::send()` then decides `Cache-Control` from whether a session was
actually opened:

| Request | Header |
|---|---|
| Nothing touched the session | `public, max-age=0, s-maxage=CACHE_TTL` |
| Session opened (form, login, flash) | `private, no-store` |

Only GET/HEAD with status 200, and only when the response didn't set
`Cache-Control` itself. **`CACHE_TTL=0` (the default) disables the whole
thing** — no header is emitted and behaviour is exactly as before. A cached
page carries one CSP nonce for every visitor — see
[the nonce and the edge cache](#content-security-policy-public-site).

`s-maxage` rather than `max-age`: the edge caches, the browser revalidates. A
high `max-age` would leave visitors on stale HTML until their own cache
expired, which is the worst possible behaviour during an urgent content fix.

**A page with a form is never cached**, by design. `csrf_field()` writes the
token to the session, and a CSRF token is a per-visitor secret while a cached
page is identical for everyone — the two are incompatible by definition, not
by implementation. That's fine: the pages that take traffic spikes are the
home and content pages, not the contact form.

**The theme decides the outcome more than the engine does.** A `csrf_field()`
inside a global partial — a newsletter form in the footer, say — makes *every*
page write a session, and nothing caches, with no error anywhere. Set
`APP_DEBUG=true` and read the `X-Velk-Cache` header to see which it is and
why.

### Where session data lives

The session cookie always had a lifetime; the DATA used to
live in the host's folder under php.ini's `gc_maxlifetime`. On Debian/Ubuntu
PHP-FPM that folder is cleaned by the `sessionclean` cron job, which reads
php.ini (24 min) and ignores `ini_set` and the pool — and the folder is shared
by every site on the server. So `Session` now sets, before `session_start()`
(`Session::storageSettings()` / `applyStorageSettings()`):

- `session.gc_maxlifetime` = `session.lifetime` (the longer of the two
  login limits below, 30 days by default), always;
- with the **files** handler only, `session_save_path` = `SESSION_PATH`
  (default `storage/sessions`, created on demand with `0700` by the PHP that
  serves the site — the file names are the session ids, so the folder must not
  be listable by other users of a shared server), and PHP's own GC on
  (`gc_probability = 1`, `gc_divisor = 100`), because nothing else cleans it.

`session.use_strict_mode` is on as well: only an id the server created opens a
session, so a cookie planted in someone's browser is worth nothing.

The cookie belongs to one install (`Session::forSite()`), because browsers
don't tell ports or folders apart: in a subdirectory its path is the base
path, and on a development host with a port (`localhost:8080`) the port goes
into its name (`velk_session_8080`). Two sites on the same address keep their
own logins.

A folder that can't be created or written, `SESSION_PATH=` (empty), or a
php.ini handler that isn't `files` (Redis, Memcached) keep the host's
settings — never an error page. `storage/` is denied to the public by
`.htaccess.example` and `nginx.conf.example`, and it is not an engine path, so
an upgrade keeps the sessions. Don't ship `storage/sessions` in git or in a
tarball: a checkout would create it `0755`.

**More than one server.** The files handler is per server: behind a load
balancer, a request that lands on another node doesn't find the session.
Today the answer is php.ini — `session.save_handler = redis` (or memcached)
with a shared server, which Velk leaves untouched. A database driver (a
`SessionHandlerInterface` over a `sessions` table, as Drupal and Joomla do)
was evaluated and not built: it needs a migration (`id` VARCHAR(128) PK,
`data` MEDIUMBLOB, `last_activity` INT indexed, `user_id` nullable for a future
"log out everywhere"), a lock per session id against concurrent requests of
the same visitor (`GET_LOCK`, the pattern `AutoMigrator` already uses) and one
read plus one write per request that opens a session — cached anonymous pages
open none, so the cost falls only on forms and the panel. Worth building when
a client actually runs more than one server; until then it would be a write
on every admin request for no one's benefit.

### How long a login lasts

Counted from the **last use**, not from sign-in, and separately for the two
logins that share the one session (and the one cookie):

| | Default | `.env` (seconds) | What counts as use |
|---|---|---|---|
| Admin | 2 days | `ADMIN_SESSION_LIFETIME` | opening a screen of the panel — `Controller::__construct()` calls `Auth::touch()` |
| Member | 30 days | `MEMBER_SESSION_LIFETIME` | any page that reads the member's login — `MemberAuth::check()` / `member()` |

The last use is a timestamp in the session (`_admin_seen_at`,
`_member_seen_at`), rewritten at most once a minute (`Session::markActive()`)
so a busy screen doesn't write the session on every request. Past the limit,
`Session::idleExpired()` drops only that login (`user_id` or `member_id`); the
other one stays. For the admin, the panel then redirects to the login with
`error_code: session_idle` (`Auth::expiredThisRequest()`), worded by the login
screen. A session from before the stamp existed gets one on first use instead
of being dropped.

`Auth::check()` never renews the stamp: the public site and the draft preview ask whether
an admin is signed in, and that is not use of the panel. Don't call `touch()`
outside `Controller`.

**The cookie slides.** PHP sends the session cookie only when the id is new
(first visit, login, `regenerate()`); on an existing session it doesn't resend
it, so its expiry used to stay pinned to the sign-in time. `Session` resends
it right after `session_start()` whenever the request brought the same id the
session has (`Session::cookieNeedsRefresh()`), valid for `session.lifetime` —
the longer of the two limits. It only happens on requests that already open
the session, so anonymous cached pages are untouched.

**A new password ends every other login of that account** — panel users and
members alike, whoever changed it (the person, the "forgot my password" link,
another admin). The session keeps a mark of the stored password
(`Session::rememberCredential()`), checked on every request that reads the
login; it is a cut SHA-256 of the stored hash, never the hash itself. Whoever changes their own
password in the panel stays signed in on that browser. A session from before
the mark existed gets one on first use.

No keepalive (a request every few minutes while a tab is open) and no
"remember me": the limits are long enough that neither earns its cost. The
old single `SESSION_LIFETIME` is no longer read.

## Tracking scripts & consent

Scripts live in their own screen, `/admin/scripts` — one row each, with a
name, a position (`head` / `body_start` / `body_end`), an on/off toggle, an
optional consent category, and a drag-to-reorder order. `tracking_head()`,
`tracking_body_start()` and `tracking_body_end()` emit them; themes call the
same three helpers they always did.

**Consent is off by default, per script.** A new script has no category and
always loads — the common case (GTM, a domain-verification tag, an error
monitor) needs no decision at all. Ticking *"this script requires consent"*
reveals a category select.

**Categories** are declared by the theme, and are what make the banner
readable to a visitor:

```json
"consent": {
  "enabled": true,
  "categories": {
    "analise":   { "label": "Análise",   "mode": "opt_out" },
    "marketing": { "label": "Marketing", "mode": "opt_in" }
  }
}
```

**`enabled` is the theme stating it has a banner**, and it is what makes the
whole consent area exist. Without it the admin shows no consent column and no
"requires consent" checkbox, and every script is treated as necessary. That
matters because Velk ships no banner: on a theme without one, offering the
option would invite marking a script that then never loads — nothing could
accept it, and nothing on screen would explain the silence.

`categories` is optional. `enabled` alone gives an all-or-nothing banner;
declaring categories is what lets it say "Marketing" instead of "Optional".
`schema:validate` rejects categories declared without `enabled`, since that
combination configures nothing.

| `mode` | Behaviour |
|---|---|
| `required` | Always loads; the cookie can't revoke it. |
| `opt_out` | Loads until the visitor refuses. |
| `opt_in` | Loads only after explicit acceptance. |

Without the block, consent still works — the select then offers two implicit
options (*optional, on by default* / *optional, off by default*) and approval
is all-or-nothing. Declaring categories is what lets the banner say
"Marketing" instead of "Optional".

**How the gate works.** `tracking_*()` reads the consent cookie and decides
per row:

- **no category** → emitted raw. Necessary, always.
- **granted category** → emitted raw, at its position. A returning visitor who
  already answered goes through no JavaScript at all.
- **not granted** → emitted inert, for the runtime to activate:
  `<script type="text/plain" data-velk-consent="marketing">BASE64</script>`

The payload is base64 because pasted HTML routinely contains `</script>` —
any snippet that writes another tag does — which would close the wrapper early
and spill the rest as loose markup.

A row pointing at a category the theme **no longer declares** emits nothing —
not raw, not inert. That's a renamed key in `site.json`, and "can't classify"
has to mean "doesn't load". The scripts table flags those rows in red.

**Theme API** (`window.velkConsent`, injected by `tracking_head()` only when
at least one enabled script actually has a category):

```js
velkConsent.categories()          // {marketing: {label, mode}, ...}
velkConsent.state()               // {marketing: false, analise: true}
velkConsent.answered()            // false → show the banner
velkConsent.set({marketing: true})
velkConsent.acceptAll() / rejectAll()
document.addEventListener('velkconsent', e => e.detail.state)
```

`set()` activates the inert scripts immediately — no reload. It cannot do the
reverse: a script that already executed has already set its cookies and sent
its data. Revoking applies from the next navigation on.

**Two properties worth knowing before debugging them:**

A gated `<noscript>` never renders. With JS enabled the browser doesn't parse
`<noscript>` contents; with JS disabled the activation runtime never runs.
That's the correct outcome rather than a gap — a visitor without JS can't be
shown a consent banner either. GTM's `<noscript>` iframe is dead weight in a
gated category.

Snippets of the same service must share a category. GTM's `head` script in
`marketing` and its `<noscript>` in a necessary row installs half a GTM.

Conversion events (below) are **not** gated: the site pushes to its own
`dataLayer`, and whatever listens to that push — GTM — is what sits behind
consent. Gating the push would hide conversions even from visitors who
accepted everything.

## Conversion events

Every **completed** form submission pushes `velk_form_success` to
`window.dataLayer`; a completed member registration pushes
`velk_signup_success`. Always on, no opt-in: a push nobody listens to is
inert, and a new site is trackable from day one.

With [`steps`](#multi-step-forms), "completed" is doing real work: a row is
written to `form_submissions` on every step, but only the step that closes
the lead builds and fires this event — an intermediate `step_saved` never
does, even though it saved real data. The event still fires exactly once, on
whichever request finishes the form, single-step or last-step alike.

Emitted from inside `tracking_head()`, which every theme already calls, so
existing installs get this with no theme change. Consumed one-shot — a refresh
can't fire it twice.

**The payload contract.** This is what makes a reusable GTM container
possible: build one, import it on every Velk site, swap only the conversion ID.

```js
window.velkFormSuccess = {
  form_id:       "orcamento",
  submission_id: 1234,
  params:        { utm_source: "google", gclid: "…", … },         // only captured keys
  user_data:     { email: "…", phone_number: "…" }                // only what's mapped
};
window.dataLayer = window.dataLayer || [];
window.dataLayer.push(Object.assign({ event: "velk_form_success" }, window.velkFormSuccess));
```

On a form with [`registration`](#registrations) the event fires on
confirmation, `submission_id` is `null` (a registration form writes no
submission) and one more key follows it, `registration_id`. That key exists
**only** there: a message form's payload is exactly the four keys above.

`velk_signup_success` has the same shape with `member_id` and `type` in place
of `form_id`/`submission_id`, under `window.velkSignupSuccess` — the variable
name is the event name in camelCase, so the rule holds for future producers.

**When it does NOT fire**, and these are guarantees, not best-effort:

| Case | Fires? |
|---|---|
| Submission/registration completed | yes, exactly once |
| Intermediate step of a multi-step form saved | **no** — the row is written, the event isn't; see above |
| Honeypot caught a bot | **no** — the branch returns before the enqueue |
| Validation error, CSRF failure, rate limit | **no** |
| Email or webhook dispatch failed | **yes** — a lead is a lead |
| Page refreshed afterwards | no, already consumed |

The event name is fixed and not configurable. The dataLayer event name and the
GA4/Ads conversion name are different things — in GTM you fire a
`generate_lead` tag *from* a `velk_form_success` trigger. Two forms needing
different conversions means two tags on the same trigger, keyed on `form_id`.

**Configuration** (`/admin/forms/{id}` per form; a section of *Scripts &
rastreamento* for registration — present only when `members.enabled` is true,
the same gate as the sidebar's "Membros", since with members off there is no
registration to convert):

- **Field mapping** — which field is the email, which is the phone. Nothing is
  mapped by default. Only these two exist because Google's enhanced conversions
  only consume named keys; anything else would be exposed to every script on
  the page and ignored by Google. Values go in plain text: the Google tag
  normalises and hashes them in the browser, and hashing server-side against
  the wrong normalisation silently matches nothing.
- **Snippet** — optional raw JS for sites without a tag manager. Runs alongside
  the push, never instead of it, in its own `<script>` block, and reads its
  data from `window.velkFormSuccess` (no placeholder syntax). The library
  itself (gtag, fbq) still comes from the tracking fields. **Not executed by
  the engine when the theme submits over AJAX** — the JSON body carries
  `event.snippet` as a string and the theme decides what to do with it (see
  [Content Security Policy](#content-security-policy-public-site) for
  running it under a strict policy). The
  exception is [`_event=queue`](#ajax-submission): then the engine queues the
  snippet together with the event instead of returning either in the body,
  and emits both itself — push first, snippet right after, in its own
  `<script>` — at the next page's `tracking_head()`, same as redirect mode.

## Payment webhook

A single global hook, same pattern as the forms webhook above, that fires
when a Stripe payment event is CONFIRMED — an order transitions to paid/
failed/expired, or a subscription sync is applied. Declared as a top-level
`site.json` key, string or list:

```json
"payment_webhook": "studioweb_payment_event"
"payment_webhook": ["deliver_ebook", "notify_crm"]
```

Handlers live in `theme/functions.php`. One signature for every event — the
handler FILTERS on `$event`:

```php
function studioweb_payment_event(string $event, array $data, array $context): void
```

**Orders** — `order.paid`, `order.failed`, `order.expired`. Fires only on a
real status TRANSITION: a Stripe retry, a byte-identical replay, or a second
event confirming the same outcome (e.g. `checkout.session.completed` then
`checkout.session.async_payment_succeeded`, both landing on `paid`) does NOT
re-fire.

- `$data = ['order' => ['id', 'member_id' (nullable, guest checkout), 'email', 'status', 'currency', 'total_amount', 'stripe_session_id', 'stripe_payment_intent', 'created_at'], 'items' => [['item_id', 'item_type', 'title', 'unit_amount', 'quantity'], ...]]`
- `$context = ['stripe_event', 'event_ts', 'session_id', 'payment_intent']`

**Subscriptions** — `subscription.<status>`, status verbatim from Stripe
(`active`, `canceled`, `past_due`, `trialing`, `unpaid`, `incomplete`…).
Fires when the sync is APPLIED and (the status changed OR the event
timestamp strictly advanced) — renewals (same status, later period end) DO
fire; filter on `$data['previous_status']` to tell "became active" from
"renewed" apart. A tie replay (same status, same timestamp) does NOT re-fire.
A same-status re-fire isn't necessarily a billing renewal, though — a
`cancel_at_period_end` toggle or a `checkout.session.completed` landing
after `customer.subscription.created` also re-fires with `previous_status`
equal to `status`; handlers that need TRUE renewals should compare
`current_period_end` across events instead of relying on the status alone.

- `$data = ['member_id', 'plan_key', 'status', 'previous_status', 'billing_interval', 'current_period_end', 'cancel_at_period_end']`
- `$context = ['stripe_event', 'event_ts', 'stripe_subscription_id', 'stripe_customer_id']`

Handlers run SYNCHRONOUSLY inside the Stripe webhook request — keep them
fast (Stripe times out slow endpoints); queue/defer heavy work yourself. A
missing function or a handler that throws is caught and logged
(`[Velk payment_webhook] ...`) — never breaks webhook processing, same
best-effort contract as the forms webhook. `schema:validate` errors when
`payment_webhook` is present but isn't a non-empty string or a non-empty
list of non-empty strings.

Example — deliver a digital product by email when an order is paid:

```php
function studioweb_payment_event(string $event, array $data, array $context): void
{
    if ($event !== 'order.paid') {
        return;
    }
    foreach ($data['items'] as $item) {
        if ($item['item_type'] === 'ebook') {
            \Velk\Mailer::fromEnv()->send(
                $data['order']['email'],
                'Seu ebook está pronto',
                '<p>Obrigado pela compra! Baixe seu ebook: https://example.com/download/...</p>'
            );
        }
    }
}
```

`\Velk\Mailer::fromEnv()->send($to, $subject, $htmlBody, $textBody = null)`
is the engine's own mail primitive (SMTP when `SMTP_*` env vars are set,
`mail()` fallback otherwise) — the same class password-reset and form
notification emails use. `core/` is autoloaded by namespace, so
`theme/functions.php` can call `Velk\*` classes directly by their
fully-qualified name. Note that `\Velk\Mailer` is an internal engine
class — wholesale-replaced on `velk:upgrade`, with no compatibility
contract across versions — so while it works today and is the engine's
own mail path, a stabilized `mail()` theme helper may formalize this
later.

## REST API

A server-to-server JSON API under **`/api/v1`** for reading and editing
content without the panel: items, pages, media, taxonomy terms, option groups,
and read-only access to form submissions and registrations. It goes through the
same services as the panel (`ItemService`, `PageService`, `TermService`,
`OptionService`, `MediaService`), so slugs, parents, templates, terms,
translations, variants and slug conflicts behave the same. Code: `core/Api/`
(`ApiKernel::routes()` is the route table).

### Turning it on

```json
"api": { "enabled": true }
```

- **Off by default.** Only the boolean `true` turns it on (`"true"` or `1`
  don't; `schema:validate` rejects a non-object `api` and a non-boolean
  `api.enabled`). With it off, `/api/...` is left to the site (404), the
  **API tokens** menu (**Tokens da API** in pt) is hidden and its screens
  answer 404. Tokens already
  created stay in the database and work again when the API is turned back on.
- **`/api` is reserved while it is on.** The API is registered before the
  panel, members, store and pages, so anything else there would be
  unreachable. `schema:validate` refuses a `site.json` page whose path is
  `/api` or under `/api/`, an item type or taxonomy (with a page) whose slug
  is `api` (a missing `slug` means the key), and a `members.routes` or
  `store.routes` path under `/api`. The panel refuses the slug `api` for a
  top-level custom page.
- **Upgrade of an installed site:** run the migrations (table `api_tokens`;
  the first web request or `./bin/velk migrate` does it) and add the
  `Authorization` line below to the live `.htaccess` — the upgrade never
  overwrites it.

### Tokens and permissions

Admins manage tokens in the panel sidebar, **API tokens** (**Tokens da API**
in pt; admins only, only with the API on):

- **List:** name, description, the token hint (`velk_a1b2…`), a permissions
  summary, validity and last use (`last_used_at` is written at most once a
  minute per token).
- **Create:** name (required, up to 100 characters), description (why it
  exists), validity (never, 30 days, 90 days, 1 year, or until a date —
  valid through the end of that day) and the permissions grid. The token is
  shown **once**, right after creating, with a copy button and a `curl`
  example. Only its SHA-256 hash is stored.
- **Edit:** everything but the token. **Delete** revokes it immediately.
- Format: `velk_` + 40 random base62 characters (the prefix lets secret
  scanners recognize it).

Permissions are **per area**, with the actions granted:

| Area | Actions | Covers |
|---|---|---|
| `items:{type}` | `read`, `write`, `delete` | one item type |
| `pages` | `read`, `write`, `delete` | `site.json` pages and custom pages |
| `media` | `read`, `write`, `delete` | the media library |
| `terms:{taxonomy}` | `read`, `write` | one taxonomy (terms can't be deleted through the API) |
| `options:{group}` | `read`, `write` | one `site.json` option group (the built-in `subscriptions` group is never exposed) |
| `forms:{id}` | `read` | one form's submissions or registrations (`site.json` forms and panel forms) |

- `write` = create and edit; `delete` = delete. `write` or `delete` implies
  `read`.
- Areas are **explicit**: a type, taxonomy, group or form added to `site.json`
  later is not in any existing token. An area that no longer exists stays in
  the token without effect; the token screen points it out, and it goes away
  on the next save.
- `GET /api/v1/schema` works with any valid token, but shows only the areas
  the token can read.

### Authentication and transport

- Send the token as **`Authorization: Bearer velk_...`** (the scheme is
  case-insensitive). Some Apache/PHP-FPM setups drop that header; Velk also
  reads `REDIRECT_HTTP_AUTHORIZATION` and accepts **`X-Velk-Token: velk_...`**.
  `.htaccess.example` carries the line that hands the header to PHP — add it
  to an existing site's `.htaccess`, right after `RewriteEngine On`:

  ```apache
  RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
  ```

- The panel session and cookies are **never** used. No CORS: the API is for
  servers and scripts, not for browser JavaScript on another origin.
- **HTTPS only**, except on local hosts (`localhost`, `127.0.0.1`, `::1`,
  `*.test`, `*.localhost`): a plain-HTTP request gets 403 `https_required`.
  HTTPS counts when PHP sees `HTTPS` on or `X-Forwarded-Proto: https`.
- Missing, unknown, revoked and expired tokens all get the same 401
  `invalid_token`. **30 failures in 10 minutes from one client IP**
  (`REMOTE_ADDR`) lock that IP out with 429 `too_many_attempts` and a
  `Retry-After`. Behind a reverse proxy or CDN every client shares the
  proxy's IP, so one misbehaving client can lock the rest out for up to 10
  minutes. A valid token has no request limit.

### Requests and responses

- JSON in and out (`Content-Type: application/json`), except the media upload
  (`multipart/form-data`). A write body must be a JSON **object**: an empty,
  invalid or non-object body is 422 `invalid_json`. Every response carries
  `Cache-Control: no-store`.
- One record: `{"data": {...}}` — 200, or 201 on create. Delete: 204, no body.
- Lists: `{"data": [...], "meta": {"page", "per_page", "total"}}`, with
  `?page=` (from 1, capped at 1,000,000) and `?per_page=` (1–100, default 20).
- **Warnings** that didn't stop the save come in `"warnings": [...]` next to
  `data`, each with `code`, `field` and `message`:
  - `richtext_cleaned` — HTML was removed from a richtext field (`removed`
    lists what went);
  - `field_reset` — after leaving a template `site.json` no longer has, a
    stored value didn't fit the new template's field and was emptied;
  - `slug_adjusted` — the slug asked for was taken; `requested` and the saved
    `slug`;
  - `slug_conflict` — the same message the panel flashes when a translated
    address collides with another record (`language`, `url`, `lost`,
    `others`).
- **Errors:** `{"error": {"code": "...", "message": "...", "fields": {...}}}`.
  `code` is a fixed English identifier; `message` comes from the panel's
  catalog in the `admin.locale` language. `fields` (422 only) maps a path to
  its message: `title`, `fields.itens.1.titulo`,
  `translations.en.fields.resumo`, `terms.categoria`, or a query parameter
  (`status`, `term.categoria`, `since`).

| Status | `code` | When |
|---|---|---|
| 401 | `invalid_token` | no token, wrong, revoked or expired |
| 403 | `forbidden` | valid token without that action on that area |
| 403 | `https_required` | plain HTTP on a non-local host |
| 404 | `not_found` | unknown route, type, taxonomy, group, form or record (also a submissions route on a registration form, and the reverse — the message names the right one) |
| 405 | `method_not_allowed` | known address, other method; `Allow` lists the accepted ones |
| 413 | `too_large` | upload above the limit |
| 422 | `invalid_json` | body isn't a JSON object |
| 422 | `validation_failed` | anything in `fields` |
| 422 | `not_deletable` | `DELETE` on a `site.json` page |
| 422 | `no_file` | media upload without `file` |
| 422 | `upload_failed` | file type not allowed, or the upload failed |
| 429 | `too_many_attempts` | IP locked after failed tokens (`Retry-After`) |
| 500 | `server_error` | unexpected error (details only in the PHP error log) |
| 503 | `maintenance` | the engine is updating, a migration failed, or the database can't be reached (`Retry-After` while updating and when the database is out); with the API off, `/api/...` gets the site's HTML maintenance page |

An unknown type, taxonomy, group or form is 404 before the permission check
(its area doesn't exist); a known one the token can't use is 403.

### Routes

All paths are under `/api/v1`. `HEAD` works wherever `GET` does.

| Method | Path | Notes |
|---|---|---|
| GET | `/schema` | the site structure the token reaches: `i18n`, `item_types`, `pages`, `media`, `taxonomies`, `options`, `forms`, each with its actions and fields |
| GET | `/items/{type}` | `?status=draft\|published`, `?search=` (title or slug), `?term[{taxonomy}]={id}` (a parent term includes its children), `?updated_since=` (`Y-m-d` or `Y-m-d H:i:s`), `?parent={id}\|root` |
| POST | `/items/{type}` | |
| GET, PATCH, DELETE | `/items/{type}/{id}` | DELETE is permanent, as in the panel |
| GET | `/pages` | `site.json` pages in `site.json` order (without the `not_found_page`), then custom pages by title; the list leaves out `fields`, `seo` and `translations` |
| POST | `/pages` | creates a **custom** page |
| GET, PATCH | `/pages/{key}` | |
| DELETE | `/pages/{key}` | custom pages only; a `site.json` page is 422 `not_deletable` |
| GET | `/media` | `?category=image\|video\|audio\|document\|archive`, `?search=` (name, file name or alt; every word must match) |
| POST | `/media` | multipart: `file`, optional `alt` |
| GET, PATCH, DELETE | `/media/{id}` | PATCH: `alt`, `alt_translations` |
| GET | `/terms/{taxonomy}` | `?parent={id}\|root` |
| POST | `/terms/{taxonomy}` | |
| GET, PATCH | `/terms/{taxonomy}/{id}` | no DELETE (405) |
| GET, PATCH | `/options/{group}` | |
| GET | `/forms/{id}/submissions` | `?since=`, `?include=spam,incomplete` |
| GET | `/forms/{id}/submissions/{sid}` | |
| GET | `/forms/{id}/submissions/{sid}/files/{field}` | the uploaded file itself |
| GET | `/forms/{id}/registrations` | `?since=`, `?status=active\|pending\|confirmed\|cancelled`, `?include=spam` |
| GET | `/forms/{id}/registrations/{rid}` | |
| GET | `/forms/{id}/registrations/{rid}/files/{field}` | the uploaded file itself |

A bad filter value is 422 with the parameter in `fields`. Order: items by
`sort_order` on `manual_order` types, newest first otherwise; terms by name
(`sort_order` first with `manual_order`); media, submissions and
registrations newest first.

### The item format

The same shape is read and written, so a client can GET a record, change
what it wants and PATCH the whole object back:

```json
{
  "id": 42,
  "type": "post",
  "title": "Título",
  "slug": "titulo",
  "status": "published",
  "published_at": "2026-11-24 10:00:00",
  "template": null,
  "parent_id": null,
  "fields": { "resumo": "...", "capa": 17, "conteudo": "<p>...</p>" },
  "seo": { "meta_title": "...", "og_image": 17 },
  "terms": { "categoria": [3, 8] },
  "translations": {
    "en": { "active": true, "title": "Title", "slug": "title", "fields": { "resumo": "...", "meta_title": "..." } }
  },
  "url": "https://example.com/blog/titulo",
  "sort_order": 0,
  "created_at": "2026-11-24 09:58:12",
  "updated_at": "2026-11-24 10:00:00"
}
```

- **`fields`** uses the `site.json` names, flat (`group` and `tabs` don't
  nest). A field that is the same in every language (`"translatable": false`,
  and always a sellable type's `price`) is only here, never in `translations`.
  A field with no stored value is left out (not `null`). Keys the `site.json`
  no longer declares aren't shown.
- **`seo`** holds the built-in SEO fields (`meta_title`, `meta_description`,
  `og_image`), only on types with a page. In `translations` they go inside
  that language's `fields`.
- **`terms`**: one list of term ids per taxonomy of the type. On write, each
  taxonomy sent **replaces** that taxonomy's terms (as in the panel); a
  taxonomy the type doesn't have or a term from another taxonomy is 422.
- **`url`** is absolute, always in the default language (the site's
  `?lang=` preview doesn't apply to the API), and `null` on types without a
  page.
- **Writable:** `title` (required on POST), `slug` (`null` or `""` = derive
  from the title), `status` (`draft` — the default — or `published`),
  `template` (required on POST when the type has a `templates` list),
  `parent_id`, `fields`, `seo`, `terms`, `translations`. On a type that isn't
  `hierarchical`, `parent_id` accepts only `null` or the stored value (a
  parent left over from when the type was hierarchical); another id is 422.
- **Read-only keys are ignored on write:** `id`, `type`, `url`,
  `published_at`, `created_at`, `updated_at`, `sort_order`. `published_at` is
  stamped on the first publish, as in the panel. **Any other unknown
  top-level key is 422.**
- Over-long text is 422 (title, slug and template up to 255 characters; a
  page slug 200, a page template 100; media alt 500), and so is a non-string
  value where text is expected.

Terms use the same shape with `taxonomy`, `name` (instead of `title`), `slug`
(`null` or `""` = derive from the name; a taken one gets `-2` and the
`slug_adjusted` warning, as items do),
`template`, `parent_id` (only on hierarchical taxonomies; `null` otherwise —
a taxonomy that stopped being hierarchical shows `null`, and the next save
clears the stored parent, in the panel too),
`fields`, `translations` (`{lang: {active, name, slug, fields}}`), `url` and the
read-only `id`, `taxonomy`, `url`, `sort_order`. No `seo`, no `status`.

Pages have `key`, `title`, `custom`, `template`, `slug`, `parent` (a page
key), `fields`, `seo`, `translations`, `url`, `updated_at`. Read-only:
`key`, `custom`, `url`, `updated_at`.

- A **`site.json` page** only edits `fields`, `seo` and `translations`;
  `title`, `slug`, `template` and `parent` come from the theme and are
  ignored when sent. Reading never writes: a page not saved yet comes with
  empty `fields`.
- A **custom page** (`POST /pages`) needs `title` and `template` (a
  `page_templates` key); `slug` and `parent` are optional. `slug` `null`
  derives it from the title, on POST and on PATCH (from the title sent, or
  the stored one); `""` on PATCH is 422, as in the panel. On PATCH, a new
  `template` validates `fields` against the new template's fields, and what
  the new one doesn't declare is dropped.

### Field values

`null` clears a field of any type.

| Type | JSON value |
|---|---|
| `text`, `textarea`, `color` | string, stored as sent |
| `date` | `"YYYY-MM-DD"` of a date that exists; `""` = empty. Anything else (`24/11/2026`, a date-time) is 422 — the panel's date input couldn't show it |
| `email` | an address the panel's e-mail input accepts (`name@host`, one address, no display name); `""` = empty. Surrounding whitespace is trimmed |
| `url` | an **absolute** URL — with scheme (`https://…`, `mailto:…`, `tel:…`); `""` = empty. `example.com` and `/contact` are 422. Surrounding whitespace is trimmed. The scheme itself isn't judged, as in the panel |
| `richtext` | HTML string, **cleaned** (see below); a broken theme-block marker is 422 |
| `select` | one of the field's `options` keys (string); `""` = empty |
| `number` | JSON number (int or float) |
| `boolean` | `true` / `false` |
| `image` | id of an existing **image** in the media library |
| `file` | id of any existing media |
| `gallery` | list of image ids (at most 500 per request) |
| `item` | id of an existing item (of the field's `item_type`, when declared) |
| `form` | id of an existing panel form (of the field's `form_template`, when declared) |
| `link` | `{"url": "...", "title": "...", "new_tab": true}` — `url` required and safe (no `javascript:`/`data:`), the others optional |
| `repeater` | list of objects, each with the subfields |
| `flexible` | list of objects, each with `_layout` (a key of the field's `layouts`) and that layout's fields |

- The forms the panel stores are accepted too: numeric strings for
  `image`/`file`/`item`/`gallery` ids, and `""` or `"0"` meaning empty in
  `image`/`file`/`item`.
- **`required`** is enforced by the API (the panel only does it in the
  browser): on POST every required field visible under its `show_if` must come
  and not be empty; on PATCH a required field that is sent can't be emptied.
  Repeater and flexible rows always come whole, so each row's required
  subfields must be there. In `translations` only an active one is asked: see
  below.
- Errors point at the path: `fields.itens.1.titulo`, `fields.blocos.0._layout`.

### PATCH and translations

- **PATCH is partial:** an absent key keeps its value. Inside `fields` (and
  `seo`), each field sent is replaced **whole** — a repeater comes complete.
- A value **identical to the stored one** is accepted as is, without
  re-validation: GET → change one thing → PATCH the whole `data` back is safe,
  even when a stored value no longer passes the rules (an orphaned
  reference, an id stored as text).
- **Fields that left `site.json` are erased, as in the panel:** whenever a
  PATCH writes `fields` or `seo`, the whole set is saved again with only the
  declared fields, so a stored key no field declares any more goes away. The
  same holds for each language whose `fields` are sent in `translations`. A PATCH without
  `fields`/`seo` (only `title`, say) doesn't touch the stored fields.
- **Switching `template`** (types and taxonomies with per-template fields,
  custom pages): a field with the same name **and the same shape** (type, and
  subfields in a repeater/flexible) in both templates keeps its value, and so
  do SEO and sale fields. A field whose type changed starts empty — a
  textarea, never cleaned, must not become richtext — and the old template's
  other fields are dropped. Stored translations follow the same rule. A
  `select`'s options and a reference's `item_type` aren't compared. Send only
  `template` and the new template's fields: an old template's field in the
  body is a 422 (unknown field).
- With per-template fields, a record whose stored template is no longer in
  `site.json` refuses `fields`, `seo` and `translations` with a 422 on
  `template` until a valid one is chosen (writing them would erase everything).
  Choosing one keeps the values that pass the new fields' validation and
  cleaning; `richtext_cleaned` and `field_reset` warnings tell what changed in
  the default language (translations go through the same, without a warning).
  A `site.json` where only some templates declare `fields` (a
  `schema:validate` error) is a 422 on `template` too.
- **`translations` merges field by field** (the panel sends the whole
  language): only the languages sent are touched and, inside one, only
  `active`, `title`/`name`, `slug` and the fields sent. A translation AI can
  send one field at a time without erasing the others.
  - A language must be enabled and not the default one; with i18n off,
    `translations` must be absent or `{}`.
  - **`active`** (`true`/`false`) says whether the site uses the translation:
    see [Active translation](#active-translation). A new language is active
    unless it comes with `"active": false`, which stores a draft: nothing is
    required and the site keeps showing the default language.
  - An active translation needs a `title` (`name` in terms) and the `required`
    fields: all of them when it becomes active, only what was sent after that.
    What is left blank is blank on the page, so a translation sent field by
    field is better kept as a draft until it is complete, then published with
    `"active": true`.
  - `null` (or `""`) blanks a field; in `slug` it means the default language's
    address. `"en": null` removes the whole language.
  - A field that is the same in every language is a 422 here: send it in
    `fields`.
  - In GET, `translations` lists only enabled languages with something
    stored, active or not.
- **Media:** a record has `id`, `url`, `thumb_url`, `filename`,
  `original_name`, `mime`, `width`, `height`, `size`, `human_size`,
  `is_image`, `category`, `created_at` (all read-only), `alt` and
  `alt_translations`. `url` and `thumb_url` (`null` when not an image) are
  absolute, like the other resources' `url`. A multipart `alt` that isn't
  valid UTF-8 is 422. On PATCH,
  `alt` replaces the default alt (`null` or `""` clears it);
  `alt_translations` is merged per language (`null` removes one). GET shows
  only enabled non-default languages; translations of hidden languages stay
  in the database untouched.
- **Options:** `{"group", "label", "fields", "translations"}`; each language
  in `translations` has only `active` and `fields`
  (`{"en": {"active": true, "fields": {...}}}`). A group with
  `"translatable": false` accepts only `{}` there.

### Richtext is cleaned; nothing else is

Every `richtext` value that comes through the API — including richtext
inside theme blocks — goes through an allowlist of what the panel editor
produces (paragraphs, headings, lists, quote, links, images, tables, code,
`<hr>`, `<br>`, text marks, the theme-block marker; an ordered list keeps
`start` and `type`, a code block keeps `class="language-…"`). `<script>`, `<iframe>`,
`<style>`, `on*` and `style` attributes, `javascript:`/`data:` URLs and any
link `rel` value other than `noopener`, `noreferrer`, `nofollow`, `ugc` and
`sponsored` are removed, the clean version is saved, and the response carries a
`richtext_cleaned` warning. HTML that isn't in the editor's own form (single
quotes, uppercase tags, unclosed markup) is rewritten, with `malformed` in the
warning. Text comes back intact in UTF-8; a `<` that doesn't open a tag
(`price < 100`) is saved as `&lt;`, with no warning.

> **Theme authors:** every other field is saved **without cleaning**, as in
> the panel (`date`, `email` and `url` are only checked for format). A field the theme prints **without `e()`** — an embed code, a
> "raw HTML" textarea — accepts active HTML (scripts included) from anyone
> holding a token with `write` on that area. Escape every non-richtext field
> with `e()`; where a raw field is intended, treat a `write` token on that area
> like a panel login.

### Forms: submissions and registrations

Read-only. A message form answers on `/submissions`, a registration form on
`/registrations` (the other route is 404, with the right one in the
message).

- **Submissions** list without spam and without unfinished multi-step
  entries; `?include=spam`, `?include=incomplete` or both
  (`?include=spam,incomplete`) bring them in. Each one: `id`, `form_id`,
  `created_at`, `spam`, `complete`, `email_status`, `ip`, `user_agent`,
  `referer`, `params` (tracking parameters) and `values`.
- **Registrations** list every status unless `?status=` is given (the panel
  defaults to active ones), without spam unless `?include=spam`. Each one:
  `id`, `status`, `holds_seat`, `email`, `seats`, `values`, `created_at`,
  `confirmed_at`, `cancelled_at`, `spam`.
- **`?since=`** takes an id (only newer ones) or a date / date-time
  (`Y-m-d`, `Y-m-d H:i:s`; from then on) — poll with the last id seen.
- A file in `values` comes as `{name, mime, size, url}`; the `url` is the
  API's download route and needs the token too.

### Examples

```sh
# Create a published post with a term
curl -X POST https://example.com/api/v1/items/post \
  -H "Authorization: Bearer velk_xxxxxxxxxxxx" \
  -H "Content-Type: application/json" \
  -d '{"title": "Novo post", "status": "published",
       "fields": {"resumo": "Em uma linha.", "conteudo": "<p>Texto.</p>"},
       "terms": {"categoria": [3]}}'

# Upload an image (201, {"data": {"id": 17, ...}}) and use it as the cover
curl -X POST https://example.com/api/v1/media \
  -H "Authorization: Bearer velk_xxxxxxxxxxxx" \
  -F "file=@capa.jpg" -F "alt=Capa do post"
curl -X PATCH https://example.com/api/v1/items/post/42 \
  -H "Authorization: Bearer velk_xxxxxxxxxxxx" \
  -H "Content-Type: application/json" \
  -d '{"fields": {"capa": 17}}'

# Change one field of the English translation, leaving the rest of it alone
curl -X PATCH https://example.com/api/v1/items/post/42 \
  -H "Authorization: Bearer velk_xxxxxxxxxxxx" \
  -H "Content-Type: application/json" \
  -d '{"translations": {"en": {"fields": {"resumo": "In one line."}}}}'

# Store a translation as a draft (the site keeps showing the default language),
# and publish it when it is complete
curl -X PATCH https://example.com/api/v1/items/post/42 \
  -H "Authorization: Bearer velk_xxxxxxxxxxxx" \
  -H "Content-Type: application/json" \
  -d '{"translations": {"es": {"active": false, "title": "Título"}}}'
curl -X PATCH https://example.com/api/v1/items/post/42 \
  -H "Authorization: Bearer velk_xxxxxxxxxxxx" \
  -H "Content-Type: application/json" \
  -d '{"translations": {"es": {"active": true, "fields": {"resumo": "En una línea."}}}}'

# Read the submissions newer than the last one seen
curl "https://example.com/api/v1/forms/contato/submissions?since=120&per_page=100" \
  -H "X-Velk-Token: velk_xxxxxxxxxxxx"
```

## Site members

Members are end-user accounts for the public site — separate from
admin-panel `users`. Two distinct realms with their own tables, auth
classes, session keys, password-reset tokens, and rate-limit tables.
There are NO predefined roles like WordPress; each site defines its
own `types` in `site.json` and the theme decides what each type can
access.

### Enabling

Add a `members` block to `site.json`:

```json
"members": {
  "enabled": true,
  "public_registration": false,
  "fields": [
    { "name": "phone", "type": "text", "label": "Telefone" }
  ],
  "types": {
    "lead": {
      "label": "Lead",
      "fields": [
        { "name": "company", "type": "text", "label": "Empresa" }
      ]
    },
    "client": {
      "label": "Cliente",
      "fields": [
        { "name": "cnpj", "type": "text", "label": "CNPJ" }
      ]
    }
  },
  "routes": {
    "login": "/entrar",
    "register": "/cadastro"
  }
}
```

- `enabled: false` (or absent): the entire feature is invisible
- `public_registration: false`: only admins can create accounts (default)
- `types` is optional — when omitted, members are a single flat list
- `fields` are global (apply to all members); each type can add its own
- `routes` overrides the default `/member/*` paths (one or more keys)

Default route paths if `routes` is omitted: `/member/login`,
`/member/logout`, `/member/register`, `/member/password-reset`,
`/member/password-new`.

### Theme integration

The theme implements its own login/register/password-reset forms.
Velk just exposes POST endpoints that the forms target via `action=`.
All POSTs require `<?= csrf_field() ?>`, same as public forms.

Theme helpers (in `helpers.php`):

```php
member_enabled()                     // is the members feature on?
member_check()                       // is someone logged in?
member()                             // returns Member|null
member_field('phone')                // current member's custom field
member_is('client')                  // type check
member_route('login')                // resolves to /entrar (or the default)
member_require()                     // gate the page; redirects to login
member_require_type('client')        // gate by type; redirects to /
member_status()                      // read-and-clear last flash message
```

Example login form in a theme template:

```php
<form method="post" action="<?= e(member_route('login')) ?>">
  <?= csrf_field() ?>
  <?php $s = member_status(); ?>
  <?php if ($s !== null): ?>
    <p class="<?= $s['status'] === 'error' ? 'error' : 'ok' ?>"><?= e(theme_message($s)) ?></p>
  <?php endif; ?>
  <input type="email"    name="email"    required>
  <input type="password" name="password" required>
  <button type="submit">Entrar</button>
</form>
```

Restricting a page:

```php
<?php member_require(); ?>             <!-- redirects to login if not auth'd -->
<?php member_require_type('client'); ?> <!-- 'client' type only -->
```

After the login the engine takes the person back to the page that asked for
it. A login form sent with `fetch` (`Accept: application/json`) gets
`{"status":"success","code":"signed_in","redirect":"/that-page"}` instead of a
redirect, and the theme navigates; without a page waiting there is no
`redirect` key. The address kept is always a path of this site
(`Request::selfUrl()`) — never store or redirect to the raw `REQUEST_URI`:
`//other.com/account` is routed as `/account`, and as a `Location` it is
another domain.

Signing in renews the form token, so the `_csrf` printed on the page before it
no longer works. A theme that sends the login, the sign-up or the new password
by `fetch` always loads a page after the success: the one in `redirect`, or the
current one again.

### Admin panel

When members are enabled, a "Membros" link appears in the admin
sidebar. Both admins and editors can create, edit, and delete
members — it's content management, not user management of the
admin panel itself.

### Why separate from `users`

Different domains, different threat models, different security
requirements. Mixing them (WordPress-style) creates problems:

- A spray attack against member emails could lock out an admin's IP
- Password-reset tokens from one realm could theoretically be used
  against the other if both are stored in the same table
- Admin role evolution (admin/editor) is independent of site role
  evolution (lead/client/whatever the site needs)

Separation makes each realm's security state independent and the
data model cleaner.

### Subscriptions and the store — setting Stripe up

Two Stripe integrations share one secret key and use **two separate webhook
endpoints**, each with its own signing secret:

| Feature | Declared by | Webhook endpoint | Signing secret |
|---|---|---|---|
| Member subscriptions | `members.plans` in `site.json` | `POST /member/stripe-webhook` | `STRIPE_WEBHOOK_SECRET` |
| Store (one-off sales) | `item_types.<type>.sellable: true` | `POST /store/stripe-webhook` | `STRIPE_STORE_WEBHOOK_SECRET` |

```
STRIPE_SECRET_KEY="sk_test_..."           # one key for both
STRIPE_WEBHOOK_SECRET="whsec_..."         # subscriptions endpoint
STRIPE_STORE_WEBHOOK_SECRET="whsec_..."   # store endpoint
```

**A feature only turns on when its webhook secret is set too.** With the
secret key alone the checkout would open and Stripe would charge — but every
webhook would arrive unsigned, be rejected with 400, and the member would pay
without ever getting access (or the order would sit in `pending` forever).
Half-configured has to look *off*, not broken. `schema:validate` reports the
gap by name when `site.json` declares plans or sellable types and the matching
secret is missing.

In the Stripe dashboard, create one endpoint per feature and subscribe it to:

- subscriptions: `checkout.session.completed`, `customer.subscription.created`,
  `customer.subscription.updated`, `customer.subscription.deleted`
- store: `checkout.session.completed`, `checkout.session.async_payment_succeeded`,
  `checkout.session.async_payment_failed`, `checkout.session.expired`

Prices and the active flag are **not** in `site.json`. The engine builds an
options screen (`/admin/options/subscriptions`) from the declared plans, and
that is where the price per interval, the active toggle and the currency live.
`site.json` declares identity only: `name`, `intervals` (`month`/`year`),
`features`, `description`. Products and prices are created in Stripe on first
use and cached; changing a price in the panel creates a new Stripe price and
leaves existing subscriptions on the old one, which is what you want.

That screen has no language tabs, even on a multilingual site: a price, the
active toggle and the currency have no translation, and the engine reads only
the default-language values. Its labels follow the admin's language (the
`subscriptions.*` keys of the admin catalog).

**Two currencies, set in two places.** Subscriptions use the **Currency**
field of that screen (blank = `BRL`). The store uses `store.currency` in
`site.json` (a 3-letter ISO code, default `BRL`), and every sellable item's
`price` is read in it:

```json
"store": { "currency": "USD" }
```

They are independent: a site that sells in dollars and charges subscriptions
in dollars sets both.

**An item's price is the same in every language.** The checkout has no language
in its address and charges the default language's price, so the engine declares
the field with `"translatable": false`: it shows only in the default language's
tab, and `item_price()` and `field('price')` return that one everywhere. Up to
v3.11.0 the language tabs accepted another price and the page showed it; one
still stored in a translation is ignored, and goes away on the item's next save.
A field called `price` on a type that isn't `sellable` is a field like any
other.

A price is typed as people write it (`49,90`, `49.90`, `1.500`, `1,500`) and
goes to Stripe in the currency's smallest unit: cents for most, the number
itself for the ones without cents (`JPY`, `CLP`, `KRW`…), thousandths for
`KWD` and the other three-decimal ones. `item_price()['amount']` and the
amounts of an order are in that unit too: don't divide by 100 in a theme,
print `formatted`.

Things that follow from the design and are worth knowing before the first
client asks:

- **How many subscriptions a member can hold is a `site.json` decision.**
  By default one: a second `subscribe` from a member who already has one
  (status `active`, `trialing` or `past_due`) answers `already_subscribed`
  and does not touch Stripe; changing plan is done in the Stripe Customer
  Portal (`/member/subscription/portal`). With `members.multiple_plans: true`
  a member can hold several — **one per plan** (`basic` + `pro` yes, `pro` +
  `pro` no), and `already_subscribed` then means "already on *this* plan".
  With `multiple_plans`, configure the Stripe Customer Portal **without plan
  switching**: a switch there changes the price of an existing subscription,
  which is exactly the `pro` + `pro` the form guard cannot see — the engine
  records it, logs it and flags it in the members list, but does not undo it.
  Theme side: `member_subscriptions()` lists the active ones (most recent
  first), `member_subscribed_plans()` their plan definitions, and
  `member_can_subscribe($key)` is the guard's answer, so the button can be
  hidden before the click. `member_on_plan()` and `member_require_plan()`
  pass when *any* active subscription matches; `member_subscription()` and
  `member_plan()` keep returning the most recent one.
- **`repeat_purchase` decides whether an item can be bought twice.** Default
  yes. With `item_types.<type>.repeat_purchase: false`, a logged-in member
  who already has the item in a paid order is not charged for it again — the
  line is dropped from the cart, and if nothing is left the checkout answers
  `already_purchased` — and quantity is always 1 for those types. Guests are
  not tracked: the rule is per member, so require login in the theme if it
  matters. `item_purchasable($item)` is the "show the buy button?" helper.
- **The guard runs at the form; the record is written by the webhook.** Two
  tabs that both finish checkout before the first webhook arrives both pass.
  The engine never cancels or refunds on its own: the webhook writes the row,
  logs a line starting with `[Velk] ATENÇÃO:` (again on every subscription
  event for that member until the anomaly is resolved in Stripe), and the
  members list shows every active subscription with a red `!` when they exceed
  the rule. A duplicate paid order simply shows up as two orders. Resolve in
  the Stripe dashboard.
- **The webhook is the only source of truth.** The success page just flashes
  `subscription_paid`; it grants nothing. The visitor usually lands on it a
  few seconds *before* the webhook arrives, so `member_subscription()` can be
  `null` for a moment. A theme that reads it on the success page should say
  "we're confirming your payment" rather than "not subscribed".
- **`past_due` still has access.** Stripe keeps that status while it retries
  a failed card; cutting access on the first failed charge is harsher than
  most sites want. `canceled` and `unpaid` do not.
- A member cancelling "at period end" keeps `status = active` until the
  period actually ends — Stripe flips it to `canceled` then, and the engine
  follows. No date math in the engine.
- If webhooks stop arriving (endpoint removed, secret rotated), the engine's
  state freezes at the last event: access does not expire on its own.
  Stripe's dashboard shows failed deliveries; there is no panel indicator yet.

Use Stripe's **test mode** keys during development; the flows are identical
and the dashboard lets you replay events. Going live is swapping the keys and
the webhook secrets: the customer, product and price ids kept from test mode
don't exist in live mode, and the first checkout replaces them on its own. Delete
the members you tested with — a test subscription stays active here, since its
webhooks stop arriving. Deleting a member never cancels anything in Stripe;
the panel says so before deleting someone with an active subscription.

Reactions to a confirmed payment
(e-mail, CRM, unlocking content) go through the `payment_webhook` hook —
see the section above.

## Internationalization (i18n) — Phase 1

The i18n system has three phases. Phase 1 ships the translation
runtime for hardcoded strings (theme + engine). Phases 2 and 3 will
add URL prefix routing and per-language content fields.

### Phase 1 status: SHIPPED

What's working:
- Source strings wrapped in `t()` get translated at render time
- Admin manages additional languages at `/admin/languages` (default
  comes from `site.json → i18n.default` — not editable in admin)
- Admin translates strings at `/admin/translations` with inline edit
- CLI scan: `./bin/velk i18n:scan` finds `t()` calls in theme+core
  and registers them in the catalog
- `?lang=<code>` query param previews translations until Phase 2
  adds proper `/en/`, `/es/` URL prefixes

### Enabling

```json
"i18n": {
  "enabled": true,
  "default": "pt-BR",
  "default_label": "Português"
}
```

Then in `/admin/languages` add the extra languages with their
url_prefix (used in Phase 2) and labels.

**`default_label` is required whenever `enabled` is true**, and
`schema:validate` enforces it. It's the display name of the default language
— what shows in the site's language switcher and on the admin's language
tabs. It lives here rather than in the panel because the default language is
the only one with no row in `languages`: the admin creates *additional*
languages and refuses a code equal to the default. Every language has exactly
one owner for its name — the default's is the theme, the others' is the panel.

Pick whatever reads right for the site: `Português`, `Brasil`, `PT`. A
single-language site (`enabled: false`) never renders a language label and
doesn't need the key.

### Theme usage

```php
echo t('Read more');
echo t('Hello, {name}!', ['name' => 'World']);
echo t('Post', context: 'noun');   // disambiguate from verb
```

**Write the string in whatever language the theme is written in.** `t()` looks
it up in the catalog (read once per request, then cached in memory) and falls
back to the source string when there is no translation — which is exactly what
the site's default language always gets, because the panel refuses to register
the default as a translatable language (`/admin/languages` manages the ones
declared *on top of* the default). So a Portuguese theme on a Portuguese site
needs no translation at all: you register `en`, fill that column, and the
Portuguese visitor keeps reading the literal in the template.

There is deliberately **no shortcut keyed on a language**. One existed until
v3.7.8: it returned the source without consulting the catalog when the
visitor's language matched a constant hardcoded to `en` — which made a
Portuguese theme show *Portuguese* to an English visitor, with the registered
translation never consulted and no way to fix it from the panel.

Helpers:

```php
lang()                  // current language code, e.g., "en"
lang_is('en')           // bool
default_language()      // from site.json
available_languages()   // list of all enabled languages
i18n_enabled()          // bool
```

### What the engine itself puts through `t()`

Almost nothing, since v3.7.1: visitor-facing engine messages are **codes**
now, and the theme writes the words — see [Messages: the engine returns
codes](#messages-the-engine-returns-codes-the-theme-writes-the-words) above.

What remains is `success_message` from `site.json → forms.<id>.success_message`
— wrapped so the panel can translate it without touching site.json — and three
default button labels in `core/helpers.php` (`member_subscribe_button()`,
`member_portal_button()`, `store_checkout_button()`), each overridable by
passing your own `$label`, which is what most themes do.

### What's NOT in Phase 1

- ~~URL prefix routing~~ (added in Phase 2 — see below)
- Per-language content fields (item title in en/pt, etc.). Item
  fields are still single-language. Phase 3 will add this.
- Hardcoded strings in templates that aren't wrapped with `t()`
  are not translated — wrap them first.
- Auto-detection of language from `Accept-Language` header.
- Language switcher in the theme — write one yourself using
  `available_languages()`.

## i18n Phase 2 — URL routing + config translations

Phase 2 adds proper language-aware URLs. `?lang=en` still works as
a fallback when calling `url()` without a request prefix.

### URL structure

```
Default language:  /sobre, /blog/post-x, /categoria/tag-x
en (with prefix):  /en/about, /en/news/post-x, /en/category/tag-x
```

Two layers of translation behind those URLs:

1. **Page slugs** — stored in `pages.slug_translations` JSON column.
   `pages.sobre.slug_translations.en = "about"` makes `/en/about`
   resolve to the JSON page `sobre`. Edit via the page editor in
   Phase 3 (Phase 2 just adds the column + routing; admin UI inline
   in the page editor follows in Phase 3).

2. **Item type / taxonomy prefixes** — stored in
   `config_translations` table. The slug `blog` (from
   `item_types.post.slug` in site.json) can be translated to `news`
   in en, `noticias` in es. Edit via the "Traduções" button at
   `/admin/items/{type}` and `/admin/taxonomies/{taxonomy}`.

### One URL per language

In a non-default language, a page, item or term answers at its
**translated slug** — or, when it has no translated slug in that language
(missing, blank, or in a translation that isn't
[active](#active-translation)), at its **default-language slug**:

```
no English slug:   /sobre (pt)  and  /en/sobre (en)
English "about":   /sobre (pt)  and  /en/about (en) — /en/sobre is a 404
```

Each level of a hierarchical path follows the rule on its own
(`/en/services/consultoria` when only the parent is translated), the
same way the type/taxonomy prefix already fell back to the
site.json `slug`. Each record keeps a single URL per language, so
there's no duplicate content: once translated, the default slug stops
answering in that language.

When two records land on the same URL — one's translated slug is
another's (untranslated) default slug — **the translated one wins**, and
the other has **no URL in that language**.
In a hierarchy that's decided level by level from the root: the
translated record takes the level, and its children come first below
it; a child that only exists under the record that lost is still
reachable at its own URL. A draft never takes a published item's URL:
between items, the published one wins first, and the translated-slug
rule decides between two of the same status.

The record that lost is left out where it matters: `the_hreflangs()`
and the sitemap skip that language for it, and `lang_url()` (the
language switcher) sends the visitor to the language's home.
`$item->url()` still builds the path from its slug — it doesn't run the
router's query, so it stays cheap in listings — and that path opens the
winner; `$item->ownsUrlIn('en')` (also on `Term`, and
`Page::ownsUrlIn($key, $config, 'en')`) says whether the record is the
one that answers there. The admin warns on save when a translated slug
collides with another record's slug in a language, naming who lost.

`url()` / `$item->url()`, `lang_url()` (the language switcher,
`the_hreflangs()`, `the_canonical()`) and the sitemap's alternates all
build these same URLs. Until v3.8.x the rule was strict: without a
translated slug the content had no URL in that language at all
(`url()` returned `''`, the switcher pointed at `/`, the sitemap
skipped it).

The home URL `/` always resolves to the home page regardless of
language, since "/" has no meaningful translation.

### Theme helpers (Phase 2 additions)

```php
url('/sobre')              // /sobre in pt, /en/sobre in en — only adds the
                           // language prefix; it doesn't translate the slug
url('/sobre', 'en')        // /en/sobre — explicit language
$page->url()               // the page's URL in the active language, with its
                           // translated slug: /en/about (Page::findByKey('sobre'))
lang_url('en')             // URL of the CURRENT page in English
lang_switcher()            // [['code', 'label', 'url', 'is_current'], …]
the_html_lang()            // for <html lang="...">
the_hreflangs()            // <link rel="alternate" hreflang="…" href="…">
the_canonical()            // absolute URL of current page in current language
```

Typical theme `<head>`:

```php
<html lang="<?= e(the_html_lang()) ?>">
<head>
  <link rel="canonical" href="<?= e(the_canonical()) ?>">
  <?= the_hreflangs() ?>
</head>
```

### What Phase 2 does NOT do yet

- ~~Item slug translation~~ (added in Phase 3 — see below)
- ~~Title and other content field translations~~ (Phase 3)
- ~~Page editor UI for `slug_translations`~~ (Phase 3 partial)

## i18n Phase 3 — content translation (titles, slugs, fields)

Per-language content for items, pages, terms, and options. The
shape is `column + column_translations` everywhere: defaults in the
existing columns (zero-impact on existing code), translations in
parallel JSON columns.

### Schema additions

```
items:    title_translations, slug_translations, fields_translations
pages:    title_translations, fields_translations
          (slug_translations already added in Phase 2)
terms:    name_translations, slug_translations, fields_translations
settings: value_translations  (for option groups)
all four: active_translations  (v3.12.0+)
```

### Active translation

Each record has one switch per language, at the top of that language's tab in
the panel: **is this translation active?**

- **Active:** in that language the site uses the whole translation, blank
  fields included. An English tab with no photo is a page with no photo in
  English.
- **Not active:** the site uses the title, the slug and the fields of the
  default language. What was typed in the tab stays stored, as a draft.

Two things still come from the default language in an active translation: a
blank **slug** (the address is the same one) and a blank **title** (the panel and
the API ask for it, but a script may have left it out).

**Fields that are the same in every language** — a photo, a date, a phone
number — are declared in the theme, so nobody fills them in twice and no copy
goes stale:

```json
{ "name": "telefone", "type": "text", "label": "Phone", "translatable": false }
```

They show only in the default language's tab, and every language reads them
from there, whatever a translation still has stored. It works on fields of item
types, taxonomies, pages, page templates and option groups, inside a `group` or
`tabs` too. A `repeater` or `flexible` is marked as a whole: `schema:validate`
refuses the mark inside a row, and on the `group` or `tabs` itself. Adding or
removing the mark needs no migration.

A field added to the theme later is blank in the translations already active,
as it is in the default language.

`active_translations` holds the switch: `{"en": true, "es": false}`. A language
missing from it is active when anything is stored for it, so a script that
writes only `title_translations` still shows up on the site.

**Up to v3.11.0 the fallback was field by field:** a blank field showed the
default language's value. The migration `2026_12_30_000001` converts what was
already translated so that no page changes: each translation becomes active and
its blank fields receive the value the page was showing. A record nobody
translated, with nothing but checkbox and dropdown answers in the tab (the panel
used to store those by itself), stays not active, with the answers kept.

### Model API

Each translatable model exposes lookup helpers that follow the rule above:

```php
$item->hasTranslationIn('en');    // bool — the translation is active (always true in the default language)
$item->titleIn('en');             // its title, or $item->title
$item->slugIn('en');              // its slug, or $item->slug
$item->hasSlugIn('en');           // bool — it has a slug of its own
$item->fieldIn('content', 'en');  // one field
$item->fieldsIn('en');            // all of them

// Terms: same but with nameIn instead of titleIn
$term->nameIn('en');
$term->slugIn('en');
$term->fieldIn('description', 'en');

// Pages: titleIn + fieldIn + fieldsIn (slugTranslationFor for slug)
$page->titleIn('en');

// Option groups
\Velk\Models\Option::hasTranslationIn('contato', 'en');
```

To list only what exists in a language, ask `hasTranslationIn()`. The
`titleTranslations`, `slugTranslations` and `fieldsTranslations` arrays hold the
drafts too.

Theme code typically calls the i18n-aware helpers in helpers.php
(`field()`, `the_title()`) which auto-resolve to the active
language — themes don't need to call `titleIn()` directly.

### Routing

FrontRouter now matches against translated slugs:

```
/blog/<pt-slug>           → item by pt slug
/en/news/<en-slug>        → same item, looked up by slug_translations.en
/en/news/<pt-slug>        → the item, when it has no English slug;
                            404 when it has one
```

See "One URL per language" above: without a slug translation in
language X, the item answers there at its default slug; once
translated, only the translated slug does.

### Admin UI

Items editor (`/admin/items/{type}/{id}`) has language tabs at the
top of the form. Default tab uses the existing inputs (title, slug,
fields[…]). Each additional language tab opens with the **Translation
active** checkbox and, while it is ticked, renders the same fields with
the input names prefixed for translation storage:

```
title              → items.title (default)
active_translations[en]  → items.active_translations.en
title_translations[en]   → items.title_translations.en
slug_translations[en]    → items.slug_translations.en
fields_translations[en][content] → items.fields_translations.en.content
```

- Ticked for the first time, the tab starts **blank**. The title and the
  visible `required` fields are asked only while it is ticked.
- Unticking hides the fields; saving keeps what was typed. A tab never
  ticked and left blank stores nothing.
- Each field has the same control and label as in the default tab. A
  dropdown nobody answered starts at its `placeholder` ("— choose —").
- Fields with `"translatable": false` aren't in the tab, and a line says
  where they are.

Pages and Terms get the same treatment in a follow-up (UI only —
the schema, model API, and routing already work for them).

### What Phase 3 does NOT do yet

- ~~Page editor UI for translations~~ (added in Phase 3b)
- ~~Term editor UI for translations~~ (added in Phase 3b)
- ~~Options editor UI for value_translations~~ (added in Phase 3b)
- ~~Sitemap <xhtml:link rel="alternate">~~ (added in Phase 3b)
- Item slug regeneration on title change in non-default language —
  currently slug must be set manually for non-default languages
- Auto-translation suggestions / LLM integration

## i18n Phase 3b — admin UI completion + sitemap alternates

Phase 3b finishes the admin UI surface so the entire i18n feature is
usable without touching the database directly.

### What Phase 3b adds

**Editor UIs with language tabs** (same pattern as Phase 3a items):

- **Pages** (both JSON-defined and custom) — `/admin/pages/{key}`
  has language tabs at the top. For JSON pages, the default tab
  shows title/url as read-only (they come from site.json) and only
  the custom fields are editable. Translation tabs let you set
  title/slug/fields per language.
- **Terms** — `/admin/taxonomies/{taxonomy}/{id}` gets name + slug
  translation tabs.
- **Options** — `/admin/options/{key}` gets per-language field
  panels. Translations stored in `settings.value_translations`.

**Sitemap with hreflang alternates** — `/sitemap.xml` now emits
`<xhtml:link rel="alternate" hreflang="…" href="…">` tags for every
URL when i18n is enabled. Includes `hreflang="x-default"` pointing at
the default-language version. Every language gets an alternate — the
translated slug, or the default one where there's none — the same URL
the router answers at, so Google never sees a broken URL. A record that
lost a slug conflict in a language gets no alternate there. Paths are
built in memory, once per item type and taxonomy, so the number of
queries doesn't grow with the number of items.

**i18n-aware `option()` and `options()` helpers** — `option()` reads
from `Option::getPathIn($path, $lang)` when on a non-default language,
and `options()` the whole group from `Option::getGroupIn($key, $lang)`
(since v3.9.1 — before it always returned the default language), both by
the [active translation](#active-translation) rule. Theme code calling
`option('footer.tagline')` or `options('footer')` automatically gets the
translation when it is active, without any code change.

### Pattern summary

For all four editor surfaces (items, pages, terms, options), the
form structure is:

1. Default-language tab: existing inputs (`name="title"`, `name="slug"`,
   `name="fields[X]"`). Backward compatible — saves to the original
   columns.
2. Each additional-language tab: same fields rendered with prefixed
   input names (`title_translations[en]`, `slug_translations[en]`,
   `fields_translations[en][X]`), under the `active_translations[en]`
   checkbox. The default title shows under the translated one, so the
   translator has context.
3. JS swaps panel visibility on tab click; single form submit covers
   all languages at once.
4. The tab is saved whole. A language posted without its
   `active_translations` value (a screen opened before the upgrade) is
   left as it was.

### What Phase 3 (a+b) does NOT do yet

- Item slug auto-generation from translated title — slug must be
  set manually for non-default languages (or via SQL)
- Auto-translation suggestions / LLM integration
- Cron to clean orphan translations (rare, low value)
- Email templates per language (members.password_reset email
  currently uses single-language hardcoded HTML — improvement for
  future when a real client demands it)

## Admin-panel i18n (`__()`) vs. content i18n (`t()`)

Everything above (`t()`, Phases 1-3b) is content i18n — theme strings and
item/page/term/option values, translated at render time via the DB catalog.
The admin panel UI itself (buttons, labels, validation messages) is
translated separately by **`__()`**, a file-based catalog at
`core/Admin/lang/{en,pt,es}.php` — not editable from the UI, linted by
`./bin/velk i18n:scan-admin`. A variant, `__raw()`, skips HTML-escaping
params for plain-text sinks (e.g. an email Subject header). Don't confuse
the two systems: a string translated with `t()` never shows up for `__()`
and vice versa.

**`ADMIN_LOCALE`** (`.env`, default `en`) sets the default admin-panel
locale — used on pre-login screens and for any user with no personal
`locale` preference. Fresh installs are English-first; existing
Portuguese installs should set `ADMIN_LOCALE=pt` on upgrade. It's also the
fallback language for 2FA one-time-code emails and password-reset emails
when the recipient has no locale of their own, and the language
member-facing (site-visitor) auth emails render in.

## Future / stubs

These are designed-but-not-built; do not pretend they exist:

- i18n: email templates per language (members + admin reset emails
  currently use a single hardcoded language)
- i18n: auto-slug from translated title in the item/term editors
- Static page cache + invalidation
- Multi-site
- Field types: `relationship`, `color`
- Migrations CLI scaffolder (`make:migration`)
- Member email verification (schema-ready: `email_verified_at`
  column exists, but no UI/flow yet)
- Social login (Google/GitHub/etc.) for members

When asked to add any of the above, treat as a real feature design task.
