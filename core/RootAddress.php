<?php

declare(strict_types=1);

namespace Velk;

use Velk\Models\Page;

/**
 * Quem já usa o primeiro segmento do endereço (`/blog/...`). Ele é dividido
 * entre o motor, as pastas do projeto, as rotas de membros e da loja, os
 * tipos, as taxonomias, as páginas e os prefixos de idioma: o painel recusa
 * aqui a escolha que esconderia outra parte do site.
 */
final class RootAddress
{
    /**
     * O endereço é do motor ou de uma pasta do projeto (`docs/`, `storage/`,
     * ou outra que alguém pôs na raiz): o servidor web responde por ela antes
     * do Velk, e nada do site abre ali.
     */
    public static function isSystem(string $segment, Config $config): bool
    {
        $admin = self::first((string) $config->get('admin.prefix', '/admin'));

        return in_array($segment, [$admin, 'theme', 'uploads'], true)
            || ($segment === 'api' && $config->isApiEnabled())
            || is_dir(dirname(__DIR__) . '/' . $segment);
    }

    /** O endereço é de algum conteúdo ou rota do idioma padrão. */
    public static function isContent(string $segment, Config $config): bool
    {
        $used = [];
        foreach ($config->itemTypes() as $type => $def) {
            $used[] = self::first((string) ($def['slug'] ?? $type));
        }
        foreach ($config->taxonomies() as $taxonomy => $def) {
            $used[] = self::first((string) ($def['slug'] ?? $taxonomy));
        }
        foreach (array_keys($config->pages()) as $key) {
            $used[] = self::first(Page::fullPath((string) $key, $config));
        }
        $routes = [
            ...($config->isMembersEnabled() ? array_values($config->memberRoutes()) : []),
            ...($config->isStoreEnabled() ? array_values($config->storeRoutes()) : []),
        ];
        foreach ($routes as $route) {
            $used[] = self::first((string) $route);
        }

        return in_array($segment, $used, true) || Page::siblingsWithSlug('', $segment) !== [];
    }

    private static function first(string $path): string
    {
        return explode('/', trim($path, '/'))[0];
    }
}
