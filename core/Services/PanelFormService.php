<?php

declare(strict_types=1);

namespace Velk\Services;

use Velk\App;
use Velk\Models\FormSubmission;
use Velk\Models\Registration;

/**
 * O que o painel faz com os formulários criados a partir de `form_templates`
 * (AGENTS.md, "Form templates"): de que tipo é cada template, quantos registros um
 * formulário tem e apagar tudo dele.
 */
final class PanelFormService
{
    /**
     * Tabelas de ajuste por formulário, apagadas junto. Os registros
     * (envios e inscrições) vão um a um, com os arquivos.
     */
    private const SETTINGS_TABLES = ['form_settings', 'registration_settings', 'form_recipients'];

    /**
     * O template gera inscrições? É o que decide em que aba do painel ele
     * aparece (Formulários ou Inscrições). Segue a presença da chave, como
     * `Config::formRegistration()`; um `registration` malformado o
     * `schema:validate` recusa.
     */
    public static function templateIsRegistration(string $key): bool
    {
        $tpl = App::instance()->config->formTemplate($key);
        return $tpl !== null && is_array($tpl['registration'] ?? null);
    }

    /**
     * Os templates de um tipo do índice: `messages` ou `registrations`.
     *
     * @return array<string,array>
     */
    public static function templatesOfType(string $type): array
    {
        $out = [];
        foreach (App::instance()->config->formTemplates() as $key => $tpl) {
            if (!is_array($tpl)) continue;
            if (self::templateIsRegistration((string) $key) === ($type === 'registrations')) {
                $out[(string) $key] = $tpl;
            }
        }
        return $out;
    }

    /**
     * O que o `schema:validate` acusa sobre os formulários do painel — o
     * que depende do banco, e por isso não vem do site.json:
     *
     * - erro: id do site.json que já é de um formulário do painel. Os dados
     *   de formulário são chaveados só pelo id; os dois se misturariam
     *   (envios, inscrições, destinatários, conversão);
     * - aviso: formulário do painel cujo template sumiu do site.json. Ele
     *   some do painel e do site, mas os registros ficam no banco.
     *
     * @param list<array{id:string,template:string,label:string}> $rows
     * @return array{issues:list<string>, warnings:list<string>}
     */
    public static function schemaProblems(array $rows): array
    {
        $config = App::instance()->config;
        $static = $config->staticForms();
        $issues = $warnings = [];
        foreach ($rows as $row) {
            if (array_key_exists($row['id'], $static)) {
                $issues[] = "site.json form \"{$row['id']}\" uses the id of a form created in the panel — their submissions, registrations and settings would mix. Rename the form in site.json.";
            } elseif ($config->formTemplate($row['template']) === null) {
                $warnings[] = "Panel form \"{$row['id']}\" uses template \"{$row['template']}\", which is no longer in form_templates — it is hidden from the panel and the site.";
            }
        }
        return ['issues' => $issues, 'warnings' => $warnings];
    }

    /**
     * Tudo o que apagar o formulário levaria — spam e etapas pendentes
     * incluídos: a confirmação não pode prometer menos do que some.
     *
     * @return array{submissions:int, registrations:int}
     */
    public static function counts(string $id): array
    {
        $db = App::instance()->db;
        return [
            'submissions' => (int) $db->fetchColumn('SELECT COUNT(*) FROM form_submissions WHERE form_id = ?', [$id]),
            'registrations' => (int) $db->fetchColumn('SELECT COUNT(*) FROM registrations WHERE form_id = ?', [$id]),
        ];
    }

    /**
     * Apaga o formulário e tudo dele: envios e inscrições com os arquivos,
     * ajustes, destinatários e a linha em `forms`.
     *
     * Sem webhook nem e-mail: quem apaga o formulário apaga o evento, não
     * cancela inscrição por inscrição. A linha em `forms` sai POR ÚLTIMO: se
     * o processo cair no meio, o formulário continua no painel e apagar de
     * novo termina o serviço. Sem dado nenhum com o id, ele pode voltar a
     * ser usado (`PanelForm::generateId()`).
     */
    public static function delete(string $id): void
    {
        $db = App::instance()->db;
        foreach ($db->fetchAll('SELECT * FROM form_submissions WHERE form_id = ?', [$id]) as $row) {
            FormSubmission::fromRow($row)->deleteWithFiles();
        }
        foreach ($db->fetchAll('SELECT * FROM registrations WHERE form_id = ?', [$id]) as $row) {
            Registration::fromRow($row)->deleteWithFiles();
        }
        $db->transaction(static function ($db) use ($id): void {
            foreach (self::SETTINGS_TABLES as $table) {
                $db->delete($table, ['form_id' => $id]);
            }
            $db->delete('forms', ['id' => $id]);
        });
    }
}
