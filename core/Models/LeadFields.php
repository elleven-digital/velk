<?php

declare(strict_types=1);

namespace Velk\Models;

use Velk\App;
use Velk\Services\FormUploadService;

/**
 * O que `FormSubmission` e `Registration` têm em comum como lead (ver
 * `Lead`): as propriedades das colunas de mesmo nome e sentido nas duas
 * tabelas, a hidratação delas a partir de uma linha, o registro do aviso à
 * equipe (`markEmail()`) e a remoção dos uploads.
 *
 * A classe que usa o trait declara `private const TABLE` — a tabela onde
 * `markEmail()` grava. Um trait não sabe de que tabela é, e uma constante
 * resolvida em tempo de compilação é o jeito mais curto de dizer.
 *
 * Mudar algo aqui muda os DOIS leads ao mesmo tempo — é o ponto. Coluna que
 * só um deles tem (as etapas de `form_submissions`, a situação da inscrição)
 * fica na classe dele.
 */
trait LeadFields
{
    public int $id;
    public string $formId;
    /** As respostas, no formato que a validação devolve (arquivo = array com `_file`). */
    public array $data = [];
    public ?string $ip = null;
    public ?string $userAgent = null;
    public ?string $referer = null;
    /** Aviso à equipe: 'sent' | 'partial' | 'failed' | 'skipped' | null (ainda não saiu). */
    public ?string $emailStatus = null;
    public ?string $emailError = null;
    public ?string $sentTo = null;
    /**
     * Qual antispam reprovou: 'honeypot', 'turnstile', 'manual' (o painel),
     * ou null (aprovado).
     *
     * Só existe linha bloqueada pelo antispam quando o formulário declara
     * `keep_spam` no site.json. Sem a flag, o envio reprovado é descartado
     * como sempre foi — a coluna fica NULL para todo mundo e nada muda.
     */
    public ?string $blockedBy = null;
    /**
     * Parâmetros de rastreamento atribuídos à visita (UTM + click IDs),
     * governados pela whitelist de Velk\Params. Só as chaves realmente
     * capturadas — array vazio quando a visita foi direta.
     *
     * @var array<string, string>
     */
    public array $params = [];
    public string $createdAt;

    /**
     * Preenche as propriedades comuns a partir de uma linha da tabela.
     *
     * Null-coalesce em tudo o que é opcional: é o mesmo que a hidratação do
     * `FormSubmission` sempre fez, e uma coluna ausente significa o mesmo
     * que NULL. `data` e `params` são JSON; um JSON quebrado vira array vazio
     * em vez de derrubar a listagem inteira do painel.
     *
     * @param array<string,mixed> $row
     */
    private function hydrateLeadFields(array $row): void
    {
        $this->id = (int) $row['id'];
        $this->formId = (string) $row['form_id'];
        $this->data = is_string($row['data'] ?? null) ? (array) (json_decode($row['data'], true) ?? []) : [];
        $this->ip = $row['ip'] ?? null;
        $this->userAgent = $row['user_agent'] ?? null;
        $this->referer = $row['referer'] ?? null;
        $this->emailStatus = $row['email_status'] ?? null;
        $this->emailError = $row['email_error'] ?? null;
        $this->sentTo = $row['sent_to'] ?? null;
        $this->blockedBy = $row['blocked_by'] ?? null;
        $this->params = is_string($row['params'] ?? null) ? (array) (json_decode($row['params'], true) ?? []) : [];
        $this->createdAt = (string) $row['created_at'];
    }

    /** O resultado do aviso à equipe, na linha deste lead (ver `Lead::markEmail()`). */
    public function markEmail(string $status, ?string $error = null, ?string $sentTo = null): void
    {
        App::instance()->db->update(self::TABLE, [
            'email_status' => $status,
            'email_error'  => $error,
            'sent_to'      => $sentTo,
        ], ['id' => $this->id]);
        $this->emailStatus = $status;
        $this->emailError = $error;
        $this->sentTo = $sentTo;
    }

    /**
     * Apaga os arquivos de upload que `data` referencia (os valores com o
     * marcador `_file`). Só os arquivos: a linha é de quem chama, porque cada
     * lead decide o que mais sai junto.
     *
     * Não-fatal por construção: `FormUploadService::delete()` nunca lança —
     * arquivo já ausente ou path corrompido simplesmente não faz nada.
     */
    private function deleteUploadedFiles(): void
    {
        foreach ($this->data as $value) {
            if (is_array($value) && !empty($value['_file']) && isset($value['path'])) {
                FormUploadService::delete((string) $value['path']);
            }
        }
    }
    /**
     * Apaga as linhas que batem com `$where`, com os arquivos, e devolve
     * quantas: as limpezas por idade e a exclusão de um formulário inteiro.
     *
     * Lê de 500 em 500: o spam de um formulário sob ataque não cabe na
     * memória, e é nele que a limpeza não pode falhar.
     *
     * O DELETE repete o critério: entre a leitura e a exclusão a linha pode
     * ter mudado — tirada do spam, confirmada pela pessoa, reenviada pela
     * equipe — e aí ela fica. Os arquivos só saem depois que a linha saiu de
     * fato.
     *
     * @param string $where SQL de quem chama, nunca do usuário
     * @param list<mixed> $params
     */
    public static function deleteWhere(string $where, array $params): int
    {
        $db = App::instance()->db;
        $table = self::TABLE;
        $deleted = 0;
        $lastId = 0;
        do {
            $rows = $db->fetchAll(
                "SELECT * FROM {$table} WHERE id > ? AND ({$where}) ORDER BY id LIMIT 500",
                [$lastId, ...$params]
            );
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                if ($db->query("DELETE FROM {$table} WHERE id = ? AND ({$where})", [$lastId, ...$params])->rowCount() === 1) {
                    self::fromRow($row)->deleteUploadedFiles();
                    $deleted++;
                }
            }
        } while (count($rows) === 500);
        return $deleted;
    }
}
