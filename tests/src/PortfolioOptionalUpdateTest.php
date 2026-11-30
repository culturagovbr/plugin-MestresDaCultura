<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A atualização deixa opcionais mini-biografia, vídeo e links do portfólio; o termo da LGPD segue obrigatório.
 */
class PortfolioOptionalUpdateTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use UserDirector;

    private Opportunity $opportunity;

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
                ->createStep('Portfólio e LGPD', 1)
                    ->createField('bio', 'agent-owner-field', title: 'Mini-biografia', required: true, config: ['entityField' => 'longDescription'])
                    ->createField('video', 'agent-owner-field', title: 'Vídeo', required: true, config: ['entityField' => '@videos'])
                    ->createField('links', 'agent-owner-field', title: 'Links', required: true, config: ['entityField' => '@links'])
                    ->createField('lgpd', 'checkbox', title: 'Declaro', required: true)
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->opportunity->id;
    }

    // Roda a atualização pelo nome, como no deploy.
    private function update(): mixed
    {
        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';

        return $updates['mdc: deixa opcionais a mini-biografia, o vídeo e os links do portfólio']();
    }

    /** @return array<string,bool> identificador => obrigatória */
    private function required(array $names): array
    {
        $result = [];

        foreach ($names as $name) {
            $id = (int) substr($this->opportunityBuilder->getFieldName($name, $this->opportunity), 6);
            $result[$name] = (bool) $this->app->conn->fetchOne('SELECT required FROM registration_field_configuration WHERE id = :id', ['id' => $id]);
        }

        return $result;
    }

    function testBioVideoAndLinksBecomeOptionalAndTheConsentStaysRequired()
    {
        $this->assertNotFalse($this->update());
        $this->assertSame(
            ['bio' => false, 'video' => false, 'links' => false, 'lgpd' => true],
            $this->required(['bio', 'video', 'links', 'lgpd'])
        );
    }

    function testAMissingQuestionIsReported()
    {
        $id = (int) substr($this->opportunityBuilder->getFieldName('video', $this->opportunity), 6);
        $this->app->conn->executeStatement('DELETE FROM registration_field_configuration WHERE id = :id', ['id' => $id]);

        $log = $this->captureLog();
        $this->update();

        $this->assertSame(['bio' => false, 'links' => false], $this->required(['bio', 'links']));
        $this->assertTrue($log->hasWarningThatContains('pergunta do portfólio não achada: @videos'));
    }
}
