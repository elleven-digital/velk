<?php

declare(strict_types=1);

namespace Velk;

use Velk\Models\User;

final class Auth
{
    /** Carimbo do último uso do painel, na sessão. */
    public const SEEN_KEY = '_admin_seen_at';

    /** Marca da senha com que o login foi feito, na sessão. */
    private const CREDENTIAL_KEY = '_admin_credential';

    /** Padrão de ADMIN_SESSION_LIFETIME: 2 dias sem usar o painel. */
    public const DEFAULT_LIFETIME = 60 * 60 * 24 * 2;

    private Database $db;
    private Session $session;
    private ?User $cachedUser = null;
    private int $lifetime;
    private bool $expired = false;

    /**
     * `$lifetime`: segundos sem usar o painel até o login cair
     * (ADMIN_SESSION_LIFETIME). Contados do último uso — ver touch().
     */
    public function __construct(Database $db, Session $session, int $lifetime = self::DEFAULT_LIFETIME)
    {
        $this->db = $db;
        $this->session = $session;
        // Zero ou negativo é configuração quebrada: vale o padrão, não "cair já".
        $this->lifetime = $lifetime > 0 ? max(60, $lifetime) : self::DEFAULT_LIFETIME;
    }

    /**
     * Check credentials WITHOUT creating a session. Returns the User on
     * success, null on failure. Split from attempt() so the 2FA flow
     * can verify the password first and only establish the session
     * after the emailed code checks out.
     */
    public function validate(string $email, string $password): ?User
    {
        $row = $this->db->fetch(
            'SELECT * FROM users WHERE email = ? LIMIT 1',
            [strtolower(trim($email))]
        );

        if ($row === null) {
            // Dummy verify keeps timing roughly constant between "email
            // not found" and "wrong password" — same as MemberAuth.
            password_verify($password, DecoyHash::like($this->db, 'users'));
            return null;
        }

        if (!password_verify($password, $row['password_hash'])) {
            return null;
        }

        return User::fromRow($row);
    }

    /**
     * Establish the session for an already-verified user. Regenerates
     * the session id (fixation defense). Callers are responsible for
     * having ACTUALLY verified the user — via validate() or a completed
     * 2FA challenge.
     */
    public function login(User $user): void
    {
        $this->session->regenerate();
        // O token dos formulários de antes do login não vale depois dele.
        $this->session->forget('_csrf');
        $this->session->put('user_id', $user->id);
        $this->session->put(self::SEEN_KEY, time());
        $this->session->rememberCredential(
            self::CREDENTIAL_KEY,
            (string) $this->db->fetchColumn('SELECT password_hash FROM users WHERE id = ?', [$user->id])
        );
        $this->cachedUser = $user;
        $this->expired = false;
    }

    /**
     * One-step credential check + session. Kept for flows without 2FA
     * (and for BC) — composes the two halves above.
     */
    public function attempt(string $email, string $password): bool
    {
        $user = $this->validate($email, $password);
        if ($user === null) {
            return false;
        }
        $this->login($user);
        return true;
    }

    /**
     * Há um admin logado: dentro do limite de inatividade, com a conta de pé e
     * a mesma senha de quando entrou. Só confere: quem conta como uso é
     * touch(), chamado pelas telas do painel; o site público perguntar se há
     * admin (a prévia de rascunho) não renova nada.
     */
    public function check(): bool
    {
        return $this->user() !== null;
    }

    /**
     * A sessão tem um login do painel dentro do limite de inatividade? Passado
     * o limite, ele sai da sessão (o de membro, se houver, fica).
     */
    private function hasLiveLogin(): bool
    {
        if (!$this->session->has('user_id')) {
            return false;
        }
        if ($this->session->idleExpired(self::SEEN_KEY, $this->lifetime)) {
            $this->session->forget('user_id');
            $this->cachedUser = null;
            $this->expired = true;
            return false;
        }
        return true;
    }

    /** O login caiu por inatividade nesta requisição? (O painel avisa no login.) */
    public function expiredThisRequest(): bool
    {
        return $this->expired;
    }

    /**
     * Uso do painel: renova o prazo. Chamado pelo construtor das telas do
     * admin (Controller) — abrir, salvar, subir um arquivo, reordenar.
     */
    public function touch(): void
    {
        if ($this->check()) {
            $this->session->markActive(self::SEEN_KEY);
        }
    }

    public function user(): ?User
    {
        if (!$this->hasLiveLogin()) {
            return null;
        }
        if ($this->cachedUser !== null) {
            return $this->cachedUser;
        }

        $userId = $this->session->get('user_id');
        if (!is_int($userId) && !is_numeric($userId)) {
            return null;
        }

        $row = $this->db->fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [(int) $userId]);
        if ($row === null || !$this->session->credentialHolds(self::CREDENTIAL_KEY, (string) $row['password_hash'])) {
            // Conta apagada, ou senha trocada depois deste login.
            $this->session->forget('user_id');
            $this->session->forget(self::CREDENTIAL_KEY);
            return null;
        }

        $this->cachedUser = User::fromRow($row);
        return $this->cachedUser;
    }

    public function logout(): void
    {
        $this->session->forget('user_id');
        $this->session->forget(self::SEEN_KEY);
        $this->session->forget(self::CREDENTIAL_KEY);
        $this->session->regenerate();
        $this->cachedUser = null;
    }
}
