<?php

declare(strict_types=1);

namespace Velk\Admin\Controllers;

use Velk\Models\FormRecipient;
use Velk\Models\FormSettings;
use Velk\Models\FormSubmission;
use Velk\Models\Registration;
use Velk\Models\RegistrationSettings;
use Velk\Request;
use Velk\Response;
use Velk\Services\FormCsv;
use Velk\Services\FormUploadService;
use Velk\Services\PanelFormService;
use Velk\Services\RegistrationService;
use Velk\Models\PanelForm;

final class FormController extends Controller
{
    public function index(Request $request): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $forms = (array) $this->app->config->site('forms', []);
        $stats = [];
        foreach ($forms as $id => $def) {
            // Formulário com `registration`: o número é de inscrições
            // CONFIRMADAS (AGENTS.md, "Registrations in the panel"), o mesmo do menu lateral. Envio
            // pendente ainda não é ninguém no evento.
            $hasRegistration = $this->app->config->formHasRegistration((string) $id);
            $stats[(string) $id] = [
                'def'             => $def,
                'submission_count' => $hasRegistration
                    ? RegistrationService::confirmedCount((string) $id)
                    : FormSubmission::count((string) $id),
                'recipient_count'  => count(FormRecipient::forForm((string) $id)),
                'registration'     => $hasRegistration,
            ];
        }

        // Dois índices na mesma rota: formulários de mensagem (padrão) e, com
        // `?type=registrations`, os de inscrição — os dois grupos do menu.
        // Um template daquele tipo também conta: é por esta aba, mesmo vazia,
        // que o cliente cria o primeiro formulário dele.
        $hasMessages = PanelFormService::templatesOfType('messages') !== [];
        $hasRegistrations = PanelFormService::templatesOfType('registrations') !== [];
        foreach ($stats as $st) {
            if ($st['registration']) {
                $hasRegistrations = true;
            } else {
                $hasMessages = true;
            }
        }
        $type = self::indexType((string) ($request->query['type'] ?? ''), $hasMessages, $hasRegistrations);
        $stats = array_filter($stats, static fn(array $st): bool => $st['registration'] === ($type === 'registrations'));

        return $this->render('forms/index', [
            'forms' => $stats,
            'type'  => $type,
            'canCreate' => PanelFormService::templatesOfType($type) !== [],
        ]);
    }

    /**
     * Qual dos dois índices mostrar: `messages` (formulários de mensagem) ou
     * `registrations` (formulários com `registration`). Pedido explícito vale
     * se houver formulário daquele tipo; senão, o tipo que existe — um site só
     * com inscrições não pode abrir `/admin/forms` numa lista vazia. O menu
     * lateral usa isto para saber qual dos dois links acender.
     */
    public static function indexType(string $requested, bool $hasMessages, bool $hasRegistrations): string
    {
        if ($requested === 'registrations' && $hasRegistrations) {
            return 'registrations';
        }
        if ($hasMessages) {
            return 'messages';
        }
        return $hasRegistrations ? 'registrations' : 'messages';
    }

    public function show(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $id = (string) ($params['id'] ?? '');
        $form = $this->app->config->site('forms.' . $id);
        if (!is_array($form)) {
            return Response::notFound(__('forms.error_not_found'));
        }

        // Duas listas na mesma tela: os preenchimentos e, atrás do link
        // "Spam", os que o antispam reprovou. Não é um filtro entre os
        // outros — é outro conjunto, e por isso a contagem, a paginação e o
        // vazio são todos do recorte escolhido.
        $isSpamView = !empty($request->query['spam']);

        // Formulário com `registration`: a lista é de INSCRIÇÕES (tabela
        // `registrations`), não de envios — um formulário de inscrição não
        // grava nada em `form_submissions`. As duas classes têm a mesma
        // superfície de lista (`filteredRecent`, `countFiltered`,
        // `countSpam`, ver `Lead`), e o resto da tela não precisa saber de
        // qual tabela o cartão veio.
        $registration = $this->app->config->formRegistration($id);
        $leadClass = $registration === null ? FormSubmission::class : Registration::class;

        // Pull filter state from query string. Only dates: UTM filters were
        // dropped in v4 along with the columns behind them — see the view.
        // Completude: '' (padrão) = só completos · 'all' · 'incomplete'.
        // Valor fora dos três cai no padrão — o recorte seguro.
        //
        // Quem decide se o controle EXISTE é o `$showCompleteness`, e ele é
        // mais largo que `formHasSteps()` de propósito — mesma forma do
        // `showSpamLink` logo abaixo, e pelo mesmo motivo. `formSteps()`
        // devolve [] para qualquer malformação estrutural, calada: tirar o
        // `steps` do site.json, ou só errar a digitação, fazia o `<select>`
        // desaparecer, forçava um `?completeness=` montado à mão de volta ao
        // default e punha `AND pending_step IS NULL` em toda consulta do
        // painel. O lead que já tinha sido coletado sumia da tela e ficava
        // inapagável junto — o delete precisa do `sid` que a lista parou de
        // exibir. Oferecer o recorte quando JÁ EXISTE linha incompleta é o
        // que mantém o dado alcançável enquanto a configuração não volta ao
        // lugar. A contagem some quando a última linha incompleta sai.
        //
        // Inscrição não tem etapa (o config recusa `registration` junto com
        // `steps`) nem lead em andamento: lá o recorte nunca existe, e a tela
        // nem consulta `form_submissions`.
        $hasSteps = $this->app->config->formHasSteps($id);
        $incompleteCount = $registration === null ? FormSubmission::countIncomplete($id) : 0;
        $showCompleteness = $hasSteps || $incompleteCount > 0;

        $completeness = (string) ($request->query['completeness'] ?? '');
        if (!$showCompleteness || !in_array($completeness, ['all', 'incomplete'], true)) {
            $completeness = '';
        }

        $filters = [
            'date_from'    => (string) ($request->query['date_from'] ?? ''),
            'date_to'      => (string) ($request->query['date_to'] ?? ''),
            'spam'         => $isSpamView,
            // O painel de spam é sempre 'all', e não o default: o controle
            // nunca é oferecido ali, e desde que `markSpam()` voltou a
            // PRESERVAR o `pending_step` uma linha bloqueada pode estar
            // incompleta. Sem isto ela sumiria da tela um segundo depois de o
            // badge "Spam (1)" anunciar que existe. Fixo aqui, e não apoiado
            // numa invariante de outro método, porque foi exatamente uma
            // invariante dessas que falhou da primeira vez.
            'completeness' => $isSpamView ? 'all' : $completeness,
        ];

        // Situação da inscrição: só num formulário com `registration`, e
        // nunca no painel de spam (lá é tudo o que foi bloqueado, qualquer
        // que fosse a situação). Padrão `active` — confirmadas e pendentes, a
        // lista de quem vai ao evento. Valor fora da lista cai no padrão,
        // como a completude.
        //
        // O parâmetro da URL continua `registration=` (não `status=`): é o
        // nome que os links e favoritos já usam, e numa tela que só existe
        // para inscrições ele não é ambíguo. Por dentro vira a chave `status`
        // de `Registration::filterWhere()`; '' no spam = sem recorte. Sem
        // `registration` nada disto entra em `$filters`: é o que mantém a
        // consulta do formulário comum byte a byte igual.
        $registrationFilter = '';
        if ($registration !== null) {
            if (!$isSpamView) {
                $registrationFilter = (string) ($request->query['registration'] ?? Registration::DEFAULT_FILTER);
                if (!in_array($registrationFilter, Registration::FILTERS, true)) {
                    $registrationFilter = Registration::DEFAULT_FILTER;
                }
            }
            $filters['status'] = $registrationFilter;
        }

        // `completeness` conta como filtro ativo quando o controle é oferecido
        // e o estado não é 'all': o default '' já recorta (só completos),
        // então SEM query string nenhuma um formulário com um lead só em
        // andamento mentia "Nenhum preenchimento ainda." sem o sufixo
        // "· filtrado" e sem o link para ver o próprio lead. Onde o controle
        // não aparece — sem etapas e sem nenhuma linha incompleta — o recorte
        // é irrelevante e não pode virar filtro ativo, senão todo painel do
        // mundo passaria a dizer "filtrado".
        // E não conta no painel de spam, onde o recorte é 'all' fixo: um
        // filtro que não filtra seria só barulho constante.
        // O recorte de inscrição entra pelo mesmo motivo da completude: o
        // padrão `active` já recorta, e um formulário só com canceladas diria
        // "Nenhum preenchimento ainda." sem o "· filtrado".
        $hasActiveFilter = $filters['date_from'] !== '' || $filters['date_to'] !== ''
            || ($showCompleteness && !$isSpamView && $completeness !== 'all')
            || ($registrationFilter !== '' && $registrationFilter !== 'all');

        $spamCount = $leadClass::countSpam($id);

        // O link aparece se o formulário guarda spam OU se já existe spam
        // guardado. A segunda metade importa: desligar `keep_spam` depois de
        // ter coletado não pode esconder o que já está no banco — dado
        // pessoal invisível e inapagável pelo painel é o pior desfecho
        // possível, ainda mais com LGPD no meio. O link some quando o último
        // registro é apagado.
        $showSpamLink = $this->app->config->keepsSpamFor($id) || $spamCount > 0;

        $leadsTotal = $leadClass::countFiltered($id, $filters);
        $pg = \Velk\Paginator::make($request->query['page'] ?? null, $leadsTotal);
        $leads = $leadClass::filteredRecent($id, $filters, $pg['perPage'], $pg['offset']);

        // O bloco "Inscrições" e o que os cartões precisam saber de cada
        // inscrição. Null = formulário comum, e a view não mostra nada disso.
        // A situação vem do próprio cartão (o lead É a inscrição); aqui só o
        // que custaria decidir na view.
        $registrationPanel = null;
        if ($registration !== null) {
            $regSettings = RegistrationSettings::forForm($id);
            // "Reenviar e-mail" só onde há o que mandar — a mesma decisão do
            // `resend()` (RegistrationService::resendKind()), por inscrição.
            $resendable = [];
            foreach ($leads as $r) {
                $resendable[$r->id] = RegistrationService::resendKind($r, $registration) !== null;
            }
            $registrationPanel = [
                'settings'   => $regSettings,
                'state'      => $regSettings->state(),
                'counts'     => Registration::countByStatus($id),
                'filter'     => $registrationFilter,
                'resendable' => $resendable,
            ];
        }

        // Formulário criado no painel: o template, e o que apagar levaria.
        $panelTemplate = $this->app->config->panelFormTemplate($id);
        $panelForm = $panelTemplate === null ? null : [
            'template' => (string) ($this->app->config->formTemplate($panelTemplate)['label'] ?? $panelTemplate),
            'counts' => PanelFormService::counts($id),
        ];

        return $this->render('forms/show', [
            'formId'      => $id,
            'form'        => $form,
            'panelForm'   => $panelForm,
            'settings'    => FormSettings::forForm($id),
            'recipients'  => FormRecipient::forForm($id),
            'leads'       => $leads,
            'registrationPanel' => $registrationPanel,
            'leadsTotal'  => $leadsTotal,
            'pg'          => $pg,
            'pgQuery'     => array_diff_key($request->query, ['page' => '']),
            'fields'      => (array) ($form['fields'] ?? []),
            // Qual campo rotula o cartão fechado na lista. Null = regra
            // histórica (primeiro texto não-vazio). Resolvido aqui, e não na
            // view, pelo mesmo motivo que 'fields': a view consome valores,
            // não escava a definição crua do site.json.
            'previewField' => is_string($form['preview_field'] ?? null)
                ? (string) $form['preview_field']
                : null,
            // E qual vai na linha de baixo, antes da data. Null = só a data.
            'previewSubtitleField' => is_string($form['preview_subtitle_field'] ?? null)
                ? (string) $form['preview_subtitle_field']
                : null,
            'hasSteps'     => $hasSteps,
            // Quem gateia o `<select>` é este, não o `hasSteps`: ver o
            // comentário lá em cima. Um formulário cujo `steps` parou de
            // parsear continua oferecendo o recorte enquanto restar lead em
            // andamento para alcançar.
            'showCompleteness' => $showCompleteness,
            'completeness' => $completeness,
            'stepCount'    => count($this->app->config->formSteps($id)),
            'filters'     => $filters,
            'hasActiveFilter' => $hasActiveFilter,
            'isSpamView'  => $isSpamView,
            'spamCount'   => $spamCount,
            'showSpamLink' => $showSpamLink,
            // Diferente do showSpamLink de propósito: aquele fica ligado
            // quando há spam antigo mesmo com a chave desligada, para não
            // esconder dado já coletado. Marcar lead NOVO exige a chave.
            'canMarkSpam' => $this->app->config->keepsSpamFor($id),
            // Os checkboxes do bloco "Exportar" saem da mesma lista que monta
            // o cabeçalho do arquivo — ver exportColumns().
            'exportColumns' => $this->exportColumns($id, $form),
            // Formulário com `registration`: o bloco ganha o grupo de
            // situação e a opção de incluir pendentes.
            'exportRegistration' => $registration !== null,
        ]);
    }

    /**
     * Baixa os preenchimentos em CSV — o bloco "Exportar" da tela.
     *
     * Só leads reais (aprovados e completos): os filtros passam apenas o
     * período, e o resto é o default do `filterWhere()`. O recorte da tela
     * (spam, completude) não vale aqui, de propósito — spam e lead em
     * andamento ficam só na tela.
     *
     * GET, como o `downloadFile()`: é leitura, exige sessão e não CSRF, e a
     * URL resultante serve de "exportação salva".
     *
     * ─── O marcador `p` ──────────────────────────────────────────────────
     *
     * Checkbox desmarcado não é enviado, então "desmarquei todas as colunas"
     * e "link nu, sem `cols`" chegam iguais: sem o parâmetro. E têm de
     * significar o oposto — o link nu exporta tudo; desmarcar tudo é um
     * pedido impossível. O formulário manda `p=1` sempre, e é ele que separa
     * os dois. Cai no mesmo erro o link salvo cujas colunas sumiram todas do
     * site.json: um CSV sem colunas não é um arquivo, é um bug silencioso.
     */
    public function export(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $id = (string) ($params['id'] ?? '');
        $form = $this->app->config->site('forms.' . $id);
        if (!is_array($form)) {
            return Response::notFound(__('forms.error_not_found'));
        }

        $q = $request->query;
        $requested = FormCsv::requested($q['cols'] ?? null);
        $columns = FormCsv::select($requested, $this->exportColumns($id, $form));
        if (($requested === [] && !empty($q['p'])) || $columns === []) {
            $this->app->session->flash('error', __('forms.export_no_columns'));
            return Response::redirect(admin_url('forms/' . $id));
        }

        // Separador fora dos dois cai no padrão, sem erro; data inválida é
        // ignorada. Os dois só chegam de uma URL montada à mão — o formulário
        // não manda outra coisa.
        $sep = ($q['sep'] ?? '') === ',' ? ',' : ';';
        $filters = [
            'date_from' => FormCsv::validDate($q['date_from'] ?? null) ? (string) $q['date_from'] : '',
            'date_to'   => FormCsv::validDate($q['date_to'] ?? null) ? (string) $q['date_to'] : '',
        ];
        $name = FormCsv::filename($id, date('Y-m-d'));

        // A primeira consulta roda aqui — o exportRows() a faz na chamada —,
        // antes de qualquer header: se o banco falhar, é um 500 comum. Dentro
        // do stream() ela rodaria depois do 200 com cabeçalho de CSV, e a
        // página de erro sairia colada no arquivo baixado, como se ele
        // estivesse certo.
        //
        // Formulário com `registration` exporta as inscrições, não envios
        // (ele não grava nada em `form_submissions`): só confirmadas, e
        // `pending=1` inclui as pendentes. Cancelada e spam nunca saem — o
        // `Registration::exportQuery()` garante.
        if ($this->app->config->formHasRegistration($id)) {
            $filters['status'] = FormCsv::registrationFilter(!empty($q['pending']));
            $rows = Registration::exportRows($id, $filters);
        } else {
            $rows = FormSubmission::exportRows($id, $filters);
        }

        return (new Response())
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header(
                'Content-Disposition',
                'attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($name)
            )
            // Nome, e-mail, telefone e IP de quem preencheu — nunca cacheado
            // por proxy/CDN, o mesmo cuidado do download de anexo.
            ->header('Cache-Control', 'private, no-store')
            ->stream(function () use ($rows, $columns, $sep): void {
                $out = fopen('php://output', 'w');
                FormCsv::write($out, $rows, $columns, $sep, true);
                fclose($out);
            });
    }

    /**
     * As colunas que este formulário pode exportar — a MESMA lista para os
     * checkboxes do bloco "Exportar" (show) e para o cabeçalho do arquivo
     * (export). Um lugar só: é o que faz a tela oferecer exatamente o que a
     * rota entende.
     *
     * @param array<string,mixed> $form `forms.<id>` do site.json
     * @return list<array{key:string, label:string, group:string}>
     */
    private function exportColumns(string $id, array $form): array
    {
        return FormCsv::columns(
            $form,
            fn(string $key): string => __raw($key),
            $this->app->config->formHasRegistration($id)
        );
    }

    /**
     * `GET /forms/new?type=messages|registrations` — criar um formulário a
     * partir de um template daquele tipo. O cliente dá só o nome (ver
     * AGENTS.md, "Form templates"): campos, mensagens e inscrição vêm do template.
     */
    public function createForm(Request $request, array $params = []): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $type = ($request->query['type'] ?? '') === 'registrations' ? 'registrations' : 'messages';
        $templates = PanelFormService::templatesOfType($type);
        if ($templates === []) {
            return Response::notFound(__('forms.error_no_templates'));
        }
        return $this->renderCreate($type, $templates, ['label' => '', 'template' => (string) array_key_first($templates)], []);
    }

    /** `POST /forms/new?type=…` — grava e leva para a tela do formulário. */
    public function storeForm(Request $request, array $params = []): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $type = ($request->query['type'] ?? '') === 'registrations' ? 'registrations' : 'messages';
        $templates = PanelFormService::templatesOfType($type);
        if ($templates === []) {
            return Response::notFound(__('forms.error_no_templates'));
        }

        $values = [
            'label' => trim((string) ($request->post['label'] ?? '')),
            'template' => (string) ($request->post['template'] ?? ''),
        ];
        $errors = [];
        if ($values['label'] === '') {
            $errors['label'] = __('forms.error_name_required');
        } elseif (mb_strlen($values['label']) > 255) {
            $errors['label'] = __('forms.error_name_too_long');
        }
        // Só um template do tipo da aba: a aba decide se é inscrição.
        if (!isset($templates[$values['template']])) {
            $errors['template'] = __('forms.error_invalid_template');
        }
        if ($errors !== []) {
            return $this->renderCreate($type, $templates, $values, $errors);
        }

        $form = PanelForm::create($values['template'], $values['label']);
        $this->app->session->flash('success', __('forms.flash_created'));
        return Response::redirect(admin_url('forms/' . $form->id));
    }

    /** `POST /forms/{id}/rename` — o nome muda; o id nunca. */
    public function renameForm(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $form = $this->panelFormFromRoute($params);
        if ($form === null) {
            return Response::notFound(__('forms.error_not_found'));
        }
        $label = trim((string) ($request->post['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 255) {
            $this->app->session->flash('error', $label === '' ? __('forms.error_name_required') : __('forms.error_name_too_long'));
        } else {
            $form->rename($label);
            $this->app->session->flash('success', __('forms.flash_renamed'));
        }
        return Response::redirect(admin_url('forms/' . $form->id));
    }

    /**
     * `POST /forms/{id}/delete` — apaga o formulário e tudo dele (decisão do
     * usuário; ver AGENTS.md, "Form templates"). A confirmação na tela mostra os números.
     */
    public function deleteForm(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $form = $this->panelFormFromRoute($params);
        if ($form === null) {
            return Response::notFound(__('forms.error_not_found'));
        }
        $type = PanelFormService::templateIsRegistration($form->template) ? 'registrations' : 'messages';
        PanelFormService::delete($form->id);
        $this->app->session->flash('success', __('forms.flash_form_deleted'));
        return Response::redirect(admin_url('forms') . ($type === 'registrations' ? '?type=registrations' : ''));
    }

    /**
     * O formulário do painel da rota. Null para os do site.json (que não se
     * renomeiam nem se apagam pelo painel) e para os que não estão no mapa
     * — inclusive o de template removido, que o painel não mostra.
     */
    private function panelFormFromRoute(array $params): ?PanelForm
    {
        $id = (string) ($params['id'] ?? '');
        if ($this->app->config->panelFormTemplate($id) === null) {
            return null;
        }
        return PanelForm::find($id);
    }

    /** @param array<string,array> $templates @param array{label:string,template:string} $values */
    private function renderCreate(string $type, array $templates, array $values, array $errors): Response
    {
        return $this->render('forms/create', [
            'type' => $type,
            'templates' => $templates,
            'values' => $values,
            'errors' => $errors,
        ]);
    }

    /**
     * Save the per-form conversion settings: which fields map onto Google's
     * enhanced-conversion identifiers, and the optional snippet that runs
     * when the conversion fires.
     *
     * The mapping arrives keyed by Google's names, but nothing here trusts
     * that — FormSettings::save() walks its own whitelist, so an extra key
     * in the POST is never read rather than merely rejected.
     */
    public function saveConversion(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        if (!is_array($this->app->config->site('forms.' . $id))) {
            return Response::notFound(__('forms.error_not_found'));
        }

        $snippet = (string) ($request->post['conversion_snippet'] ?? '');

        FormSettings::save(
            $id,
            (array) ($request->post['mapping'] ?? []),
            trim($snippet) === '' ? null : $snippet
        );

        $this->app->session->flash('success', __('forms.flash_conversion_saved'));
        return Response::redirect(admin_url('forms/' . $id));
    }

    public function addRecipient(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $email = trim((string) ($request->post['email'] ?? ''));
        $name = trim((string) ($request->post['name'] ?? ''));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->app->session->flash('error', __('auth.invalid_email'));
            return Response::redirect(admin_url('forms/' . $id));
        }

        $existing = $this->app->db->fetch(
            'SELECT id FROM form_recipients WHERE form_id = ? AND email = ? LIMIT 1',
            [$id, strtolower($email)]
        );
        if ($existing !== null) {
            $this->app->session->flash('error', __('forms.error_email_exists'));
            return Response::redirect(admin_url('forms/' . $id));
        }

        FormRecipient::create($id, $email, $name === '' ? null : $name);
        $this->app->session->flash('success', __('forms.flash_recipient_added'));
        return Response::redirect(admin_url('forms/' . $id));
    }

    public function removeRecipient(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $rid = (int) ($params['rid'] ?? 0);
        $r = FormRecipient::find($rid);
        if ($r !== null && $r->formId === $id) {
            $r->delete();
            $this->app->session->flash('success', __('forms.flash_recipient_removed'));
        }
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * Apaga um preenchimento de um formulário de MENSAGEM.
     *
     * Num formulário com `registration` o lead é a inscrição, não um envio
     * (um formulário de inscrição não grava nada em `form_submissions`): esta
     * rota responde 404 lá, e o painel usa `deleteRegistration()`. Vale para
     * as quatro rotas de `submissions/{sid}` — o par de cada uma está na
     * rota de `registrations/{rid}`, que recusa o formulário sem inscrição.
     */
    public function deleteSubmission(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        if ($this->app->config->formHasRegistration($id)) {
            return Response::notFound(__('forms.error_not_found'));
        }
        $sid = (int) ($params['sid'] ?? 0);
        $s = FormSubmission::find($sid);
        if ($s !== null && $s->formId === $id) {
            // Arquivos antes da linha — ver FormSubmission::deleteWithFiles(),
            // que é o mesmo caminho que os dois `cleanup:*` usam.
            $s->deleteWithFiles();
            $this->app->session->flash('success', __('forms.flash_submission_deleted'));
        }
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * Marca à mão um preenchimento como spam.
     *
     * Exige `keep_spam` LIGADO no formulário, e não basta existir spam
     * guardado: o link "Spam" do topo também aparece com a chave desligada,
     * só para não esconder dado pessoal já coletado. Marcar um lead NOVO num
     * formulário que declarou não guardar spam seria gravar registro que a
     * configuração diz não querer.
     *
     * Formulário com `registration`: 404, como o `deleteSubmission()` — o
     * par é `markRegistrationSpam()`.
     */
    public function markSpam(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $sid = (int) ($params['sid'] ?? 0);

        if (!$this->app->config->keepsSpamFor($id) || $this->app->config->formHasRegistration($id)) {
            return Response::notFound();
        }

        $s = FormSubmission::find($sid);

        // Mesma conferência do markNotSpam e do deleteSubmission: sem ela, o
        // id de uma submissão de OUTRO formulário seria marcável por aqui.
        // `blockedBy === null` impede remarcar o que já está bloqueado.
        if ($s !== null && $s->formId === $id && $s->blockedBy === null) {
            $s->markSpam();
            $this->app->session->flash('success', __('forms.flash_marked_spam'));
        }

        // Volta para a lista em que a pessoa estava, não para a de spam: aqui
        // ela está triando a caixa de entrada, e ser jogada para outra tela a
        // cada marcação quebraria o fluxo. O flash é a confirmação.
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * "Não é spam": devolve um preenchimento bloqueado para a lista normal.
     *
     * O antispam erra — autofill preenchendo o campo escondido, Turnstile
     * reprovando quem está numa conexão ruim. Guardar o bloqueado só resolve
     * metade do problema; sem este caminho de volta, o lead recuperado fica
     * preso numa lista que ninguém trata como caixa de entrada.
     *
     * Volta para a lista de preenchimentos, e não para uma terceira lista de
     * "recuperados": depois de você dizer que não é spam, ele é um lead como
     * qualquer outro.
     *
     * Formulário com `registration`: 404, como o `deleteSubmission()` — o
     * par é `markRegistrationNotSpam()`.
     */
    public function markNotSpam(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        if ($this->app->config->formHasRegistration($id)) {
            return Response::notFound(__('forms.error_not_found'));
        }
        $sid = (int) ($params['sid'] ?? 0);
        $s = FormSubmission::find($sid);

        // A conferência do formulário importa: sem ela, o id de uma submissão
        // de OUTRO formulário desbloquearia por esta rota. Mesmo cuidado do
        // deleteSubmission logo acima.
        if ($s !== null && $s->formId === $id && $s->blockedBy !== null) {
            $s->markNotSpam();
            $this->app->session->flash('success', __('forms.flash_not_spam'));
        }

        // Volta para a lista normal, não para a de spam: é onde a submissão
        // está agora, e é o que confirma para quem clicou que deu certo.
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * Apaga uma inscrição — o "Excluir" do cartão num formulário com
     * `registration`. A inscrição ATIVA conta antes como cancelamento pelo
     * painel (`registration.webhook` com `cancelled`, sem e-mail à pessoa);
     * a regra mora em `RegistrationService::delete()`, que também leva os
     * arquivos de upload.
     */
    public function deleteRegistration(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $r = $this->registrationFromRoute($id, $params);
        if ($r === null) {
            return Response::notFound(__('forms.error_not_found'));
        }

        RegistrationService::delete($r);
        $this->app->session->flash('success', __('forms.registration.flash_deleted'));
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * "É spam" de uma inscrição. A mesma exigência de `keep_spam` do
     * `markSpam()`, pelo mesmo motivo. A ativa é cancelada em silêncio antes
     * (`registration.webhook` com `cancelled`, sem e-mail à pessoa) e a vaga
     * volta: spam não ocupa lugar — ver `RegistrationService::markSpam()`.
     */
    public function markRegistrationSpam(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $r = $this->app->config->keepsSpamFor($id) ? $this->registrationFromRoute($id, $params) : null;
        if ($r === null) {
            return Response::notFound(__('forms.error_not_found'));
        }

        // Já bloqueada: nada (e nenhum flash dizendo que algo aconteceu).
        if ($r->blockedBy === null) {
            RegistrationService::markSpam($r);
            $this->app->session->flash('success', __('forms.flash_marked_spam'));
        }
        // Volta para a lista em que a pessoa estava — ver `markSpam()`.
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * "Não é spam" de uma inscrição: volta para a lista como pendente SEM
     * reserva e sem e-mail (ver `RegistrationService::recoverFromSpam()`) —
     * ou não volta, e o flash diz por quê.
     *
     * Ao contrário do envio, a inscrição pode ficar no spam: ela precisa de
     * uma identidade (o e-mail do `email_field`), e a pessoa não pode ter
     * duas ativas. Nesse caso a tela abre de novo no spam, onde ela continua,
     * com o motivo — e a equipe decide (apagar, ou tratar a outra inscrição).
     */
    public function markRegistrationNotSpam(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $r = $this->registrationFromRoute($id, $params);
        if ($r === null) {
            return Response::notFound(__('forms.error_not_found'));
        }
        if ($r->blockedBy === null) {
            return Response::redirect(admin_url('forms/' . $id));
        }

        // Chaves literais (nunca montadas): o `i18n:scan-admin` só enxerga
        // chamadas com string.
        $stays = match (RegistrationService::recoverFromSpam($r)) {
            null                                         => null,
            RegistrationService::RECOVER_DUPLICATE       => __('forms.registration.flash_not_spam_duplicate'),
            RegistrationService::RECOVER_INVALID_EMAIL   => __('forms.registration.flash_not_spam_invalid_email'),
            default                                      => __('forms.registration.flash_not_spam_no_registration'),
        };
        if ($stays === null) {
            $this->app->session->flash('success', __('forms.registration.flash_not_spam_pending'));
            return Response::redirect(admin_url('forms/' . $id));
        }
        $this->app->session->flash('error', $stays);
        return Response::redirect(admin_url('forms/' . $id) . '?spam=1');
    }

    /**
     * Grava o bloco "Inscrições" da tela: vagas, abre em, encerra em e
     * "encerrar agora". A conversão e a regra "tudo ou nada" moram em
     * RegistrationService::saveOperation(); aqui é só pedido → flash.
     *
     * 404 para formulário sem `registration`: o bloco nem aparece nele, e
     * gravar operação de um formulário sem inscrição deixaria linha órfã.
     */
    public function saveRegistration(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        if (!$this->app->config->formHasRegistration($id)) {
            return Response::notFound(__('forms.error_not_found'));
        }

        $refused = RegistrationService::saveOperation($id, $request->post);
        $this->app->session->flash(...match ($refused) {
            null           => ['success', __('forms.registration.flash_saved')],
            'capacity'     => ['error', __('forms.registration.error_capacity')],
            'period'       => ['error', __('forms.registration.error_period_missing')],
            'period_order' => ['error', __('forms.registration.error_period_order')],
            default        => ['error', __('forms.registration.error_date')],
        });
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * Cancela uma inscrição pelo painel: como o cancelamento da pessoa, com
     * `cancelled_by = admin`. Avisa a pessoa (`cancelled.php`, se o tema
     * tiver) e o `registration.webhook`; a vaga volta. Não tem volta.
     *
     * As três ações por inscrição conferem que ela é do formulário da URL —
     * a mesma guarda do markNotSpam e do deleteSubmission: sem ela, o id de
     * uma inscrição de OUTRO evento seria alcançável por aqui.
     */
    public function cancelRegistration(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $r = Registration::find((int) ($params['rid'] ?? 0));
        if ($r !== null && $r->formId === $id) {
            $this->flashRegistrationCode(RegistrationService::cancel($r, RegistrationService::BY_ADMIN, null));
        }
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * "Reenviar e-mail": a confirmação para a pendente, o "você já está
     * inscrito" para a confirmada, com link novo. As regras (reserva, token)
     * estão em RegistrationService::resend().
     */
    public function resendRegistration(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $r = Registration::find((int) ($params['rid'] ?? 0));
        if ($r !== null && $r->formId === $id) {
            // Falhou: o erro do envio fica na inscrição, à vista no cartão.
            $this->app->session->flash(...(RegistrationService::resend($r)
                ? ['success', __('forms.registration.flash_resent')]
                : ['error', __('forms.registration.error_resend')]));
        }
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * "Confirmar à mão" uma pendente: a mesma checagem de vaga e abertura, sob
     * a mesma trava, que a confirmação da pessoa — vaga a mais vale também
     * para o painel. Recusado, o flash diz o motivo; para pôr alguém além do
     * limite, a equipe aumenta o limite. Dispara os dois webhooks e avisa a
     * pessoa (`confirmed.php`, se o tema tiver, com link novo), sem e-mail à
     * equipe (foi ela que confirmou) e sem conversão (não há navegador da
     * pessoa).
     */
    public function confirmRegistration(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;
        $csrf = $this->verifyCsrfOrFail($request);
        if ($csrf !== null) return $csrf;

        $id = (string) ($params['id'] ?? '');
        $r = Registration::find((int) ($params['rid'] ?? 0));
        if ($r !== null && $r->formId === $id) {
            $this->flashRegistrationCode(RegistrationService::confirm($r, RegistrationService::BY_ADMIN, null)['code']);
        }
        return Response::redirect(admin_url('forms/' . $id));
    }

    /**
     * O código que o serviço devolveu, em texto do painel. Chaves literais
     * (nunca montadas): o `i18n:scan-admin` só enxerga chamadas com string.
     */
    private function flashRegistrationCode(string $code): void
    {
        $this->app->session->flash(...match ($code) {
            'registration_confirmed' => ['success', __('forms.registration.flash_confirmed')],
            'registration_cancelled' => ['success', __('forms.registration.flash_cancelled')],
            'registration_full'      => ['error', __('forms.registration.error_full')],
            'registration_closed'    => ['error', __('forms.registration.error_closed')],
            'registration_not_open'  => ['error', __('forms.registration.error_not_open')],
            'already_confirmed'      => ['error', __('forms.registration.error_already_confirmed')],
            'already_cancelled'      => ['error', __('forms.registration.error_already_cancelled')],
            default                  => ['error', __('forms.registration.error_not_found')],
        });
    }

    /**
     * A inscrição `{rid}` da URL, se o formulário `{id}` tem `registration`
     * e ela é dele; senão null, e a rota responde 404.
     *
     * As duas guardas juntas, num lugar só, para as ações que espelham as de
     * `submissions/{sid}` (apagar, spam, não é spam, arquivo): sem a
     * primeira, a rota de inscrição agiria num formulário de mensagem (que
     * pode nem ter a tabela por perto); sem a segunda, o id de uma inscrição
     * de OUTRO evento seria alcançável pela URL deste.
     *
     * @param array<string,mixed> $params
     */
    private function registrationFromRoute(string $id, array $params): ?Registration
    {
        if (!$this->app->config->formHasRegistration($id)) {
            return null;
        }
        $r = Registration::find((int) ($params['rid'] ?? 0));
        return $r !== null && $r->formId === $id ? $r : null;
    }

    /**
     * Download autenticado de um campo de arquivo de uma submissão. O
     * caminho em disco vem SEMPRE da submissão gravada (nunca de input do
     * usuário) e passa pelo containment por realpath() de
     * FormUploadService::absolutePath() — qualquer coisa que não bata
     * (submissão de outro formulário, campo sem arquivo, path que escapa de
     * `form_uploads`, arquivo ausente) devolve 404, nunca um erro que
     * revele detalhe do sistema de arquivos.
     *
     * Formulário com `registration`: 404 — o arquivo está na inscrição, e
     * o link é o de `downloadRegistrationFile()`.
     */
    public function downloadFile(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $id = (string) ($params['id'] ?? '');
        $sid = (int) ($params['sid'] ?? 0);
        $field = (string) ($params['field'] ?? '');

        if ($this->app->config->formHasRegistration($id)) {
            return Response::notFound(__('forms.error_file_not_found'));
        }
        $s = FormSubmission::find($sid);
        if ($s === null || $s->formId !== $id) {
            return Response::notFound(__('forms.error_file_not_found'));
        }

        return $this->fileResponse($s->data, $field);
    }

    /**
     * O mesmo download, de um arquivo enviado com uma inscrição. Mesmas
     * regras do `downloadFile()`: caminho só da linha gravada, e tudo o que
     * não bate é 404.
     */
    public function downloadRegistrationFile(Request $request, array $params): Response
    {
        $auth = $this->requireAuth($request);
        if ($auth !== null) return $auth;

        $id = (string) ($params['id'] ?? '');
        $r = $this->registrationFromRoute($id, $params);
        if ($r === null) {
            return Response::notFound(__('forms.error_file_not_found'));
        }

        return $this->fileResponse($r->data, (string) ($params['field'] ?? ''));
    }

    /**
     * Entrega o arquivo do campo `$field` das respostas `$data` de um lead
     * (envio ou inscrição — o mesmo formato, ver `LeadFields`). Quem chama já
     * conferiu que o lead é do formulário da URL.
     *
     * @param array<string,mixed> $data
     */
    private function fileResponse(array $data, string $field): Response
    {
        $meta = $data[$field] ?? null;
        if (!is_array($meta) || empty($meta['_file']) || !isset($meta['path'])) {
            return Response::notFound(__('forms.error_file_not_found'));
        }

        $abs = FormUploadService::absolutePath((string) $meta['path']);
        if ($abs === null) {
            return Response::notFound(__('forms.error_file_not_found'));
        }

        $mime = (string) ($meta['mime'] ?? 'application/octet-stream');
        $originalName = (string) ($meta['name'] ?? basename($abs));
        // CR/LF e aspas fora do nome — evita injeção de header via um nome
        // de arquivo malicioso. filename* (RFC 5987) cobre acentos (comuns
        // em nomes pt-BR, ex. "Currículo.pdf") pros navegadores modernos;
        // filename= plano fica como fallback pros que não leem filename*.
        $safeName = str_replace(['"', "\r", "\n"], '', $originalName);

        return (new Response())
            ->header('Content-Type', $mime)
            ->header(
                'Content-Disposition',
                'attachment; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($originalName)
            )
            ->header('Content-Length', (string) filesize($abs))
            // Conteúdo privado enviado por um visitante anônimo (pode ser
            // PII — currículo, documento) — nunca cacheado por proxy/CDN.
            ->header('Cache-Control', 'private, no-store')
            ->stream(function () use ($abs): void {
                readfile($abs);
            });
    }
}
