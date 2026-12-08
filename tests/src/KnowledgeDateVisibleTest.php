<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\MasterPortfolio;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A comissão das mestras passa a ver a data da titulação do notório saber; o resto da lista fica como estava.
 */
class KnowledgeDateVisibleTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: mostra à comissão a data da titulação do notório saber';

    private function masters(): Opportunity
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
                    ->createField('nome', 'text', title: 'Nome')
                    ->createField('data', 'date', title: 'Data', config: [MasterPortfolio::MARK => 'knowledgeDate'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
    }

    private function visible(Opportunity $opportunity): array
    {
        return json_decode((string) $this->app->conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $opportunity->id]), true) ?: [];
    }

    function testTheCommitteeSeesTheKnowledgeDate()
    {
        $masters = $this->masters();
        $name = $this->opportunityBuilder->getFieldName('nome', $masters);
        $date = $this->opportunityBuilder->getFieldName('data', $masters);
        $this->app->conn->update('opportunity', ['avaliable_evaluation_fields' => json_encode([$name => 'false'])], ['id' => $masters->id]);

        $this->assertSame([], $this->runUpdate(self::UPDATE, $masters));
        $this->assertSame([$name => 'false', $date => 'true'], $this->visible($masters));

        $this->runUpdate(self::UPDATE, $masters);
        $this->assertSame([$name => 'false', $date => 'true'], $this->visible($masters));
    }
}
