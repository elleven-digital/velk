<?php

declare(strict_types=1);

namespace Velk\Models;

use Velk\App;

/**
 * Inscrição: o lead de um formulário com `registration` — o que a pessoa
 * respondeu, de onde veio, e o lugar dela no evento, com situação. Uma linha
 * em `registrations`, e só ela: um formulário de inscrição não grava nada em
 * `form_submissions`. O que esta classe tem em comum com `FormSubmission`
 * (respostas, rastreamento, aviso à equipe, spam) vem de `LeadFields`.
 *
 * O modelo só guarda e lê; quem decide o que pode acontecer (abertura,
 * vagas, e-mails, webhook, spam) é `RegistrationService`. Mesmo assim as
 * regras que são verdade do DADO vivem aqui, para não existirem em dois
 * lugares: o que ocupa vaga, a identidade normalizada, o token que só existe
 * em claro no link, e que linha bloqueada não conta para nada.
 *
 * ─── Bloqueada ──────────────────────────────────────────────────────────
 * `blocked_by` preenchido é spam: o antispam pegou (`honeypot`/`turnstile`,
 * com `keep_spam`) ou a equipe marcou (`manual`). Bloqueada tem `active`
 * NULL (não segura a identidade de ninguém), `hold_until` NULL (não segura
 * vaga) e um token que nunca foi para e-mail nenhum. TODA consulta de
 * situação, contagem, lista normal, exportação e limpeza por idade recorta
 * `blocked_by IS NULL` — spam não é inscrito.
 *
 * ─── Tempo ──────────────────────────────────────────────────────────────
 * Toda comparação de tempo usa `now()` — relógio do PHP, injetável por
 * `$clock` — e nunca `NOW()` do SQL: os testes rodam em SQLite e fixam a
 * hora, e MySQL e PHP poderiam discordar de fuso.
 */
final class Registration implements Lead
{
    use LeadFields;

    /** A tabela de `markEmail()` (ver `LeadFields`). */
    private const TABLE = 'registrations';

    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const CANCELLED = 'cancelled';

    /**
     * O recorte de situação do painel (`filterWhere()`, chave `status`) → as
     * situações que ele aceita. `all` (sem recorte) não é situação e fica
     * fora do mapa; `FILTERS` é a lista inteira, a que o painel oferece e
     * aceita da query string, e `DEFAULT_FILTER` o que ele mostra sem
     * escolha: confirmadas e pendentes, a lista de quem vai ao evento.
     */
    public const STATUS_FILTERS = [
        'active'    => [self::PENDING, self::CONFIRMED],
        'pending'   => [self::PENDING],
        'confirmed' => [self::CONFIRMED],
        'cancelled' => [self::CANCELLED],
    ];
    public const FILTERS = ['active', 'confirmed', 'pending', 'cancelled', 'all'];
    public const DEFAULT_FILTER = 'active';

    /**
     * Teto de `registrations.email` (VARCHAR(255)). O `FILTER_VALIDATE_EMAIL`
     * aceita endereço maior (uma parte local entre aspas com pares escapados
     * passa de 255 bytes), e o `maxlength` padrão de um campo é 1000: sem
     * esta conferência antes de gravar, o MySQL estrito recusaria o INSERT —
     * um erro 500 no formulário público.
     */
    public const EMAIL_MAX = 255;

    /**
     * Flags de `json_encode` de `data` e `params` — as mesmas de
     * `FormSubmission`: `data` vem do POST de um visitante anônimo, e um
     * único byte inválido sem `JSON_INVALID_UTF8_SUBSTITUTE` faria o
     * `json_encode` devolver false e o INSERT estourar (um 500 e a inscrição
     * perdida). Substituir o byte perde um caractere; falhar perde a pessoa.
     */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Relógio injetável (testes). Devolve `'Y-m-d H:i:s'`; null = relógio real. */
    public static ?\Closure $clock = null;

    /** Como a pessoa digitou; a comparação usa `identityKey`. */
    public string $email;
    public string $identityKey;
    /** Membro logado no envio (só registro na v1). */
    public ?int $memberId = null;
    public string $status;
    public int $seats = 1;
    public ?string $locale = null;
    /** Até quando a pendente segura a vaga; NULL = não segura. */
    public ?string $holdUntil = null;
    public ?string $confirmedAt = null;
    public ?string $cancelledAt = null;
    /** `self` | `admin` — quem cancelou. */
    public ?string $cancelledBy = null;
    /**
     * O e-mail À PESSOA (confirm, already, confirmed, cancelled): quando saiu
     * o último — é também a janela de reenvio —, e como foi. O aviso À EQUIPE
     * é `emailStatus`/`emailError`/`sentTo`, do `LeadFields`, com o mesmo
     * nome e sentido de `form_submissions`.
     */
    public ?string $personEmailAt = null;
    public ?string $personEmailStatus = null;
    public ?string $personEmailError = null;

    public static function now(): string
    {
        return self::$clock !== null ? (string) (self::$clock)() : date('Y-m-d H:i:s');
    }

    /**
     * Chave de identidade: e-mail sem espaços nas pontas e em minúsculas.
     * Pontos e `+` ficam — são endereços diferentes.
     */
    public static function identityKey(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** Token em claro: 64 hex minúsculos (256 bits). Vai só no link do e-mail. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** O que o banco guarda: com o dump na mão ninguém consegue montar um link. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Cria a inscrição. `$data['token']` é o token em CLARO; só o hash é gravado.
     *
     * `active` é 1 enquanto não cancelada nem bloqueada, e NULL nos dois
     * casos — é o que faz a chave única `(form_id, identidade, active)` valer
     * só para as ativas. O banco é a última defesa contra duas ativas da
     * mesma pessoa: a segunda lança PDOException e o chamador decide o que
     * fazer.
     *
     * Bloqueada (`blocked_by` preenchido, ver o docblock da classe): `active`
     * e `hold_until` saem NULL aqui, seja o que for que o chamador mandou —
     * spam não segura vaga nem identidade por descuido de quem chama.
     *
     * Respostas e rastreamento com os mesmos cortes de
     * `FormSubmission::create()`: `user_agent`/`referer` até 500 caracteres,
     * `params` vazio = NULL ("nenhum clique rastreado", não um JSON vazio).
     *
     * `created_at` vem do relógio do PHP (não do default da coluna) para os
     * testes e a lógica de tempo enxergarem a mesma hora.
     *
     * `person_email_at` (opcional): quem cria já sabendo que vai mandar
     * e-mail à pessoa marca a hora aqui, na mesma escrita — ver
     * `rotateTokenForEmail()`.
     *
     * @param array<string,mixed> $data form_id, email, member_id, status,
     *   locale, hold_until, token, person_email_at, data, ip, user_agent,
     *   referer, params, blocked_by
     */
    public static function create(array $data): self
    {
        $status = (string) $data['status'];
        $blockedBy = $data['blocked_by'] ?? null;
        $now = self::now();
        $params = (array) ($data['params'] ?? []);

        $id = App::instance()->db->insert('registrations', [
            'form_id'         => $data['form_id'],
            'blocked_by'      => $blockedBy,
            'data'            => json_encode($data['data'] ?? [], self::JSON_FLAGS),
            'email'           => $data['email'],
            'identity_key'    => self::identityKey((string) $data['email']),
            'member_id'       => $data['member_id'] ?? null,
            'status'          => $status,
            'active'          => $status === self::CANCELLED || $blockedBy !== null ? null : 1,
            'seats'           => 1,
            'token_hash'      => self::hashToken((string) $data['token']),
            'locale'          => $data['locale'] ?? null,
            'hold_until'      => $blockedBy !== null ? null : ($data['hold_until'] ?? null),
            'confirmed_at'    => $status === self::CONFIRMED ? $now : null,
            'person_email_at' => $data['person_email_at'] ?? null,
            'ip'              => $data['ip'] ?? null,
            'user_agent'      => isset($data['user_agent']) ? mb_substr((string) $data['user_agent'], 0, 500) : null,
            'referer'         => isset($data['referer']) ? mb_substr((string) $data['referer'], 0, 500) : null,
            'params'          => $params === [] ? null : json_encode($params, self::JSON_FLAGS),
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return self::find($id) ?? throw new \RuntimeException('Registration vanished after insert.');
    }

    public static function find(int $id): ?self
    {
        $row = App::instance()->db->fetch('SELECT * FROM registrations WHERE id = ? LIMIT 1', [$id]);
        return $row === null ? null : self::fromRow($row);
    }

    /**
     * Acha pelo token em claro. Recusa sem consultar o que não tem a forma
     * de um token (64 hex minúsculos): URL adulterada, maiúsculas, barras —
     * e o próprio hash, que tem a mesma forma mas não casa com nenhum hash.
     *
     * Bloqueada não é achada: o link de quem está no spam não abre página
     * nem aceita botão. (A bloqueada pelo antispam nunca teve link; a que a
     * equipe marcou já teve o token girado pelo serviço — isto é a defesa em
     * profundidade, como o `blocked_by IS NULL` de
     * `FormSubmission::findOpenByStepToken()`.)
     */
    public static function findByToken(string $token): ?self
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $row = App::instance()->db->fetch(
            'SELECT * FROM registrations WHERE token_hash = ? AND blocked_by IS NULL LIMIT 1',
            [self::hashToken($token)]
        );
        return $row === null ? null : self::fromRow($row);
    }

    /** A inscrição ATIVA (pendente ou confirmada) desta identidade neste formulário. */
    public static function findActive(string $formId, string $identityKey): ?self
    {
        $row = App::instance()->db->fetch(
            'SELECT * FROM registrations WHERE form_id = ? AND identity_key = ? AND active = 1 LIMIT 1',
            [$formId, $identityKey]
        );
        return $row === null ? null : self::fromRow($row);
    }

    /** Pendente cuja reserva ainda vale. */
    public function holdsSeat(): bool
    {
        return $this->blockedBy === null
            && $this->status === self::PENDING
            && $this->holdUntil !== null
            && $this->holdUntil > self::now();
    }

    /** Confirmada, ou pendente com reserva valendo. Cancelada e bloqueada nunca. */
    public function occupiesSeat(): bool
    {
        return $this->blockedBy === null && ($this->status === self::CONFIRMED || $this->holdsSeat());
    }

    /** Ativa: pendente ou confirmada, fora do spam — a que segura a identidade. */
    public function isActive(): bool
    {
        return $this->blockedBy === null && $this->status !== self::CANCELLED;
    }

    public function confirm(): void
    {
        $this->status = self::CONFIRMED;
        $this->confirmedAt = self::now();
        $this->holdUntil = null;
        $this->persist(['status' => $this->status, 'confirmed_at' => $this->confirmedAt, 'hold_until' => null]);
    }

    /**
     * `$by` é o valor da coluna (`self` | `admin`); quem traduz visitante em
     * `self` é a camada de serviço. `active` vira NULL: libera a pessoa.
     */
    public function cancel(string $by): void
    {
        $this->status = self::CANCELLED;
        $this->cancelledAt = self::now();
        $this->cancelledBy = $by;
        $this->holdUntil = null;
        $this->persist([
            'status' => $this->status, 'active' => null, 'cancelled_at' => $this->cancelledAt,
            'cancelled_by' => $by, 'hold_until' => null,
        ]);
    }

    /** Nova reserva de `$hours` horas a partir de agora (relógio do PHP). */
    public function renewHold(int $hours): void
    {
        $this->holdUntil = date('Y-m-d H:i:s', strtotime(self::now() . " +{$hours} hours"));
        $this->persist(['hold_until' => $this->holdUntil]);
    }

    public function clearHold(): void
    {
        $this->holdUntil = null;
        $this->persist(['hold_until' => null]);
    }

    /**
     * Troca o token e devolve o novo em claro. O antigo morre na hora: o
     * link já enviado deixa de funcionar quando um novo é emitido.
     */
    public function rotateToken(): string
    {
        $token = self::newToken();
        $this->persist(['token_hash' => self::hashToken($token)]);
        return $token;
    }

    /**
     * Gira o token E marca `person_email_at` agora, numa escrita só — para
     * quem vai mandar o link novo depois do commit.
     *
     * A marca precisa nascer DENTRO da transação que decidiu mandar, e não só
     * no `recordEmail()` do mailer (que roda depois do commit e depois do
     * SMTP): entre os dois, um segundo envio da mesma pessoa (duplo clique)
     * pegaria o lock, veria `person_email_at` vazio, giraria o token de novo
     * e mandaria outro e-mail — e o link do primeiro já chegaria morto. O
     * `recordEmail()` continua carimbando depois do envio; é inofensivo.
     */
    public function rotateTokenForEmail(): string
    {
        $token = self::newToken();
        $this->personEmailAt = self::now();
        $this->persist(['token_hash' => self::hashToken($token), 'person_email_at' => $this->personEmailAt]);
        return $token;
    }

    /**
     * Marca `person_email_at` agora SEM girar o token — o par de
     * `rotateTokenForEmail()` para quem já tem o token em claro: a pessoa na
     * página, com o token na sessão, que acabou de confirmar ou cancelar. O
     * link que ela tem continua valendo, e o e-mail leva esse mesmo link.
     *
     * Mesmo motivo do carimbo de lá: a marca nasce DENTRO da transação que
     * decidiu mandar, para um envio do formulário logo depois (dentro dos
     * 300 s) não mandar outro e-mail por cima.
     */
    public function stampEmail(): void
    {
        $this->personEmailAt = self::now();
        $this->persist(['person_email_at' => $this->personEmailAt]);
    }

    /** O resultado de um e-mail À PESSOA (o da equipe é `markEmail()`). */
    public function recordEmail(string $status, ?string $error): void
    {
        $this->personEmailAt = self::now();
        $this->personEmailStatus = $status;
        $this->personEmailError = $error;
        $this->persist([
            'person_email_at' => $this->personEmailAt,
            'person_email_status' => $status,
            'person_email_error' => $error,
        ]);
    }

    /**
     * Manda para o spam, à mão (`blocked_by = 'manual'`): sai da lista, das
     * contagens e das vagas, e `active` NULL solta a identidade.
     *
     * Só marca. Cancelar antes a inscrição ativa (e avisar o webhook) e matar
     * o link são regras do serviço (`RegistrationService::markSpam()`).
     */
    public function markSpam(): void
    {
        $this->blockedBy = 'manual';
        $this->holdUntil = null;
        $this->persist(['blocked_by' => 'manual', 'active' => null, 'hold_until' => null]);
    }

    /**
     * Tira do spam e devolve à lista como PENDENTE SEM RESERVA, com a
     * identidade de `$email`: `blocked_by` e as marcas de confirmação e
     * cancelamento NULL, `active` 1. Numa escrita só, para nunca existir um
     * instante "fora do spam mas ainda cancelada".
     *
     * Pendente sem reserva, e não "a situação de antes", porque antes do
     * spam ela foi cancelada (marcar cancela) ou nunca existiu como inscrição
     * (o antispam a pegou): a vaga não pode voltar escondida, e a pessoa
     * precisa de um link novo, que só o "reenviar e-mail" manda.
     *
     * `$email` porque o spam do antispam guarda o e-mail como chegou (ou
     * vazio, ver `RegistrationService::recordBlocked()`): a identidade
     * verdadeira é recalculada de `data` por quem decide.
     *
     * Só grava. Conferir o e-mail e que a pessoa não tem outra ativa — sob o
     * lock do formulário — é do serviço (`RegistrationService::recoverFromSpam()`);
     * o índice único é a última defesa.
     */
    public function markNotSpam(string $email): void
    {
        $this->blockedBy = null;
        $this->email = $email;
        $this->identityKey = self::identityKey($email);
        $this->status = self::PENDING;
        $this->holdUntil = null;
        $this->confirmedAt = null;
        $this->cancelledAt = null;
        $this->cancelledBy = null;
        $this->persist([
            'blocked_by' => null, 'active' => 1, 'email' => $email, 'identity_key' => $this->identityKey,
            'status' => self::PENDING, 'hold_until' => null, 'confirmed_at' => null,
            'cancelled_at' => null, 'cancelled_by' => null,
        ]);
    }

    public function delete(): void
    {
        App::instance()->db->delete('registrations', ['id' => $this->id]);
    }

    /**
     * Apaga a inscrição e os arquivos que ela guardava (o mesmo laço do
     * `FormSubmission`, em `LeadFields`). Só apaga: cancelar antes, se ativa,
     * e avisar o webhook é do serviço (`RegistrationService::delete()`).
     */
    public function deleteWithFiles(): void
    {
        $this->deleteUploadedFiles();
        $this->delete();
    }

    /** `forms/<form>/registrations/<id>` — ver `Lead::adminPath()`. */
    public function adminPath(): string
    {
        return 'forms/' . $this->formId . '/registrations/' . $this->id;
    }

    /**
     * Retenção (`bin/velk cleanup:registrations`): apaga, com os arquivos,
     * as canceladas com `cancelled_at` e as pendentes PARADAS (`updated_at`)
     * há mais de `$days` dias e sem reserva valendo.
     *
     * Pendente conta pelo `updated_at`, e não pelo `created_at`, porque ela
     * pode voltar à vida: a recuperada do spam semanas depois de o antispam a
     * pegar, ou a que recebeu um "reenviar e-mail" (que renova a reserva e
     * gira o link). Pelo `created_at`, a limpeza da madrugada apagaria a que
     * a equipe acabou de recuperar — com a vaga, os arquivos e o link que
     * acabou de sair. A reserva valendo é a segunda trava: quem segura vaga
     * não é lixo, seja qual for a idade.
     *
     * Nunca confirmadas: são o registro do evento, não saem por idade.
     * Pendente aqui é a que nunca confirmou — quem confirmou deixou de ser
     * `pending`. Nunca bloqueadas: spam tem a retenção dele
     * (`cleanupBlocked()`, pelo `cleanup:spam-submissions`). Sem webhook: é
     * retenção de dado, não mudança de situação (o cancelamento já foi
     * avisado quando aconteceu).
     *
     * O corte sai do relógio do PHP (`now()`), e não de `NOW() - INTERVAL`,
     * para rodar igual no SQLite dos testes. A fronteira é estrita: a que
     * completa exatamente N dias ainda fica.
     *
     * @return int quantas inscrições foram apagadas
     */
    public static function cleanup(int $days): int
    {
        $cutoff = self::cutoff($days);
        return self::deleteRows(
            'blocked_by IS NULL'
                . ' AND ((status = ? AND cancelled_at < ?)'
                . ' OR (status = ? AND updated_at < ? AND (hold_until IS NULL OR hold_until <= ?)))',
            [self::CANCELLED, $cutoff, self::PENDING, $cutoff, self::now()]
        );
    }

    /**
     * Retenção do spam (`bin/velk cleanup:spam-submissions`): apaga, com os
     * arquivos, as bloqueadas há mais de `$days` dias — o par de inscrição
     * da limpeza de envios bloqueados.
     *
     * Conta do `updated_at` (o momento do bloqueio), e não do `created_at`:
     * a que o antispam pegou nasce bloqueada e os dois coincidem, mas a
     * confirmada de dois meses que a equipe marcou como spam por engano
     * seria apagada na madrugada seguinte, sem janela para o "não é spam".
     * Assim toda bloqueada ganha os mesmos `$days` de arrependimento.
     *
     * @return int quantas inscrições foram apagadas
     */
    public static function cleanupBlocked(int $days): int
    {
        return self::deleteRows(
            'blocked_by IS NOT NULL AND updated_at < ?',
            [self::cutoff($days)]
        );
    }

    /**
     * O formato público: o que o helper do tema e o modelo de e-mail veem.
     * Sem token, sem identity_key, sem dados internos. `values` são as
     * respostas gravadas — nunca o que veio num reenvio.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'status'       => $this->status,
            'holds_seat'   => $this->holdsSeat(),
            'email'        => $this->email,
            'seats'        => $this->seats,
            'values'       => $this->data,
            'created_at'   => $this->createdAt,
            'confirmed_at' => $this->confirmedAt,
            'cancelled_at' => $this->cancelledAt,
        ];
    }

    /**
     * O corpo do evento do webhook (sem os valores do formulário).
     *
     * @return array<string,mixed>
     */
    public function webhookArray(?string $previousStatus, string $by): array
    {
        return [
            'id'              => $this->id,
            'status'          => $this->status,
            'previous_status' => $previousStatus,
            'email'           => $this->email,
            'seats'           => $this->seats,
            'created_at'      => $this->createdAt,
            'confirmed_at'    => $this->confirmedAt,
            'cancelled_at'    => $this->cancelledAt,
            'cancelled_by'    => $this->cancelledBy,
            'member_id'       => $this->memberId,
            'by'              => $by,
        ];
    }

    /**
     * Lugares ocupados no formulário: confirmadas + pendentes com reserva
     * valendo. Pendente vencida, sem reserva, cancelada ou bloqueada não
     * conta. Conta LUGARES (`seats`), não linhas.
     *
     * `blocked_by IS NULL` por clareza: a bloqueada já não tem reserva (e a
     * confirmada que vai para o spam é cancelada antes), mas quem lê a
     * consulta não precisa saber disso para confiar no número.
     */
    public static function seatsTaken(string $formId): int
    {
        return (int) App::instance()->db->fetchColumn(
            'SELECT COALESCE(SUM(seats), 0) FROM registrations
             WHERE form_id = ? AND blocked_by IS NULL
               AND (status = ? OR (status = ? AND hold_until IS NOT NULL AND hold_until > ?))',
            [$formId, self::CONFIRMED, self::PENDING, self::now()]
        );
    }

    /**
     * Quantas inscrições em cada situação — fora do spam.
     *
     * @return array{pending:int,confirmed:int,cancelled:int}
     */
    public static function countByStatus(string $formId): array
    {
        $out = [self::PENDING => 0, self::CONFIRMED => 0, self::CANCELLED => 0];
        $rows = App::instance()->db->fetchAll(
            'SELECT status, COUNT(*) AS n FROM registrations WHERE form_id = ? AND blocked_by IS NULL GROUP BY status',
            [$formId]
        );
        foreach ($rows as $row) {
            if (array_key_exists($row['status'], $out)) {
                $out[$row['status']] = (int) $row['n'];
            }
        }
        return $out;
    }

    /**
     * Quantas o antispam (ou a equipe) bloqueou — o `FormSubmission::countSpam()`
     * da inscrição. Nunca soma com `countByStatus()`: "quantos inscritos eu
     * tenho" não inclui bot.
     */
    public static function countSpam(string $formId): int
    {
        return (int) App::instance()->db->fetchColumn(
            'SELECT COUNT(*) FROM registrations WHERE form_id = ? AND blocked_by IS NOT NULL',
            [$formId]
        );
    }

    /**
     * Cláusulas de filtro da lista do painel, concatenáveis após
     * "WHERE form_id = ?" — o `FormSubmission::filterWhere()` da inscrição,
     * compartilhado entre `filteredRecent()` e `countFiltered()` para os dois
     * nunca divergirem. Pura.
     *
     *   - `spam`: o recorte spam/normal mora AQUI pelo mesmo motivo de lá —
     *     o default seguro. Ausência de chave = só fora do spam.
     *   - `status`: uma chave de `STATUS_FILTERS` (`active`, `confirmed`,
     *     `pending`, `cancelled`). Ausente, `all` ou desconhecido = sem
     *     recorte; o padrão do painel (`DEFAULT_FILTER`) é o painel quem
     *     escolhe, como o de completude no envio.
     *   - `date_from`/`date_to` (`Y-m-d`): `date_to` inclusivo até o fim do dia.
     *   - `spam => 'all'`, `after_id` (int) e `created_since` (`Y-m-d H:i:s`):
     *     da API; ausentes, a saída é a de sempre.
     *
     * @param array<string,mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    public static function filterWhere(array $filters): array
    {
        // `spam => 'all'` (a API, `include=spam`): sem recorte de spam.
        $spam = $filters['spam'] ?? null;
        if ($spam === 'all') {
            $sql = '';
        } else {
            $sql = empty($spam) ? ' AND blocked_by IS NULL' : ' AND blocked_by IS NOT NULL';
        }
        $params = [];

        $status = $filters['status'] ?? null;
        $statuses = is_string($status) ? (self::STATUS_FILTERS[$status] ?? null) : null;
        if ($statuses !== null) {
            $sql .= ' AND status IN (' . implode(', ', array_fill(0, count($statuses), '?')) . ')';
            array_push($params, ...$statuses);
        }

        if (!empty($filters['date_from'])) {
            $sql .= ' AND created_at >= ?';
            $params[] = $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $sql .= ' AND created_at <= ?';
            $params[] = $filters['date_to'] . ' 23:59:59';
        }

        // Recortes da API (`since=`): depois de um id, ou a partir de um instante.
        if (isset($filters['after_id'])) {
            $sql .= ' AND id > ?';
            $params[] = (int) $filters['after_id'];
        }
        if (!empty($filters['created_since'])) {
            $sql .= ' AND created_at >= ?';
            $params[] = (string) $filters['created_since'];
        }

        return [$sql, $params];
    }

    /**
     * Uma página da lista do painel, da mais nova para a mais antiga. `id`
     * desempata o mesmo segundo, para a paginação não repetir nem pular
     * linha entre duas páginas.
     *
     * @param int $limit 0 = sem limite
     * @return list<self>
     */
    public static function filteredRecent(string $formId, array $filters = [], int $limit = 50, int $offset = 0): array
    {
        [$where, $extraParams] = self::filterWhere($filters);
        $sql = 'SELECT * FROM registrations WHERE form_id = ?' . $where . ' ORDER BY created_at DESC, id DESC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
        }
        $rows = App::instance()->db->fetchAll($sql, array_merge([$formId], $extraParams));
        return array_map(static fn(array $r): self => self::fromRow($r), $rows);
    }

    public static function countFiltered(string $formId, array $filters = []): int
    {
        [$where, $extraParams] = self::filterWhere($filters);
        return (int) App::instance()->db->fetchColumn(
            'SELECT COUNT(*) FROM registrations WHERE form_id = ?' . $where,
            array_merge([$formId], $extraParams)
        );
    }

    /**
     * PURO — a consulta de UM bloco da exportação em CSV: keyset por id, da
     * mais nova para a mais antiga (ver `FormSubmission::exportQuery()`, de
     * onde vem o porquê de keyset em vez de OFFSET).
     *
     * Dos filtros só passam `date_from`, `date_to` e `status`, e `status`
     * só como `confirmed` (o padrão: a lista de inscritos) ou `active`
     * (confirmadas e pendentes — o `pending=1` do painel, o `--pending` do
     * CLI). Qualquer outra coisa vira `confirmed`, e `spam` nunca chega:
     * cancelada e bloqueada nunca saem no arquivo, e isso é propriedade da
     * exportação, não de cada chamador lembrar.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function exportQuery(string $formId, array $filters, ?int $belowId, int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('exportQuery: o bloco precisa ter pelo menos 1 linha.');
        }
        $safe = array_intersect_key($filters, ['date_from' => true, 'date_to' => true]);
        $safe['status'] = ($filters['status'] ?? null) === 'active' ? 'active' : 'confirmed';
        [$where, $params] = self::filterWhere($safe);
        $sql = 'SELECT * FROM registrations WHERE form_id = ?' . $where;
        $args = array_merge([$formId], $params);
        if ($belowId !== null) {
            $sql .= ' AND id < ?';
            $args[] = $belowId;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . (int) $limit;
        return [$sql, $args];
    }

    /**
     * Todas as inscrições da exportação, em blocos de `$chunk` — mesmo
     * contrato de `FormSubmission::exportRows()`: a PRIMEIRA consulta roda na
     * chamada (banco fora do ar aparece antes de qualquer byte do arquivo), e
     * uma exportação vazia volta como lista vazia.
     *
     * @return iterable<self>
     */
    public static function exportRows(string $formId, array $filters, int $chunk = 500): iterable
    {
        $rows = self::exportBlocks($formId, $filters, $chunk);
        $rows->current();
        return $rows->valid() ? $rows : [];
    }

    /** @return \Generator<int, self> */
    private static function exportBlocks(string $formId, array $filters, int $chunk): \Generator
    {
        $belowId = null;
        do {
            [$sql, $args] = self::exportQuery($formId, $filters, $belowId, $chunk);
            $rows = App::instance()->db->fetchAll($sql, $args);
            foreach ($rows as $row) {
                $r = self::fromRow($row);
                $belowId = $r->id;
                yield $r;
            }
        } while (count($rows) === $chunk);
    }

    /** `now() - $days` dias, para as duas limpezas. */
    private static function cutoff(int $days): string
    {
        return (new \DateTimeImmutable(self::now()))
            ->modify('-' . max(0, $days) . ' days')
            ->format('Y-m-d H:i:s');
    }

    /**
     * Apaga as inscrições que batem com `$where`, com os arquivos.
     *
     * O DELETE repete o critério: entre a leitura e a exclusão a inscrição
     * pode ter mudado — confirmada pela pessoa, reenviada pela equipe
     * (reserva renovada), tirada do spam — e aí ela fica. Os arquivos só
     * saem depois que a linha saiu de fato.
     *
     * @param list<mixed> $params
     */
    private static function deleteRows(string $where, array $params): int
    {
        $db = App::instance()->db;
        $deleted = 0;
        foreach ($db->fetchAll('SELECT * FROM registrations WHERE ' . $where, $params) as $row) {
            $gone = $db->query(
                'DELETE FROM registrations WHERE id = ? AND (' . $where . ')',
                array_merge([(int) $row['id']], $params)
            )->rowCount();
            if ($gone === 1) {
                self::fromRow($row)->deleteUploadedFiles();
                $deleted++;
            }
        }
        return $deleted;
    }

    /** @param array<string,mixed> $set */
    private function persist(array $set): void
    {
        $set['updated_at'] = self::now();
        App::instance()->db->update('registrations', $set, ['id' => $this->id]);
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new self();
        $r->hydrateLeadFields($row);
        $r->email = (string) $row['email'];
        $r->identityKey = (string) $row['identity_key'];
        $r->memberId = $row['member_id'] === null ? null : (int) $row['member_id'];
        $r->status = (string) $row['status'];
        $r->seats = (int) $row['seats'];
        $r->locale = $row['locale'];
        $r->holdUntil = $row['hold_until'];
        $r->confirmedAt = $row['confirmed_at'];
        $r->cancelledAt = $row['cancelled_at'];
        $r->cancelledBy = $row['cancelled_by'];
        $r->personEmailAt = $row['person_email_at'];
        $r->personEmailStatus = $row['person_email_status'];
        $r->personEmailError = $row['person_email_error'];
        return $r;
    }
}
