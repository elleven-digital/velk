<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\App;
use Velk\Config;

/**
 * Permissões por área da API REST. Um token guarda `array<área, list<ação>>`;
 * as áreas saem do site.json (e dos formulários do painel), então um tipo ou
 * taxonomia novo nunca entra num token já existente.
 */
final class ApiPermissions
{
    public const READ = 'read';
    public const WRITE = 'write';
    public const DELETE = 'delete';

    private const ORDER = [self::READ, self::WRITE, self::DELETE];

    /**
     * As áreas na ordem da grade do painel.
     *
     * @return array<string, array{label: string, group: string, actions: list<string>}>
     */
    public static function areas(Config $config): array
    {
        $full = [self::READ, self::WRITE, self::DELETE];
        $rw = [self::READ, self::WRITE];
        $areas = [];

        foreach ($config->itemTypes() as $type => $def) {
            $areas["items:{$type}"] = ['label' => self::label($def, (string) $type), 'group' => 'items', 'actions' => $full];
        }
        $areas['pages'] = ['label' => self::adminLabel('nav.pages', 'Pages'), 'group' => 'pages', 'actions' => $full];
        $areas['media'] = ['label' => self::adminLabel('nav.media', 'Media'), 'group' => 'media', 'actions' => $full];
        foreach ($config->taxonomies() as $tax => $def) {
            $areas["terms:{$tax}"] = ['label' => self::label($def, (string) $tax), 'group' => 'terms', 'actions' => $rw];
        }
        // Só os grupos do site.json: os embutidos (subscriptions) ficam de fora.
        foreach ((array) $config->site('options', []) as $group => $def) {
            $areas["options:{$group}"] = ['label' => self::label($def, (string) $group), 'group' => 'options', 'actions' => $rw];
        }
        foreach ((array) $config->site('forms', []) as $id => $def) {
            $areas["forms:{$id}"] = ['label' => self::label($def, (string) $id), 'group' => 'forms', 'actions' => [self::READ]];
        }

        return $areas;
    }

    /**
     * Limpa o que veio do painel ou da API: some área desconhecida e ação que
     * a área não tem, `read` entra com `write`/`delete`, ações em ordem.
     *
     * @param array<mixed> $raw
     * @return array<string, list<string>>
     */
    public static function normalize(array $raw, Config $config): array
    {
        $areas = self::areas($config);
        $out = [];
        foreach ($raw as $area => $actions) {
            if (!is_string($area) || !isset($areas[$area]) || !is_array($actions)) {
                continue;
            }
            $valid = array_values(array_intersect(self::ORDER, $areas[$area]['actions']));
            $picked = array_values(array_filter(
                $valid,
                static fn(string $a): bool => in_array($a, $actions, true)
            ));
            if ($picked !== [] && !in_array(self::READ, $picked, true)) {
                array_unshift($picked, self::READ);
            }
            if ($picked !== []) {
                $out[$area] = $picked;
            }
        }
        return $out;
    }

    /**
     * `read` também vale quando a área tem `write` ou `delete`, para o JSON
     * gravado à mão não ficar pior que o do painel.
     *
     * @param array<mixed> $permissions
     */
    public static function allows(array $permissions, string $area, string $action): bool
    {
        $granted = $permissions[$area] ?? null;
        if (!is_array($granted)) {
            return false;
        }
        if (in_array($action, $granted, true)) {
            return true;
        }
        return $action === self::READ
            && (in_array(self::WRITE, $granted, true) || in_array(self::DELETE, $granted, true));
    }

    /**
     * Áreas gravadas no token que o site não declara mais.
     *
     * @param array<mixed> $permissions
     * @return list<string>
     */
    public static function orphans(array $permissions, Config $config): array
    {
        $areas = self::areas($config);
        $orphans = [];
        foreach (array_keys($permissions) as $area) {
            if (!isset($areas[(string) $area])) {
                $orphans[] = (string) $area;
            }
        }
        return $orphans;
    }

    private static function label(mixed $def, string $fallback): string
    {
        $label = is_array($def) ? (string) ($def['label'] ?? '') : '';
        return $label !== '' ? $label : $fallback;
    }

    /** Texto do catálogo do painel; fora do painel (CLI, testes) cai no padrão. */
    private static function adminLabel(string $key, string $fallback): string
    {
        $app = App::instance();
        return isset($app->adminI18n) ? $app->adminI18n->translate($key) : $fallback;
    }
}
