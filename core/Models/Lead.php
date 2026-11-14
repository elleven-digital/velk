<?php

declare(strict_types=1);

namespace Velk\Models;

/**
 * Um lead: o que chegou por um formulário e o painel mostra como um cartão.
 * Hoje são dois — o envio de um formulário de mensagem (`FormSubmission`,
 * tabela `form_submissions`) e a inscrição de um formulário com
 * `registration` (`Registration`, tabela `registrations`).
 *
 * As duas tabelas não se ligam: um formulário de inscrição não grava nada
 * em `form_submissions`. O que é comum fica no código — esta interface, para
 * quem só precisa "de um lead" (os efeitos de lead novo, o CSV, o e-mail à
 * equipe, o card do painel), e o trait `LeadFields`, que dá às duas classes
 * as mesmas propriedades (`id`, `formId`, `data`, `ip`, `userAgent`,
 * `referer`, `params`, `blockedBy`, `emailStatus`, `emailError`, `sentTo`,
 * `createdAt`) lidas das colunas de mesmo nome.
 *
 * Quem precisa saber QUAL dos dois é usa `instanceof` — o caso do contexto
 * do webhook e do evento de conversão, que dizem `submission_id` ou
 * `registration_id`.
 */
interface Lead
{
    /** O resultado do aviso à equipe (`sent` | `partial` | `failed` | `skipped`). */
    public function markEmail(string $status, ?string $error = null, ?string $sentTo = null): void;

    /** Apaga a linha e os arquivos de upload que ela referencia. */
    public function deleteWithFiles(): void;

    /**
     * O caminho do lead no painel, relativo a `/admin` (sem `admin_url()`,
     * para quem monta o link escolher relativo ou absoluto):
     * `forms/<form>/submissions/<id>` ou `forms/<form>/registrations/<id>`.
     */
    public function adminPath(): string;
}
