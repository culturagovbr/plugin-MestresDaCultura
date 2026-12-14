<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\MasterPortfolio;
use MDC\Services\RecognitionStep;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A etapa de reconhecimento do formulário das mestras: instituição e data do notório saber no lugar da descrição, e os
 * comprovantes com títulos próprios.
 */
class RecognitionStepTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RunsDbUpdate;

    private const UPDATE = 'mdc: pede instituição e data do notório saber e dá título aos comprovantes';
    use UserDirector;

    private Opportunity $opportunity;

    /** @var array<string,int> nome => id do anexo */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $this->opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Etapa 1', 1)
                    ->createField('secao', 'section', title: 'Reconhecimento pela comunidade')
                    ->createField('reconhecida', 'select', title: 'Você tem reconhecimento formal pela sua comunidade como mestre/mestra?', options: ['Sim', 'Não'], config: [MasterPortfolio::MARK => 'recognized'])
                    ->createField('secao2', 'section', title: 'Notório saber')
                    ->createField('notorio', 'select', title: 'Já foi titulado(a) ou certificado(a) com notório saber?', options: ['Sim', 'Não'], config: [MasterPortfolio::MARK => 'knowledge'])
                    ->createField('descricao', 'textarea', title: 'Descrição curta do reconhecimento', required: true, field_condition: 'notorio:Sim', config: [MasterPortfolio::MARK => 'knowledgeText'])
                    ->createField('depois', 'text', title: 'Pergunta depois')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        foreach (['secao', 'reconhecida', 'secao2', 'notorio', 'descricao', 'depois'] as $position => $name) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => [1, 2, 4, 5, 6, 8][$position], 'id' => $this->id($name)]);
        }

        $this->file('anexoReconhecimento', 'reconhecida', 3);
        $this->file('anexoNotorio', 'notorio', 7);
        $this->file('outroAnexo', null, 9);
        $this->app->em->refresh($this->opportunity);
    }

    private function id(string $name): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
    }

    // Anexo com o título de hoje, que depende da pergunta dada.
    private function file(string $name, ?string $parent, int $order): void
    {
        $id = (int) $this->app->conn->fetchOne("SELECT nextval('registration_file_configuration_id_seq')");
        $step = $this->app->conn->fetchOne('SELECT step_id FROM registration_field_configuration WHERE id = :id', ['id' => $this->id('reconhecida')]);
        $this->app->conn->insert('registration_file_configuration', [
            'id' => $id, 'opportunity_id' => $this->opportunity->id, 'title' => 'Anexar documento comprobatório', 'description' => '',
            'required' => 'true', 'categories' => '[]', 'display_order' => $order, 'step_id' => $step,
            'conditional' => $parent ? 'true' : 'false', 'conditional_field' => $parent ? "field_{$this->id($parent)}" : null, 'conditional_value' => $parent ? 'Sim' : null,
        ]);
        $this->files[$name] = $id;
    }

    private function field(int $id): array
    {
        return $this->app->conn->fetchAssociative('SELECT * FROM registration_field_configuration WHERE id = :id', ['id' => $id]);
    }

    function testTheKnowledgeAsksForTheInstitutionAndTheDate()
    {
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity));

        $institution = $this->field($this->id('descricao'));
        $this->assertSame(['text', RecognitionStep::INSTITUTION, 'Exemplo: Universidade Federal do Oeste – UFOE ou Instituto Federal do Oeste – IFOE', 'knowledgeText'], [$institution['field_type'], $institution['title'], $institution['description'], json_decode($institution['config'], true)[MasterPortfolio::MARK]]);

        $date = $this->app->conn->fetchAssociative("SELECT * FROM registration_field_configuration WHERE opportunity_id = :id AND config LIKE '%knowledgeDate%'", ['id' => $this->opportunity->id]);
        $this->assertSame(['date', RecognitionStep::DATE, 'Verifique a data no seu comprovante do Notório Saber.', true, 7], [$date['field_type'], $date['title'], $date['description'], $date['required'], $date['display_order']]);
        $this->assertSame(["field_{$this->id('notorio')}", 'Sim'], [$date['conditional_field'], $date['conditional_value']]);
        $this->assertSame(8, (int) $this->app->conn->fetchOne('SELECT display_order FROM registration_file_configuration WHERE id = :id', ['id' => $this->files['anexoNotorio']]), 'O comprovante desce para depois da data');
        $this->assertSame(9, (int) $this->field($this->id('depois'))['display_order']);

        $titles = $this->app->conn->fetchAllKeyValue('SELECT id, title FROM registration_file_configuration WHERE id IN (:ids)', ['ids' => array_values($this->files)], ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]);
        $this->assertSame(['Comprovação reconhecimento', 'Comprovação notório saber', 'Anexar documento comprobatório'], [$titles[$this->files['anexoReconhecimento']], $titles[$this->files['anexoNotorio']], $titles[$this->files['outroAnexo']]]);

        $this->app->em->refresh($this->opportunity);
        $count = (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration_field_configuration WHERE opportunity_id = :id', ['id' => $this->opportunity->id]);
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->opportunity), 'Rodar de novo não reclama');
        $this->assertSame($count, (int) $this->app->conn->fetchOne('SELECT count(*) FROM registration_field_configuration WHERE opportunity_id = :id', ['id' => $this->opportunity->id]), 'Nem cria outra data');
    }

    function testAQuestionChangedByHandStaysAsItIs()
    {
        $this->app->conn->executeStatement("UPDATE registration_field_configuration SET title = 'Conte como foi' WHERE id = :id", ['id' => $this->id('descricao')]);
        $this->app->em->refresh($this->opportunity);

        $this->assertSame(['mdc: etapa de reconhecimento não ajustada: knowledgeInstitution'], $this->runUpdate(self::UPDATE, $this->opportunity));
        $this->assertSame(['textarea', 'Conte como foi'], [$this->field($this->id('descricao'))['field_type'], $this->field($this->id('descricao'))['title']]);
    }
}
