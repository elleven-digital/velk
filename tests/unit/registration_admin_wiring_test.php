<?php

declare(strict_types=1);

/**
 * A fiação das ações de inscrição no painel, pelo texto-fonte — no molde do
 * `not_spam_test.php`. As três guardas que, se somem, deixam a ação
 * funcionando para quem não devia, sem nenhum teste de comportamento
 * perceber:
 *
 *   - POST, nunca GET: um `<img src>` numa página que o admin abrisse
 *     cancelaria uma inscrição;
 *   - autenticação ANTES do CSRF (a ordem de todas as ações do painel);
 *   - a inscrição precisa ser do formulário da URL: sem isso, o id de uma
 *     inscrição de OUTRO evento seria cancelável por esta rota;
 *   - cada lead na rota do seu tipo: as ações de `submissions/{sid}` não
 *     tocam formulário com `registration`, e as de `registrations/{rid}`
 *     não tocam formulário sem (um formulário de inscrição não grava nada
 *     em `form_submissions`).
 *
 * O comportamento (o que cada ação faz no banco, nos e-mails e nos webhooks)
 * está em `registration_admin_test.php`, com o controller rodando de verdade.
 */

if (!function_exists('rgw_src')) {
    function rgw_src(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }
}

if (!function_exists('rgw_body')) {
    /**
     * O corpo do método `$name` do FormController, até a chave que o fecha
     * (a primeira no recuo de método) — sem o docblock do método seguinte.
     */
    function rgw_body(string $name): string
    {
        $src = rgw_src('core/Admin/Controllers/FormController.php');
        $i = strpos($src, 'function ' . $name . '(');
        check($i !== false, "{$name} não existe no FormController");
        $end = strpos($src, "\n    }\n", $i);
        return substr($src, $i, $end === false ? null : $end - $i);
    }
}

if (!function_exists('rgw_actions')) {
    /** @return array<string,string> caminho depois de `/forms/{id}/` => método */
    function rgw_actions(): array
    {
        return [
            'registration'                 => 'saveRegistration',
            'registrations/{rid}/cancel'   => 'cancelRegistration',
            'registrations/{rid}/resend'   => 'resendRegistration',
            'registrations/{rid}/confirm'  => 'confirmRegistration',
            'registrations/{rid}/delete'   => 'deleteRegistration',
            'registrations/{rid}/spam'     => 'markRegistrationSpam',
            'registrations/{rid}/not-spam' => 'markRegistrationNotSpam',
        ];
    }
}

test('as rotas de inscrição existem e são POST; o arquivo é GET', function () {
    $src = rgw_src('core/Admin/AdminRouter.php');
    foreach (rgw_actions() as $path => $method) {
        $route = "\$router->post(\$prefix . '/forms/{id}/{$path}', [FormController::class, '{$method}']);";
        check(str_contains($src, $route), "rota ausente ou não é POST: {$path}");
        check(!str_contains($src, "\$router->get(\$prefix . '/forms/{id}/{$path}'"), "{$path} não pode ter GET");
    }
    // Leitura, como o arquivo do envio: exige sessão, não CSRF.
    check(str_contains($src, "\$router->get(\$prefix . '/forms/{id}/registrations/{rid}/file/{field}', [FormController::class, 'downloadRegistrationFile']);"));
});

test('cada ação exige autenticação e CSRF, nessa ordem, antes de tocar em qualquer coisa', function () {
    foreach (rgw_actions() as $method) {
        $body = rgw_body($method);
        $auth = strpos($body, '$this->requireAuth($request)');
        $csrf = strpos($body, '$this->verifyCsrfOrFail($request)');
        check($auth !== false, "{$method} sem requireAuth");
        check($csrf !== false, "{$method} sem verificação de CSRF");
        check($auth < $csrf, "{$method}: autenticação tem que vir antes do CSRF");
        foreach (['Registration::', 'RegistrationService::', 'registrationFromRoute('] as $needle) {
            $use = strpos($body, $needle);
            check($use === false || $use > $csrf, "{$method}: {$needle} antes das guardas");
        }
    }
    $body = rgw_body('downloadRegistrationFile');
    check(strpos($body, '$this->requireAuth($request)') < strpos($body, 'registrationFromRoute('), 'o arquivo exige sessão antes de tudo');
});

test('cancelar, reenviar e confirmar conferem que a inscrição é do formulário da URL', function () {
    foreach (['cancelRegistration', 'resendRegistration', 'confirmRegistration'] as $method) {
        $body = rgw_body($method);
        $guard = strpos($body, '$r->formId === $id');
        check($guard !== false, "{$method} não confere o formulário da inscrição");
        $call = strpos($body, 'RegistrationService::');
        check($call !== false && $call > $guard, "{$method}: o serviço só é chamado depois da conferência");
    }
});

test('apagar, spam, não é spam e arquivo da inscrição passam pelo resolvedor, que confere tipo e formulário', function () {
    $resolver = rgw_body('registrationFromRoute');
    $hasReg = strpos($resolver, 'formHasRegistration($id)');
    check($hasReg !== false, 'o resolvedor não confere se o formulário tem registration');
    check($hasReg < strpos($resolver, 'Registration::find'), 'nem uma consulta antes de saber que o formulário é de inscrição');
    check(str_contains($resolver, '$r->formId === $id'), 'o resolvedor não confere o formulário da inscrição');

    foreach (['deleteRegistration', 'markRegistrationSpam', 'markRegistrationNotSpam', 'downloadRegistrationFile'] as $method) {
        $body = rgw_body($method);
        $resolve = strpos($body, 'registrationFromRoute(');
        check($resolve !== false, "{$method} não usa o resolvedor");
        check(str_contains($body, 'Response::notFound('), "{$method}: o que o resolvedor recusa é 404");
        $call = strpos($body, 'RegistrationService::');
        check($call === false || $call > $resolve, "{$method}: o serviço só depois do resolvedor");
        check(!str_contains($body, 'Registration::find('), "{$method}: nada de achar a inscrição por fora do resolvedor");
    }

    // Marcar exige `keep_spam`, como no formulário de mensagem.
    $spam = rgw_body('markRegistrationSpam');
    check(strpos($spam, 'keepsSpamFor($id)') < strpos($spam, 'RegistrationService::markSpam'), 'spam sem keep_spam');
});

test('as ações de submissions/{sid} recusam formulário com registration antes de tocar no envio', function () {
    // Formulário comum: a guarda é só config — nem uma consulta a mais (os
    // testes desses formulários rodam num SQLite sem a tabela `registrations`).
    foreach (['deleteSubmission', 'markSpam', 'markNotSpam', 'downloadFile'] as $method) {
        $body = rgw_body($method);
        $guard = strpos($body, 'formHasRegistration($id)');
        check($guard !== false, "{$method} sem a conferência de registration");
        check($guard < strpos($body, 'FormSubmission::find'), "{$method}: a conferência vem antes de achar o envio");
        foreach (['RegistrationService::', 'Registration::'] as $needle) {
            check(!str_contains($body, $needle), "{$method} não mexe em inscrição: {$needle}");
        }
    }
});

test('salvar a operação exige formulário com registration', function () {
    $body = rgw_body('saveRegistration');
    $guard = strpos($body, 'formHasRegistration($id)');
    check($guard !== false, 'saveRegistration não confere se o formulário tem registration');
    check($guard < strpos($body, 'RegistrationService::saveOperation'), 'a conferência vem antes de gravar');
});

test('o download do envio e o da inscrição usam o mesmo streaming', function () {
    // Um lugar só para o containment do caminho e os headers (nome do
    // arquivo, no-store): duas cópias divergiriam na primeira correção.
    // O streaming mora em LeadFile::response() (a API reusa); o controller só o chama.
    check_same(1, substr_count(rgw_src('core/Services/LeadFile.php'), 'readfile('), 'uma cópia só do streaming');
    check_same(0, substr_count(rgw_src('core/Admin/Controllers/FormController.php'), 'readfile('), 'o controller não copia o streaming');
    foreach (['downloadFile', 'downloadRegistrationFile'] as $method) {
        check(str_contains(rgw_body($method), '$this->fileResponse('), "{$method} não usa fileResponse()");
    }
});
