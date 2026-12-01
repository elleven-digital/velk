<?php

declare(strict_types=1);

namespace Velk\Api\Controllers;

use Velk\Api\ApiContext;
use Velk\Api\ApiError;
use Velk\Api\ApiFieldInput;
use Velk\Api\ApiInput;
use Velk\Api\ApiPermissions;
use Velk\Api\ApiResponse;
use Velk\Api\ApiTranslations;
use Velk\Api\Presenter;
use Velk\App;
use Velk\Models\Option;
use Velk\Response;
use Velk\Services\OptionService;

/**
 * `/options/{group}`: os grupos de opções do site.json. Os embutidos
 * (`subscriptions`) ficam de fora: 404, mesmo que o token tenha a área
 * gravada à mão. Não há criar nem excluir: o grupo existe pelo site.json.
 */
final class OptionController
{
    /** Chaves que o GET devolve e a escrita ignora (ida e volta). */
    private const READ_ONLY = ['group', 'label'];

    private const WRITABLE = ['fields', 'translations'];

    public static function show(ApiContext $ctx, array $params): Response
    {
        $group = self::area($ctx, $params, ApiPermissions::READ);
        return ApiResponse::data(Presenter::option($group, App::instance()->config));
    }

    /**
     * PATCH: os `fields` do corpo são mesclados sobre os valores gravados
     * (o que não veio fica) e as traduções por idioma, campo a campo. Checa o
     * corpo inteiro e junta os erros antes de gravar.
     */
    public static function update(ApiContext $ctx, array $params): Response
    {
        $group = self::area($ctx, $params, ApiPermissions::WRITE);
        $config = App::instance()->config;
        $def = $config->optionGroup($group) ?? [];
        $defs = $config->resolveFields((array) ($def['fields'] ?? []));
        $body = $ctx->request->json();
        $errors = [];
        $warnings = [];

        ApiInput::rejectUnknown($body, array_merge(self::READ_ONLY, self::WRITABLE), $errors);

        $existing = Option::getGroup($group);
        $values = $existing;
        if (array_key_exists('fields', $body)) {
            $result = ApiFieldInput::normalize($defs, $body['fields'], $existing, false, 'fields');
            $errors += $result['errors'];
            array_push($warnings, ...$result['warnings']);
            $values = $result['values'];
        }

        $updates = [];
        if (array_key_exists('translations', $body)) {
            $incoming = $body['translations'];
            if (($def['translatable'] ?? true) === false) {
                // O grupo não tem traduções; `{}` (o que o GET devolve) passa.
                if (!ApiFieldInput::isObject($incoming) || $incoming !== []) {
                    $errors['translations'] = __raw('api.translations.not_translatable');
                }
            } else {
                $incoming = self::onlyFields($incoming, $errors);
                $result = ApiTranslations::updates(
                    $incoming,
                    Option::getTranslations($group),
                    $defs,
                    $values
                );
                $errors += $result['errors'];
                array_push($warnings, ...$result['warnings']);
                $updates = $result['fields'];
            }
        }

        if ($errors !== []) {
            throw ApiError::validation($errors);
        }

        OptionService::save($group, $values, $updates);
        return ApiResponse::data(Presenter::option($group, $config), 200, $warnings);
    }

    /**
     * O grupo da rota: só os do site.json; senão 404. O 403 vem depois, com
     * a ação da rota.
     */
    private static function area(ApiContext $ctx, array $params, string $action): string
    {
        $group = (string) ($params['group'] ?? '');
        if (!isset(((array) App::instance()->config->site('options', []))[$group])) {
            throw ApiError::notFound();
        }
        $ctx->requirePermission("options:{$group}", $action);
        return $group;
    }

    /**
     * Opções não têm título nem slug por idioma: de cada idioma só `fields`
     * vale. Outra chave é erro (a validação do resto fica com o
     * ApiTranslations); o valor que não é objeto passa adiante para ele recusar.
     *
     * @param array<string,string> $errors
     */
    private static function onlyFields(mixed $incoming, array &$errors): mixed
    {
        if (!ApiFieldInput::isObject($incoming)) {
            return $incoming;
        }
        foreach ($incoming as $code => $entry) {
            if (!ApiFieldInput::isObject($entry)) {
                continue;
            }
            foreach (array_keys($entry) as $key) {
                if ($key !== 'fields') {
                    $errors["translations.{$code}.{$key}"] = __raw('api.field.unknown');
                    unset($incoming[$code][$key]);
                }
            }
        }
        return $incoming;
    }
}
