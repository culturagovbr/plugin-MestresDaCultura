<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityMastersField;
use MDC\Services\FestivityOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A pergunta das Mestras e Mestres do festejo leva o nome da Rede Nacional e depois fica opcional, com a nota sem pedir
 * pelo menos uma; título ou nota trocados à mão ficam como estão.
 */
class FestivityMastersQuestionTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: dá o nome da Rede Nacional à pergunta das Mestras e Mestres do festejo';

    private const TITLE = 'Mestras e Mestres da Rede Nacional no Festejo';

    private const NOTE = 'Indique pelo menos uma Mestra ou um Mestre da Rede Nacional que participe do Festejo. Busque pelo nome. Se a Mestra ou Mestre não tiver cadastro na Rede, você poderá citá-la(lo) no campo “Sobre”.';

    private const OPTIONAL = 'mdc: deixa opcional a pergunta das Mestras e Mestres do festejo';

    private const OPTIONAL_NOTE = 'Indique as Mestras e os Mestres da Rede Nacional que participam do Festejo. Busque pelo nome. Se a Mestra ou o Mestre não tiver cadastro na Rede, você poderá citá-la(lo) no campo “Sobre”.';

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
                ->createStep('Impacto Cultural, Social e Econômico', 1)
                    ->createField('mestres', FestivityMastersField::SLUG, title: 'Mestras e Mestres da Rede no festejo', required: true)
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->set('description', 'Busque pelo nome as mestras e os mestres da Rede que participam do festejo. Quem ainda não está na Rede pode ser citado no "Sobre".');
        $this->useAsProgram($this->opportunity->id);
    }

    private function id(): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName('mestres', $this->opportunity), 6);
    }

    private function set(string $column, string $value): void
    {
        $this->app->conn->executeStatement("UPDATE registration_field_configuration SET {$column} = :value WHERE id = :id", ['value' => $value, 'id' => $this->id()]);
    }

    /** @return array{string, string} título e nota */
    private function question(): array
    {
        $row = $this->app->conn->fetchAssociative('SELECT title, description FROM registration_field_configuration WHERE id = :id', ['id' => $this->id()]);

        return [$row['title'], $row['description']];
    }

    private function update(): array
    {
        return $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY);
    }

    function testTheQuestionGetsTheNationalNetworkTitleAndNote()
    {
        $this->assertSame([], $this->update());
        $this->assertSame([self::TITLE, self::NOTE], $this->question());

        $this->assertSame([], $this->update(), 'Rodar de novo não muda nada');
        $this->assertSame([self::TITLE, self::NOTE], $this->question());
    }

    function testATitleAndANoteChangedByHandStayAsTheyAre()
    {
        $this->set('title', 'Mestres no festejo');
        $this->set('description', 'Nota da gestão.');

        $this->update();

        $this->assertSame(['Mestres no festejo', 'Nota da gestão.'], $this->question());
    }

    private function required(): bool
    {
        return (bool) $this->app->conn->fetchOne('SELECT required FROM registration_field_configuration WHERE id = :id', ['id' => $this->id()]);
    }

    function testTheQuestionBecomesOptionalWithoutAskingForAtLeastOne()
    {
        $this->update();

        $this->assertSame([], $this->runUpdate(self::OPTIONAL, $this->opportunity, FestivityOpportunity::CONFIG_KEY));
        $this->assertFalse($this->required());
        $this->assertSame([self::TITLE, self::OPTIONAL_NOTE], $this->question());
    }

    function testANoteChangedByHandStaysWhenTheQuestionBecomesOptional()
    {
        $this->set('description', 'Nota da gestão.');

        $this->runUpdate(self::OPTIONAL, $this->opportunity, FestivityOpportunity::CONFIG_KEY);

        $this->assertFalse($this->required());
        $this->assertSame('Nota da gestão.', $this->question()[1]);
    }
}
