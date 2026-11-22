<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\EventOccurrence;
use MapasCulturais\Entities\Space;
use MDC\Services\FestivityAgendaField;
use MDC\Services\FestivityPlace;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A agenda do festejo na inscrição: os locais e os períodos, conferidos no servidor e lidos em texto.
 */
class FestivityAgendaTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private const NOT_YOURS = 'Escolha um dos seus locais da lista.';

    private string $agenda;

    private function createWithAgenda(): void
    {
        $this->createFestivityRegistration();
        $this->agenda = $this->addFestivityField(FestivityAgendaField::SLUG, visible: true, required: true);
    }

    private function space(Agent $owner, string $name = 'Praça da Matriz', int $status = Space::STATUS_ENABLED, string $city = 'Cachoeira', string $uf = 'BA'): Space
    {
        $space = new Space;
        $space->name = $name;
        $space->owner = $owner;
        $space->type = FestivityPlace::type();
        $space->En_Municipio = $city;
        $space->En_Estado = $uf;
        $this->asSystem(fn () => $space->save(true));
        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [$status, $space->id]);

        return $space;
    }

    private function newPlace(array $changes = []): array
    {
        return $changes + ['chave' => 'novo', 'nome' => 'Terreiro do Bembé', 'cep' => '44300-000', 'logradouro' => 'Rua da Feira', 'numero' => '10', 'bairro' => 'Centro', 'cidade' => 'Cachoeira', 'uf' => 'BA'];
    }

    private function period(array $changes = []): array
    {
        return $changes + ['inicio' => '2026-12-03', 'fim' => '2026-12-05', 'horaInicio' => '18:00', 'horaFim' => '23:00', 'local' => 'novo'];
    }

    private function answer(array $locals, array $periods): void
    {
        $this->fill($this->agenda, json_encode(['locais' => $locals, 'periodos' => $periods]));
    }

    /** @return list<string> os erros de envio da agenda */
    private function errors(): array
    {
        return $this->registration()->getSendValidationErrors()[$this->agenda] ?? [];
    }

    function testAValidAgendaWithANewAndAnOwnPlacePasses()
    {
        $this->createWithAgenda();
        $own = $this->space($this->registration()->owner);
        $this->answer(
            [$this->newPlace(), ['chave' => 'meu', 'id' => $own->id, 'nome' => 'Falso', 'uf' => 'SP']],
            [$this->period(), $this->period(['inicio' => '2026-12-31', 'fim' => null, 'horaFim' => '02:00', 'local' => 'meu'])]
        );

        $this->assertSame([], $this->errors());
        $stored = FestivityAgendaField::unserialize($this->registration()->getMetadata($this->agenda));
        $this->assertSame(['nome' => 'Praça da Matriz', 'cidade' => 'Cachoeira', 'uf' => 'BA'], array_intersect_key($stored['locais'][1], array_flip(['nome', 'cidade', 'uf'])), 'O espelho vem do banco');
    }

    function testAnotherOwnersPlaceIsNotCopiedIntoTheAnswer()
    {
        $this->createWithAgenda();
        $other = $this->space($this->userDirector->createUser()->profile, 'Praça alheia', Space::STATUS_DRAFT);
        $this->answer([['chave' => 'x', 'id' => $other->id, 'nome' => 'Falso']], [$this->period(['local' => 'x'])]);

        $stored = FestivityAgendaField::unserialize($this->registration()->getMetadata($this->agenda));
        $this->assertSame([['chave' => 'x', 'id' => $other->id]], $stored['locais']);
    }

    function testThePlaceNameStaysUntilTheAgendaChanges()
    {
        $this->createWithAgenda();
        $own = $this->space($this->registration()->owner);
        $agenda = [[['chave' => 'meu', 'id' => $own->id]], [$this->period(['local' => 'meu'])]];
        $this->answer(...$agenda);
        $this->app->conn->executeStatement('UPDATE space SET name = ? WHERE id = ?', ['Praça Nova', $own->id]);
        $this->app->em->clear();

        $this->fill($this->about, 'Outro texto');
        $this->assertSame('Praça da Matriz', $this->storedPlaceName(), 'Gravação sem mexer na agenda');

        $this->answer(...$agenda);
        $this->assertSame('Praça Nova', $this->storedPlaceName(), 'A agenda gravada de novo lê o banco');
    }

    private function storedPlaceName(): ?string
    {
        return FestivityAgendaField::unserialize($this->meta('registration_meta', $this->registration()->id, $this->agenda))['locais'][0]['nome'] ?? null;
    }

    function testARepeatedKeyKeepsTheFirstPlace()
    {
        $this->createWithAgenda();
        $other = $this->space($this->userDirector->createUser()->profile, 'Praça alheia');
        $this->answer([['chave' => 'x', 'id' => $other->id], $this->newPlace(['chave' => 'x'])], [$this->period(['local' => 'x'])]);

        $this->assertSame([self::NOT_YOURS], $this->errors());
    }

    function testAPlaceThatIsNotYoursIsRefusedWithTheSameMessage()
    {
        $this->createWithAgenda();
        $other = $this->space($this->userDirector->createUser()->profile, 'Praça alheia');
        $draft = $this->space($this->registration()->owner, 'Local em rascunho', Space::STATUS_DRAFT);
        $trash = $this->space($this->registration()->owner, 'Local na lixeira', Space::STATUS_TRASH);

        foreach ([$other->id, $draft->id, $trash->id, 999999] as $id) {
            $this->answer([['chave' => 'x', 'id' => $id]], [$this->period(['local' => 'x'])]);
            $this->assertSame([self::NOT_YOURS], $this->errors(), "Local {$id}");
        }
    }

    function testAPlaceOfTheApprovedVersionStaysValidOffTheAir()
    {
        $this->createWithAgenda();
        $own = $this->space($this->registration()->owner);
        $this->answer([['chave' => 'meu', 'id' => $own->id]], [$this->period(['local' => 'meu'])]);
        $this->approve();
        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [Space::STATUS_DRAFT, $own->id]);

        $this->assertSame([], $this->errors(), 'Já estava na versão aprovada');

        $this->app->conn->executeStatement('UPDATE space SET status = ? WHERE id = ?', [Space::STATUS_TRASH, $own->id]);
        $this->assertSame([self::NOT_YOURS], $this->errors(), 'Na lixeira, não');
    }

    function testAnOwnPlaceNeedsStateAndCity()
    {
        $this->createWithAgenda();
        $own = $this->space($this->registration()->owner, city: '', uf: '');
        $this->answer([['chave' => 'meu', 'id' => $own->id]], [$this->period(['local' => 'meu'])]);

        $this->assertSame(['O local escolhido não tem UF e cidade: escolha outro ou cadastre um local novo.'], $this->errors());
    }

    function testEachPeriodPointsToAPlace()
    {
        $this->createWithAgenda();
        $this->answer([$this->newPlace()], [$this->period(['local' => 'outro'])]);

        $this->assertSame(['Escolha o local de cada período.'], $this->errors());
    }

    function testTheNewPlaceNeedsAValidAddress()
    {
        $this->createWithAgenda();
        $cases = [
            'Informe o nome do local novo.' => ['nome' => ' '],
            'Escolha a UF do local novo.' => ['uf' => 'XX'],
            'Escolha a cidade do local novo na lista da UF.' => ['cidade' => 'Salvadorr'],
            'Informe o CEP com 8 números.' => ['cep' => '4430-000'],
            'O ponto no mapa do local novo está fora do Brasil.' => ['lat' => 48.85, 'lng' => 2.35],
        ];

        foreach ($cases as $message => $changes) {
            $this->answer([$this->newPlace($changes)], [$this->period()]);
            $this->assertSame([$message], $this->errors(), $message);
        }

        $this->answer([$this->newPlace(['cep' => '', 'lat' => -12.6])], [$this->period()]);
        $this->assertSame([], $this->errors(), 'CEP em branco; ponto sem longitude fica sem ponto');
        $stored = FestivityAgendaField::unserialize($this->registration()->getMetadata($this->agenda));
        $this->assertSame([null, null, null], [$stored['locais'][0]['cep'], $stored['locais'][0]['lat'], $stored['locais'][0]['lng']]);
    }

    function testThePeriodNeedsRealDatesAndHours()
    {
        $this->createWithAgenda();
        $cases = [
            'Informe datas válidas no período.' => ['inicio' => '2026-02-30'],
            'O fim do período vem antes do início.' => ['fim' => '2026-12-01'],
            'Informe horas válidas no período.' => ['horaInicio' => '24:00'],
            'O término é igual ao início: informe outra hora ou deixe o término em branco.' => ['horaFim' => '18:00'],
        ];

        foreach ($cases as $message => $changes) {
            $this->answer([$this->newPlace()], [$this->period($changes)]);
            $this->assertSame([$message], $this->errors(), $message);
        }

        $this->answer([$this->newPlace()], [$this->period(['inicio' => '2020-01-10', 'fim' => '2020-01-10'])]);
        $this->assertSame([], $this->errors(), 'Passado, como no core');
    }

    function testAnAgendaWithoutPeriodsIsEmpty()
    {
        $this->createWithAgenda();
        $this->answer([$this->newPlace()], []);

        $this->assertSame(['O campo é obrigatório.'], $this->errors());
    }

    function testTheRuleIsTheRuleOfTheCore()
    {
        $daily = FestivityAgendaField::rule($this->period());
        $once = FestivityAgendaField::rule($this->period(['fim' => '2026-12-03', 'horaFim' => '02:00']));

        $this->assertSame(['startsOn' => '2026-12-03', 'until' => '2026-12-05', 'startsAt' => '18:00', 'duration' => 300, 'frequency' => 'daily'], array_diff_key($daily, array_flip(['description', 'price'])));
        $this->assertSame(['startsOn' => '2026-12-03', 'startsAt' => '18:00', 'duration' => 480, 'frequency' => 'once'], array_diff_key($once, array_flip(['description', 'price'])), 'Fim igual ao início é um dia; a madrugada soma 24 h');

        $occurrence = new EventOccurrence;
        $occurrence->rule = $daily;
        $occurrence->description = $daily['description'];
        $this->assertSame(['2026-12-03 18:00', '2026-12-03 23:00', '2026-12-05'], [$occurrence->startsAt->format('Y-m-d H:i'), $occurrence->endsAt->format('Y-m-d H:i'), $occurrence->until->format('Y-m-d')]);
        $this->assertSame([], array_diff(array_keys($occurrence->validationErrors), ['event', 'space']), 'Só faltam o evento e o local');
    }

    function testTheTextOfThePeriod()
    {
        $this->assertSame('3 a 5 de dezembro de 2026, das 18:00 às 23:00', FestivityAgendaField::text($this->period()));
        $this->assertSame('30 de novembro a 2 de dezembro de 2026, a partir das 18:00', FestivityAgendaField::text($this->period(['inicio' => '2026-11-30', 'fim' => '2026-12-02', 'horaFim' => null])));
        $this->assertSame('30 de dezembro de 2026 a 2 de janeiro de 2027, das 22:00 às 02:00', FestivityAgendaField::text($this->period(['inicio' => '2026-12-30', 'fim' => '2027-01-02', 'horaInicio' => '22:00', 'horaFim' => '02:00'])));
        $this->assertSame('3 de dezembro de 2026, das 18:00 às 23:00', FestivityAgendaField::text($this->period(['fim' => null])));
    }

    function testTheAgendaReadsAsText()
    {
        $value = ['locais' => [$this->newPlace(['nome' => 'Terreiro <Bembé>'])], 'periodos' => [$this->period(), $this->period(['inicio' => '2027-12-03', 'fim' => null])]];

        $this->assertSame('3 a 5 de dezembro de 2026, das 18:00 às 23:00 — Terreiro <Bembé> (Cachoeira/BA) | 3 de dezembro de 2027, das 18:00 às 23:00 — Terreiro <Bembé> (Cachoeira/BA)', FestivityAgendaField::toCell($value));
        $this->assertStringContainsString('Terreiro &lt;Bembé&gt;', FestivityAgendaField::toHtml($value));
        $this->assertNull(FestivityAgendaField::unserializeAsText(null));
    }

    function testTheAgendaHasALimitOfPlacesPeriodsAndYears()
    {
        $this->createWithAgenda();
        $places = fn (int $count) => array_map(fn ($n) => $this->newPlace(['chave' => "n{$n}"]), range(1, $count));
        $tooMany = 'A agenda aceita até %d locais e %d períodos.';
        $message = sprintf($tooMany, FestivityAgendaField::MAX_PLACES, FestivityAgendaField::MAX_PERIODS);

        $this->answer($places(FestivityAgendaField::MAX_PLACES + 1), [$this->period(['local' => 'n1'])]);
        $this->assertSame([$message], $this->errors());

        $this->answer([$this->newPlace()], array_fill(0, FestivityAgendaField::MAX_PERIODS + 1, $this->period()));
        $this->assertSame([$message], $this->errors());

        foreach ([['inicio' => '9999-01-01', 'fim' => null], ['inicio' => '2026-01-01', 'fim' => '2029-01-01']] as $changes) {
            $this->answer([$this->newPlace()], [$this->period($changes)]);
            $this->assertSame(['Informe um período de até um ano, nos próximos dez anos.'], $this->errors());
        }
    }
}
