<?php

namespace Tests\MDC;

use MapasCulturais\ApiQuery;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Event;
use MDC\Entities\Node;
use MDC\Services\FestivityAccessibilityField;
use MDC\Services\FestivityAgenda;
use MDC\Services\FestivityAgendaField;
use MDC\Services\FestivityClassificationField;
use MDC\Services\FestivityEconomyField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityMastersField;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPeriodField;
use MDC\Services\FestivityProfile;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivitySeal;
use MDC\Services\FestivitySearch;
use MDC\Services\FestivityShelterField;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Uma inscrição com todos os campos do arquivo, aprovada pelo parecer, gera um evento com tudo o que a página, a busca
 * e o vínculo com as mestras leem, e nada do que é privado.
 */
class FestivityFullCopyTest extends TestCase
{
    use FestivityFormFile;
    use FestivityRegistration;
    use OpportunityBuilder;
    use ProgramSubsite;
    use RequestFactory;
    use UserDirector;

    private const CNPJ = '11.222.333/0001-81';

    private const PRIVATE_EMAIL = 'celina.privado@example.com';

    private Agent $master;

    private function idOf(string $tree, string $name, ?int $parent = null): int
    {
        return (int) $this->app->conn->fetchOne('SELECT id FROM mdc_tree_node WHERE tree = ? AND name = ? AND parent_id IS NOT DISTINCT FROM ?', [$tree, $name, $parent]);
    }

    private function sealedMaster(): Agent
    {
        $admin = $this->userDirector->createUser('admin');
        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;
        $master = $this->userDirector->createUser()->profile;
        $this->app->disableAccessControl();
        $master->name = 'Mestra Celina';
        $master->save(true);
        $master->createSealRelation($seal, true, true);
        $this->app->enableAccessControl();

        return $master;
    }

    // A pergunta marcada com a chave do evento que aparece para o tipo de realizador dado.
    private function forProducer(string $key, string $producer): string
    {
        $found = array_filter(
            $this->registration()->opportunity->registrationFieldConfigurations,
            fn ($field) => FestivityPublication::markOf($field) === $key && $field->conditionalValue === $producer
        );

        return array_values($found)[0]->fieldName;
    }

    // O campo de que depende a pergunta dada (o aceite, ou a pergunta do fomento público).
    private function consentOf(string $field): string
    {
        return (string) $this->app->conn->fetchOne('SELECT conditional_field FROM registration_field_configuration WHERE id = ?', [(int) substr($field, strlen('field_'))]);
    }

    // Preenche a inscrição inteira, na ordem do formulário, e aprova.
    private function approveAFullRegistration(): void
    {
        $this->createFestivityRegistration();
        $fields = $this->addFieldsFromTheFormFile();
        $owner = $this->registration()->owner;
        $subsite = $this->createProgramSubsite($owner->id);
        $this->putInSubsite('opportunity', $this->app->config[FestivityOpportunity::CONFIG_KEY], $subsite);
        $this->putInSubsite('opportunity', $this->masters, $subsite);
        $this->master = $this->sealedMaster();
        $owner = $this->registration()->owner;
        $this->app->disableAccessControl();
        $owner->emailPrivado = self::PRIVATE_EMAIL;
        $owner->raca = 'Preta';
        $owner->save(true);
        $this->app->enableAccessControl();

        $segment = $this->idOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Celebrações e Rituais');
        $technical = $this->idOf(Node::TREE_FESTIVITY_ECONOMY, 'Áreas Técnicas');
        $answers = [
            $this->document => '123',
            $this->name => 'Celina',
            $fields[FestivityClassificationField::SLUG] => ['nodes' => [$segment, $this->idOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval', $segment)], 'others' => [['parent' => $segment, 'text' => 'Festa do Divino']]],
            $fields[FestivityFields::FIRST_YEAR] => '1950',
            $fields[FestivityFields::EDITIONS] => '70',
            $fields[FestivityFields::SIZE] => 'Médio',
            $fields[FestivityFields::VENUE] => 'Espaço público',
            $fields[FestivityFields::TERRITORY] => 'Comunidade Quilombola',
            $fields[FestivityEconomyField::SLUG] => ['nodes' => [$technical, $this->idOf(Node::TREE_FESTIVITY_ECONOMY, 'Cenotécnico', $technical)], 'others' => [['parent' => null, 'text' => 'Bordadeira']]],
            $fields[FestivityFields::LAW] => 'Sim',
            $fields[FestivityFields::CULTURE_POINT] => 'Sim',
            $fields[FestivityFields::CULTURE_POINT_NAME] => 'Ponto do Recôncavo',
            $fields[FestivityFields::HAS_ACCESSIBILITY] => 'Sim',
            $fields[FestivityAccessibilityField::SLUG] => ['items' => ['Audiodescrição'], 'other' => 'Cão-guia'],
            $fields[FestivityFields::HAS_SHELTER] => 'Sim',
            $fields[FestivityShelterField::SLUG] => ['items' => [], 'other' => 'Sala de descanso'],
            // A pergunta se o festejo conta ou já contou com fomento público, de que as fontes dependem.
            $this->consentOf($fields['mdcFestejoRouanet']) => 'Sim',
            $fields['mdcFestejoRouanet'] => 'Sim',
            $fields['mdcFestejoRouanetAnos'] => '2024, 2023',
            $this->consentOf($fields[FestivityFields::PUBLIC_EMAIL]) => '1',
            $fields[FestivityFields::PUBLIC_EMAIL] => 'samba@example.com',
            $this->consentOf($fields[FestivityFields::PUBLIC_PHONE]) => '1',
            $fields[FestivityFields::PUBLIC_PHONE] => '(75) 99999-1234',
            $fields[FestivityFields::PRODUCER] => 'Pessoa Jurídica sem fins lucrativos',
            $this->forProducer(FestivityFields::INSTITUTION, 'Pessoa Jurídica sem fins lucrativos') => 'Associação Cultural de Cachoeira',
            $this->forProducer(FestivityFields::CNPJ, 'Pessoa Jurídica sem fins lucrativos') => self::CNPJ,
            $this->forProducer(FestivityFields::INSTITUTION_IS_POINT, 'Pessoa Jurídica sem fins lucrativos') => 'Sim',
            $fields['instagram'] => 'sambadoreconcavo',
            $fields[FestivityFields::CONSENT] => '1',
            $fields[FestivityPeriodField::SLUG] => ['periodicidade' => 'anual', 'meses' => [12]],
            $fields[FestivityAgendaField::SLUG] => [
                'locais' => [['chave' => 'n1', 'nome' => 'Praça da Aclamação', 'cep' => '44300-000', 'logradouro' => 'Rua da Feira', 'numero' => '10', 'bairro' => 'Centro', 'cidade' => 'Cachoeira', 'uf' => 'BA']],
                'periodos' => [['inicio' => '2026-12-03', 'fim' => '2026-12-05', 'horaInicio' => '18:00', 'horaFim' => '23:00', 'local' => 'n1']],
            ],
            $fields[FestivityFields::WITH_MASTERS] => 'Sim',
            $fields[FestivityMastersField::SLUG] => [$this->master->id],
        ];

        foreach ($answers as $field => $value) {
            $this->fill($field, is_array($value) ? json_encode($value) : $value);
        }

        $this->approve();
        $this->app->em->clear();
    }

    private function profile(): array
    {
        $this->logout();

        return (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($this->event());
    }

    function testThePageReadsEverythingThatWasApproved()
    {
        $this->approveAFullRegistration();

        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao']);
        $event = $this->event();
        $this->assertSame([Event::STATUS_ENABLED, self::NAME, self::ABOUT], [$event->status, $event->name, $event->longDescription]);
        $this->assertSame('sambadoreconcavo', $event->instagram);

        $profile = $this->profile();
        $expected = [
            'segment' => 'Celebrações e Rituais',
            'typologies' => ['Carnaval', 'Festa do Divino'],
            'firstYear' => '1950',
            'editions' => '70',
            'venue' => 'Espaço público',
            'territory' => 'Comunidade Quilombola',
            'place' => 'Cachoeira, BA',
            'region' => FestivityFields::region('BA'),
            'economy' => [['segment' => 'Áreas Técnicas', 'items' => ['Cenotécnico']]],
            'economyOther' => 'Bordadeira',
            'accessibility' => ['Audiodescrição', 'Cão-guia'],
            'shelter' => ['Sala de descanso'],
            'culturePoint' => 'Ponto do Recôncavo',
            'producer' => 'Pessoa Jurídica sem fins lucrativos',
            'institution' => 'Associação Cultural de Cachoeira',
            'institutionIsPoint' => true,
            'email' => 'samba@example.com',
            'phone' => '(75) 99999-1234',
            'law' => true,
        ];
        $this->assertEquals($expected, array_intersect_key($profile, $expected));
        $this->assertNotSame('', $profile['size']);
        $this->assertStringContainsStringIgnoringCase('dezembro', $profile['usualPeriod']);
        $this->assertSame([$this->master->id], array_column($profile['masters'], 'id'));
        $this->assertSame(['2023, 2024'], array_column($profile['funding'], 'years'));
        $this->assertNotNull($profile['certificateUrl']);
        $this->assertNotNull($profile['inCalendarSince']);
    }

    function testTheSearchTheCounterAndTheMastersFindIt()
    {
        $this->approveAFullRegistration();
        $event = $this->event()->id;
        $this->logout();
        $find = fn (array $params) => array_column((new ApiQuery(Event::class, ['@select' => 'id', '@seals' => (string) $this->festivitySeal()->id] + $params))->find(), 'id');

        $this->assertSame([$event], $find([]));
        $this->assertSame([$event], $find([FestivityFields::UF => 'EQ(BA)', FestivityFields::SEGMENT => 'EQ(Celebrações e Rituais)']));
        $this->assertSame([$event], $find([FestivityFields::TYPOLOGIES => 'ILIKE(*"Carnaval"*)']));

        // Pelo id do item, mesmo depois de a curadoria renomear e mover a tipologia.
        $segment = $this->idOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Celebrações e Rituais');
        $carnival = $this->idOf(Node::TREE_FESTIVITY_CLASSIFICATION, 'Carnaval', $segment);
        $this->app->conn->executeStatement("UPDATE mdc_tree_node SET name = 'Folia' WHERE id = ?", [$carnival]);
        $this->assertSame([$event], $find([FestivityFields::NODES => "ILIKE(*|{$carnival}|*)"]));
        $this->assertSame([$event], $find([FestivityFields::NODES => "ILIKE(*|{$segment}|*)"]));
        $this->assertSame([], $find([FestivityFields::NODES => 'ILIKE(*|999999|*)']));
        $this->app->em->clear();
        $options = array_column(FestivitySearch::classification(), 'typologies', 'id');
        $this->assertContains(['id' => $carnival, 'name' => 'Folia'], $options[$segment]);
        $this->assertSame([$event], $find([FestivitySearch::MONTH_PARAM => '12']));
        $this->assertSame([$event], FestivitySearch::idsWithMasters());
        $this->assertSame(1, (new FestivitySeal)->countPublished());
    }

    function testNothingPrivateReachesThePageOrTheApi()
    {
        $this->approveAFullRegistration();
        $event = $this->event();
        $this->logout();
        $api = (new ApiQuery(Event::class, ['@select' => '*', 'id' => "EQ({$event->id})"]))->find();
        $public = json_encode([$this->profile(), $api], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ([self::CNPJ, self::PRIVATE_EMAIL] as $private) {
            $this->assertStringNotContainsString($private, $public);
        }

        foreach ([FestivityFields::CNPJ, FestivityFields::CONSENT, FestivityPublication::REGISTRATION, FestivityAgenda::PLACES] as $key) {
            $this->assertNull($api[0][$key] ?? null, $key);
        }

        $this->assertStringContainsString('Associação Cultural de Cachoeira', $public, 'O público está lá');
    }
}
