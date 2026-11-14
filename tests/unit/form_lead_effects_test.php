<?php

declare(strict_types=1);

use Velk\Models\FormSubmission;
use Velk\Models\Registration;
use Velk\Services\FormLeadEffects;

/**
 * `FormLeadEffects` — os efeitos de "chegou um lead" (e-mail à equipe, webhook
 * do formulário, evento de conversão) fora do `PublicFormController`.
 *
 * Existe para que a confirmação de inscrição dispare EXATAMENTE os mesmos
 * efeitos que o `submit()`. Recebe um `Lead` — o envio (`FormSubmission`) ou
 * a inscrição (`Registration`) —, e só o `submission_id`/`registration_id`
 * diferem entre os dois. Estes testes prendem o formato: se ele mudar,
 * o `submit()` muda junto e o resto do motor (e os handlers dos temas)
 * percebe. O comportamento de ponta a ponta já é coberto por
 * public_form_webhook_dispatch_test e form_step_*.
 */

require_once dirname(__DIR__) . '/fixtures/form_step_boot.php';

if (!function_exists('fle_submission')) {
    function fle_submission(array $params = ['utm_source' => 'google']): FormSubmission
    {
        $s = new FormSubmission();
        $s->id = 7;
        $s->formId = 'orcamento';
        $s->ip = '203.0.113.9';
        $s->userAgent = 'TestAgent/1.0';
        $s->referer = 'https://example.com/x';
        $s->params = $params;
        $s->createdAt = '2026-07-25 12:00:00';
        $s->data = ['nome' => 'Ana', 'email' => 'ana@x.dev'];
        return $s;
    }
}

if (!function_exists('fle_registration')) {
    /** Uma inscrição com as mesmas propriedades comuns de `fle_submission()`. */
    function fle_registration(): Registration
    {
        $r = new Registration();
        $r->id = 41;
        $r->formId = 'orcamento';
        $r->ip = '203.0.113.9';
        $r->userAgent = 'TestAgent/1.0';
        $r->referer = 'https://example.com/x';
        $r->params = ['utm_source' => 'google'];
        $r->createdAt = '2026-07-25 12:00:00';
        $r->data = ['nome' => 'Ana', 'email' => 'ana@x.dev'];
        return $r;
    }
}

if (!function_exists('fle_handler')) {
    function fle_handler(...$args): void
    {
        $GLOBALS['__fle_calls'][] = $args;
    }
}

test('webhookContext: as 10 chaves, na ordem de sempre', function () {
    $ctx = FormLeadEffects::webhookContext(fle_submission(), 2, 3, false);
    check_same(
        ['submission_id', 'ip', 'user_agent', 'referer', 'params', 'created_at', 'step', 'total_steps', 'completed', 'data'],
        array_keys($ctx)
    );
    check_same(7, $ctx['submission_id']);
    check_same(2, $ctx['step']);
    check_same(3, $ctx['total_steps']);
    check_same(false, $ctx['completed']);
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], $ctx['data']);
});

test('interpolate: troca {{campo}} e deixa o desconhecido como está', function () {
    check_same('Oi Ana {{x}}', FormLeadEffects::interpolate('Oi {{ nome }} {{x}}', ['nome' => 'Ana']));
});

test('conversionEvent: chaves do evento, params e user_data sempre objetos', function () {
    fst_boot([], []);
    $ev = FormLeadEffects::conversionEvent('orcamento', fle_submission([]), []);
    check_same(['name', 'data', 'snippet'], array_keys($ev));
    check_same('velk_form_success', $ev['name']);
    check_same(['form_id', 'submission_id', 'params', 'user_data'], array_keys($ev['data']));
    check_same('orcamento', $ev['data']['form_id']);
    check_same(7, $ev['data']['submission_id']);
    check($ev['data']['params'] instanceof stdClass, 'params vazio precisa ser {}');
    check($ev['data']['user_data'] instanceof stdClass, 'user_data vazio precisa ser {}');
    check_same(null, $ev['snippet']);
    check_same('{}', json_encode($ev['data']['params']));
});

test('conversionEvent: params vêm da submissão', function () {
    fst_boot([], []);
    $ev = FormLeadEffects::conversionEvent('orcamento', fle_submission(['utm_source' => 'google']), []);
    check_same('{"utm_source":"google"}', json_encode($ev['data']['params']));
});

test('dispatchWebhook: extraContext entra no fim do $context', function () {
    $GLOBALS['__fle_calls'] = [];
    FormLeadEffects::dispatchWebhook(
        'orcamento',
        ['webhook' => 'fle_handler'],
        fle_submission(),
        ['nome' => 'Ana'],
        1,
        1,
        ['registration' => ['id' => 5]]
    );
    check_same(1, count($GLOBALS['__fle_calls']));
    $ctx = $GLOBALS['__fle_calls'][0][2];
    check_same(['id' => 5], $ctx['registration']);
    check_same('registration', array_key_last($ctx));
    check_same('data', array_keys($ctx)[9], 'as 10 chaves de sempre vêm antes');
});

test('dispatchWebhook: sem extraContext o $context não ganha chave nenhuma', function () {
    $GLOBALS['__fle_calls'] = [];
    FormLeadEffects::dispatchWebhook('orcamento', ['webhook' => 'fle_handler'], fle_submission(), []);
    check_same(10, count($GLOBALS['__fle_calls'][0][2]));
});

test('conversionEvent: com $params explícito, o evento leva esses e não os da submissão', function () {
    fst_boot([], []);
    $ev = FormLeadEffects::conversionEvent('orcamento', fle_submission(['utm_source' => 'google']), [], ['utm_source' => 'meta']);
    check_same('{"utm_source":"meta"}', json_encode($ev['data']['params']));
    $ev = FormLeadEffects::conversionEvent('orcamento', fle_submission(['utm_source' => 'google']), [], []);
    check_same('{}', json_encode($ev['data']['params']), 'array vazio explícito vale: sessão sem campanha');
});

test('webhookContext de uma inscrição: as mesmas 10 chaves, submission_id null', function () {
    $ctx = FormLeadEffects::webhookContext(fle_registration(), 1, 1, true);
    check_same(
        ['submission_id', 'ip', 'user_agent', 'referer', 'params', 'created_at', 'step', 'total_steps', 'completed', 'data'],
        array_keys($ctx)
    );
    check_same(null, $ctx['submission_id'], 'não há envio; o id da inscrição vai no bloco registration');
    check_same('203.0.113.9', $ctx['ip']);
    check_same(['utm_source' => 'google'], $ctx['params']);
    check_same(['nome' => 'Ana', 'email' => 'ana@x.dev'], $ctx['data']);
});

test('conversionEvent de uma inscrição: submission_id null e registration_id logo depois', function () {
    fst_boot([], []);
    $ev = FormLeadEffects::conversionEvent('orcamento', fle_registration(), []);
    check_same(['form_id', 'submission_id', 'registration_id', 'params', 'user_data'], array_keys($ev['data']));
    check_same(null, $ev['data']['submission_id']);
    check_same(41, $ev['data']['registration_id']);
    check_same('{"utm_source":"google"}', json_encode($ev['data']['params']), 'a atribuição gravada na inscrição');
    check($ev['data']['user_data'] instanceof stdClass);
});
