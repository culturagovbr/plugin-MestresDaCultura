<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A seção de endereço do formulário das mestras passa a "Onde você vive", com as perguntas curtas.
 */
class AddressQuestionsTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private function opportunity(string $cityTitle = 'Qual Cidade você vive?'): Opportunity
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        return $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Etapa 1', 1)
                    ->createField('secao', 'section', title: 'Endereço')
                    ->createField('pais', 'select', title: 'Qual País você vive?', options: ['Brasil', 'Outro (informar)'])
                    ->createField('outroPais', 'text', title: 'Informe o país', field_condition: 'pais:Outro (informar)')
                    ->createField('cidade', 'municipio', title: $cityTitle)
                    ->createField('territorio', 'select', title: 'Qual Território você vive?', options: ['Urbano', 'Rural'])
                    ->createField('outraSecao', 'section', title: 'Endereço do grupo')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
    }

    private const UPDATE = 'mdc: renomeia a seção de endereço para Onde você vive';

    /** @return array<string,string> identificador => título gravado */
    private function titles(Opportunity $opportunity, array $names): array
    {
        $titles = [];

        foreach ($names as $name) {
            $id = (int) substr($this->opportunityBuilder->getFieldName($name, $opportunity), 6);
            $titles[$name] = $this->app->conn->fetchOne('SELECT title FROM registration_field_configuration WHERE id = :id', ['id' => $id]);
        }

        return $titles;
    }

    function testTheAddressSectionBecomesWhereYouLive()
    {
        $opportunity = $this->opportunity();

        $this->assertSame([], $this->runUpdate(self::UPDATE, $opportunity));
        $this->assertSame([
            'secao' => 'Onde você vive',
            'pais' => 'País',
            'outroPais' => 'Informe o país',
            'cidade' => 'Estado e cidade',
            'territorio' => 'Território',
            'outraSecao' => 'Endereço do grupo',
        ], $this->titles($opportunity, ['secao', 'pais', 'outroPais', 'cidade', 'territorio', 'outraSecao']));

        $this->app->em->refresh($opportunity);
        $this->assertSame([], $this->runUpdate(self::UPDATE, $opportunity), 'Rodar de novo não acha nada a trocar nem a reclamar');
    }

    function testAQuestionRenamedByHandStaysAsItIs()
    {
        $opportunity = $this->opportunity('Município onde mora');

        $this->assertSame(['mdc: pergunta de endereço não renomeada: municipio'], $this->runUpdate(self::UPDATE, $opportunity));
        $this->assertSame(['cidade' => 'Município onde mora', 'pais' => 'País'], $this->titles($opportunity, ['cidade', 'pais']));
    }
}
