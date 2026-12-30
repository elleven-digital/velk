<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\App;
use Velk\ClientEvents;
use Velk\Mailer;
use Velk\Models\FormRecipient;
use Velk\Models\FormSettings;
use Velk\Models\FormSubmission;
use Velk\Models\Lead;
use Velk\Models\Registration;
use Velk\View;

/**
 * Os efeitos de "chegou um lead": e-mail à equipe, webhook do formulário e
 * evento de conversão.
 *
 * Extraído do PublicFormController sem mudança de comportamento, porque a
 * confirmação de inscrição precisa disparar os mesmos efeitos fora do
 * `submit()` — e duas cópias do mesmo e-mail/`$context` é exatamente o que
 * divergiria em silêncio. O que fica no controller é só o QUANDO (a ordem
 * dentro do `submit()`); o COMO mora aqui.
 *
 * Recebe um `Lead`: o envio de um formulário de mensagem (`FormSubmission`)
 * ou a inscrição de um formulário com `registration` (`Registration`), que
 * têm as mesmas propriedades comuns (`LeadFields`). Só dois pontos olham
 * qual é — o `submission_id` do `$context` e do evento de conversão, que é
 * `null` para a inscrição (não há envio), e o `registration_id`, que só a
 * conversão de um formulário de inscrição leva. Para o formulário de
 * mensagem, tudo sai byte a byte como antes.
 */
final class FormLeadEffects
{
    /**
     * E-mail de lead novo para os destinatários configurados no painel
     * (antigo `PublicFormController::dispatchEmail`).
     */
    public static function notifyTeam(string $formId, array $form, Lead $submission, array $values): void
    {
        $recipients = FormRecipient::forForm($formId);
        if ($recipients === []) {
            $submission->markEmail('skipped', 'no recipients configured');
            return;
        }

        [$subject, $html] = self::teamEmail($formId, $form, $submission, $values);
        $mailer = Mailer::fromEnv();
        $sentTo = [];
        $errors = [];

        foreach ($recipients as $r) {
            try {
                $mailer->send($r->email, $subject, $html);
                $sentTo[] = $r->email;
            } catch (\Throwable $e) {
                $errors[] = $r->email . ': ' . $e->getMessage();
            }
        }

        if ($sentTo === []) {
            $submission->markEmail('failed', implode(' | ', $errors), null);
            error_log('[Velk] Form email failed: ' . implode(' | ', $errors));
        } else {
            $submission->markEmail(
                $errors === [] ? 'sent' : 'partial',
                $errors === [] ? null : implode(' | ', $errors),
                implode(', ', $sentTo)
            );
        }
    }

    /**
     * O assunto e o HTML do aviso à equipe, no idioma do site: quem recebe
     * pode nem ter conta no painel.
     *
     * @return array{0: string, 1: string}
     */
    public static function teamEmail(string $formId, array $form, Lead $submission, array $values): array
    {
        $app = App::instance();
        $i18n = $app->adminI18n;
        $previous = $i18n->current();
        $locale = strtolower(substr($app->config->defaultLanguage(), 0, 2));
        $i18n->setCurrent(in_array($locale, $i18n->available(), true) ? $locale : 'en');
        try {
            $siteName = (string) ($app->config->site('site.name') ?? 'Velk');
            $subject = (string) ($form['subject'] ?? __raw('email.lead.subject', [
                'site' => $siteName,
                'form' => (string) ($form['label'] ?? $formId),
            ]));
            $html = (new View($app->config->path('core') . '/Admin/views'))->render('emails/form-submission', [
                'form'       => $form,
                'formId'     => $formId,
                'siteName'   => $siteName,
                'submission' => $submission,
                'values'     => $values,
                'fields'     => (array) ($form['fields'] ?? []),
            ]);
            return [self::interpolate($subject, $values), $html];
        } finally {
            $i18n->setCurrent($previous);
        }
    }

    /**
     * Invokes user-defined webhook function(s) for a form. The function name(s)
     * come from `site.json → forms.<id>.webhook`, which accepts either:
     *
     *   "webhook": "send_to_crm"                    (single handler)
     *   "webhook": ["send_to_crm", "notify_slack"]  (multiple handlers)
     *
     * The handlers themselves must be defined in `theme/functions.php`,
     * which App::register() loads at boot. Expected signature:
     *
     *   function name(string $formId, array $values, array $context): void
     *
     * $values has the validated form fields (same array used for DB + email).
     * $context bundles the submission metadata so handlers can attribute
     * the lead, log the IP, or attach UTM/click ID data without depending
     * on the FormSubmission class directly.
     *
     * Errors are caught and logged via error_log — the submit flow never
     * fails because a webhook misbehaved. Tradeoff: silent failures need
     * to be discovered via server logs. Adding a webhook_status column to
     * form_submissions would make this visible in the admin; intentionally
     * left for a follow-up.
     *
     * v3.8.0: `$step`/`$totalSteps` (default 1/1, o caso sem etapas) fazem o
     * `$context` trazer também `step`/`total_steps`/`completed`/`data` — ver
     * o docblock de webhookContext(), a montagem compartilhada com o
     * `step_webhook` de PublicFormController::dispatchStepWebhook().
     *
     * Movido de PublicFormController para cá, para a confirmação de inscrição
     * disparar o MESMO webhook fora do `submit()`.
     */
    public static function dispatchWebhook(
        string $formId,
        array $form,
        Lead $submission,
        array $values,
        int $step = 1,
        int $totalSteps = 1,
        array $extraContext = []
    ): void {
        $webhook = $form['webhook'] ?? null;
        if ($webhook === null || $webhook === '' || $webhook === []) {
            return;
        }

        // Snapshot dos metadados. Array puro (não o model) para o handler
        // poder serializar e encaminhar à vontade — útil ao mandar para API
        // externa, que não conhece os tipos do Velk. Ver webhookContext().
        //
        // `true` fixo, não uma variável: este método só é alcançado com
        // `$completed === true` (o `if (!$completed)` de submit() retorna
        // antes de chegar aqui; a confirmação de inscrição também só chama
        // com o lead completo).
        $context = self::webhookContext($submission, $step, $totalSteps, true);

        // `$extraContext` entra no FIM do `$context`, depois das dez chaves de
        // sempre: quem chama de fora do `submit()` (a confirmação de inscrição
        // manda `registration`) acrescenta contexto sem tocar no que um
        // handler existente já lê. Vazio = o `$context` de hoje, byte a byte.
        if ($extraContext !== []) {
            $context = array_merge($context, $extraContext);
        }

        // Normalização, function_exists, invoke + try/catch por handler
        // agora vivem em Velk\Services\WebhookDispatcher (mesmo dispatch
        // usado pelo webhook global de pagamento). O label vira o prefixo
        // das linhas de log: "[Velk webhook form=<id>] fn=<name>: ..."
        // (antes era "[Velk webhook] form=<id> fn=<name>: ..." — mesma
        // informação, na mesma ordem, só o fechamento do colchete se
        // deslocou pra depois de "form=<id>", já que o dispatcher é
        // genérico e sempre fecha o colchete logo antes de "fn=").
        WebhookDispatcher::dispatch($webhook, "Velk webhook form={$formId}", [$formId, $values, $context]);
    }

    /**
     * O `$context` dos webhooks — um lugar só, para as duas chaves
     * (`webhook` e `step_webhook`) nunca divergirem.
     * O `step_webhook` do PublicFormController chama ESTE método.
     *
     * `submission_id` existe sempre, e é `null` quando o lead é uma
     * `Registration`: num formulário de inscrição não há envio em
     * `form_submissions`, e o id da inscrição vai no bloco `registration`
     * que quem chama acrescenta. Manter a chave (em vez de tirá-la) é o que
     * deixa o `$context` com a mesma forma para um handler que serve os dois
     * tipos de formulário.
     *
     * As quatro últimas são acréscimo puro: um handler que já existe não as
     * lê e não percebe. Num formulário sem etapas elas valem `step: 1`,
     * `total_steps: 1`, `completed: true` e `data` igual ao `$values`.
     *
     * `data` é o lead ACUMULADO, e existe porque o `$values` de um
     * `step_webhook` da etapa 2 traz só os campos daquela etapa — o handler
     * que sincroniza o CRM precisa do e-mail da etapa 1 para saber QUAL
     * contato atualizar. Sem esta chave, todo handler iria ao banco buscar o
     * que o engine já tinha na mão.
     *
     * `completed` não é derivável de `step === total_steps`. O caso claro é o
     * dono do site encurtar o `steps` com lead em andamento: um lead pendente
     * na etapa 3 de 3, o `site.json` passa a declarar 2 etapas, a visitante
     * reenvia a 2 — chega `step: 2`, `total_steps: 2`, e ainda assim nada
     * completou, porque o ponteiro dela continua na 3. Quem sabe se fechou é
     * o `resolveStep()`, e é de lá que este valor vem.
     */
    public static function webhookContext(
        Lead $submission,
        int $step,
        int $totalSteps,
        bool $completed
    ): array {
        return [
            'submission_id' => $submission instanceof FormSubmission ? $submission->id : null,
            'ip'            => $submission->ip,
            'user_agent'    => $submission->userAgent,
            'referer'       => $submission->referer,
            'params'        => $submission->params,
            'created_at'    => $submission->createdAt,
            'step'          => $step,
            'total_steps'   => $totalSteps,
            'completed'     => $completed,
            'data'          => $submission->data,
        ];
    }

    /**
     * O evento de conversão `velk_form_success` que o `submit()` devolve no
     * payload (e que o tema empurra no dataLayer/snippet).
     *
     * `$params` tem dois usos. O `submit()` passa os params da SESSÃO, como
     * sempre: num formulário com etapas, o envio final carrega a submissão
     * gravada na etapa 1, e o evento continua com a atribuição da visita
     * atual — comportamento byte a byte igual ao de antes da extração. Fora
     * de uma requisição do visitante (a confirmação de inscrição roda em outra
     * sessão, ou em nenhuma) não há sessão útil: `null` usa `$submission->params`,
     * a atribuição de primeiro contato gravada na submissão.
     *
     * Num formulário de inscrição o lead é a `Registration`: `submission_id`
     * sai `null` (não há envio) e entra `registration_id`, logo depois dele.
     * A chave nova SÓ existe aí — o evento de um formulário de mensagem tem
     * as mesmas quatro chaves de sempre, porque um container GTM montado em
     * cima delas não pode ganhar variável nova por causa de outro recurso.
     *
     * (object) nos dois mapas: são mapas por contrato, e sem o cast um vazio
     * sairia como `[]` em vez de `{}`. O tipo não pode mudar entre uma
     * conversão com campanha e uma direta — é justamente a estabilidade que
     * permite montar um container GTM uma vez e reusar em todo site.
     *
     * @param array<string,mixed> $leadValues o lead INTEIRO (ver o comentário
     *        sobre `$leadValues` em PublicFormController::submit)
     * @param array<string,mixed>|null $params atribuição a usar; null = a da submissão
     * @return array{name:string, data:array<string,mixed>, snippet:?string}
     */
    public static function conversionEvent(string $formId, Lead $submission, array $leadValues, ?array $params = null): array
    {
        $settings = FormSettings::forForm($formId);

        $data = [
            'form_id'       => $formId,
            'submission_id' => $submission instanceof FormSubmission ? $submission->id : null,
        ];
        if ($submission instanceof Registration) {
            $data['registration_id'] = $submission->id;
        }
        $data['params'] = (object) ($params ?? $submission->params);
        $data['user_data'] = (object) ClientEvents::buildUserData($settings->userDataFields, $leadValues);

        return [
            'name' => 'velk_form_success',
            'data' => $data,
            'snippet' => $settings->conversionSnippet,
        ];
    }

    public static function interpolate(string $template, array $values): string
    {
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function ($m) use ($values) {
            $value = $values[$m[1]] ?? $m[0];
            // Campo de arquivo: o valor é o metadado do upload.
            return is_array($value) ? (string) ($value['name'] ?? '') : (string) $value;
        }, $template) ?? $template;
    }
}
