<?php

declare(strict_types=1);

namespace Velk\Models;

use Velk\App;

/**
 * A OPERAÇÃO de um formulário de inscrição: limite de vagas, abertura,
 * encerramento e o "encerrada à mão" (ou a pausa). Uma linha por `form_id`
 * em `registration_settings`; sem linha, valem os padrões (sem limite,
 * sempre aberta).
 *
 * Vive à parte de `form_settings` (destinatários, conversão — valem para os
 * dois tipos de formulário) porque é decisão de quem opera o evento e muda
 * enquanto ele corre, e porque é a linha que a transação do envio trava
 * (`lock()`): é ela que serializa duas pessoas disputando a última vaga.
 */
final class RegistrationSettings
{
    public string $formId;
    /** NULL = sem limite. 0 = esgotado para novos. */
    public ?int $capacity = null;
    /** `'Y-m-d H:i:s'` no fuso do site, ou NULL. */
    public ?string $opensAt = null;
    public ?string $closesAt = null;
    /** Encerrada à mão (ou pausada, no controle automático). */
    public bool $closed = false;

    /** A operação do formulário; os padrões de quem ainda não tem linha. */
    public static function forForm(string $formId): self
    {
        $t = new self();
        $t->formId = $formId;

        $row = App::instance()->db->fetch(
            'SELECT * FROM registration_settings WHERE form_id = ? LIMIT 1',
            [$formId]
        );
        if ($row !== null) {
            $t->capacity = $row['capacity'] === null ? null : (int) $row['capacity'];
            $t->opensAt = $row['opens_at'];
            $t->closesAt = $row['closes_at'];
            $t->closed = (int) $row['closed'] === 1;
        }
        return $t;
    }

    /**
     * Grava. UPDATE primeiro; se nenhuma linha mudou e ela não existe,
     * INSERT. (rowCount 0 também acontece quando nada mudou de fato no
     * MySQL, então a existência é conferida antes de inserir.)
     */
    public function save(): void
    {
        $db = App::instance()->db;
        $where = ['form_id' => $this->formId];
        $set = [
            'capacity'   => $this->capacity,
            'opens_at'   => $this->opensAt,
            'closes_at'  => $this->closesAt,
            'closed'     => $this->closed ? 1 : 0,
            'updated_at' => Registration::now(),
        ];

        if ($db->update('registration_settings', $set, $where) === 0 && !$this->rowExists()) {
            $db->insert('registration_settings', $set + $where);
        }
    }

    /**
     * Garante que a linha do formulário existe. Chamar ANTES de abrir a
     * transação (autocommit).
     *
     * Por que fora da transação: no InnoDB (REPEATABLE READ) o primeiro
     * SELECT comum de uma transação fixa o snapshot de leitura; se `lock()`
     * viesse depois de um SELECT de existência, quem esperou o lock leria
     * `registrations` num snapshot velho e duas pessoas levariam a última
     * vaga. E um INSERT que colide com chave duplicada DENTRO da transação
     * toma lock compartilhado no índice — duas transações assim se
     * travam em deadlock. Em autocommit a colisão é inofensiva: a perdedora
     * só ignora o erro, porque a linha que queria já existe.
     *
     * Sem `INSERT IGNORE`/`ON DUPLICATE KEY` (o SQLite dos testes não os
     * tem): INSERT simples, e só a violação de chave duplicada (SQLSTATE
     * 23000) é engolida — qualquer outra exceção sobe.
     */
    public function ensureExists(): void
    {
        if ($this->rowExists()) {
            return;
        }
        try {
            App::instance()->db->insert('registration_settings', [
                'form_id'    => $this->formId,
                'closed'     => 0,
                'updated_at' => Registration::now(),
            ]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
        }
    }

    /**
     * Trava a linha do formulário até o fim da transação: um UPDATE sem
     * efeito (`closed = closed`) toma o lock de escrita no InnoDB e no
     * SQLite. Não confie no rowCount (o MySQL diz 0 linhas alteradas num
     * no-op).
     *
     * Contrato: quem chama roda `ensureExists()` ANTES de
     * `Database::transaction()` e este método como PRIMEIRO comando dentro
     * dela; nada lê `registration_settings` nem `registrations` antes do
     * lock — senão o snapshot do REPEATABLE READ nasce antes de a vaga
     * ser disputada (ver `ensureExists()`).
     */
    public function lock(): void
    {
        App::instance()->db->query(
            'UPDATE registration_settings SET closed = closed WHERE form_id = ?',
            [$this->formId]
        );
    }

    /**
     * Estado para decidir e para mostrar. `code` segue a precedência
     * `registration_not_open` → `registration_closed` → `registration_full`.
     *
     * `closes_at` vale até o FIM daquele minuto: o painel só pede minutos
     * (`23:59`), e quem marca "até 23:59" espera estar aberto às 23:59:30.
     * Limite 0 é esgotado (não "sem limite"); baixar o limite abaixo do
     * ocupado dá `remaining` 0, nunca negativo, e não cancela ninguém.
     *
     * @return array{open:bool, code:?string, limit:?int, taken:int, remaining:?int, opens_at:?string, closes_at:?string}
     */
    public function state(): array
    {
        $now = Registration::now();
        $taken = Registration::seatsTaken($this->formId);
        $remaining = $this->capacity === null ? null : max(0, $this->capacity - $taken);

        $code = null;
        if ($this->opensAt !== null && $now < $this->opensAt) {
            $code = 'registration_not_open';
        } elseif ($this->closed || ($this->closesAt !== null && $now >= $this->closesEnd())) {
            $code = 'registration_closed';
        } elseif ($remaining !== null && $remaining <= 0) {
            $code = 'registration_full';
        }

        return [
            'open'      => $code === null,
            'code'      => $code,
            'limit'     => $this->capacity,
            'taken'     => $taken,
            'remaining' => $remaining,
            'opens_at'  => $this->opensAt,
            'closes_at' => $this->closesAt,
        ];
    }

    /** Cabem `$seats` lugares a mais? (Sem limite: sempre.) */
    public function hasRoom(int $seats = 1): bool
    {
        if ($this->capacity === null) {
            return true;
        }
        return Registration::seatsTaken($this->formId) + $seats <= $this->capacity;
    }

    /**
     * O período é controlado pelo relógio (o "controle automático" do
     * painel)? É ter alguma data. Não há coluna de modo: no manual o painel
     * apaga as datas, e sem data o `closed` é a caixa "Inscrições abertas"
     * (invertida); com data, é a "pausa temporária". Para o `state()` é a
     * mesma coisa nos dois — fechado é fechado.
     */
    public function isScheduled(): bool
    {
        return $this->opensAt !== null || $this->closesAt !== null;
    }

    /** O primeiro instante FECHADO: `closes_at` + 1 minuto. */
    private function closesEnd(): string
    {
        return date('Y-m-d H:i:s', strtotime((string) $this->closesAt . ' +1 minute'));
    }

    private function rowExists(): bool
    {
        return App::instance()->db->fetch(
            'SELECT 1 FROM registration_settings WHERE form_id = ?',
            [$this->formId]
        ) !== null;
    }
}
