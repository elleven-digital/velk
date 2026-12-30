<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\App;
use Velk\FrontRouter;
use Velk\Models\Registration;
use Velk\Models\RegistrationSettings;
use Velk\Request;

/**
 * As regras da inscrição: o que um envio de formulário com `registration`
 * vira, e os efeitos de cada mudança de situação.
 *
 * Um formulário de inscrição grava SÓ em `registrations` — respostas,
 * rastreamento e situação na mesma linha (`Registration`). Nada em
 * `form_submissions`: os efeitos de lead recebem a própria inscrição, como
 * `Lead`.
 *
 * O `PublicFormController` continua dono de tudo o que vem antes de gravar
 * (CSRF, honeypot, Turnstile, validação) e da forma da resposta
 * (`respond()`); daqui sai só o payload. Os efeitos de "chegou um lead"
 * (e-mail à equipe, `webhook`, conversão) moram em `FormLeadEffects` — aqui
 * se decide QUANDO eles saem, que com confirmação é só na confirmação.
 *
 * ─── Por que a resposta não diz quem está inscrito ────────────────────────
 * Com `confirm: true`, novo, pendente, confirmado e o bot do honeypot recebem
 * o MESMO `check_email`. A diferença vai para a caixa de e-mail, que só o
 * dono do endereço lê. Responder diferente transformaria o formulário num
 * "este e-mail está inscrito?" para qualquer um. Com `confirm: false` a tela
 * revela (`already_registered`) — é a escolha de quem desliga a confirmação.
 */
final class RegistrationService
{
    /** No máximo um e-mail por inscrição a cada 5 minutos (spec, "Reenvio limitado"). */
    public const RESEND_INTERVAL = 300;

    /**
     * Limite por IP e formulário: 100 envios por 60 minutos.
     *
     * Folgado de propósito: o público de um evento costuma chegar atrás de
     * UM IP — o Wi-Fi do local no dia, o NAT da empresa que manda a equipe
     * inteira, a CGNAT da operadora móvel. Com 20/h, a vigésima primeira
     * pessoa do auditório era barrada. O teto continua cortando o disparador
     * de spam (um robô manda milhares), e honeypot e Turnstile seguem
     * recomendados.
     */
    public const RATE_WINDOW_MINUTES = 60;
    public const RATE_MAX = 100;

    /**
     * Limitador por IP. `fn(string $formId, string $ip): bool`, true = passa.
     * `null` = `RateLimiterService` (tabela `rate_limit_hits`). Os testes
     * trocam: o serviço padrão usa SQL do MySQL que o SQLite não tem.
     *
     * Existe porque, com confirmação, cada envio com e-mail novo faz o site
     * mandar um e-mail para um endereço qualquer; sem teto, o formulário vira
     * um disparador de spam com o domínio do cliente no remetente.
     */
    public static ?\Closure $rateLimiter = null;

    /**
     * Quem age numa confirmação ou cancelamento — o `by` do
     * `registration.webhook`. A coluna `cancelled_by` fala outra língua
     * (`self` | `admin`): a tradução acontece ao chamar o modelo.
     */
    public const BY_VISITOR = 'visitor';
    public const BY_ADMIN = 'admin';

    /** Teto da coluna `rate_limit_hits.bucket` (VARCHAR(64)). */
    private const BUCKET_MAX = 64;

    /**
     * Processa um envio JÁ validado de um formulário com `registration` e
     * devolve o payload que o `respond()` do controller recebe.
     *
     * A ordem é a da spec ("O fluxo do envio"):
     *
     *   1. limitador por IP;
     *   2. numa transação que trava o formulário (`registration_settings`):
     *      inscrições abertas? já existe inscrição ativa deste e-mail? — e
     *      grava a inscrição (com as respostas) ou decide o reenvio;
     *   3. depois do commit, os efeitos: e-mails, `registration.webhook` e,
     *      sem confirmação, os efeitos de lead.
     *
     * Efeito externo (e-mail, webhook) NUNCA roda dentro da transação: uma
     * transação que volta (corrida no índice único) não pode ter avisado
     * ninguém, e um SMTP lento não pode segurar o lock do formulário — que é o
     * lock de todo mundo tentando se inscrever no mesmo evento.
     *
     * @param array<string,mixed> $form   bloco do formulário no site.json
     * @param array<string,mixed> $reg    `Config::formRegistration()`
     * @param array<string,mixed> $values o que a validação aprovou
     * @param array<string,string> $params atribuição da visita (Params::fromSession)
     * @return array<string,mixed>
     */
    public static function submit(
        string $formId,
        array $form,
        array $reg,
        array $values,
        Request $request,
        array $params
    ): array {
        $app = App::instance();

        if (!self::passesRateLimit($formId, $request->ip())) {
            self::discardUploads($values);
            // `minutes` é a janela inteira, um teto honesto: o limitador
            // injetável responde só sim/não, então "tente daqui a N minutos"
            // exato não está disponível — e o tema precisa de um número.
            return [
                'status' => 'error',
                'code'   => 'rate_limited',
                'params' => ['minutes' => self::RATE_WINDOW_MINUTES],
            ];
        }

        $email = (string) ($values[$reg['email_field']] ?? '');
        $data = [
            'identity'  => Registration::identityKey($email),
            'email'     => $email,
            'locale'    => self::submitLocale($request),
            // Só registro na v1: a identidade continua sendo o e-mail, para a
            // mesma pessoa não ganhar duas inscrições por estar ou não logada.
            'member_id' => $app->memberAuth->member()?->id,
        ];

        // Uma segunda tentativa, e só uma, para a corrida no índice único:
        // dois envios do mesmo e-mail ao mesmo tempo, os dois sem ver a
        // inscrição do outro. O lock do formulário já serializa isso; o índice
        // é a última defesa. A exceção sai de dentro de `transaction()`, que
        // desfaz TUDO, e a nova tentativa decide de novo sob o lock: agora ela
        // enxerga a inscrição de quem ganhou e segue o caminho "já existe".
        // Nada de efeito externo rodou ainda, então repetir é seguro. Na
        // segunda colisão é outro problema (não corrida), e a exceção sobe.
        $attempt = static fn(): array => self::underSettingsLock(
            $formId,
            static fn(RegistrationSettings $settings): array => self::decide($formId, $reg, $values, $request, $params, $settings, $data)
        );
        try {
            $plan = $attempt();
        } catch (\PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
            $plan = $attempt();
        }

        if (!$plan['created']) {
            // Nenhuma inscrição gravada (fechado, já inscrito): o arquivo que
            // o `validate()` já guardou não pertence a linha nenhuma.
            self::discardUploads($values);
        }

        return self::afterCommit($formId, $form, $reg, $values, $params, $plan);
    }

    /**
     * `RegistrationSettings::forForm($formId)->state()` — o estado para os
     * helpers do tema e para quem decide.
     *
     * @return array{open:bool, code:?string, limit:?int, taken:int, remaining:?int, opens_at:?string, closes_at:?string}
     */
    public static function state(string $formId): array
    {
        return RegistrationSettings::forForm($formId)->state();
    }

    /**
     * Confirma uma inscrição pendente: o botão da página (`by` visitor) ou o
     * "confirmar à mão" do painel (`by` admin).
     *
     * Regras (spec "Regras"):
     *   - reserva válida SEMPRE confirma, mesmo esgotado ou encerrado: a vaga
     *     já era dela, e encerrar impede inscrição nova, não desfaz reserva;
     *   - sem reserva (vencida, ou nunca teve), confirma só com as inscrições
     *     abertas E vaga para os lugares dela; senão, o motivo (`code` do
     *     `state()`, ou `registration_full`);
     *   - já confirmada: `already_confirmed`; cancelada: `already_cancelled`.
     *     Esta guarda é obrigatória aqui: `Registration::confirm()` não olha a
     *     situação, e confirmar uma cancelada voltaria o `status` sem voltar o
     *     `active` (a pessoa ficaria confirmada e livre para outra inscrição).
     *
     * Efeitos, depois do commit. Com confirmação, é AQUI que "chegou um lead"
     * (spec "Efeitos"):
     *   - visitante: e-mail à equipe, `webhook` do formulário (com a chave
     *     `registration`), `registration.webhook`, `confirmed.php` (se o tema
     *     tiver) e o evento de conversão, que volta para o controller pôr no
     *     corpo ou na fila. A conversão usa a atribuição do PRIMEIRO toque
     *     (gravada na inscrição): a confirmação pode vir de outro aparelho, e
     *     a sessão de agora não sabe de onde a pessoa veio;
     *   - painel: os dois webhooks e o `confirmed.php` à pessoa (se o tema
     *     tiver), com link novo. Sem e-mail à equipe (foi a equipe que
     *     confirmou) e sem conversão (não há navegador da pessoa).
     *
     * `$plainToken` é o token em claro que a pessoa tem (o da sessão), e é a
     * autoridade: a inscrição é RELIDA por ele sob o lock. Se um reenvio pelo
     * formulário girou o link entre o clique e a vez desta transação, o token
     * velho não age mais (`registration_not_found`, o mesmo de quem perdeu a
     * sessão). É ele também que vai no `confirmed.php`, sem girar (spec
     * "Token"). `null` (painel): relida pelo id, e o `confirmed.php` leva um
     * token girado (o motor não guarda o em claro).
     *
     * @return array{code:string, event:?array}
     */
    public static function confirm(Registration $r, string $by, ?string $plainToken): array
    {
        self::assertBy($by);
        $formId = $r->formId;
        $reg = App::instance()->config->formRegistration($formId);
        if ($reg === null) {
            return ['code' => 'registration_not_found', 'event' => null];
        }

        $plan = self::underSettingsLock(
            $formId,
            static function (RegistrationSettings $settings) use ($r, $by, $plainToken, $reg): array {
                $fresh = self::reload($r, $plainToken);
                $plan = ['code' => 'registration_not_found', 'registration' => $fresh, 'mail' => null, 'token' => null];
                if ($fresh === null) {
                    return $plan;
                }

                $refused = self::confirmRefusal($fresh, $settings);
                if ($refused !== null) {
                    $plan['code'] = $refused;
                    return $plan;
                }

                $fresh->confirm();
                $plan['code'] = 'registration_confirmed';
                // `confirmed.php` (se o tema tiver) pelos DOIS caminhos: pelo
                // painel, a pessoa nem sabe que a vaga ficou garantida, e é
                // este e-mail que leva o link para ela cancelar. O painel não
                // tem o token em claro e gira (`tokenForEmail()`), carimbando
                // o envio dentro desta transação; sem o modelo nada sai e nada
                // gira — girar sem mandar mataria o único link dela.
                if (RegistrationMailer::hasTemplate($reg, 'confirmed')) {
                    $plan['mail'] = 'confirmed';
                    $plan['token'] = self::tokenForEmail($fresh, $plainToken);
                }
                return $plan;
            }
        );

        if ($plan['code'] !== 'registration_confirmed') {
            return ['code' => $plan['code'], 'event' => null];
        }

        $r = $plan['registration'];
        $form = self::formConfig($formId);
        // O lead é a própria inscrição: o que a pessoa escreveu ao se
        // inscrever está em `data`, gravado lá no envio.
        $values = $r->data;
        $event = null;

        // Mesma ordem do `submit()`: conversão montada primeiro (e-mail e
        // webhook não têm voto sobre ela), e-mails antes de webhooks (um HTTP
        // externo lento não atrasa o aviso às pessoas).
        if ($by === self::BY_VISITOR) {
            $event = FormLeadEffects::conversionEvent($formId, $r, $values);
            FormLeadEffects::notifyTeam($formId, $form, $r, $values);
        }
        if ($plan['mail'] !== null) {
            RegistrationMailer::send($r, $plan['mail'], (string) $plan['token'], $formId, $form, $reg);
        }
        FormLeadEffects::dispatchWebhook($formId, $form, $r, $values, 1, 1, [
            'registration' => $r->webhookArray(Registration::PENDING, $by),
        ]);
        self::dispatchRegistrationWebhook($formId, $form, $reg, $r, Registration::PENDING, $by);

        return ['code' => 'registration_confirmed', 'event' => $event];
    }

    /**
     * Cancela (pendente ou confirmada → cancelada): o botão da página (`by`
     * visitor) ou o painel (`by` admin). Libera a vaga E a identidade
     * (`active` NULL): a pessoa pode se inscrever de novo pelo formulário.
     * Não tem volta.
     *
     * Efeitos depois do commit: `cancelled.php` (se o tema tiver e
     * `$notifyPerson`) e `registration.webhook`. O `webhook` do formulário
     * não sai: ele é "chegou um lead", e cancelar não é lead.
     *
     * O link do `cancelled.php`: com `$plainToken` (a pessoa na página) vai o
     * mesmo token, sem girar. Sem ele (painel) o motor não tem o token em
     * claro e precisa girar — mas só quando um e-mail de fato sai: girar sem
     * mandar mataria o único link que a pessoa tem. `$notifyPerson = false`
     * (apagar, marcar como spam) não manda nada nem gira nada.
     *
     * `$plainToken` relê a inscrição sob o lock, como em `confirm()`.
     *
     * @return string `registration_cancelled`, `already_cancelled` ou `registration_not_found`
     */
    public static function cancel(Registration $r, string $by, ?string $plainToken, bool $notifyPerson = true): string
    {
        self::assertBy($by);
        $formId = $r->formId;
        $reg = App::instance()->config->formRegistration($formId);
        if ($reg === null) {
            return 'registration_not_found';
        }

        // Cancelar devolve uma vaga: sob o mesmo lock de quem a disputa.
        $plan = self::underSettingsLock(
            $formId,
            static function () use ($r, $by, $plainToken, $notifyPerson, $reg): array {
                $fresh = self::reload($r, $plainToken);
                $plan = ['code' => 'registration_not_found', 'registration' => $fresh, 'previous' => null, 'mail' => null, 'token' => null];
                if ($fresh === null) {
                    return $plan;
                }
                if ($fresh->status === Registration::CANCELLED) {
                    $plan['code'] = 'already_cancelled';
                    return $plan;
                }

                $plan['previous'] = $fresh->status;
                // A coluna fala `self` | `admin`; o webhook, `visitor` | `admin`.
                $fresh->cancel($by === self::BY_ADMIN ? 'admin' : 'self');
                $plan['code'] = 'registration_cancelled';
                if ($notifyPerson && RegistrationMailer::hasTemplate($reg, 'cancelled')) {
                    $plan['mail'] = 'cancelled';
                    $plan['token'] = self::tokenForEmail($fresh, $plainToken);
                }
                return $plan;
            }
        );

        if ($plan['code'] !== 'registration_cancelled') {
            return $plan['code'];
        }

        $r = $plan['registration'];
        $form = self::formConfig($formId);

        if ($plan['mail'] !== null) {
            RegistrationMailer::send($r, $plan['mail'], (string) $plan['token'], $formId, $form, $reg);
        }
        self::dispatchRegistrationWebhook($formId, $form, $reg, $r, $plan['previous'], $by);

        return 'registration_cancelled';
    }

    /**
     * "Reenviar e-mail" do painel: o link de confirmação para a pendente, o
     * "você já está inscrito" para a confirmada. Cancelada: nada.
     *
     * Gira o token sempre: o motor não guarda o token em claro, então
     * reenviar é mandar um link novo, e o anterior morre. Gira e carimba
     * `person_email_at` DENTRO da transação (`rotateTokenForEmail()`) e manda
     * depois do commit — a mesma regra do reenvio pelo formulário.
     *
     * Reserva da pendente, "como o reenvio pelo formulário": quem ainda a
     * segura renova sempre (a vaga já era dela); quem a perdeu só ganha outra
     * com as inscrições abertas e vaga para os lugares dela. Lá, encerrado, a
     * pendente nem chega a esse ponto; aqui o e-mail sai mesmo assim (a equipe
     * pediu), mas sem reserva nova — senão o reenvio do painel reabriria, para
     * esta pessoa, a porta que o encerramento fechou (reserva válida sempre
     * confirma). Sem reserva, a confirmação dependerá de vaga e abertura.
     *
     * Sem a janela de 300 s: ela existe para o formulário público não virar
     * disparador de e-mail; aqui é a equipe pedindo, um clique de cada vez.
     *
     * Sem confirmação os dois modelos são opcionais: sem o arquivo nada sai —
     * e nada gira, que girar sem mandar mataria o único link da pessoa.
     *
     * @return bool true = o e-mail saiu; false = nada a mandar, ou o envio
     *   falhou (o erro fica na inscrição, em `person_email_error`)
     */
    public static function resend(Registration $r): bool
    {
        $formId = $r->formId;
        $reg = App::instance()->config->formRegistration($formId);
        if ($reg === null) {
            return false;
        }

        $plan = self::underSettingsLock(
            $formId,
            static function (RegistrationSettings $settings) use ($r, $reg): ?array {
                $fresh = self::reload($r, null);
                $kind = $fresh === null ? null : self::resendKind($fresh, $reg);
                if ($kind === null) {
                    return null;
                }
                if ($kind === 'confirm'
                    && ($fresh->holdsSeat() || ($settings->state()['open'] && $settings->hasRoom($fresh->seats)))
                ) {
                    $fresh->renewHold((int) $reg['confirm_hours']);
                }
                return ['registration' => $fresh, 'kind' => $kind, 'token' => $fresh->rotateTokenForEmail()];
            }
        );
        if ($plan === null) {
            return false;
        }

        $r = $plan['registration'];
        return RegistrationMailer::send($r, $plan['kind'], $plan['token'], $formId, self::formConfig($formId), $reg);
    }

    /**
     * O que o "reenviar e-mail" mandaria para `$r` agora: `confirm` (pendente),
     * `already` (confirmada) ou null (nada — cancelada, ou sem modelo).
     *
     * Um lugar só para o `resend()` decidir e para o painel decidir se MOSTRA
     * o botão: sem confirmação os dois modelos são opcionais, e a confirmada
     * sem `already.php` não tem o que receber — o botão só levaria a um flash
     * de erro. Com confirmação o modelo é obrigatório, e o botão fica mesmo
     * sem o arquivo: a tentativa vira falha registrada na inscrição, à vista,
     * que é como o painel conta que o tema está quebrado.
     *
     * @param array<string,mixed> $reg `Config::formRegistration()`
     */
    public static function resendKind(Registration $r, array $reg): ?string
    {
        // Bloqueada (spam) não tem a quem escrever: o "reenviar" é o primeiro
        // link de quem saiu do spam, e só depois de sair.
        if ($r->status === Registration::CANCELLED || $r->blockedBy !== null) {
            return null;
        }
        $kind = $r->status === Registration::PENDING ? 'confirm' : 'already';
        if (!$reg['confirm'] && !RegistrationMailer::hasTemplate($reg, $kind)) {
            return null;
        }
        return $kind;
    }

    /**
     * Por que uma inscrição continua no spam depois do "não é spam" — os
     * valores que `recoverFromSpam()` devolve, para o painel dizer o motivo:
     *
     *   - `RECOVER_INVALID_EMAIL`: o e-mail gravado não é um e-mail (o spam é
     *     guardado como chegou, sem validação, e não há identidade sem e-mail);
     *   - `RECOVER_DUPLICATE`: a pessoa já tem outra inscrição ativa neste
     *     formulário (a dela continua sendo a que vale; duas ativas da mesma
     *     pessoa o banco nem aceita);
     *   - `RECOVER_NO_REGISTRATION`: o formulário deixou de ter
     *     `registration` — não há `email_field` para saber quem é a pessoa.
     */
    public const RECOVER_INVALID_EMAIL = 'invalid_email';
    public const RECOVER_DUPLICATE = 'duplicate';
    public const RECOVER_NO_REGISTRATION = 'no_registration';

    /**
     * "Não é spam" de uma inscrição bloqueada: volta para a lista como
     * PENDENTE, SEM reserva (`hold_until` NULL) e sem e-mail — ou não volta,
     * e o motivo é devolvido.
     *
     * Sem reserva porque ninguém pediu vaga agora: ela tomaria vaga escondido
     * de quem está tentando se inscrever, por alguém que nem sabe que foi
     * recuperado. Sem e-mail e sem webhook porque recuperar não dispara nada
     * (como o "não é spam" de sempre: um aviso semanas depois do envio
     * confunde mais do que ajuda). A equipe decide o passo seguinte:
     * "reenviar e-mail" manda o primeiro link e começa a reserva; "confirmar
     * à mão" passa pela checagem de vaga. O `registration.webhook` desta
     * inscrição sai na primeira mudança de situação (confirmar ou cancelar),
     * com `previous_status` pending.
     *
     * A identidade sai de `data[email_field]` (o que a pessoa digitou), não da
     * coluna `email`: o spam do antispam grava o e-mail sem validar, ou vazio
     * (ver `recordBlocked()`). Conferir o e-mail e procurar outra ativa
     * acontecem sob o lock do formulário, como toda mudança que mexe em quem
     * está inscrito; o índice único continua sendo a última defesa.
     *
     * O link não volta: quem foi marcada pelo painel teve o token girado no
     * `markSpam()`, e a do antispam nunca teve link. O primeiro link de
     * quem sai do spam é o do "reenviar", que gira de novo.
     *
     * @return ?string null = voltou para a lista (ou nem estava no spam); senão
     *   um `RECOVER_*`, e a inscrição CONTINUA no spam
     */
    public static function recoverFromSpam(Registration $r): ?string
    {
        if ($r->blockedBy === null) {
            return null;
        }
        $reg = App::instance()->config->formRegistration($r->formId);
        if ($reg === null) {
            return self::RECOVER_NO_REGISTRATION;
        }

        $raw = $r->data[$reg['email_field']] ?? '';
        $email = is_string($raw) ? trim($raw) : '';
        if (strlen($email) > Registration::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::RECOVER_INVALID_EMAIL;
        }

        return self::underSettingsLock(
            $r->formId,
            static function () use ($r, $email): ?string {
                $fresh = Registration::find($r->id);
                if ($fresh === null || $fresh->blockedBy === null) {
                    return null;
                }
                if (Registration::findActive($fresh->formId, Registration::identityKey($email)) !== null) {
                    return self::RECOVER_DUPLICATE;
                }
                $fresh->markNotSpam($email);
                return null;
            }
        );
    }

    /**
     * "Marcar como spam" pelo painel: cancela em silêncio a inscrição ativa,
     * mata o link e bloqueia (`blocked_by = 'manual'`).
     *
     * O cancelamento é o do painel (`cancelled_by` admin, a vaga e a
     * identidade voltam, `registration.webhook` com `cancelled` — a
     * integração precisa saber que a vaga foi liberada), mas sem e-mail à
     * pessoa: "sua inscrição foi cancelada" para um bot não ajuda ninguém.
     * Antes de bloquear: se o cancelamento lançar, a inscrição fica como
     * estava, e não um spam segurando vaga.
     *
     * O token gira (e o novo não vai a lugar nenhum): o link que já estava na
     * caixa de quem foi marcado deixa de abrir — se a inscrição voltar do
     * spam, voltaria a funcionar um link que a equipe já tinha condenado.
     * Mesma regra do `FormSubmission::markSpam()`, que mata o `step_token`.
     *
     * Já bloqueada: nada.
     */
    public static function markSpam(Registration $r): void
    {
        if ($r->blockedBy !== null) {
            return;
        }
        if ($r->status !== Registration::CANCELLED) {
            self::cancel($r, self::BY_ADMIN, null, false);
        }
        $fresh = Registration::find($r->id);
        if ($fresh === null) {
            return;
        }
        $fresh->rotateToken();
        $fresh->markSpam();
    }

    /**
     * "Apagar" pelo painel: a inscrição ATIVA conta antes como cancelamento
     * pelo painel (`registration.webhook` com `cancelled`, sem e-mail à
     * pessoa — ver `markSpam()`), e então a linha sai com os arquivos.
     * Cancelada ou bloqueada: só apaga (nada mudou de situação).
     */
    public static function delete(Registration $r): void
    {
        if ($r->isActive()) {
            self::cancel($r, self::BY_ADMIN, null, false);
        }
        (Registration::find($r->id) ?? $r)->deleteWithFiles();
    }

    /**
     * Grava o spam de um formulário com `registration` e `keep_spam`: o que o
     * honeypot ou o Turnstile reprovou vira uma inscrição BLOQUEADA, com as
     * respostas como chegaram (`$values`, os `spamValues()` do controller) e
     * o rastreamento — o `FormSubmission` bloqueado do formulário de mensagem,
     * na tabela da inscrição.
     *
     * Bloqueada: pendente, `active` NULL (não segura a identidade), sem
     * reserva (não ocupa vaga) e com um token aleatório que nunca vai para
     * e-mail nenhum (a coluna o exige). Nem e-mail, nem webhook, nem
     * conversão — como o spam de sempre.
     *
     * O e-mail vai como veio, aparado, e só se couber na coluna: o spam não é
     * validado (um falso positivo recuperado precisa mostrar o e-mail torto
     * que a pessoa digitou), mas um texto de 2000 caracteres estouraria o
     * VARCHAR(255) no MySQL estrito. Sem e-mail (ou grande demais), string
     * vazia — a linha bloqueada não entra no índice único porque `active` é
     * NULL. O "não é spam" recalcula a identidade a partir de `data`.
     *
     * Lança como qualquer INSERT: quem chama (`PublicFormController::recordSpam()`)
     * engole e loga, porque gravar spam nunca pode quebrar a resposta.
     *
     * @param array<string,mixed> $reg    `Config::formRegistration()`
     * @param array<string,mixed> $values os valores como o visitante mandou
     * @param array<string,string> $params atribuição da visita
     */
    public static function recordBlocked(
        string $formId,
        array $reg,
        array $values,
        Request $request,
        array $params,
        string $blockedBy
    ): Registration {
        $raw = $values[$reg['email_field']] ?? '';
        $email = is_string($raw) ? trim($raw) : '';
        if (mb_strlen($email) > Registration::EMAIL_MAX) {
            $email = '';
        }

        return Registration::create([
            'form_id'    => $formId,
            'blocked_by' => $blockedBy,
            'data'       => $values,
            'email'      => $email,
            'member_id'  => App::instance()->memberAuth->member()?->id,
            'status'     => Registration::PENDING,
            'locale'     => self::submitLocale($request),
            'token'      => Registration::newToken(),
            'ip'         => $request->ip(),
            'user_agent' => $request->userAgent(),
            'referer'    => self::submitReferer($request),
            'params'     => $params,
        ]);
    }

    /**
     * O número de um formulário com `registration` na lista de formulários e
     * no menu lateral: inscrições CONFIRMADAS. Pendente ainda não é ninguém no
     * evento, e cancelada já não é.
     */
    public static function confirmedCount(string $formId): int
    {
        $db = App::instance()->db;
        $counts = $db->remember('registration_counts', static fn(): array => array_column($db->fetchAll(
            'SELECT form_id, COUNT(*) AS n FROM registrations WHERE status = ? AND blocked_by IS NULL GROUP BY form_id',
            [Registration::CONFIRMED]
        ), 'n', 'form_id'));
        return (int) ($counts[$formId] ?? 0);
    }

    /**
     * Grava o bloco "Inscrições" do painel. Tudo ou nada: com um campo
     * recusado nada é gravado (nem os outros campos do mesmo envio), e a
     * resposta diz o motivo.
     *
     *   - Vagas: `limited` desmarcado = sem limite (`capacity` NULL), e o
     *     número que vier é ignorado; marcado, `capacity` precisa ser um
     *     inteiro ≥ 1. Baixar abaixo do ocupado não cancela ninguém, só fecha.
     *   - Período, `mode`:
     *     - `manual` (padrão, e qualquer valor fora dos dois): sem datas — as
     *       que existiam são apagadas — e `open` marcado = aberto; desmarcado
     *       = fechado (`closed`).
     *     - `auto`: `opens_at`/`closes_at` do `<input type="datetime-local">`
     *       (`2026-12-01T23:59` vira `2026-12-01 23:59:00`, no fuso do site;
     *       segundos caem, o encerramento vale até o FIM do minuto — ver
     *       `RegistrationSettings::state()`). Pelo menos uma das duas; com as
     *       duas, o início antes do fim. `paused` marcado = fechado enquanto
     *       marcado, mesmo dentro do período.
     *
     *   O modo não é guardado: automático é ter data
     *   (`RegistrationSettings::isScheduled()`). Por isso o automático sem data
     *   nenhuma é recusado em vez de gravado — reabriria como manual.
     *
     * Sem o lock do formulário: é um UPDATE da linha que o envio trava, então
     * espera a vez como qualquer um, e o envio seguinte relê a operação depois
     * do próprio lock. `ensureExists()` antes, para o `save()` nunca cair no INSERT que
     * colidiria com o de um envio simultâneo.
     *
     * @param array<string,mixed> $input o POST do bloco
     * @return ?string null = gravado; senão o motivo: `capacity`, `opens_at`,
     *   `closes_at` (data inválida), `period` (automático sem data) ou
     *   `period_order` (início não é antes do fim)
     */
    public static function saveOperation(string $formId, array $input): ?string
    {
        $capacity = null;
        if (!empty($input['limited'])) {
            $capacity = self::panelSeats($input['capacity'] ?? '');
            if (!is_int($capacity) || $capacity < 1) {
                return 'capacity';
            }
        }

        if (($input['mode'] ?? '') === 'auto') {
            $opensAt = self::panelDateTime($input['opens_at'] ?? '');
            if ($opensAt === false) {
                return 'opens_at';
            }
            $closesAt = self::panelDateTime($input['closes_at'] ?? '');
            if ($closesAt === false) {
                return 'closes_at';
            }
            if ($opensAt === null && $closesAt === null) {
                return 'period';
            }
            // Mesmo minuto também é recusado: "abre 10:00, encerra 10:00"
            // deixaria aberto um minuto só, o que é erro de digitação.
            if ($opensAt !== null && $closesAt !== null && $opensAt >= $closesAt) {
                return 'period_order';
            }
            $closed = !empty($input['paused']);
        } else {
            $opensAt = null;
            $closesAt = null;
            $closed = empty($input['open']);
        }

        $settings = RegistrationSettings::forForm($formId);
        $settings->ensureExists();
        $settings->capacity = $capacity;
        $settings->opensAt = $opensAt;
        $settings->closesAt = $closesAt;
        $settings->closed = $closed;
        $settings->save();
        return null;
    }

    /**
     * `registration.webhook`: chamado a cada mudança de situação (criação,
     * confirmação, cancelamento), por qualquer caminho — envio, link, painel.
     *
     * Mesma assinatura do `webhook` de formulário, para uma função servir aos
     * dois: `fn(string $formId, array $values, array $context)`. `$values` são
     * as respostas GRAVADAS na inscrição (o que a pessoa escreveu ao se
     * inscrever, não um reenvio); `$context` é o de sempre (`webhookContext`,
     * com `submission_id` null — não há envio) mais `registration` — nunca o
     * token. Falha ou função ausente: log, como o `webhook` de hoje
     * (WebhookDispatcher).
     *
     * `$form` vem na assinatura para as chamadas da confirmação e do painel
     * ficarem iguais às de `FormLeadEffects`; o conteúdo não depende dele.
     *
     * @param array<string,mixed> $form
     * @param array<string,mixed> $reg `Config::formRegistration()`
     */
    public static function dispatchRegistrationWebhook(
        string $formId,
        array $form,
        array $reg,
        Registration $r,
        ?string $previousStatus,
        string $by
    ): void {
        $webhook = $reg['webhook'] ?? null;
        if ($webhook === null || $webhook === '' || $webhook === []) {
            return;
        }

        // Etapa 1 de 1, completa: `registration` não convive com `steps`.
        $context = FormLeadEffects::webhookContext($r, 1, 1, true);
        $context['registration'] = $r->webhookArray($previousStatus, $by);

        WebhookDispatcher::dispatch($webhook, "Velk registration webhook form={$formId}", [$formId, $r->data, $context]);
    }

    /**
     * O sucesso de um formulário com `registration` — o do envio real E o do
     * honeypot (`PublicFormController::successPayload()` delega para cá).
     *
     * Um método só, pelo mesmo motivo do `successPayload()` do controller: as
     * respostas precisam ser byte a byte iguais, senão comparar as duas
     * entrega a armadilha. `message` segue a regra de lá — `success_message`
     * do site.json por `t()`, e nenhum texto do engine quando ausente.
     *
     * @param array<string,mixed> $form
     * @param array<string,mixed> $reg
     * @return array{status:string, code:string, message?:string}
     */
    public static function successPayload(array $form, array $reg): array
    {
        $payload = ['status' => 'success', 'code' => $reg['confirm'] ? 'check_email' : 'registration_confirmed'];
        $message = $form['success_message'] ?? null;
        if (is_string($message) && $message !== '') {
            $payload['message'] = t($message);
        }
        return $payload;
    }

    /**
     * O miolo da transação: decide e grava, sem nenhum efeito externo.
     *
     * Devolve o "plano" do que sai depois do commit:
     *   - `code`: código de erro da resposta, ou null (sucesso);
     *   - `registration`: a inscrição envolvida (a criada agora, ou a que
     *     já existia);
     *   - `created`: a inscrição nasceu agora (é o que decide se o arquivo
     *     do `validate()` fica e se os efeitos de criação saem);
     *   - `mail`/`token`: o e-mail à pessoa e o token em claro do link.
     *
     * Roda dentro de `underSettingsLock()`: toda leitura de `registrations`
     * acontece DEPOIS do lock, e `$settings` já é a operação relida sob ele —
     * limite e datas como estão AGORA, não como estavam antes de esperar a
     * vez.
     *
     * @param array{identity:string, email:string, locale:string, member_id:?int} $data
     * @return array{code:?string, registration:?Registration, created:bool, mail:?string, token:?string}
     */
    private static function decide(
        string $formId,
        array $reg,
        array $values,
        Request $request,
        array $params,
        RegistrationSettings $settings,
        array $data
    ): array {
        $state = $settings->state();
        $existing = Registration::findActive($formId, $data['identity']);

        $plan = ['code' => null, 'registration' => $existing, 'created' => false, 'mail' => null, 'token' => null];

        // 1. Fechado (antes da abertura, encerrado, esgotado): o mesmo código
        //    para todo mundo e nada gravado. Em silêncio, cada uma recebe o
        //    link de volta quando ele ainda serve para alguma coisa:
        //    - a confirmada, o `already` — é como quem perdeu o e-mail
        //      recupera o link para CANCELAR justamente quando a vaga está
        //      disputada;
        //    - a pendente com a reserva VALENDO, o `confirm` — a vaga é dela
        //      (reserva válida sempre confirma, mesmo esgotado ou encerrado),
        //      e sem o link ela não teria como usá-la. A reserva não é
        //      renovada: encerrar não desfaz a reserva, mas também não a
        //      estende — senão um envio a cada 5 minutos seguraria a vaga
        //      para sempre depois do encerramento. Com `confirm: false` nada
        //      sai, como no 2b (lá o `confirm.php` é opcional);
        //    - a pendente sem reserva (vencida, ou "não é spam"), nada:
        //      confirmar agora dependeria de vaga e abertura, que não há.
        //    A janela de 300 s vale para todas: a tela é a mesma, e o
        //    formulário não vira disparador de e-mail.
        if (!$state['open']) {
            $plan['code'] = $state['code'];
            if ($existing === null || !self::mayEmail($existing)) {
                return $plan;
            }
            if ($existing->status === Registration::CONFIRMED && self::sendsAlready($reg)) {
                $plan['mail'] = 'already';
                $plan['token'] = $existing->rotateTokenForEmail();
            } elseif ($existing->holdsSeat() && $reg['confirm']) {
                $plan['mail'] = 'confirm';
                $plan['token'] = $existing->rotateTokenForEmail();
            }
            return $plan;
        }

        // 2a. Ninguém com este e-mail: grava a inscrição — as respostas e o
        //     rastreamento (os mesmos campos que um envio de mensagem grava)
        //     na mesma linha da situação. Nada em `form_submissions`.
        if ($existing === null) {
            // O token nasce aqui e vai no e-mail desta inscrição: em claro
            // ele só existe neste request.
            $token = Registration::newToken();
            // Sem confirmação, o único e-mail é o `confirmed.php`, opcional:
            // sem o modelo não há e-mail, e então nada a carimbar.
            $mail = $reg['confirm'] ? 'confirm' : (RegistrationMailer::hasTemplate($reg, 'confirmed') ? 'confirmed' : null);
            $plan['registration'] = Registration::create([
                'form_id'         => $formId,
                'data'            => $values,
                'email'           => $data['email'],
                'member_id'       => $data['member_id'],
                'status'          => $reg['confirm'] ? Registration::PENDING : Registration::CONFIRMED,
                'locale'          => $data['locale'],
                'hold_until'      => $reg['confirm'] ? self::holdUntil((int) $reg['confirm_hours']) : null,
                'token'           => $token,
                // Carimbado já na criação, dentro da transação: o limite de
                // reenvio vale desde o primeiro e-mail, inclusive para um
                // segundo envio que chegue antes de este e-mail sair.
                'person_email_at' => $mail !== null ? Registration::now() : null,
                'ip'              => $request->ip(),
                'user_agent'      => $request->userAgent(),
                'referer'         => self::submitReferer($request),
                'params'          => $params,
            ]);
            $plan['created'] = true;
            $plan['mail'] = $mail;
            $plan['token'] = $token;
            return $plan;
        }

        // Dentro dos 5 minutos do último e-mail: nada sai e nada muda (nem a
        // reserva, nem o token — o link de minutos atrás continua valendo).
        $mayEmail = self::mayEmail($existing);

        // 2b. Já inscrito, sem confirmação: a tela diz (`already_registered`).
        //     A confirmada recebe o `already.php` se o tema o tiver (sem
        //     confirmação ele é opcional). A pendente — que só existe aqui se
        //     o `confirm` foi desligado depois — não recebe nada: o
        //     `confirm.php` também é opcional nesse modo.
        if (!$reg['confirm']) {
            $plan['code'] = 'already_registered';
            if ($existing->status === Registration::CONFIRMED && $mayEmail && self::sendsAlready($reg)) {
                $plan['mail'] = 'already';
                $plan['token'] = $existing->rotateTokenForEmail();
            }
            return $plan;
        }

        if (!$mayEmail) {
            return $plan;
        }

        // 2c. Pendente: link novo e reserva renovada. O motor não guarda o
        //     token em claro, então reenviar é girar (e carimbar o envio, na
        //     mesma escrita — ver `rotateTokenForEmail()`). Os dados da
        //     inscrição não mudam: nada do que veio neste envio é gravado.
        //     Reserva: quem ainda a segura renova sempre (a vaga já era
        //     dela); quem a perdeu só ganha outra se houver vaga.
        if ($existing->status === Registration::PENDING) {
            if ($existing->holdsSeat() || $settings->hasRoom($existing->seats)) {
                $existing->renewHold((int) $reg['confirm_hours']);
            }
            $plan['mail'] = 'confirm';
            $plan['token'] = $existing->rotateTokenForEmail();
            return $plan;
        }

        // 2d. Confirmada: "você já está inscrito", com o link (girado).
        $plan['mail'] = 'already';
        $plan['token'] = $existing->rotateTokenForEmail();
        return $plan;
    }

    /**
     * Manda o `already.php`? Com confirmação ele é obrigatório: sai sempre (se
     * faltar, o mailer registra a falha no painel). Sem confirmação é
     * opcional: só com o modelo no tema — e a pergunta vem ANTES de girar o
     * token, para não matar o link de quem não vai receber outro.
     *
     * @param array<string,mixed> $reg
     */
    private static function sendsAlready(array $reg): bool
    {
        return $reg['confirm'] || RegistrationMailer::hasTemplate($reg, 'already');
    }

    /**
     * Os efeitos, depois do commit, e o payload.
     *
     * Ordem: e-mails antes de webhooks, a mesma regra do `submit()` de hoje —
     * uma chamada HTTP externa lenta não pode atrasar o aviso às pessoas.
     *
     * @param array{code:?string, registration:?Registration, created:bool, mail:?string, token:?string} $plan
     * @return array<string,mixed>
     */
    private static function afterCommit(
        string $formId,
        array $form,
        array $reg,
        array $values,
        array $params,
        array $plan
    ): array {
        $r = $plan['registration'];
        $created = $plan['created'];

        if ($created && !$reg['confirm']) {
            // Sem confirmação, inscrever É o lead: os efeitos de hoje saem
            // agora, na ordem do `submit()` (conversão montada primeiro, para
            // e-mail e webhook não terem voto sobre ela). O lead é a própria
            // inscrição; a conversão usa os params da sessão, como o envio de
            // um formulário de mensagem.
            $event = FormLeadEffects::conversionEvent($formId, $r, $values, $params);
            FormLeadEffects::notifyTeam($formId, $form, $r, $values);
            if ($plan['mail'] !== null) {
                RegistrationMailer::send($r, $plan['mail'], (string) $plan['token'], $formId, $form, $reg);
            }
            FormLeadEffects::dispatchWebhook($formId, $form, $r, $values, 1, 1, [
                'registration' => $r->webhookArray(null, self::BY_VISITOR),
            ]);
            self::dispatchRegistrationWebhook($formId, $form, $reg, $r, null, self::BY_VISITOR);

            return self::successPayload($form, $reg) + ['event' => $event];
        }

        if ($plan['mail'] !== null && $r !== null) {
            // O modelo recebe as respostas GRAVADAS na inscrição (`$r->data`),
            // nunca as deste envio: no reenvio, quem digita o e-mail de outra
            // pessoa não escolhe o que aparece no e-mail que ela recebe.
            RegistrationMailer::send($r, $plan['mail'], (string) $plan['token'], $formId, $form, $reg);
        }

        if ($created) {
            self::dispatchRegistrationWebhook($formId, $form, $reg, $r, null, self::BY_VISITOR);
        }

        if ($plan['code'] !== null) {
            return ['status' => 'error', 'code' => $plan['code']];
        }
        return self::successPayload($form, $reg);
    }

    /** Fora da janela de reenvio? (Nunca mandou nada: sim.) */
    private static function mayEmail(Registration $r): bool
    {
        if ($r->personEmailAt === null) {
            return true;
        }
        $elapsed = strtotime(Registration::now()) - strtotime($r->personEmailAt);
        return $elapsed >= self::RESEND_INTERVAL;
    }

    /**
     * O idioma em que a pessoa se inscreveu — o dos e-mails e o da página
     * para onde o link leva.
     *
     * Sai do prefixo de idioma do Referer do MESMO host (a página onde o
     * formulário estava), validado contra os idiomas disponíveis; sem prefixo
     * válido, o padrão. Não do `i18n->current()`: o `POST /forms/{id}` é uma
     * rota fixa, fora do FrontRouter, que é quem lê o prefixo da URL — ali o
     * idioma do request seria sempre o padrão (ou o `?lang=` de prévia), e a
     * pessoa que se inscreveu em `/en/workshop` receberia tudo em português.
     *
     * Referer de outro host não conta (`refererSameHost()`): é o visitante
     * quem o manda, e de fora ele não diz nada sobre o site. O pior que um
     * Referer forjado do mesmo host faz é escolher um idioma que o site TEM.
     */
    private static function submitLocale(Request $request): string
    {
        $app = App::instance();
        $default = $app->config->defaultLanguage();
        if (!$app->config->isI18nEnabled()) {
            return $default;
        }
        // A página do formulário (`_page`) vale mais que o Referer: é ela que
        // diz em que idioma a pessoa estava, mesmo sem Referer.
        $path = self::pagePath($request->post['_page'] ?? null);
        if ($path === null) {
            $referer = $request->refererSameHost();
            $path = $referer !== null ? parse_url($referer, PHP_URL_PATH) : null;
        }
        if (!is_string($path)) {
            return $default;
        }

        $found = FrontRouter::detectLanguagePrefix(Request::stripBasePath($path, $app->basePath));
        return $found !== null && $app->i18n->isAvailable($found['language']) ? $found['language'] : $default;
    }

    /**
     * O que a inscrição grava como `referer`: a página do formulário quando o
     * tema manda o campo `_page` (`form_page_field()`), senão o cabeçalho.
     *
     * É dele que sai a volta do link de confirmação num formulário de
     * template (`RegistrationController::pageUrl()`). O cabeçalho falha
     * calado — extensão de privacidade, proxy, `Referrer-Policy` só com a
     * origem —, e aí o link cairia na home, que não tem o botão de confirmar.
     */
    private static function submitReferer(Request $request): ?string
    {
        $page = self::pagePath($request->post['_page'] ?? null);
        if ($page !== null) {
            return $page;
        }
        $header = $request->server['HTTP_REFERER'] ?? null;
        return is_string($header) && $header !== '' ? $header : null;
    }

    /**
     * Um caminho do próprio site, vindo do visitante: começa com uma barra
     * só (`//host` e `/\host` o navegador lê como outro host), sem query nem
     * fragmento, sem caractere de controle, UTF-8 válido, até 500 bytes, e
     * fora de `/registration/`. Qualquer outra coisa é null.
     */
    public static function pagePath(mixed $raw): ?string
    {
        // 500: o tamanho da coluna `referer`; acima disso o corte na gravação
        // partiria o caminho no meio.
        if (!is_string($raw) || $raw === '' || strlen($raw) > 500 || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        if ($raw[0] !== '/' || preg_match('#^/[/\\\\]#', $raw) === 1 || preg_match('/[\x00-\x1f\x7f?#]/', $raw) === 1) {
            return null;
        }
        // Nunca outro link de inscrição: o redirecionamento abriria aquele
        // token na sessão de quem clicou, no lugar do dele.
        $app = App::instance();
        if (str_starts_with(Request::stripBasePath($raw, $app->basePath), '/registration/')) {
            return null;
        }
        return $raw;
    }

    /** Fim da reserva: `$hours` horas a partir de agora (mesma conta de `renewHold()`). */
    private static function holdUntil(int $hours): string
    {
        return date('Y-m-d H:i:s', strtotime(Registration::now() . " +{$hours} hours"));
    }

    /** @return array<string,mixed> o bloco do formulário no site.json */
    private static function formConfig(string $formId): array
    {
        $forms = (array) App::instance()->config->site('forms', []);
        return (array) ($forms[$formId] ?? []);
    }

    /**
     * Relê a inscrição DEPOIS do lock: a situação que vale é a de agora, não
     * a de antes de esperar a vez. Com o token em claro, relê por ele — e ele
     * precisa ainda ser desta inscrição (ver `confirm()`).
     *
     * Bloqueada (spam) relê como null: confirmar, cancelar e reenviar não
     * agem sobre o que está no spam — a equipe tira do spam antes. (Quem
     * mexe na bloqueada, `recoverFromSpam()`, relê pelo id por conta própria.)
     */
    private static function reload(Registration $r, ?string $plainToken): ?Registration
    {
        $fresh = $plainToken !== null ? Registration::findByToken($plainToken) : Registration::find($r->id);
        return $fresh !== null && $fresh->id === $r->id && $fresh->blockedBy === null ? $fresh : null;
    }

    /**
     * Por que esta inscrição não pode ser confirmada agora (null = pode).
     * Chamado sob o lock, com a operação relida por `underSettingsLock()`:
     * limite e datas como estão quando chega a vez.
     */
    private static function confirmRefusal(Registration $r, RegistrationSettings $settings): ?string
    {
        if ($r->status === Registration::CANCELLED) {
            return 'already_cancelled';
        }
        if ($r->status === Registration::CONFIRMED) {
            return 'already_confirmed';
        }
        // A vaga já era dela: nem esgotar nem encerrar desfaz a reserva.
        if ($r->holdsSeat()) {
            return null;
        }

        $state = $settings->state();
        if (!$state['open']) {
            return (string) $state['code'];
        }
        // `open` já diz "há vaga"; os lugares DESTA inscrição precisam caber
        // (hoje sempre 1, mas a conta é de lugares desde a v1).
        return $settings->hasRoom($r->seats) ? null : 'registration_full';
    }

    /**
     * O contrato do lock do formulário, num lugar só (ver `RegistrationSettings`):
     *
     *   1. `ensureExists()` ANTES da transação, em autocommit — um INSERT que
     *      colide dentro dela toma lock compartilhado e duas transações assim
     *      se travam;
     *   2. `lock()` como PRIMEIRO comando dentro dela — no MySQL, o snapshot
     *      do REPEATABLE READ nasce na primeira leitura, e ele precisa nascer
     *      com a vaga já disputada;
     *   3. a operação relida DEPOIS do lock e entregue a `$work`: limite e
     *      datas valem como estão quando chega a vez, não como estavam antes
     *      de esperar.
     *
     * Toda mudança que mexe em vaga ou em quem está inscrito passa por aqui —
     * envio, confirmação, cancelamento, reenvio e a volta do spam —, pelo
     * visitante ou pelo painel. `$work` relê a inscrição que vai mudar (ela
     * também pode ter mudado enquanto esperava) e não tem efeito externo
     * nenhum: e-mail e webhook saem depois do commit, por quem chamou.
     *
     * @template T
     * @param \Closure(RegistrationSettings): T $work
     * @return T
     */
    private static function underSettingsLock(string $formId, \Closure $work): mixed
    {
        $settings = RegistrationSettings::forForm($formId);
        $settings->ensureExists();

        return App::instance()->db->transaction(static function () use ($formId, $settings, $work): mixed {
            $settings->lock();
            return $work(RegistrationSettings::forForm($formId));
        });
    }

    /**
     * O token do link do e-mail que vai sair, com a janela de reenvio
     * carimbada DENTRO da transação (ver `Registration::rotateTokenForEmail()`).
     * Com o token em claro em mãos, ele mesmo, sem girar; sem, gira.
     */
    private static function tokenForEmail(Registration $r, ?string $plainToken): string
    {
        if ($plainToken !== null) {
            $r->stampEmail();
            return $plainToken;
        }
        return $r->rotateTokenForEmail();
    }

    /**
     * Vagas, como o painel as manda: null = sem limite; false = recusado.
     *
     * Só dígitos, e no máximo nove: `-1`, `2.5`, `1e3`, `+5`, `0x10` e um
     * número que estoura a coluna (INT UNSIGNED) são recusados, em vez de
     * virarem outro número calado pelo `(int)`.
     */
    private static function panelSeats(mixed $raw): int|false|null
    {
        if (!is_string($raw)) {
            return false;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        return preg_match('/^\d{1,9}$/', $raw) === 1 ? (int) $raw : false;
    }

    /**
     * Uma data do `<input type="datetime-local">`: null = vazio; false =
     * recusada. Aceita `Y-m-d\TH:i` e `Y-m-d\TH:i:s` (o navegador manda os
     * segundos quando o valor os tem) e devolve `Y-m-d H:i:00`.
     */
    private static function panelDateTime(mixed $raw): string|false|null
    {
        if (!is_string($raw)) {
            return false;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $format, $raw);
            // A volta ao texto recusa o que o PHP "corrige" calado: 31 de
            // fevereiro vira 3 de março, 24:00 vira o dia seguinte.
            if ($dt !== false && $dt->format($format) === $raw) {
                return $dt->format('Y-m-d H:i:00');
            }
        }
        return false;
    }

    /** `by` errado é erro de quem chama, não de quem visita: falha alto. */
    private static function assertBy(string $by): void
    {
        if ($by !== self::BY_VISITOR && $by !== self::BY_ADMIN) {
            throw new \InvalidArgumentException("Registration actor must be 'visitor' or 'admin', got '{$by}'.");
        }
    }

    private static function passesRateLimit(string $formId, string $ip): bool
    {
        if (self::$rateLimiter !== null) {
            return (bool) (self::$rateLimiter)($formId, $ip);
        }

        // Mesma ordem dos outros limitadores (ver RateLimiterService): conferir
        // antes de contar, e quem já está barrado não conta — senão o próprio
        // martelar empurraria a janela para frente.
        $limiter = new RateLimiterService(self::bucket($formId), self::RATE_WINDOW_MINUTES, self::RATE_MAX);
        if ($limiter->checkLock($ip)['locked']) {
            return false;
        }
        $limiter->record($ip);
        return true;
    }

    /**
     * `registration_submit:<id>`. Id de formulário não tem teto de tamanho e a
     * coluna tem 64: um id longo viraria erro de "dado longo demais" no MySQL
     * estrito — um 500 no formulário público. Passando do teto, o id vira um
     * hash (estável, então o limite continua valendo por formulário).
     */
    private static function bucket(string $formId): string
    {
        $bucket = 'registration_submit:' . $formId;
        if (strlen($bucket) <= self::BUCKET_MAX) {
            return $bucket;
        }
        return 'registration_submit:' . substr(hash('sha256', $formId), 0, self::BUCKET_MAX - 20);
    }

    /**
     * Apaga os arquivos que o `validate()` já gravou, quando o envio não vira
     * linha (mesmo motivo do `discardUploads()` do controller: `store()` roda
     * antes de se saber se haverá envio, e um arquivo que nenhuma linha
     * referencia nunca mais é apagado por ninguém).
     *
     * @param array<string,mixed> $values
     */
    private static function discardUploads(array $values): void
    {
        foreach ($values as $value) {
            if (is_array($value) && !empty($value['_file'])) {
                FormUploadService::delete((string) ($value['path'] ?? ''));
            }
        }
    }
}
