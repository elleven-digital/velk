<?php

declare(strict_types=1);

namespace Velk\Api\Controllers;

use Velk\Admin\Controllers\MediaController as AdminMedia;
use Velk\Api\ApiContext;
use Velk\Api\ApiError;
use Velk\Api\ApiFieldInput;
use Velk\Api\ApiInput;
use Velk\Api\ApiPermissions;
use Velk\Api\ApiResponse;
use Velk\Api\ApiTranslations;
use Velk\Api\Presenter;
use Velk\Models\Media;
use Velk\Response;
use Velk\Services\MediaService;
use Velk\Services\MediaTooLargeException;
use Velk\Services\TextRules;
use Velk\Services\ValidationException;

/**
 * `/media` e `/media/{id}`: a biblioteca de mídia. O envio e a exclusão são os
 * do MediaService (os mesmos do painel); a API acrescenta o multipart e o
 * alt por idioma.
 */
final class MediaController
{
    private const CATEGORIES = ['image', 'video', 'audio', 'document', 'archive'];

    /** Chaves que o GET devolve e a escrita ignora (ida e volta). */
    private const READ_ONLY = [
        'id', 'url', 'thumb_url', 'filename', 'original_name', 'mime', 'width', 'height',
        'size', 'human_size', 'is_image', 'category', 'created_at',
    ];

    private const WRITABLE = ['alt', 'alt_translations'];

    public static function index(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('media', ApiPermissions::READ);
        $query = $ctx->request->request->query;

        $categories = [];
        if (array_key_exists('category', $query)) {
            if (!is_string($query['category']) || !in_array($query['category'], self::CATEGORIES, true)) {
                throw ApiError::validation(['category' => __raw('api.query.invalid_category')]);
            }
            $categories = [$query['category']];
        }
        $search = '';
        if (array_key_exists('search', $query)) {
            if (!is_string($query['search'])) {
                throw ApiError::validation(['search' => __raw('validation.not_text')]);
            }
            $search = AdminMedia::parseSearch($query['search']);
        }

        $page = $ctx->request->page();
        $perPage = $ctx->request->perPage();
        $total = Media::countFiltered($categories, $search);
        $rows = array_map(
            self::present(...),
            Media::listFiltered($categories, $search, $perPage, ($page - 1) * $perPage)
        );
        return ApiResponse::list($rows, $page, $perPage, $total);
    }

    public static function show(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('media', ApiPermissions::READ);
        return ApiResponse::data(self::present(self::find($params)));
    }

    /**
     * POST multipart: `file` e, opcional, `alt`. O alt é checado antes de
     * gravar o arquivo, para um alt inválido não deixar mídia órfã.
     */
    public static function create(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('media', ApiPermissions::WRITE);
        $request = $ctx->request->request;

        // post_max_size estourado: o PHP descarta o corpo inteiro (arquivo e
        // campos). Só vale para multipart; um JSON no lugar é "sem arquivo".
        $contentType = strtolower((string) ($request->server['CONTENT_TYPE'] ?? ''));
        $length = (int) ($request->server['CONTENT_LENGTH'] ?? 0);
        $limit = ini_bytes((string) ini_get('post_max_size'));
        if (
            str_starts_with($contentType, 'multipart/')
            && AdminMedia::postWasDiscarded($length, $request->post, $request->files)
            // Sem partes e abaixo do teto: multipart vazio, não corpo descartado.
            && $limit > 0 && $length > $limit
        ) {
            throw ApiError::tooLarge();
        }

        $file = $request->file('file');
        if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || !is_string($file['name'] ?? null)) {
            throw ApiError::noFile();
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw ApiError::noFile();
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw ApiError::tooLarge();
        }

        $alt = $request->post['alt'] ?? null;
        $alt = TextRules::text('alt', $alt, 500);
        // O multipart não passa pelo json_decode, que recusaria UTF-8
        // inválido: sem isso o MySQL estrito recusaria a gravação (500).
        if (!mb_check_encoding($alt, 'UTF-8')) {
            throw ApiError::validation(['alt' => __raw('api.field.not_utf8')]);
        }

        $service = new MediaService();
        try {
            $media = $service->upload($file);
        } catch (MediaTooLargeException $e) {
            throw ApiError::tooLarge($e->getMessage());
        } catch (\PDOException $e) {
            throw $e; // falha de banco: 500 genérico, sem vazar a consulta
        } catch (\RuntimeException $e) {
            throw ApiError::uploadFailed($e->getMessage());
        }

        if ($alt !== '') {
            $media = $service->setAlt($media, $alt, null);
        }
        return ApiResponse::data(self::present($media), 201);
    }

    /**
     * PATCH: `alt` substitui o alt padrão (vazio ou null limpa); o que não
     * veio fica. As `alt_translations` são mescladas por idioma sobre o mapa
     * atual (null remove o idioma). Checa o corpo inteiro e junta os erros
     * antes de gravar.
     */
    public static function update(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('media', ApiPermissions::WRITE);
        $media = self::find($params);
        $body = $ctx->request->json();
        $errors = [];

        ApiInput::rejectUnknown($body, array_merge(self::READ_ONLY, self::WRITABLE), $errors);

        $alt = $media->alt;
        if (array_key_exists('alt', $body)) {
            if (!ApiInput::isText($body['alt'], true)) {
                $errors['alt'] = __raw('validation.not_text');
            } else {
                try {
                    $alt = TextRules::text('alt', $body['alt'], 500);
                } catch (ValidationException $e) {
                    $errors += $e->errors;
                }
            }
        }

        $translations = null;
        if (array_key_exists('alt_translations', $body)) {
            $translations = self::mergeTranslations($body['alt_translations'], $media->altTranslations, $errors);
        }

        if ($errors !== []) {
            throw ApiError::validation($errors);
        }

        $media = (new MediaService())->setAlt($media, $alt === '' ? null : $alt, $translations);
        return ApiResponse::data(self::present($media));
    }

    public static function delete(ApiContext $ctx, array $params): Response
    {
        $ctx->requirePermission('media', ApiPermissions::DELETE);
        (new MediaService())->delete(self::find($params));
        return ApiResponse::noContent();
    }

    /**
     * O mapa do corpo mesclado, idioma a idioma, sobre o gravado. Mesmas
     * regras de idioma do ApiTranslations: ativo e diferente do padrão, e
     * com i18n desligado nada além de `{}`. Devolve null (não mexer) se
     * houve erro.
     *
     * @param array<string,string> $current
     * @param array<string,string> $errors
     * @return ?array<string,string>
     */
    private static function mergeTranslations(mixed $incoming, array $current, array &$errors): ?array
    {
        if (!ApiFieldInput::isObject($incoming)) {
            $errors['alt_translations'] = __raw('api.field.not_object');
            return null;
        }
        if ($incoming === []) {
            return null;
        }
        if (!\Velk\App::instance()->config->isI18nEnabled()) {
            $errors['alt_translations'] = __raw('api.translations.disabled');
            return null;
        }

        $languages = ApiTranslations::languages();
        $merged = $current;
        $failed = false;
        foreach ($incoming as $code => $value) {
            $code = (string) $code;
            $path = "alt_translations.{$code}";
            if (!isset($languages[$code])) {
                $errors[$path] = __raw('api.translations.unknown_language');
                $failed = true;
            } elseif ($value === null) {
                unset($merged[$code]);
            } elseif (!is_string($value)) {
                $errors[$path] = __raw('validation.not_text');
                $failed = true;
            } else {
                $merged[$code] = $value;
            }
        }
        return $failed ? null : $merged;
    }

    /** A mídia da rota; senão 404. */
    private static function find(array $params): Media
    {
        $media = Media::find((int) ($params['id'] ?? 0));
        if ($media === null) {
            throw ApiError::notFound();
        }
        return $media;
    }

    /**
     * O payload do Media::toArray(), com `url` e `thumb_url` absolutas (como a
     * `url` dos outros recursos; o painel segue com o caminho relativo) e
     * `alt_translations` só dos idiomas que a API aceita de volta (ativos e
     * não padrão; nenhum com i18n desligado), vazio como `{}`. O resto do
     * mapa gravado fica no banco, intocado pelo PATCH.
     */
    private static function present(Media $media): array
    {
        $data = $media->toArray();
        // Media::url() já traz o caminho base.
        $data['url'] = app_origin() . $data['url'];
        if ($data['thumb_url'] !== null) {
            $data['thumb_url'] = app_origin() . $data['thumb_url'];
        }
        $data['alt_translations'] = Presenter::object(
            array_intersect_key($data['alt_translations'], ApiTranslations::languages())
        );
        return $data;
    }
}
