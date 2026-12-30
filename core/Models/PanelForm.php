<?php

declare(strict_types=1);

namespace Velk\Models;

use Velk\App;

/**
 * Formulário criado pelo cliente no painel, a partir de um `form_templates`
 * do site.json (tabela `forms`).
 *
 * A linha é mínima de propósito: id, template e nome. Campos, mensagens e o
 * modo de inscrição vêm do template; o `Config::mergePanelForms()` junta tudo
 * no boot e, daí em diante, o formulário é igual a um do site.json para o
 * resto do sistema.
 *
 * O id nasce do nome e NUNCA muda: envios, inscrições, links de confirmação
 * e conversões são chaveados por ele.
 */
final class PanelForm
{
    /** Ids que colidiriam com rotas do painel (`/admin/forms/new`). */
    public const RESERVED_IDS = ['new', 'create'];
    /** O tamanho de `form_submissions.form_id` e `form_recipients.form_id`. */
    public const MAX_ID = 100;
    /** Id de quem dá um nome que não vira slug ("!!!", só emoji). */
    public const FALLBACK_ID = 'formulario';

    /**
     * Tabelas onde um `form_id` deixa rastro. Um id com linha em qualquer
     * uma delas está tomado, mesmo sem formulário: um formulário novo com
     * aquele id herdaria envios, inscrições, destinatários e links.
     */
    private const DATA_TABLES = ['form_submissions', 'registrations', 'form_settings', 'registration_settings', 'form_recipients'];

    public string $id;
    public string $template;
    public string $label;
    public string $createdAt;
    public string $updatedAt;

    public static function fromRow(array $row): self
    {
        $f = new self();
        $f->id = (string) $row['id'];
        $f->template = (string) $row['template'];
        $f->label = (string) $row['label'];
        $f->createdAt = (string) ($row['created_at'] ?? '');
        $f->updatedAt = (string) ($row['updated_at'] ?? '');
        return $f;
    }

    /**
     * As linhas para a fusão no Config. Sem a tabela (site antes da
     * migration, CLI de setup) devolve [] — a fusão então não faz nada.
     *
     * @return list<array{id:string,template:string,label:string}>
     */
    public static function rows(): array
    {
        try {
            $rows = App::instance()->db->fetchAll('SELECT id, template, label FROM forms ORDER BY id');
        } catch (\PDOException) {
            return [];
        }
        return array_map(static fn(array $r): array => [
            'id' => (string) $r['id'],
            'template' => (string) $r['template'],
            'label' => (string) $r['label'],
        ], $rows);
    }

    public static function find(string $id): ?self
    {
        $row = App::instance()->db->fetch('SELECT * FROM forms WHERE id = ? LIMIT 1', [$id]);
        return $row === null ? null : self::fromRow($row);
    }

    /** @return list<self> ordenados pelo nome */
    public static function all(?string $template = null): array
    {
        $db = App::instance()->db;
        $rows = $db->remember("panel_forms:{$template}", static fn(): array => $template === null
            ? $db->fetchAll('SELECT * FROM forms ORDER BY label, id')
            : $db->fetchAll('SELECT * FROM forms WHERE template = ? ORDER BY label, id', [$template]));
        return array_map(static fn(array $r): self => self::fromRow($r), $rows);
    }

    public static function create(string $template, string $label): self
    {
        $id = self::generateId($label);
        $now = date('Y-m-d H:i:s');
        App::instance()->db->insert('forms', [
            'id' => $id,
            'template' => $template,
            'label' => $label,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return self::find($id) ?? throw new \RuntimeException('Failed to create form.');
    }

    /**
     * O id para um formulário novo com este nome: o slug do nome, cortado em
     * MAX_ID, com `-2`, `-3`… enquanto estiver tomado. O corte acontece
     * ANTES do sufixo, para o sufixo sempre caber.
     */
    public static function generateId(string $label): string
    {
        // `slugify()` devolve 'item' para slug vazio; aqui o padrão é outro.
        // Com um sufixo fixo, o slug vazio aparece como só o sufixo.
        $empty = slugify($label . ' x') === 'x';
        $base = $empty ? '' : rtrim(substr(slugify($label), 0, self::MAX_ID), '-');
        if ($base === '') {
            $base = self::FALLBACK_ID;
        }
        if (!self::isTaken($base)) {
            return $base;
        }
        // Teto só contra um laço sem fim se `isTaken()` um dia errar.
        for ($n = 2; $n < 10000; $n++) {
            $suffix = '-' . $n;
            $candidate = rtrim(substr($base, 0, self::MAX_ID - strlen($suffix)), '-') . $suffix;
            if (!self::isTaken($candidate)) {
                return $candidate;
            }
        }
        throw new \RuntimeException("No free form id for \"{$base}\".");
    }

    /** Muda o nome; o id fica. */
    public function rename(string $label): void
    {
        $this->label = $label;
        $this->updatedAt = date('Y-m-d H:i:s');
        App::instance()->db->update('forms', ['label' => $label, 'updated_at' => $this->updatedAt], ['id' => $this->id]);
    }

    private static function isTaken(string $id): bool
    {
        if (in_array($id, self::RESERVED_IDS, true)) {
            return true;
        }
        $app = App::instance();
        if (array_key_exists($id, $app->config->staticForms())) {
            return true;
        }
        $db = $app->db;
        if ($db->fetchColumn('SELECT 1 FROM forms WHERE id = ? LIMIT 1', [$id]) !== null) {
            return true;
        }
        foreach (self::DATA_TABLES as $table) {
            if ($db->fetchColumn("SELECT 1 FROM {$table} WHERE form_id = ? LIMIT 1", [$id]) !== null) {
                return true;
            }
        }
        return false;
    }
}
