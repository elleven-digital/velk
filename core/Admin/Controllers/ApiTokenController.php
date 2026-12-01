<?php

declare(strict_types=1);

namespace Velk\Admin\Controllers;

use Velk\Api\ApiPermissions;
use Velk\Models\ApiToken;
use Velk\Request;
use Velk\Response;

/**
 * Tokens da API REST no painel: lista, criar, editar e revogar.
 *
 * Só admin, e só com a API ligada (`api.enabled` no site.json): com ela
 * desligada o menu some e estas telas respondem 404, como se não existissem.
 *
 * O token puro aparece uma vez, na resposta do POST que o cria — renderizada
 * direto, com `Cache-Control: no-store`, sem redirect. Nunca passa pela sessão
 * nem pelo flash: um redirect exigiria guardá-lo em algum lugar até a próxima
 * requisição, e o que não é guardado não vaza.
 */
final class ApiTokenController extends Controller
{
    private const MAX_NAME = 100;

    /** A coluna é TEXT (64 KB); o teto fica bem abaixo, num número redondo. */
    private const MAX_DESCRIPTION = 2000;

    /** Opções de validade; `keep` só existe na edição. */
    private const VALIDITIES = ['never', '30', '90', '365', 'date'];

    public function index(Request $request): Response
    {
        $gate = $this->gate($request);
        if ($gate !== null) return $gate;

        $areas = ApiPermissions::areas($this->app->config);
        $tokens = ApiToken::all();
        $summaries = [];
        foreach ($tokens as $token) {
            $summaries[$token->id] = $this->summarize($token->permissions, $areas);
        }

        return $this->render('api-tokens/index', [
            'tokens' => $tokens,
            'summaries' => $summaries,
        ]);
    }

    public function create(Request $request): Response
    {
        $gate = $this->gate($request);
        if ($gate !== null) return $gate;

        return $this->editOrCreate($request, null);
    }

    public function edit(Request $request, array $params): Response
    {
        $gate = $this->gate($request);
        if ($gate !== null) return $gate;

        $token = ApiToken::find((int) ($params['id'] ?? 0));
        if ($token === null) {
            return Response::notFound(__('api_tokens.error_not_found'));
        }
        return $this->editOrCreate($request, $token);
    }

    public function delete(Request $request, array $params): Response
    {
        $gate = $this->gate($request);
        if ($gate !== null) return $gate;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $token = ApiToken::find((int) ($params['id'] ?? 0));
        if ($token === null) {
            // Já revogado (outra aba) ou id inventado: não dizer que revogou.
            $this->app->session->flash('error', __('api_tokens.error_not_found'));
        } else {
            $token->delete();
            $this->app->session->flash('success', __('api_tokens.flash_revoked'));
        }
        return Response::redirect(admin_url('api-tokens'));
    }

    private function editOrCreate(Request $request, ?ApiToken $token): Response
    {
        $config = $this->app->config;
        $values = [
            'name' => $token?->name ?? '',
            'description' => $token?->description ?? '',
            'validity' => $token === null ? 'never' : 'keep',
            'expires_on' => '',
            'permissions' => $token?->permissions ?? [],
        ];
        $errors = [];

        if ($request->isPost()) {
            $csrf = $this->verifyCsrfOrFail($request);
            if ($csrf !== null) return $csrf;

            $post = $request->post;
            $scalar = static fn(mixed $v): string => is_string($v) ? trim($v) : '';
            $values['name'] = $scalar($post['name'] ?? null);
            $values['description'] = $scalar($post['description'] ?? null);
            $values['expires_on'] = $scalar($post['expires_on'] ?? null);
            $validity = $scalar($post['validity'] ?? null);
            if ($validity === 'keep' && $token !== null || in_array($validity, self::VALIDITIES, true)) {
                $values['validity'] = $validity;
            } else {
                // Valor desconhecido não vira "nunca expira": na edição isso
                // tiraria a validade em silêncio.
                $errors['validity'] = __('api_tokens.error_validity_invalid');
            }
            $rawPermissions = $post['permissions'] ?? [];
            $values['permissions'] = ApiPermissions::normalize(is_array($rawPermissions) ? $rawPermissions : [], $config);

            if ($values['name'] === '') {
                $errors['name'] = __('api_tokens.error_name_required');
            } elseif (mb_strlen($values['name'], 'UTF-8') > self::MAX_NAME) {
                $errors['name'] = __('api_tokens.error_name_too_long', ['max' => (string) self::MAX_NAME]);
            }
            if (mb_strlen($values['description'], 'UTF-8') > self::MAX_DESCRIPTION) {
                $errors['description'] = __('api_tokens.error_description_too_long', ['max' => (string) self::MAX_DESCRIPTION]);
            }

            $expiresAt = null;
            if (isset($errors['validity'])) {
                // já tem erro; nada a resolver
            } elseif ($values['validity'] === 'keep') {
                $expiresAt = $token?->expiresAt;
            } else {
                [$expiresAt, $expiresError] = $this->resolveExpiry($values['validity'], $values['expires_on']);
                if ($expiresError !== null) {
                    $errors['expires_on'] = $expiresError;
                }
            }

            if ($errors === []) {
                $description = $values['description'] !== '' ? $values['description'] : null;
                if ($token === null) {
                    $created = ApiToken::create($values['name'], $description, $values['permissions'], $expiresAt);
                    return $this->render('api-tokens/created', [
                        'token' => $created['token'],
                        'plain' => $created['plain'],
                    ])->header('Cache-Control', 'no-store');
                }
                $token->save($values['name'], $description, $values['permissions'], $expiresAt);
                $this->app->session->flash('success', __('api_tokens.flash_saved'));
                return Response::redirect(admin_url('api-tokens/' . $token->id));
            }
        }

        return $this->render('api-tokens/edit', [
            'token' => $token,
            'values' => $values,
            'errors' => $errors,
            'areas' => ApiPermissions::areas($config),
            'orphans' => $token !== null ? ApiPermissions::orphans($token->permissions, $config) : [],
        ]);
    }

    /**
     * Admin + API ligada. Admin primeiro: quem não é admin não fica sabendo
     * se a API existe.
     */
    private function gate(Request $request): ?Response
    {
        $gate = $this->requireAdmin($request);
        if ($gate !== null) return $gate;
        if (!$this->app->config->isApiEnabled()) {
            return Response::notFound();
        }
        return null;
    }

    /**
     * A validade escolhida em `Y-m-d H:i:s` (ou null, que não expira) e o erro,
     * se a escolha não vale. Dias e data terminam às 23:59:59 do dia.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveExpiry(string $validity, string $expiresOn): array
    {
        if ($validity === 'never') {
            return [null, null];
        }
        if ($validity !== 'date') {
            return [date('Y-m-d 23:59:59', strtotime('+' . (int) $validity . ' days')), null];
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $expiresOn);
        if ($date === false || $date->format('Y-m-d') !== $expiresOn) {
            return [null, __('api_tokens.error_expires_invalid')];
        }
        $expiresAt = $expiresOn . ' 23:59:59';
        if ($expiresAt <= date('Y-m-d H:i:s')) {
            return [null, __('api_tokens.error_expires_past')];
        }
        return [$expiresAt, null];
    }

    /**
     * "Posts: ler, editar · Mídia: ler". Só as áreas que o site ainda declara
     * (as órfãs aparecem na tela de edição).
     *
     * @param array<mixed> $permissions
     * @param array<string, array{label: string, group: string, actions: list<string>}> $areas
     */
    private function summarize(array $permissions, array $areas): string
    {
        $names = [
            ApiPermissions::READ => __('api_tokens.action_read'),
            ApiPermissions::WRITE => __('api_tokens.action_write_short'),
            ApiPermissions::DELETE => __('api_tokens.action_delete_short'),
        ];
        $parts = [];
        foreach ($areas as $area => $def) {
            $granted = $permissions[$area] ?? null;
            if (!is_array($granted) || $granted === []) {
                continue;
            }
            $labels = [];
            foreach ($names as $action => $label) {
                if (ApiPermissions::allows($permissions, $area, $action)) {
                    $labels[] = $label;
                }
            }
            $parts[] = $def['label'] . ': ' . implode(', ', $labels);
        }
        return implode(' · ', $parts);
    }
}
