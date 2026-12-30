<?php

declare(strict_types=1);

namespace Velk\Admin\Controllers;

use Velk\App;
use Velk\Models\Item;
use Velk\Request;
use Velk\Response;

final class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) {
            return $auth;
        }

        $itemTypes = $this->app->config->itemTypes();
        $stats = [];
        foreach ($itemTypes as $type => $def) {
            $count = (int) $this->app->db->fetchColumn(
                'SELECT COUNT(*) FROM items WHERE type = ?',
                [$type]
            );
            $stats[(string) $type] = [
                'label' => (string) ($def['label'] ?? $type),
                'count' => $count,
            ];
        }

        return $this->render('pages/dashboard', [
            'stats' => $stats,
            'pages' => $this->app->config->pages(),
            'taxonomies' => $this->app->config->taxonomies(),
            'missingAppUrl' => self::missingAppUrl($request) ? 'https://' . ($request->server['HTTP_HOST'] ?? '') : null,
        ]);
    }

    /**
     * Site no ar sem APP_URL: os links dos e-mails saem com o host da
     * requisição, que quem pede uma senha nova pode falsificar. Só o
     * administrador vê o aviso, porque só ele pode mandar resolver.
     */
    public static function missingAppUrl(Request $request): bool
    {
        $app = App::instance();
        return trim((string) $app->config->get('app.url', '')) === ''
            && !$request->isLocalHost()
            && $app->auth->user()?->isAdmin() === true;
    }
}
