<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPublication;
use MDC\Services\RecognitionStep;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * O anexo da lei do festejo se chama Reconhecimento legislação, nome que vai para o arquivo enviado, e pede o
 * comprovante pelo botão das mestras.
 */
class FestivityLawAttachmentTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: dá ao anexo da lei do festejo o título Reconhecimento legislação';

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
                ->createStep('Impacto Cultural, Social e Econômico', 1)
                    ->createField('lei', 'select', title: 'O festejo é reconhecido pelo poder público local com legislação própria?', options: ['Sim', 'Não'], config: [FestivityPublication::EVENT_KEY => FestivityFields::LAW])
                    ->createField('outra', 'select', title: 'Outra pergunta', options: ['Sim', 'Não'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->file('lei', 'Arquivo da lei', 'lei');
        $this->file('outro', 'Arquivo da lei', 'outra');
        $this->app->em->refresh($this->opportunity);
        $this->useAsProgram($this->opportunity->id);
    }

    private function fieldName(string $name): string
    {
        return $this->opportunityBuilder->getFieldName($name, $this->opportunity);
    }

    // Anexo com o título dado, que depende do "Sim" da pergunta dada.
    private function file(string $name, string $title, string $parent): void
    {
        $id = (int) $this->app->conn->fetchOne("SELECT nextval('registration_file_configuration_id_seq')");
        $step = $this->app->conn->fetchOne('SELECT step_id FROM registration_field_configuration WHERE id = :id', ['id' => substr($this->fieldName($parent), 6)]);
        $this->app->conn->insert('registration_file_configuration', [
            'id' => $id, 'opportunity_id' => $this->opportunity->id, 'title' => $title, 'description' => '',
            'required' => 'true', 'categories' => '[]', 'display_order' => 10, 'step_id' => $step,
            'conditional' => 'true', 'conditional_field' => $this->fieldName($parent), 'conditional_value' => 'Sim',
        ]);
        $this->files[$name] = $id;
    }

    private function title(string $name): string
    {
        return $this->app->conn->fetchOne('SELECT title FROM registration_file_configuration WHERE id = :id', ['id' => $this->files[$name]]);
    }

    private function update(): array
    {
        return $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY);
    }

    function testTheLawAttachmentGetsTheTitleAndTheProofButton()
    {
        $this->assertSame([], $this->update());

        $this->assertSame('Reconhecimento legislação', $this->title('lei'));
        $this->assertSame('Arquivo da lei', $this->title('outro'), 'Só o anexo da pergunta da lei');
        $this->assertSame(["rfc_{$this->files['lei']}"], RecognitionStep::proofGroups($this->opportunity), 'O botão do comprovante só no anexo da lei');

        $this->assertSame([], $this->update(), 'Rodar de novo não muda nada');
        $this->assertSame('Reconhecimento legislação', $this->title('lei'));
    }

    function testATitleChangedByHandStaysAsItIs()
    {
        $this->app->conn->executeStatement('UPDATE registration_file_configuration SET title = :title WHERE id = :id', ['title' => 'Lei municipal', 'id' => $this->files['lei']]);

        $this->assertSame(['mdc: anexo da lei do festejo com outro título; título mantido'], $this->update());
        $this->assertSame('Lei municipal', $this->title('lei'));
    }
}
