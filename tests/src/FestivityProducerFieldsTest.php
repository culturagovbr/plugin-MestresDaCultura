<?php

namespace Tests\MDC;

use MapasCulturais\ApiQuery;
use MapasCulturais\Entities\Event;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O realizador do festejo na inscrição: o tipo e, para cada tipo que os pede, a instituição, se ela é Ponto de Cultura
 * e o CNPJ, todos no mesmo dado do evento.
 */
class FestivityProducerFieldsTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private const AGENCY_CNPJ = '11.222.333/0001-81';
    private const COMPANY_CNPJ = '11.444.777/0001-61';

    /** @return array<string, mixed> o tipo e, por tipo que os pede, os campos da instituição, do "é Ponto" e do CNPJ */
    private function addProducer(): array
    {
        $producer = $this->addFestivityField('select', visible: false, config: [FestivityPublication::EVENT_KEY => FestivityFields::PRODUCER], options: [
            'Pessoa Física', 'Pessoa Jurídica com fins lucrativos', 'Pessoa Jurídica sem fins lucrativos',
            'Grupo/Coletivo Cultural', 'Comunidade (Festeiro)', 'Órgão Público',
        ], required: true);
        $fields = ['producer' => $producer, 'institution' => [], 'point' => [], 'cnpj' => []];

        foreach (FestivityFields::WITH_INSTITUTION as $type) {
            $fields['institution'][$type] = $this->addFestivityField('text', visible: false, condition: [$producer, $type], config: [FestivityPublication::EVENT_KEY => FestivityFields::INSTITUTION], required: true);
            $fields['point'][$type] = $this->addFestivityField('select', visible: false, condition: [$producer, $type], config: [FestivityPublication::EVENT_KEY => FestivityFields::INSTITUTION_IS_POINT], options: ['Sim', 'Não']);
        }

        foreach (FestivityFields::WITH_CNPJ as $type) {
            $fields['cnpj'][$type] = $this->addFestivityField('cnpj', visible: false, condition: [$producer, $type], config: [FestivityPublication::EVENT_KEY => FestivityFields::CNPJ], required: true);
        }

        return $fields;
    }

    /** @return list<string> a instituição, o "é Ponto" e o CNPJ gravados no evento */
    private function producerOfTheEvent(): array
    {
        $id = $this->event()->id;
        $keys = [FestivityFields::INSTITUTION, FestivityFields::INSTITUTION_IS_POINT, FestivityFields::CNPJ];

        $sql = 'SELECT value FROM event_meta WHERE object_id = ? AND key = ?';

        return array_map(fn ($key) => (string) $this->app->conn->fetchOne($sql, [$id, $key]), $keys);
    }

    function testOnlyTheAnswersOfTheChosenTypeReachTheEvent()
    {
        $this->createFestivityRegistration();
        $fields = $this->addProducer();
        $this->fill($fields['institution']['Grupo/Coletivo Cultural'], 'Coletivo Filhas do Recôncavo');
        $this->fill($fields['point']['Grupo/Coletivo Cultural'], 'Sim');
        $this->fill($fields['cnpj']['Pessoa Jurídica com fins lucrativos'], self::COMPANY_CNPJ);
        $this->fill($fields['producer'], 'Órgão Público');
        $this->fill($fields['institution']['Órgão Público'], 'Secretaria de Cultura de Cachoeira');
        $this->fill($fields['point']['Órgão Público'], 'Não');
        $this->fill($fields['cnpj']['Órgão Público'], self::AGENCY_CNPJ);

        $this->approve();

        $this->assertSame('Órgão Público', (string) $this->event()->{FestivityFields::PRODUCER});
        $this->assertSame(['Secretaria de Cultura de Cachoeira', 'Não', self::AGENCY_CNPJ], $this->producerOfTheEvent());
    }

    function testChangingTheTypeLeavesOnlyWhatStillApplies()
    {
        $this->createFestivityRegistration();
        $fields = $this->addProducer();
        $this->fill($fields['producer'], 'Pessoa Jurídica sem fins lucrativos');
        $this->fill($fields['institution']['Pessoa Jurídica sem fins lucrativos'], 'Associação Filhas do Recôncavo');
        $this->fill($fields['point']['Pessoa Jurídica sem fins lucrativos'], 'Sim');
        $this->fill($fields['cnpj']['Pessoa Jurídica sem fins lucrativos'], self::AGENCY_CNPJ);
        $this->approve();

        $this->fill($fields['producer'], 'Grupo/Coletivo Cultural');
        $this->fill($fields['institution']['Grupo/Coletivo Cultural'], 'Coletivo Filhas do Recôncavo');
        $this->approveAgain();

        $this->assertSame(['Coletivo Filhas do Recôncavo', '', ''], $this->producerOfTheEvent(), 'O grupo não tem CNPJ, e o "é Ponto" ficou sem resposta');

        $this->fill($fields['producer'], 'Pessoa Física');
        $this->approveAgain();

        $this->assertSame(['', '', ''], $this->producerOfTheEvent(), 'Pessoa física, sem instituição');
    }

    function testTheTypeAsksForItsInstitutionAndAValidCnpj()
    {
        $this->createFestivityRegistration();
        $fields = $this->addProducer();
        $errors = fn () => $this->registration()->getSendValidationErrors();

        $this->assertSame(['O campo é obrigatório.'], $errors()[$fields['producer']] ?? null, 'O tipo é obrigatório');

        $this->fill($fields['producer'], 'Pessoa Jurídica com fins lucrativos');
        $this->assertSame(['O campo é obrigatório.'], $errors()[$fields['institution']['Pessoa Jurídica com fins lucrativos']] ?? null);
        $this->assertArrayNotHasKey($fields['institution']['Órgão Público'], $errors(), 'Só o do tipo escolhido');

        $this->fill($fields['cnpj']['Pessoa Jurídica com fins lucrativos'], '11.111.111/1111-11');
        $this->assertSame(['O cnpj inserido não é válido'], $errors()[$fields['cnpj']['Pessoa Jurídica com fins lucrativos']] ?? null);

        $this->fill($fields['producer'], 'Órgão Público');
        $this->assertArrayNotHasKey($fields['cnpj']['Pessoa Jurídica com fins lucrativos'], $errors(), 'O CNPJ escondido não trava o envio');
    }

    function testTheCnpjDoesNotLeaveThePublishedEvent()
    {
        $this->createFestivityRegistration();
        $fields = $this->addProducer();
        $this->fill($fields['producer'], 'Órgão Público');
        $this->fill($fields['institution']['Órgão Público'], 'Secretaria de Cultura de Cachoeira');
        $this->fill($fields['cnpj']['Órgão Público'], self::AGENCY_CNPJ);
        $this->approve();
        $id = $this->event()->id;
        $this->assertSame(self::AGENCY_CNPJ, $this->producerOfTheEvent()[2], 'O CNPJ está no evento');
        $this->logout();

        $festivity = (new ApiQuery(Event::class, ['@select' => 'id,' . FestivityFields::CNPJ . ',' . FestivityFields::INSTITUTION, 'id' => "EQ({$id})"]))->findOne();

        $this->assertSame($id, $festivity['id'] ?? null, 'O festejo publicado sai');
        $this->assertNull($festivity[FestivityFields::CNPJ] ?? null, 'O CNPJ não sai');
        $this->assertSame('Secretaria de Cultura de Cachoeira', $festivity[FestivityFields::INSTITUTION] ?? null);
    }

    function testTheInstitutionKeysTakeTheirFieldTypes()
    {
        $this->assertTrue(FestivityPublication::acceptsEventKey('text', FestivityFields::INSTITUTION));
        $this->assertTrue(FestivityPublication::acceptsEventKey('select', FestivityFields::INSTITUTION_IS_POINT));
        $this->assertFalse(FestivityPublication::acceptsEventKey('text', FestivityFields::CNPJ), 'O CNPJ só pelo campo de CNPJ');
    }
}
