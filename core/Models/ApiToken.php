<?php

declare(strict_types=1);

namespace Velk\Models;

use Velk\App;

/**
 * Token de acesso à API REST. O banco guarda só o hash; o token puro é
 * devolvido uma vez por create().
 */
final class ApiToken
{
    public const PREFIX = 'velk_';

    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const LENGTH = 40;

    public int $id;
    public string $name;
    public ?string $description = null;
    public string $tokenHint;
    /** @var array<mixed> */
    public array $permissions = [];
    public ?string $expiresAt = null;
    public ?string $lastUsedAt = null;
    public string $createdAt;
    public string $updatedAt;

    public static function fromRow(array $row): self
    {
        $t = new self();
        $t->id = (int) $row['id'];
        $t->name = (string) $row['name'];
        $t->description = $row['description'] ?? null;
        $t->tokenHint = (string) $row['token_hint'];
        $decoded = json_decode((string) ($row['permissions'] ?? ''), true);
        $t->permissions = is_array($decoded) ? $decoded : [];
        $t->expiresAt = $row['expires_at'] ?? null;
        $t->lastUsedAt = $row['last_used_at'] ?? null;
        $t->createdAt = (string) $row['created_at'];
        $t->updatedAt = (string) $row['updated_at'];
        return $t;
    }

    /**
     * `velk_` + 40 caracteres base62. Cada byte de random_bytes só vale se
     * ficar abaixo de 248 (4 * 62), o que elimina o viés de módulo.
     */
    public static function generatePlain(): string
    {
        $out = '';
        while (strlen($out) < self::LENGTH) {
            foreach (str_split(random_bytes(self::LENGTH)) as $char) {
                $byte = ord($char);
                if ($byte >= 248) {
                    continue;
                }
                $out .= self::ALPHABET[$byte % 62];
                if (strlen($out) === self::LENGTH) {
                    break;
                }
            }
        }
        return self::PREFIX . $out;
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function hint(string $plain): string
    {
        return substr($plain, 0, 9) . '…';
    }

    /**
     * @param array<mixed> $permissions
     * @return array{token: self, plain: string}
     */
    public static function create(string $name, ?string $description, array $permissions, ?string $expiresAt): array
    {
        $plain = self::generatePlain();
        $now = date('Y-m-d H:i:s');
        $id = App::instance()->db->insert('api_tokens', [
            'name'        => $name,
            'description' => $description,
            'token_hash'  => self::hash($plain),
            'token_hint'  => self::hint($plain),
            'permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'expires_at'  => $expiresAt,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $token = self::find($id) ?? throw new \RuntimeException('Failed to create API token.');
        return ['token' => $token, 'plain' => $plain];
    }

    public static function find(int $id): ?self
    {
        $row = App::instance()->db->fetch('SELECT * FROM api_tokens WHERE id = ? LIMIT 1', [$id]);
        return $row === null ? null : self::fromRow($row);
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        $rows = App::instance()->db->fetchAll('SELECT * FROM api_tokens ORDER BY created_at DESC, id DESC');
        return array_map(fn($r) => self::fromRow($r), $rows);
    }

    public static function findActiveByPlain(string $plain, string $now): ?self
    {
        $row = App::instance()->db->fetch(
            'SELECT * FROM api_tokens WHERE token_hash = ? AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
            [self::hash($plain), $now]
        );
        return $row === null ? null : self::fromRow($row);
    }

    /**
     * @param array<mixed> $permissions
     */
    public function save(string $name, ?string $description, array $permissions, ?string $expiresAt): void
    {
        $this->updatedAt = date('Y-m-d H:i:s');
        App::instance()->db->update('api_tokens', [
            'name'        => $name,
            'description' => $description,
            'permissions' => json_encode($permissions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'expires_at'  => $expiresAt,
            'updated_at'  => $this->updatedAt,
        ], ['id' => $this->id]);
        $this->name = $name;
        $this->description = $description;
        $this->permissions = $permissions;
        $this->expiresAt = $expiresAt;
    }

    public function delete(): void
    {
        App::instance()->db->delete('api_tokens', ['id' => $this->id]);
    }

    /**
     * Marca o último uso, no máximo uma vez por minuto, para não gravar a
     * cada requisição da API.
     */
    public function touch(string $now): void
    {
        $threshold = date('Y-m-d H:i:s', strtotime($now) - 60);
        App::instance()->db->query(
            'UPDATE api_tokens SET last_used_at = ? WHERE id = ? AND (last_used_at IS NULL OR last_used_at < ?)',
            [$now, $this->id, $threshold]
        );
        $this->lastUsedAt = (string) App::instance()->db->fetchColumn(
            'SELECT last_used_at FROM api_tokens WHERE id = ?',
            [$this->id]
        );
    }
}
