<?php

declare(strict_types=1);

namespace Velk\Api\Controllers;

use Velk\Api\ApiContext;
use Velk\Api\ApiError;
use Velk\Api\ApiInput;
use Velk\Api\ApiPermissions;
use Velk\Api\ApiResponse;
use Velk\Api\Presenter;
use Velk\App;
use Velk\Models\FormSubmission;
use Velk\Models\Registration;
use Velk\Response;
use Velk\Services\LeadFile;

/**
 * Só leitura dos envios (`/forms/{id}/submissions`) e das inscrições
 * (`/forms/{id}/registrations`) de um formulário. Formulário de inscrição
 * não grava envios, e o inverso: a rota errada é 404 com a certa na mensagem.
 *
 * Formulário inexistente é 404 antes de olhar a permissão (a área
 * `forms:{id}` nem existe); sem `forms:{id}` de leitura, 403.
 */
final class FormController
{
    public static function submissions(ApiContext $ctx, array $params): Response
    {
        $id = self::form($ctx, $params, false);
        $filters = self::filters($ctx->request->request->query, false);

        $page = $ctx->request->page();
        $perPage = $ctx->request->perPage();
        $total = FormSubmission::countFiltered($id, $filters);
        $rows = FormSubmission::filteredRecent($id, $filters, $perPage, ($page - 1) * $perPage);

        return ApiResponse::list(array_map([Presenter::class, 'submission'], $rows), $page, $perPage, $total);
    }

    public static function submission(ApiContext $ctx, array $params): Response
    {
        return ApiResponse::data(Presenter::submission(self::findSubmission($ctx, $params)));
    }

    public static function submissionFile(ApiContext $ctx, array $params): Response
    {
        $lead = self::findSubmission($ctx, $params);
        return LeadFile::response($lead->data, (string) ($params['field'] ?? '')) ?? throw ApiError::notFound();
    }

    public static function registrations(ApiContext $ctx, array $params): Response
    {
        $id = self::form($ctx, $params, true);
        $filters = self::filters($ctx->request->request->query, true);

        $page = $ctx->request->page();
        $perPage = $ctx->request->perPage();
        $total = Registration::countFiltered($id, $filters);
        $rows = Registration::filteredRecent($id, $filters, $perPage, ($page - 1) * $perPage);

        return ApiResponse::list(array_map([Presenter::class, 'registration'], $rows), $page, $perPage, $total);
    }

    public static function registration(ApiContext $ctx, array $params): Response
    {
        return ApiResponse::data(Presenter::registration(self::findRegistration($ctx, $params)));
    }

    public static function registrationFile(ApiContext $ctx, array $params): Response
    {
        $lead = self::findRegistration($ctx, $params);
        return LeadFile::response($lead->data, (string) ($params['field'] ?? '')) ?? throw ApiError::notFound();
    }

    /**
     * O formulário da rota, do tipo da rota (`$registrations`): 404 se não
     * existe ou se é do outro tipo, 403 se o token não lê `forms:{id}`.
     */
    private static function form(ApiContext $ctx, array $params, bool $registrations): string
    {
        $id = (string) ($params['id'] ?? '');
        $forms = (array) App::instance()->config->site('forms', []);
        if ($id === '' || !isset($forms[$id]) || !is_array($forms[$id])) {
            throw ApiError::notFound();
        }
        $ctx->requirePermission("forms:{$id}", ApiPermissions::READ);
        if ((App::instance()->config->formRegistration($id) !== null) !== $registrations) {
            throw ApiError::wrongFormKind(!$registrations);
        }
        return $id;
    }

    /** O envio da rota, do formulário da rota; senão 404. */
    private static function findSubmission(ApiContext $ctx, array $params): FormSubmission
    {
        $id = self::form($ctx, $params, false);
        $lead = FormSubmission::find((int) ($params['sid'] ?? 0));
        if ($lead === null || $lead->formId !== $id) {
            throw ApiError::notFound();
        }
        return $lead;
    }

    /** A inscrição da rota, do formulário da rota; senão 404. */
    private static function findRegistration(ApiContext $ctx, array $params): Registration
    {
        $id = self::form($ctx, $params, true);
        $lead = Registration::find((int) ($params['rid'] ?? 0));
        if ($lead === null || $lead->formId !== $id) {
            throw ApiError::notFound();
        }
        return $lead;
    }

    /**
     * Os filtros da lista no formato do `filterWhere()` do modelo. Por
     * padrão sem spam e (nos envios) só os completos; `include=spam,incomplete`
     * traz os dois. `since` e `status` inválidos, ou de tipo errado, são 422.
     *
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private static function filters(array $query, bool $registrations): array
    {
        $errors = [];
        $filters = [];

        if (array_key_exists('include', $query)) {
            $allowed = $registrations ? ['spam'] : ['spam', 'incomplete'];
            $include = is_string($query['include']) ? array_map('trim', explode(',', $query['include'])) : null;
            if ($include === null || array_diff($include, $allowed) !== []) {
                $errors['include'] = __raw('api.query.invalid_include');
            } else {
                if (in_array('spam', $include, true)) {
                    $filters['spam'] = 'all';
                }
                if (in_array('incomplete', $include, true)) {
                    $filters['completeness'] = 'all';
                }
            }
        }

        if (array_key_exists('since', $query)) {
            $since = $query['since'];
            if (ApiInput::isId($since)) {
                $filters['after_id'] = (int) $since;
            } elseif (($date = ApiInput::dateTime($since)) !== null) {
                $filters['created_since'] = $date;
            } else {
                $errors['since'] = __raw('api.query.invalid_since');
            }
        }

        if ($registrations && array_key_exists('status', $query)) {
            if (!is_string($query['status']) || !isset(Registration::STATUS_FILTERS[$query['status']])) {
                $errors['status'] = __raw('api.query.invalid_status');
            } else {
                $filters['status'] = $query['status'];
            }
        }

        if ($errors !== []) {
            throw ApiError::validation($errors);
        }
        return $filters;
    }
}
