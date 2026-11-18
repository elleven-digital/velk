<?php

declare(strict_types=1);

use Velk\RegistrationController;
use Velk\Request;
use Velk\Response;
use Velk\Router;

/**
 * As rotas públicas das inscrições não podem tomar endereços que o site já
 * usa. Antes da 3.11 nada respondia em `/registration/...`: um site com
 * página em `/registration/obrigado`, ou com o cadastro de membros em
 * `/registration` (`members.routes.register`), tem de continuar igual depois
 * do upgrade.
 */

require_once dirname(__DIR__) . '/fixtures/registration_boot.php';

if (!function_exists('rrt_router')) {
    /** Router com as rotas das inscrições e, depois, um "site" que responde a tudo. */
    function rrt_router(): Router
    {
        $router = new Router();
        RegistrationController::registerRoutes($router);
        $router->get('/{path:.+}', static fn(Request $r): Response => Response::html('pagina:' . $r->path));
        return $router;
    }
}

test('rota do link: só um token de 64 hex vira inscrição; outro segmento segue para o site', function () {
    $res = rrt_router()->dispatch(new Request('GET', '/registration/obrigado', [], [], [], [], []));
    check_same('pagina:/registration/obrigado', $res->getBody());
    $res = rrt_router()->dispatch(new Request('GET', '/registration/' . str_repeat('a', 63), [], [], [], [], []));
    check_same('pagina:/registration/' . str_repeat('a', 63), $res->getBody(), 'token curto também não');
});

test('App registra as rotas das inscrições depois das de membros e da loja, antes do site', function () {
    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/core/App.php');
    $member = strpos($src, 'MemberRouter::register(');
    $store = strpos($src, 'StoreRouter::register(');
    $reg = strpos($src, 'RegistrationController::registerRoutes(');
    $front = strpos($src, 'FrontRouter::register(');
    check($member !== false && $store !== false && $reg !== false && $front !== false, 'as quatro chamadas existem');
    check($member < $reg && $store < $reg, 'membros e loja antes: um cadastro em /registration continua dos membros');
    check($reg < $front, 'antes do site');
    check(!str_contains($src, "'/registration/{token}'"), 'nada de rota solta sem o formato do token');
});

test('rota do link: um token de 64 hex chega ao RegistrationController (não ao site)', function () {
    reg_boot(); // open() procura o token no banco
    $res = rrt_router()->dispatch(new Request('GET', '/registration/' . str_repeat('a', 64), [], [], [], [], []));
    check(!str_starts_with($res->getBody(), 'pagina:'), 'o token não pode cair no site: ' . substr($res->getBody(), 0, 60));
});

test('Router: restrição com quantificador entre chaves ({64}) funciona', function () {
    $router = new Router();
    $router->get('/t/{x:[a-f0-9]{4}}', static fn(Request $r, array $p): Response => Response::html('x=' . $p['x']));
    check_same('x=beef', $router->dispatch(new Request('GET', '/t/beef', [], [], [], [], []))->getBody());
    check_same(404, $router->dispatch(new Request('GET', '/t/beefa', [], [], [], [], []))->getStatus());
});
