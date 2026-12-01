<?php

declare(strict_types=1);

namespace Velk\Api;

use Velk\Models\ApiToken;

/** O que um controller da API recebe: o pedido e o token já autenticado. */
final class ApiContext
{
    public function __construct(
        public readonly ApiRequest $request,
        public readonly ApiToken $token,
    ) {
    }

    /** 403 `forbidden` quando o token não tem a ação na área. */
    public function requirePermission(string $area, string $action): void
    {
        if (!ApiPermissions::allows($this->token->permissions, $area, $action)) {
            throw ApiError::forbidden();
        }
    }
}
