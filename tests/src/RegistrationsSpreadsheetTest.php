<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Job;
use MapasCulturais\Entities\Registration;
use MDC\Dtos\TreeNode;
use MDC\Entities\Node;
use MDC\Services\ActingField;
use MDC\Services\AgentMediaView;
use MDC\Services\ApprovedVersion;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityEconomyField;
use MDC\Services\FestivityField;
use MDC\Services\FestivityMastersField;
use MDC\Services\FestivityPeriodField;
use MDC\Services\FestivityShelterField;
use MDC\Services\FestivityYearsField;
use MDC\Services\RegistrationsSpreadsheet;
use MDC\Services\RegistrationsTable;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

// A planilha de inscrições, com o job montado e rodado pelos métodos públicos do core.
class RegistrationsSpreadsheetTest extends TestCase
{
    use GalleryPhotos,
        MastersAsProgram,
        OpportunityBuilder,
        RegistrationDirector,
        UserDirector;

    /** Inscrição numa oportunidade nova, que passa a ser a do programa. */
    private function registration(): Registration
    {
        // No tema, só o super administrador do SaaS cria oportunidade.
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('etapa')
                ->createField('secao', 'section', title: 'Contato')
                ->createField('nome', 'text', title: 'Nome')
                ->createField('aceite', 'checkbox', title: 'Aceito que meu telefone fique público')
                ->createField('porte', 'select', title: 'Porte', options: ['Micro:Micro: até 100 pessoas', 'Grande'])
                ->createField('deficiencias', 'checkboxes', title: 'Deficiências', options: ['Física-motora:Física', 'Visual'])
                ->createField('lgpd', 'checkbox', title: 'Declaro que as informações são verdadeiras')
                ->createField('atuacao', ActingField::SLUG, title: 'Atuação Cultural')
                ->createField('classificacao', FestivityClassificationField::SLUG, title: 'Classificação do festejo')
                ->createField('economia', FestivityEconomyField::SLUG, title: 'Economia criativa')
                ->createField('acolhimento', FestivityShelterField::SLUG, title: 'Espaços de acolhimento')
                ->createField('anos', FestivityYearsField::SLUG, title: 'Anos com recursos')
                ->createField('periodo', FestivityPeriodField::SLUG, title: 'Quando costuma acontecer')
                ->createField('mestres', FestivityMastersField::SLUG, title: 'Mestras e mestres da Rede')
                ->createField('festejo', FestivityField::SLUG, title: 'Festejo do Calendário')
                ->createField('galeria', 'agent-owner-field', title: 'Fotos', config: ['entityField' => AgentMediaView::GALLERY])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->useAsProgram($opportunity->id);

        $registration = $this->registrationDirector->createDraftRegistrations($opportunity, 1)[0];
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();

        return $registration;
    }

    private function field(string $identifier): string
    {
        return $this->opportunityBuilder->getFieldName($identifier);
    }

    /** @return int[] ids da raiz até o último nome do caminho, na árvore da carga */
    private function path(string ...$names): array
    {
        $ids = [];
        $nodes = $this->app->repo(Node::class)->findTree();

        foreach ($names as $name) {
            $node = current(array_filter($nodes, fn (TreeNode $n) => $n->name === $name));
            $ids[] = $node->id;
            $nodes = $node->children;
        }

        return $ids;
    }

    protected function job(Registration $registration, string $select): Job
    {
        return $this->app->enqueueOrReplaceJob(RegistrationsSpreadsheet::JOB, [
            'owner' => $registration->opportunity,
            'authenticatedUser' => $this->app->user,
            'extension' => 'csv',
            'entityClassName' => Registration::class,
            'query' => ['@select' => $select, '@opportunity' => $registration->opportunity->id],
        ]);
    }

    protected function batch(Job $job): array
    {
        $job_type = $this->app->getRegisteredJobType(RegistrationsSpreadsheet::JOB);
        (new \ReflectionProperty($job_type, 'page'))->setValue($job_type, 1);

        return $job_type->getBatch($job);
    }

    /** @return array<string,string> coluna => título */
    protected function columns(Job $job): array
    {
        return $this->app->getRegisteredJobType(RegistrationsSpreadsheet::JOB)->getHeader($job);
    }

    function testWritesTheActingAnswerAsPathsInOneCellAndRestoresTheReadingAfterTheBatch()
    {
        $registration = $this->registration();
        $field = $this->field('atuacao');
        $ids = $this->path('Saberes e Ofícios', 'Artesanato', 'Couro', 'Bruacas, Charruas e Tranças');

        $this->app->controller('registration')->setEntityProperties($registration, [
            $field => ['nodes' => $ids, 'others' => [['parent' => $ids[2], 'text' => 'Couro de bode']]],
        ]);
        $registration->save(true);
        // A gestão exporta as inscrições enviadas.
        $registration->send();

        $rows = array_column($this->batch($this->job($registration, "number,{$field}")), $field, 'number');

        $this->assertSame(
            'Saberes e Ofícios › Artesanato › Couro › Bruacas, Charruas e Tranças | Saberes e Ofícios › Artesanato › Couro › Outro: Couro de bode',
            $rows[$registration->number] ?? null,
            'O job apaga as quebras de linha da célula: os caminhos vão separados por " | "'
        );

        $this->assertSame(
            [ActingField::class, 'unserialize'],
            $this->app->getRegisteredMetadata(Registration::class)[$field]->unserialize,
            'Depois do lote, o campo volta a ser lido como espelho, para o resto do processo do job'
        );
    }

    /** Linha da inscrição no lote, depois de responder pelo caminho do formulário e enviar. */
    private function exportedRow(Registration $registration, array $answers, string $select): array
    {
        $values = [];

        foreach ($answers as $identifier => $value) {
            $values[$this->field($identifier)] = $value;
        }

        $this->app->controller('registration')->setEntityProperties($registration, $values);
        $registration->save(true);
        $registration->send();

        $rows = array_column($this->batch($this->job($registration, $select)), null, 'number');

        return $rows[$registration->number] ?? [];
    }

    function testWritesTheFestivityClassificationAsLinesInOneCell()
    {
        $registration = $this->registration();
        $field = $this->field('classificacao');
        $segment = (int) $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ?', [Node::TREE_FESTIVITY_CLASSIFICATION, 'Celebrações e Rituais']);
        $carnaval = (int) $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE parent_id = ? AND name = ?', [$segment, 'Carnaval']);

        $row = $this->exportedRow($registration, ['classificacao' => ['nodes' => [$segment, $carnaval], 'others' => [['parent' => $segment, 'text' => 'Festa do Divino']]]], "number,{$field}");

        $this->assertSame('Segmento: Celebrações e Rituais | Tipologias: Carnaval | Outra tipologia: Festa do Divino', $row[$field] ?? null);
    }

    function testWritesTheFestivityEconomyAsOneLinePerSegmentInOneCell()
    {
        $registration = $this->registration();
        $field = $this->field('economia');
        $id = fn (string $name, ?int $parent = null) => (int) $this->app->conn->fetchOne(
            'SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ? AND parent_id IS NOT DISTINCT FROM ?',
            [Node::TREE_FESTIVITY_ECONOMY, $name, $parent]
        );
        $segment = $id('Áreas Técnicas');
        $nodes = [$segment, $id('Cenotécnico', $segment), $id('Eletricista de eventos', $segment)];

        $row = $this->exportedRow($registration, ['economia' => ['nodes' => $nodes, 'others' => [['parent' => null, 'text' => 'Bordadeira']]]], "number,{$field}");

        $this->assertSame('Áreas Técnicas: Cenotécnico; Eletricista de eventos | Outra atividade: Bordadeira', $row[$field] ?? null);
    }

    function testWritesTheShelterListWithTheColonItemWhole()
    {
        $registration = $this->registration();
        $field = $this->field('acolhimento');
        $family = 'Espaço família: fraldário e amamentação';

        $row = $this->exportedRow($registration, ['acolhimento' => ['items' => [$family], 'other' => 'Rede de apoio']], "number,{$field}");

        $this->assertSame("{$family} | Outro espaço de acolhimento: Rede de apoio", $row[$field] ?? null);
    }

    function testWritesTheYearsAsTheStoredText()
    {
        $registration = $this->registration();
        $field = $this->field('anos');

        $row = $this->exportedRow($registration, ['anos' => '2024, 2023'], "number,{$field}");

        $this->assertSame('2023, 2024', $row[$field] ?? null);
    }

    function testWritesThePeriodAsText()
    {
        $registration = $this->registration();
        $field = $this->field('periodo');

        $row = $this->exportedRow($registration, ['periodo' => ['periodicidade' => 'semestral', 'meses' => [12, 6]]], "number,{$field}");

        $this->assertSame('Semestral, em junho e dezembro', $row[$field] ?? null);
    }

    function testWritesTheMastersByTheirPublicName()
    {
        $registration = $this->registration();
        $field = $this->field('mestres');
        $master = $this->userDirector->createUser()->profile;
        $master->name = 'Celina Pereira';
        $this->app->disableAccessControl();
        $master->save(true);
        $this->app->enableAccessControl();

        $row = $this->exportedRow($registration, ['mestres' => [$master->id]], "number,{$field}");

        $this->assertSame('Celina Pereira (sem o selo)', $row[$field] ?? null, 'Sem o selo, a marca aparece');
    }

    function testWritesTheFestivityOfTheCalendarAsItCame()
    {
        $registration = $this->registration();
        $field = $this->field('festejo');
        $row = $this->exportedRow($registration, ['festejo' => 'Festa sem cadastro'], "number,{$field}");

        $this->assertSame('Festa sem cadastro', $row[$field] ?? null, 'O que não é id de festejo sai como veio');
    }

    function testWritesTheCheckboxesAsYesOrNoAndTheOwnerAsSent()
    {
        $registration = $this->registration();
        $owner = $registration->owner->name;
        $row = $this->exportedRow($registration, ['aceite' => false, 'lgpd' => true], 'number,owner.{name}');

        $this->assertSame('Não', $row[$this->field('aceite')] ?? null, 'A caixa desmarcada é a resposta "Não", e não uma célula em branco');
        $this->assertSame('Sim', $row[$this->field('lgpd')] ?? null);
        $this->assertSame($owner, $row['ownerName'] ?? null, 'Sem os dados dos agentes na consulta, o responsável sai em branco');
    }

    function testWritesTheListsWithTheFormText()
    {
        $row = $this->exportedRow($this->registration(), ['porte' => 'Micro', 'deficiencias' => ['Física-motora', 'Visual']], 'number');

        $this->assertSame('Micro: até 100 pessoas', $row[$this->field('porte')] ?? null);
        $this->assertSame('Física, Visual', $row[$this->field('deficiencias')] ?? null);
    }

    function testAsksForTheStatusSoTheAgentFieldsShowWhatWasSentOnlyInTheProgramOpportunity()
    {
        $other = $this->registration();
        $other_select = 'number,' . $this->field('nome');
        $program = $this->registration();
        $program_select = 'number,' . $this->field('nome');

        $other_job = $this->job($other, $other_select);
        $program_job = $this->job($program, $program_select);
        $this->batch($other_job);
        $this->batch($program_job);

        $this->assertSame($other_select, $other_job->query['@select'], 'Fora da oportunidade do programa, a consulta fica como veio');
        $this->assertSame("{$program_select},status,agentsData", $program_job->query['@select'], 'Sem o status, os campos do agente saem do perfil atual');
    }

    function testLeavesOutTheColumnsThatNeverHaveAnAnswerOnlyInTheProgramOpportunity()
    {
        $other = $this->registration();
        $other_section = $this->field('secao');
        $program = $this->registration();
        [$program_section, $program_name] = [$this->field('secao'), $this->field('nome')];

        // O core põe todos os campos do formulário no cabeçalho, escolhidos ou não.
        $other_columns = $this->columns($this->job($other, 'number'));
        $program_columns = $this->columns($this->job($program, 'number'));

        $this->assertArrayHasKey($other_section, $other_columns, 'Fora da oportunidade do programa, o cabeçalho fica como o core monta');
        $this->assertArrayNotHasKey($program_section, $program_columns, 'Seção não tem resposta: não vira coluna vazia');
        $this->assertArrayNotHasKey('projectName', $program_columns, 'O programa não usa projeto');
        $this->assertArrayHasKey($program_name, $program_columns);
    }

    function testBringsTheLastApprovedUpdateOnlyWhenTheColumnIsChosen()
    {
        $updated = $this->registration();
        $never = $this->registrationDirector->createDraftRegistrations($updated->opportunity, 1)[0];
        $updated->send();
        $never->send();
        $this->app->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), ?, ?, ?)",
            [$updated->id, ApprovedVersion::MASTER, json_encode(['updatedAt' => '2026-12-03 10:00:00'])]
        );

        $job = $this->job($updated, 'number,' . RegistrationsTable::UPDATED);
        $columns = $this->columns($job);
        $rows = array_column($this->batch($job), null, 'id');

        $this->assertArrayHasKey(RegistrationsTable::UPDATED, $columns);
        $this->assertSame('03/12/2026', $rows[$updated->id][RegistrationsTable::UPDATED] ?? null);
        $this->assertSame('', $rows[$never->id][RegistrationsTable::UPDATED] ?? null, 'Sem atualização aprovada, a célula fica vazia');
        $this->assertArrayNotHasKey(RegistrationsTable::UPDATED, $this->columns($this->job($updated, 'number')), 'Desmarcada, a coluna fica de fora');
    }

    // Na planilha, a galeria da inscrição enviada lista só as fotos do dono, mesmo com o id de outra no valor gravado.
    function testListsOnlyTheOwnersPhotosInTheGallery()
    {
        $registration = $this->registration();
        $field = $this->field('galeria');
        $mine = $this->galleryPhoto($registration->owner);
        $theirs = $this->galleryPhoto($this->userDirector->createUser()->profile);
        $registration->send();

        // O valor que o navegador gravou, com a foto de outra pessoa.
        $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration->id, 'key' => $field]);
        $this->app->conn->executeStatement('INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval(\'registration_meta_id_seq\'), :id, :key, :value)', [
            'id' => $registration->id, 'key' => $field, 'value' => json_encode([['id' => $mine->id, 'name' => 'minha.jpg'], ['id' => $theirs->id, 'name' => 'alheia.jpg']]),
        ]);
        $this->app->em->clear();

        $rows = array_column($this->batch($this->job($this->app->repo('Registration')->find($registration->id), "number,{$field}")), $field, 'number');

        $this->assertSame("{$mine->name}: {$mine->url}", $rows[$registration->number] ?? null, 'A foto de outra pessoa não sai na planilha');
    }

    function testCountsTheAgeInCompleteYearsOnTheExportDate()
    {
        $on = new \DateTimeImmutable('2026-10-23');

        $this->assertSame(68, RegistrationsSpreadsheet::age('1958-03-20', $on));
        $this->assertSame(67, RegistrationsSpreadsheet::age('1958-10-24', $on), 'O aniversário ainda não chegou');
        $this->assertSame(68, RegistrationsSpreadsheet::age('1958-10-23', $on), 'No dia do aniversário, já conta');
        $this->assertSame(68, RegistrationsSpreadsheet::age(new \DateTime('1958-03-20'), $on));
        $this->assertNull(RegistrationsSpreadsheet::age(null, $on));
        $this->assertNull(RegistrationsSpreadsheet::age('2030-01-01', $on), 'Data no futuro não vira idade negativa');
    }
}
