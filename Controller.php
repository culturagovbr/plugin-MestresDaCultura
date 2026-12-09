<?php

namespace MDC;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Exceptions\PermissionDenied;
use MapasCulturais\i;
use MDC\Entities\Node;
use MDC\Exceptions\CurationRefused;
use MDC\Services\AddressRegion;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityList;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPlace;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivitySeal;
use MDC\Services\FestivitySearch;
use MDC\Services\ApprovedUpdate;
use MDC\Services\FixedOpportunity;
use MDC\Services\CurationTrees;
use MDC\Services\Curators;
use MDC\Services\MasterPortfolio;
use MDC\Services\ModerationRefusal;
use MDC\Services\OtherQueue;
use MDC\Services\ProgramOpportunities;
use MDC\Services\ProgramSeal;
use MDC\Services\TreeCuration;
use MDC\Services\TreeDuplicates;
use MDC\Services\TreeEquivalence;
use MDC\Services\TreeExport;
use MDC\Services\TreeHistory;

class Controller extends \MapasCulturais\Controller
{
    function GET_index()
    {
        $app = App::i();

        $this->requireAuthentication();

        $opportunity = (new FixedOpportunity)->get();

        // Fora do ar, a tela de aviso (views/mdc/unavailable.php); o motivo vai para o log.
        if (!$opportunity) {
            $this->render('unavailable');

            return;
        }

        if ($opportunity->status !== Opportunity::STATUS_ENABLED) {
            $app->log->error("MDC: a oportunidade {$opportunity->id} não está publicada; o cadastro não seria acessível a quem o criasse.");
            $this->render('unavailable');

            return;
        }

        // Busca e criação do cadastro em fila por usuário.
        $lock = "mdc-registration-{$app->user->id}";
        $app->lock($lock, wait_for_unlock: 5);

        try {
            if ($url = $this->existingUrl($opportunity)) {
                $app->redirect($url);
            }

            if (!$opportunity->canUser('register')) {
                $app->log->error("MDC: inscrição recusada na oportunidade {$opportunity->id}; o período está fechado.");
                $this->render('unavailable');

                return;
            }

            $registration = $this->create($opportunity);

            if (!$registration) {
                $this->render('unavailable');

                return;
            }

            $app->redirect($registration->editUrl);
        } finally {
            $app->unlock($lock);
        }
    }

    // Busca pública de Mestras e Mestres (views/mdc/masters.php), só no subsite dos Mestres; lista só quem tem o selo.
    function GET_masters()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $app->view->jsObject['config']['mdcMasters'] = [
            'sealId' => (new ProgramSeal)->configuredId(),
            'formUrl' => $app->createUrl('mdc', 'index'),
            'regions' => AddressRegion::STATES,
        ];
        $this->render('masters');
    }

    // Busca pública de festejos (views/mdc/festivities.php), só no subsite dos Mestres; lista só os que têm o selo.
    function GET_festivities()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $app->view->jsObject['config']['mdcFestivities'] = [
            'sealId' => (new FestivitySeal)->configuredId(),
            'classification' => FestivitySearch::classification(),
            'sizes' => FestivityFields::definitions()[FestivityFields::SIZE]['options'],
            'monthParam' => FestivitySearch::MONTH_PARAM,
            'mastersParam' => FestivitySearch::MASTERS_PARAM,
            'formUrl' => $app->createUrl('mdc', 'festivity'),
        ];
        $this->render('festivities');
    }

    // "Meus locais" (views/mdc/places.php, `/meus-locais/`), no painel: os locais da agenda dos festejos da conta.
    function GET_places()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $tabs = array_keys(FestivityPlace::TABS);
        $app->view->jsObject['config']['mdcPlaces'] = [
            'tabs' => array_combine($tabs, array_map(fn ($tab) => FestivityPlace::pageOfUser($app->user, $tab), $tabs)),
            'counts' => FestivityPlace::countsOfUser($app->user),
            'editUrl' => $app->createUrl('mdc', 'editFestivity'),
        ];

        $this->layout = 'panel';
        $this->render('places');
    }

    // "Meus festejos" (views/mdc/my-festivities.php, `/meus-festejos/`), no painel: as inscrições de festejo da conta.
    function GET_myFestivities()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $tabs = array_keys(FestivityList::TABS);
        $app->view->jsObject['config']['mdcMyFestivities'] = [
            'tabs' => array_combine($tabs, array_map(fn ($tab) => FestivityList::page($app->user, 0, $tab), $tabs)),
            'counts' => FestivityList::counts($app->user),
        ];

        $this->layout = 'panel';
        $this->render('my-festivities');
    }

    // A página seguinte de uma aba de "Meus locais", a partir de `offset`.
    function GET_placesPage()
    {
        $this->requireAuthentication();
        $tab = $this->data['tab'] ?? null;

        if (!is_string($tab) || !isset(FestivityPlace::TABS[$tab])) {
            $this->errorJson(i::__('Aba inválida'), 400);
        }

        $this->json(FestivityPlace::pageOfUser(App::i()->user, $tab, (int) ($this->data['offset'] ?? 0)));
    }

    // A página seguinte de "Meus festejos", a partir de `offset`, na aba `tab` ou em todas.
    function GET_myFestivitiesPage()
    {
        $this->requireAuthentication();
        $tab = $this->data['tab'] ?? null;

        if ($tab !== null && (!is_string($tab) || !isset(FestivityList::TABS[$tab]))) {
            $this->errorJson(i::__('Aba inválida'), 400);
        }

        $this->json(FestivityList::page(App::i()->user, (int) ($this->data['offset'] ?? 0), $tab));
    }

    // `/cadastrar-festejo/`: o festejo novo é uma inscrição em rascunho na oportunidade dos festejos; o rascunho vazio
    // de quem entra é retomado.
    function GET_festivity()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $festivities = new FestivityOpportunity;
        $opportunity = $festivities->isConfigured() ? $festivities->get() : null;

        if (!$opportunity || $opportunity->status !== Opportunity::STATUS_ENABLED) {
            $app->log->error($opportunity ? "MDC: a oportunidade dos festejos {$opportunity->id} não está publicada." : 'MDC: a oportunidade dos festejos não está configurada.');
            $this->render('unavailable', ['festivity' => true]);

            return;
        }

        // Busca e criação do festejo em fila por usuário.
        $lock = "mdc-festivity-{$app->user->id}";
        $app->lock($lock, wait_for_unlock: 5);

        try {
            $registration = $this->emptyDraftIn($opportunity) ?? ($opportunity->canUser('register') ? $this->create($opportunity) : null);

            if (!$registration) {
                $app->log->error("MDC: festejo novo recusado na oportunidade {$opportunity->id}; o período está fechado ou a inscrição foi recusada.");
                $this->render('unavailable', ['festivity' => true]);

                return;
            }

            $app->redirect($registration->editUrl);
        } finally {
            $app->unlock($lock);
        }
    }

    // `/editar-festejo/{número da inscrição}/` leva à página da inscrição: formulário, correção ou ficha.
    function GET_editFestivity()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $festivities = new FestivityOpportunity;
        $registration = $app->repo('Registration')->find((int) ($this->data['id'] ?? 0));

        if (!$registration || !$festivities->isConfigured() || $festivities->get()?->id !== $registration->opportunity->id) {
            $app->pass();
        }

        $registration->checkPermission('view');

        $app->redirect($registration->singleUrl);
    }

    // `/meu-portfolio/{número da inscrição}/`: o portfólio da mestra aprovada, para a conta dona e para a gestão.
    function GET_portfolio()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $portfolio = (new MasterPortfolio)->of($app->user, $this->requestedRegistration());

        if (!$portfolio) {
            $app->pass();
        }

        $this->render('portfolio', ['portfolio' => $portfolio]);
    }

    // `/minha-carteirinha/{número da inscrição}/`: a carteirinha, com o mesmo acesso do portfólio.
    function GET_idCard()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $card = (new MasterPortfolio)->cardOf($app->user, $this->requestedRegistration());

        if (!$card) {
            $app->pass();
        }

        $this->render('id-card', ['card' => $card]);
    }

    private function requestedRegistration(): ?Registration
    {
        $id = (int) ($this->data['id'] ?? 0);

        return $id <= 0x7FFFFFFF ? App::i()->repo('Registration')->find($id) : null;
    }

    // Árvore pública, com os itens ativos: a de atuação, ou a do festejo pedida em `tree`.
    function GET_tree()
    {
        $tree = $this->data['tree'] ?? Node::TREE_ACTING;

        if (!is_string($tree) || !in_array($tree, Node::TREES, true)) {
            $this->errorJson(i::__('Árvore não encontrada.'), 404);
        }

        $this->json(App::i()->repo(Node::class)->findTree($tree));
    }

    // Árvore da curadoria, com os desativados e o uso. Cada ação de curadoria responde `true` ou o id do item criado.
    function GET_curationTree()
    {
        $this->requireCurator();

        $this->json(App::i()->repo(Node::class)->findCurationTree($this->requestedTree($this->data)));
    }

    // Histórico de um item, a partir das revisões do core (ver TreeHistory).
    function GET_curationHistory()
    {
        $this->requireCurator();

        $app = App::i();

        $node = $app->repo(Node::class)->findOneBy(['id' => (int) ($this->data['id'] ?? 0), 'tree' => array_keys(CurationTrees::all())]);

        if (!$node) {
            $this->errorJson(i::__('Item da árvore não encontrado.'), 404);
        }

        $this->json((new TreeHistory())->forNode($node));
    }

    // Baixa a árvore ativa no formato do arquivo da carga dela (ver TreeExport).
    function GET_curationExport()
    {
        $this->requireCurator();

        $app = App::i();
        $tree = $this->requestedTree($this->data);

        $app->response = $app->response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', sprintf('attachment; filename="%s"', CurationTrees::of($tree)['file']));
        $app->halt(200, TreeExport::json($tree));
    }

    // Abre ao dono a atualização do cadastro aprovado (festejo ou mestra); já aberta, devolve o mesmo endereço.
    function POST_openApprovedUpdate()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $registration = $app->repo('Registration')->find((int) ($this->postData['id'] ?? 0));

        if (!$registration || $registration->owner?->user?->id !== $app->user->id) {
            $this->errorJson(i::__('Cadastro não encontrado.'), 404);
        }

        ApprovedUpdate::open($registration);

        if (ApprovedUpdate::situationOf($registration) !== ApprovedUpdate::OPEN) {
            $this->errorJson(i::__('O cadastro não pode ser atualizado agora.'), 409);
        }

        $this->json(['editUrl' => ApprovedUpdate::editUrl($registration)]);
    }

    // O dono descarta a alteração aberta do cadastro aprovado, antes de enviar.
    function POST_discardApprovedUpdate()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $registration = $app->repo('Registration')->find((int) ($this->postData['id'] ?? 0));

        if (!$registration || $registration->owner?->user?->id !== $app->user->id) {
            $this->errorJson(i::__('Cadastro não encontrado.'), 404);
        }

        if (!ApprovedUpdate::discard($registration)) {
            $this->errorJson(i::__('A alteração não pode ser descartada: só a aberta, antes de enviar.'), 409);
        }

        $this->json(['discarded' => true]);
    }

    // O moderador designado ou a gestão recusa o cadastro devolvido, com o motivo.
    function POST_refuseRegistration()
    {
        $app = App::i();

        if (!Plugin::isTheme()) {
            $app->pass();
        }

        $this->requireAuthentication();

        $registration = $app->repo('Registration')->find((int) ($this->postData['id'] ?? 0));
        $refusal = new ModerationRefusal;

        if (!$registration) {
            $this->errorJson(i::__('Cadastro não encontrado.'), 404);
        }

        if (!$refusal->canRefuse($registration, $app->user)) {
            $this->errorJson(i::__('Este cadastro não pode ser recusado.'), 403);
        }

        $reason = trim((string) ($this->postData['reason'] ?? ''));

        if ($reason === '' || mb_strlen($reason) > ModerationRefusal::REASON_LIMIT) {
            $this->errorJson(sprintf(i::__('Informe o motivo da recusa, com até %d caracteres.'), ModerationRefusal::REASON_LIMIT), 400);
        }

        if (!$refusal->refuse($registration, $app->user, $reason)) {
            $this->errorJson(i::__('Este cadastro não pode ser recusado.'), 403);
        }

        $this->json(['status' => $registration->status]);
    }

    // A gestão refaz a publicação do festejo que falhou e recebe a situação depois.
    function POST_republish()
    {
        if (!Plugin::isTheme()) {
            App::i()->pass();
        }

        $this->requireAuthentication();

        if (!Curators::includes()) {
            $this->errorJson(i::__('Só a gestão do programa publica o festejo de novo.'), 403);
        }

        $registration = App::i()->repo('Registration')->find((int) ($this->postData['id'] ?? 0));

        if (!$registration || !((new ProgramOpportunities)->registrationPhaseOf($registration->opportunity) instanceof FestivityOpportunity)) {
            $this->errorJson(i::__('Cadastro não encontrado.'), 404);
        }

        $state = (new FestivityPublication)->republish($registration);

        if ($state === null) {
            $this->errorJson(i::__('Esta inscrição não tem publicação para refazer.'), 409);
        }

        $this->json($state);
    }

    function POST_curationAdd()
    {
        $this->curate(function (TreeCuration $curation) {
            $parent = $this->nodeFromPost('parent', optional: true);
            $tree = $this->requestedTree($this->postData);

            if ($parent && isset($this->postData['tree']) && $parent->getTree() !== $tree) {
                throw CurationRefused::otherTree($parent->name);
            }

            return $curation->add($parent, (string) ($this->postData['name'] ?? ''), $tree)->id;
        });
    }

    function POST_curationRename()
    {
        $this->curate(fn (TreeCuration $curation) => $curation->rename($this->nodeFromPost('id'), (string) ($this->postData['name'] ?? '')));
    }

    function POST_curationReorder()
    {
        $this->curate(fn (TreeCuration $curation) => $curation->reorder($this->nodeFromPost('id'), (int) ($this->postData['offset'] ?? 0) < 0 ? -1 : 1));
    }

    function POST_curationMove()
    {
        $this->curate(fn (TreeCuration $curation) => $curation->move($this->nodeFromPost('id'), $this->nodeFromPost('parent', optional: true)));
    }

    function POST_curationDisable()
    {
        $this->curate(fn (TreeCuration $curation) => $curation->disable($this->nodeFromPost('id')));
    }

    function POST_curationEnable()
    {
        $this->curate(fn (TreeCuration $curation) => $curation->enable($this->nodeFromPost('id')));
    }

    // Uma página da fila "Não encontrou?" (ver OtherQueue): `@limit`, `@page` e `@keyword` na consulta e os números,
    // contagens e totais no cabeçalho `API-Metadata`. `status`: pending (padrão) ou decided; `decision` filtra os tratados.
    function GET_curationOthers()
    {
        $this->requireCurator();

        $app = App::i();
        $limit = max(1, min(100, (int) ($this->data['@limit'] ?? 20)));
        $page = max(1, (int) ($this->data['@page'] ?? 1));
        $status = ($this->data['status'] ?? '') === OtherQueue::DECIDED ? OtherQueue::DECIDED : OtherQueue::PENDING;
        $decision = in_array($this->data['decision'] ?? null, OtherQueue::DECISIONS, true) ? $this->data['decision'] : null;
        $keyword = trim((string) ($this->data['@keyword'] ?? ''));

        $queue = new OtherQueue($this->requestedTree($this->data, queue: true));
        $result = $queue->page($status, $keyword, $decision, $page, $limit);

        $app->response = $app->response->withHeader('API-Metadata', json_encode([
            'count' => $result['count'],
            'page' => $page,
            'limit' => $limit,
            'numPages' => (int) ceil($result['count'] / $limit),
            'keyword' => $keyword,
            'counts' => $result['counts'],
            'totals' => $result['totals'],
        ]));

        $this->json($result['entries']);
    }

    // Os textos aninhados na fila "Não encontrou?", só para leitura (ver OtherQueue::waiting).
    function GET_curationOthersWaiting()
    {
        $this->requireCurator();

        $this->json((new OtherQueue($this->requestedTree($this->data, queue: true)))->waiting());
    }

    // `parent` é onde o texto foi escrito; `place`, onde o item novo entra (sem ele, vira segmento).
    function POST_curationOtherCreate()
    {
        $this->curate(fn () => (new OtherQueue($this->requestedTree($this->postData, queue: true)))->create($this->nodeFromPost('parent', optional: true), (string) ($this->postData['key'] ?? ''), (string) ($this->postData['name'] ?? ''), $this->nodeFromPost('place', optional: true))->id);
    }

    function POST_curationOtherAssociate()
    {
        $this->curate(fn () => (new OtherQueue($this->requestedTree($this->postData, queue: true)))->associate($this->nodeFromPost('parent', optional: true), (string) ($this->postData['key'] ?? ''), $this->nodeFromPost('node')));
    }

    function POST_curationOtherArchive()
    {
        $this->curate(fn () => (new OtherQueue($this->requestedTree($this->postData, queue: true)))->archive($this->nodeFromPost('parent', optional: true), (string) ($this->postData['key'] ?? ''), (string) ($this->postData['note'] ?? '')));
    }

    function POST_curationLegitimate()
    {
        $this->curate(fn () => (new TreeDuplicates())->markLegitimate($this->nodeFromPost('id')));
    }

    function POST_curationLegitimateUndo()
    {
        $this->curate(fn () => (new TreeDuplicates())->unmarkLegitimate($this->nodeFromPost('id')));
    }

    function POST_curationEquivalence()
    {
        $this->curate(fn () => (new TreeEquivalence())->mark($this->nodeFromPost('id'), $this->nodeFromPost('to')));
    }

    function POST_curationEquivalenceUndo()
    {
        $this->curate(fn () => (new TreeEquivalence())->undo($this->nodeFromPost('id')));
    }

    // Executa a ação de curadoria; regra quebrada volta como a mensagem do serviço.
    private function curate(callable $action): void
    {
        // Barra quem não é curador antes de a ação mexer no item.
        $this->requireCurator();

        try {
            $result = $action(new TreeCuration());
        } catch (CurationRefused $e) {
            $this->errorJson($e->getMessage(), 400);
        } catch (PermissionDenied) {
            $this->errorJson(Curators::refusal(), 403);
        }

        $this->json(is_int($result) ? ['id' => $result] : true);
    }

    // Libera a curadoria só no subsite dos Mestres e a quem Curators inclui; visitante vai para a autenticação.
    private function requireCurator(): void
    {
        if (!Plugin::isTheme()) {
            App::i()->pass();
        }

        $this->requireAuthentication();

        if (!Curators::includes()) {
            $this->errorJson(Curators::refusal(), 403);
        }
    }

    // A árvore pedida em `tree`, da lista da curadoria (com `queue`, só as que têm a fila); sem ela, a de atuação.
    private function requestedTree(array $source, bool $queue = false): string
    {
        $tree = $source['tree'] ?? Node::TREE_ACTING;

        if (!is_string($tree) || !isset(CurationTrees::all()[$tree]) || ($queue && !CurationTrees::of($tree)['queue'])) {
            $this->errorJson(i::__('Árvore não encontrada.'), 404);
        }

        return $tree;
    }

    // Item do POST, de qualquer árvore (a ação confere a árvore); sem o id e com `optional`, null (a raiz).
    private function nodeFromPost(string $key, bool $optional = false): ?Node
    {
        $id = $this->postData[$key] ?? null;

        if (($id === null || $id === '') && $optional) {
            return null;
        }

        $node = App::i()->repo(Node::class)->findOneBy(['id' => (int) $id]);

        if (!$node || $node->status === Node::STATUS_TRASH) {
            $this->errorJson(i::__('Item da árvore não encontrado.'), 404);
        }

        return $node;
    }

    // O endereço de edição do primeiro cadastro do usuário; mais de um vai para o log.
    private function existingUrl(Opportunity $opportunity): ?string
    {
        $app = App::i();
        $found = (new FixedOpportunity)->registrationsOf($app->user);

        if (!$found) {
            return null;
        }

        if (count($found) > 1) {
            $ids = implode(', ', array_map(fn (Registration $registration) => $registration->id, $found));

            $app->log->error("MDC: o usuário {$app->user->id} tem mais de um cadastro na oportunidade {$opportunity->id}: {$ids}.");
        }

        return $found[0]->editUrl;
    }

    // O rascunho de festejo de quem entra sem resposta nem anexo, o mais antigo.
    private function emptyDraftIn(Opportunity $opportunity): ?Registration
    {
        $app = App::i();
        $id = $app->conn->fetchOne(
            "SELECT r.id FROM registration r
             WHERE r.opportunity_id = :opportunity AND r.agent_id = :agent AND r.status = :draft
               AND NOT EXISTS (SELECT 1 FROM registration_meta m WHERE m.object_id = r.id AND m.key LIKE 'field\\_%' AND COALESCE(m.value, '') NOT IN ('', '[]', '{}', '\"\"', 'null'))
               AND NOT EXISTS (SELECT 1 FROM file f WHERE f.object_type = :type AND f.object_id = r.id)
             ORDER BY r.create_timestamp, r.id LIMIT 1",
            ['opportunity' => $opportunity->id, 'agent' => $app->user->profile->id, 'draft' => Registration::STATUS_DRAFT, 'type' => Registration::class]
        );

        return $id ? $app->repo('Registration')->find($id) : null;
    }

    // Grava o cadastro que passa nas validações da entidade; a recusa vai para o log.
    private function create(Opportunity $opportunity): ?Registration
    {
        $app = App::i();

        $registration = new Registration;
        $registration->opportunity = $opportunity;
        $registration->owner = $app->user->profile;

        // Confere o rascunho novo sem os campos do formulário.
        $errors = array_filter($registration->validationErrors, fn ($key) => !preg_match('/^(field|file)_\d+$/', (string) $key), ARRAY_FILTER_USE_KEY);

        if ($errors) {
            $app->log->error("MDC: cadastro recusado na oportunidade {$opportunity->id}: " . json_encode($errors, JSON_UNESCAPED_UNICODE));

            return null;
        }

        $registration->save(true);

        return $registration;
    }
}
