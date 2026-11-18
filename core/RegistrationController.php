<?php

declare(strict_types=1);

namespace Velk;

use Velk\Models\Registration;
use Velk\Services\RegistrationService;

/**
 * O link do e-mail e os botões da página da inscrição (spec "O link e a
 * página da inscrição"):
 *
 *   GET  /registration/{token}  só ABRE: guarda o token na sessão e manda
 *                               para a página do tema (`registration.page`)
 *   POST /registration          os botões da página: `action` confirm|cancel
 *
 * ─── Por que o link só abre ─────────────────────────────────────────────
 * Antivírus de e-mail corporativo abre links sozinhos. Se abrir já
 * confirmasse, um robô confirmaria por quem nunca pediu — e, com o e-mail de
 * outra pessoa, daria para ocupar vaga. O botão exige alguém no navegador
 * (e o CSRF prova que o clique veio da página).
 *
 * ─── Por que o token vai para a sessão ──────────────────────────────────
 * Na URL da página do tema ele vazaria para o analytics e, pelo `Referer`,
 * para qualquer recurso de terceiro da página. O `GET` guarda e redireciona;
 * o tema chama `registration($formId)` e os botões mandam só o id do
 * formulário. Um token por formulário (`_registration_tokens`), porque o
 * mesmo navegador pode abrir os links de dois eventos.
 *
 * A URL é fixa para sempre (vai na caixa de e-mail das pessoas): nem idioma,
 * nem página, nem id de formulário — só o token.
 */
final class RegistrationController
{
    /** Sessão: `formId => token em claro` dos links abertos neste navegador. */
    public const TOKENS_KEY = '_registration_tokens';

    /** Sessão: o flash do último `POST /registration`, lido por `registration_status()`. */
    public const STATUS_KEY = '_registration_status';

    /** As ações dos botões. Qualquer outra coisa é erro do tema. */
    private const ACTIONS = ['confirm', 'cancel'];

    /**
     * `status` de cada código (spec "Códigos"). O que não está aqui é erro.
     * `info` é "nada mudou, e está tudo bem": confirmar o que já estava
     * confirmado não é falha da pessoa (duplo clique, F5 do POST).
     */
    private const STATUS_OF = [
        'registration_confirmed' => 'success',
        'registration_cancelled' => 'success',
        'already_confirmed'      => 'info',
        'already_cancelled'      => 'info',
    ];

    /**
     * As duas rotas públicas. URLs fixas para sempre — o link fica na caixa
     * das pessoas —, então só tomam o que é delas: o GET exige o formato do
     * token (64 hex, `Registration::newToken()`), e uma página do site em
     * `/registration/obrigado` continua respondendo.
     */
    public static function registerRoutes(Router $router): void
    {
        $router->get('/registration/{token:[a-f0-9]{64}}', [self::class, 'open']);
        $router->post('/registration', [self::class, 'act']);
    }

    /**
     * `GET /registration/{token}`.
     *
     * 404 para token que não tem a forma de um (curto, maiúsculo, com barra —
     * recusado sem consultar), desconhecido, de inscrição no spam
     * (`Registration::findByToken()` não acha bloqueada), ou de formulário que
     * deixou de ter `registration` (spec "Convivência": as inscrições ficam no
     * banco, o link para de abrir). Cancelada abre normalmente: o tema mostra
     * "cancelada".
     *
     * O 404 é o do TEMA (`not_found_page`, o mesmo do FrontRouter), com
     * status 404: quem chega aqui é uma pessoa clicando no link do e-mail —
     * velho, girado, cortado pelo cliente de e-mail —, e ela precisa do site
     * em volta (menu, "voltar"), não da página crua do motor. Sem
     * `not_found_page`, o 404 genérico, como em qualquer URL do front.
     *
     * O redirect vai para a página no idioma DA INSCRIÇÃO (gravado no envio),
     * não no do link — que não tem idioma.
     */
    public function open(Request $request, array $params): Response
    {
        $app = App::instance();
        $token = (string) ($params['token'] ?? '');

        $r = Registration::findByToken($token);
        $reg = $r === null ? null : self::registrationConfig($r);
        if ($r === null || $reg === null) {
            return FrontRouter::renderNotFound($app->config);
        }

        $tokens = self::sessionTokens($app->session);
        $tokens[$r->formId] = $token;
        $app->session->put(self::TOKENS_KEY, $tokens);

        return Response::redirect(self::pageUrl($r, $reg, $request));
    }

    /**
     * `POST /registration` — `_csrf`, `form`, `action`.
     *
     * A ordem: CSRF (`session_expired`) → ação conhecida (senão 404: é o tema
     * que mandou errado, e um código "de visitante" esconderia o bug) → o
     * token da sessão para `form` (`registration_not_found` se não há, ou se
     * ele não acha mais a inscrição: sessão perdida, outro navegador, link
     * que girou) → o serviço, que decide sob o lock do formulário.
     *
     * Volta para o `Referer` do mesmo host (a página onde o botão estava);
     * sem ele, para a página da inscrição. Nunca para outro host.
     */
    public function act(Request $request, array $params): Response
    {
        $app = App::instance();
        $formId = (string) ($request->post['form'] ?? '');
        $reg = $formId === '' ? null : $app->config->formRegistration($formId);
        $back = $request->refererSameHost() ?? ($reg !== null && $reg['page'] !== null ? url($reg['page']) : base_path() . '/');

        if (!$app->session->verifyCsrf((string) ($request->post['_csrf'] ?? ''))) {
            return $this->respond($request, $back, 'session_expired');
        }

        $action = (string) ($request->post['action'] ?? '');
        if (!in_array($action, self::ACTIONS, true)) {
            return Response::notFound();
        }

        // A mesma resolução do helper `registration()`: o botão só age sobre
        // a inscrição que a página mostrou.
        $r = self::fromSession($formId);
        if ($r === null || $reg === null) {
            return $this->respond($request, $back, 'registration_not_found');
        }
        $token = self::sessionTokens($app->session)[$formId];
        // Com a inscrição em mãos, o fallback é a página no idioma dela —
        // o mesmo destino do link.
        $back = $request->refererSameHost() ?? self::pageUrl($r, $reg, $request);

        if ($action === 'confirm') {
            $result = RegistrationService::confirm($r, RegistrationService::BY_VISITOR, $token);
            return $this->respond($request, $back, $result['code'], $result['event']);
        }

        return $this->respond($request, $back, RegistrationService::cancel($r, RegistrationService::BY_VISITOR, $token));
    }

    /**
     * A inscrição que ESTE navegador abriu pelo link, para o formulário — ou
     * null (nenhum link aberto, token que girou, formulário sem
     * `registration`). Só lê a sessão: chamar numa página não cria sessão.
     */
    public static function fromSession(string $formId): ?Registration
    {
        $app = App::instance();
        $token = self::sessionTokens($app->session)[$formId] ?? null;
        if ($token === null) {
            return null;
        }
        $r = Registration::findByToken($token);
        if ($r === null || $r->formId !== $formId || self::registrationConfig($r) === null) {
            return null;
        }
        return $r;
    }

    /**
     * A mesma forma de resposta do `PublicFormController::respond()`, para o
     * tema tratar os dois do mesmo jeito: JSON (422 no erro, 200 no resto)
     * com `Accept: application/json`; senão flash + redirect.
     *
     * O evento de conversão segue as mesmas regras de "exatamente uma vez":
     * em JSON vai no corpo (ou na fila, se o tema pedir `_event=queue` porque
     * vai navegar); em redirect vai para a fila do `ClientEvents` e dispara
     * no `tracking_head()` da página. Nunca nos dois.
     *
     * @param array{name:string, data:array, snippet:?string}|null $event
     */
    private function respond(Request $request, string $back, string $code, ?array $event = null): Response
    {
        $payload = ['status' => self::STATUS_OF[$code] ?? 'error', 'code' => $code];
        $session = App::instance()->session;

        if ($request->wantsJson()) {
            if ($event !== null && ClientEvents::requestedQueue($request)) {
                ClientEvents::queue($session, $event['name'], $event['data'], $event['snippet'] ?? null);
            } elseif ($event !== null) {
                $payload['event'] = $event;
            }
            return Response::json($payload, $payload['status'] === 'error' ? 422 : 200);
        }

        if ($event !== null) {
            ClientEvents::queue($session, $event['name'], $event['data'], $event['snippet'] ?? null);
        }
        $session->put(self::STATUS_KEY, $payload);
        return Response::redirect($back);
    }

    /**
     * A página da inscrição: para onde o link do e-mail leva, e o retorno de
     * reserva dos botões.
     *
     * Formulário do site.json: `registration.page`, no idioma da inscrição.
     * Formulário criado no painel não tem página fixa — o mesmo formulário
     * pode estar em várias páginas do cliente —, então volta para a página de
     * onde a pessoa se inscreveu, gravada no `referer`: o caminho do campo
     * `_page` (`form_page_field()`), já validado no envio; ou o Referer do
     * mesmo site (`www.` e o host do APP_URL contam como o mesmo), só o
     * caminho, sem query nem fragmento. O caminho já vem com o prefixo de
     * idioma e de subdiretório. Sem isso, a home no idioma da inscrição.
     *
     * @param array{page:?string} $reg
     */
    private static function pageUrl(Registration $r, array $reg, Request $request): string
    {
        if ($reg['page'] !== null) {
            return url($reg['page'], $r->locale);
        }
        $referer = (string) $r->referer;
        // Gravado só como caminho: veio do campo `_page`, já validado.
        $stored = RegistrationService::pagePath($referer);
        if ($stored !== null) {
            return $stored;
        }
        $refHost = parse_url($referer, PHP_URL_HOST);
        // `www.site.com` e `site.com` são o mesmo site: quem se inscreveu num
        // e abre o link no outro (o do APP_URL) volta para a página igual.
        $norm = static fn(string $h): string => preg_replace('/^www\./', '', strtolower(preg_replace('/:\d+$/', '', $h) ?? $h)) ?? $h;
        $hosts = array_filter([
            (string) ($request->server['HTTP_HOST'] ?? ''),
            (string) parse_url((string) App::instance()->config->get('app.url', ''), PHP_URL_HOST),
        ], static fn(string $h): bool => $h !== '');
        $own = array_map($norm, $hosts);
        $path = RegistrationService::pagePath(parse_url($referer, PHP_URL_PATH));
        // `//host` e `/\host` o navegador lê como OUTRO host: o Referer
        // vem do visitante, e o link sai num e-mail legítimo do site.
        if (is_string($refHost) && $refHost !== '' && in_array($norm($refHost), $own, true) && $path !== null) {
            return $path;
        }
        return url('/', $r->locale);
    }

    /**
     * `registration` do formulário desta inscrição (com os padrões), ou null
     * se o formulário deixou de tê-lo.
     *
     * @return array{email_field:string,page:?string,confirm:bool,confirm_hours:int,emails:string,webhook:mixed}|null
     */
    private static function registrationConfig(Registration $r): ?array
    {
        return App::instance()->config->formRegistration($r->formId);
    }

    /**
     * O mapa da sessão, sem confiar na forma: só tokens string. (A chave pode
     * voltar int — o PHP converte um id de formulário numérico, `'2026'` —,
     * e a busca por `'2026'` acha do mesmo jeito.)
     *
     * @return array<int|string,string>
     */
    private static function sessionTokens(Session $session): array
    {
        $raw = $session->get(self::TOKENS_KEY);
        if (!is_array($raw)) {
            return [];
        }
        return array_filter($raw, 'is_string');
    }
}
