<?php

namespace Tests\MDC;

use MapasCulturais\ApiQuery;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\RegistrationFileConfiguration;
use MapasCulturais\Exceptions\Api\PropertyDoesNotExists;
use MDC\Services\FestivityAccessibilityField;
use MDC\Services\FestivityEconomyField;
use MDC\Services\FestivityFields;
use MDC\Services\ApprovedVersion;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivityShelterField;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Os campos simples da inscrição de festejo chegam ao evento na aprovação pela chave marcada na configuração, que só
 * aceita a lista fechada; a versão aprovada guarda todas as respostas e os anexos.
 */
class FestivityEventFieldsTest extends TestCase
{
    use FestivityFormFile;
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    /** @var array<string, string> chave do evento => nome do campo */
    private array $fields;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->fields = $this->addFieldsFromTheFormFile();
    }

    /** @param array<string, string> $answers chave do evento => resposta */
    private function answer(array $answers): void
    {
        foreach ($answers as $key => $value) {
            $this->fill($this->fields[$key], $value);
        }
    }

    private function fieldOf(string $key): RegistrationFieldConfiguration
    {
        $this->app->em->clear();

        return $this->app->repo('RegistrationFieldConfiguration')->find((int) substr($this->fields[$key], strlen('field_')));
    }

    private function newField(string $type, array $config): RegistrationFieldConfiguration
    {
        $opportunity = $this->registration()->opportunity;
        $field = new RegistrationFieldConfiguration;
        $field->owner = $opportunity;
        $field->step = $opportunity->registrationSteps[0];
        $field->title = 'Campo';
        $field->fieldType = $type;
        $field->config = $config;

        return $field;
    }

    function testTheSimpleFieldsOfTheFirstStepsReachTheEvent()
    {
        $answers = [
            FestivityFields::FIRST_YEAR => '1950',
            FestivityFields::EDITIONS => '70',
            FestivityFields::SIZE => 'Micro',
            FestivityFields::VENUE => 'Espaço público',
            FestivityFields::TERRITORY => 'Comunidade Quilombola',
            FestivityFields::LAW => 'Não',
            FestivityFields::CULTURE_POINT => 'Sim',
            FestivityFields::CULTURE_POINT_NAME => 'Ponto de Cultura Samba de Roda',
        ];
        $this->answer($answers);

        $this->approve();
        $event = $this->event();

        foreach ($answers as $key => $value) {
            $this->assertSame($value, (string) $event->$key, "{$key} chega ao evento");
        }
        $this->assertSame(self::NAME, $event->name, 'Com o nome');
        $expected = [
            ...FestivityEconomyField::clearedEventFields(),
            ...FestivityAccessibilityField::clearedEventFields(),
            ...FestivityShelterField::clearedEventFields(),
            FestivityFields::HAS_ACCESSIBILITY => '',
            FestivityFields::HAS_SHELTER => '',
            FestivityFields::PUBLIC_EMAIL => '',
            FestivityFields::PUBLIC_PHONE => '',
            FestivityFields::PRODUCER => '',
            FestivityFields::INSTITUTION => '',
            FestivityFields::INSTITUTION_IS_POINT => '',
            FestivityFields::CNPJ => '',
            FestivityFields::CONSENT => '',
            FestivityFields::USUAL_PERIOD => '',
            FestivityFields::WITH_MASTERS => '',
            FestivityFields::MASTERS => '',
            ...array_fill_keys(FestivityFields::NETWORKS, ''),
            ...array_fill_keys(array_keys(FestivityFields::fundingSources()), ''),
            ...array_fill_keys(array_map(fn ($key) => "{$key}Anos", array_keys(FestivityFields::fundingSources())), ''),
            'name' => self::NAME,
            'longDescription' => self::ABOUT,
            ...$answers,
        ];
        $version = $this->approvedVersion()['fields'];
        ksort($expected);
        ksort($version);
        $this->assertSame($expected, $version, 'A versão guarda o que foi ao evento; as listas sem resposta ou escondidas, limpas');
    }

    function testAHiddenConditionalDoesNotReachTheEventAndItsQuestionDoes()
    {
        $this->answer([FestivityFields::CULTURE_POINT => 'Sim', FestivityFields::CULTURE_POINT_NAME => 'Ponto de Cultura Samba de Roda']);
        $this->approve();

        $this->answer([FestivityFields::CULTURE_POINT => 'Não']);
        $this->approveAgain();
        $event = $this->event();

        $this->assertSame('Não', $event->{FestivityFields::CULTURE_POINT}, 'A pergunta chega');
        $this->assertSame('', (string) $event->{FestivityFields::CULTURE_POINT_NAME}, 'O nome escondido sai do evento');
        $this->assertSame('', $this->approvedVersion()['fields'][FestivityFields::CULTURE_POINT_NAME] ?? null, 'Vazio desde a cópia');
        $this->assertSame('Ponto de Cultura Samba de Roda', $this->meta('registration_meta', $this->registrationId, $this->fields[FestivityFields::CULTURE_POINT_NAME]), 'E fica na inscrição');
        $this->assertArrayNotHasKey($this->fields[FestivityFields::CULTURE_POINT_NAME], $this->approvedVersion()['answers'], 'Fora da versão');
    }

    // Cada valor das opções do formulário é um valor do festejo.
    function testTheOptionsOfTheFormAreTheOptionsOfTheFestivity()
    {
        $checked = 0;

        foreach ($this->festivityFormFile()['phases'][0]['form']['fields'] as $reference => $item) {
            $key = $item['config'][FestivityPublication::EVENT_KEY] ?? null;
            $this->assertTrue($key === null || FestivityPublication::acceptsEventKey($item['fieldType'], $key), "{$reference} vai a uma chave aceita");
            $options = $key ? $this->app->getRegisteredMetadataByMetakey($key, Event::class)?->options : null;

            if ($options) {
                $form = [];
                foreach ($item['fieldOptions'] as $option) {
                    [$value, $label] = array_pad(explode(':', $option, 2), 2, $option);
                    $form[$value] = $label;
                }

                $this->assertSame(array_map('strval', array_keys($options)), array_map('strval', array_keys($form)), "As opções de {$reference} ({$key})");
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(5, $checked, 'Porte, local, território, lei e Ponto');
    }

    function testOnlyThePrivateKeysTakePrivateData()
    {
        $this->assertTrue(FestivityPublication::acceptsEventKey('cnpj', FestivityFields::CNPJ));
        $this->assertTrue(FestivityPublication::acceptsEventKey('checkbox', FestivityFields::CONSENT));
        $this->assertTrue(FestivityPublication::acceptsEventKey('select', FestivityFields::SIZE));
        $this->assertFalse(FestivityPublication::acceptsEventKey('cnpj', FestivityFields::CULTURE_POINT_NAME), 'O CNPJ não vai a chave pública');
        $this->assertFalse(FestivityPublication::acceptsEventKey('checkbox', FestivityFields::CULTURE_POINT_NAME), 'O aceite não vai a chave pública');
        $this->assertFalse(FestivityPublication::acceptsEventKey('text', FestivityFields::CNPJ), 'A chave privada só recebe o tipo dela');
        $this->assertFalse(FestivityPublication::acceptsEventKey('text', 'status'), 'Fora da lista');
        foreach (['cpf', 'email', 'brPhone', 'persons', 'bankFields', 'agent-owner-field'] as $type) {
            $this->assertFalse(FestivityPublication::acceptsEventKey($type, FestivityFields::CULTURE_POINT_NAME), "{$type} não vai a chave de texto");
        }
        $this->assertFalse(FestivityPublication::acceptsEventKey('text', FestivityFields::SIZE), 'Chave de opções só recebe seleção');
        $this->assertFalse(FestivityPublication::acceptsEventKey('text', FestivityFields::FIRST_PUBLISHED), 'Fora da lista');
    }

    // Gravado sem validação, o destino recusado não chega ao evento e vai ao log.
    function testARefusedDestinationDoesNotReachTheEvent()
    {
        $field = $this->newField('cpf', [FestivityPublication::EVENT_KEY => 'longDescription']);
        $this->app->disableAccessControl();
        $field->save(true);
        $this->app->enableAccessControl();
        $this->app->em->clear();
        $this->registration()->opportunity->registerRegistrationMetadata();
        $this->fill($field->fieldName, '123.456.789-09');

        $this->approve();

        $this->assertSame(self::ABOUT, $this->event()->longDescription, 'O CPF não chega ao evento');
        $this->assertSame(self::ABOUT, $this->approvedVersion()['fields']['longDescription'] ?? null, 'Nem à versão');
        $this->assertTrue($this->log->hasErrorThatContains('destino recusado'), 'O motivo vai ao log');
    }

    // O construtor reenvia o campo inteiro: a marca gravada fica; na criação, a marca fora da regra é recusada.
    function testTheBuilderKeepsTheMarkAndRefusesAWrongOne()
    {
        $this->login($this->app->repo('User')->find($this->registration()->opportunity->owner->user->id));
        $field = $this->fieldOf(FestivityFields::SIZE);
        $data = $field->jsonSerialize();
        $data['title'] = 'Porte';
        $data['config'] = (array) $field->config;
        $data['step'] = $field->step->id;

        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registrationfieldconfiguration', 'single', [$field->id], $data), false);
        $this->assertSame(200, $this->app->response->getStatusCode(), (string) $this->app->response->getBody());
        $this->assertSame('Porte', $this->fieldOf(FestivityFields::SIZE)->title);
        $this->assertSame(FestivityFields::SIZE, $this->fieldOf(FestivityFields::SIZE)->config[FestivityPublication::EVENT_KEY] ?? null, 'A marca fica');

        $data['config'][FestivityPublication::EVENT_KEY] = FestivityFields::CONSENT;
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registrationfieldconfiguration', 'single', [$field->id], $data), false);
        $this->assertSame(200, $this->app->response->getStatusCode(), (string) $this->app->response->getBody());
        $this->assertSame(FestivityFields::SIZE, $this->fieldOf(FestivityFields::SIZE)->config[FestivityPublication::EVENT_KEY] ?? null, 'A marca gravada vence a enviada');

        $this->assertNotEmpty($this->newField('text', [FestivityPublication::EVENT_KEY => 'status'])->validationErrors, 'Nem chave fora da lista');
        $point = $this->fieldOf(FestivityFields::CULTURE_POINT);
        $this->assertEmpty($point->validationErrors, 'As opções do festejo valem');
        $point->fieldOptions = ['Sim, participa', 'Não'];
        $this->assertNotEmpty($point->validationErrors, 'Opção fora das do festejo é recusada');
        $this->assertEmpty($this->newField('text', [])->validationErrors, 'Campo sem marca segue livre');
    }

    function testTheYearAndTheEditionsAreCheckedOnSend()
    {
        $errorsWith = function (string $year, string $editions): array {
            $this->answer([FestivityFields::FIRST_YEAR => $year, FestivityFields::EDITIONS => $editions]);

            return $this->registration()->getSendValidationErrors();
        };
        $year = $this->fields[FestivityFields::FIRST_YEAR];
        $editions = $this->fields[FestivityFields::EDITIONS];
        $current = date('Y');

        $errors = $errorsWith('1499', '1');
        $this->assertContains("Informe um ano entre 1500 e {$current}", $errors[$year] ?? []);
        $this->assertArrayNotHasKey($editions, $errors, 'Uma edição basta');

        $this->assertArrayHasKey($year, $errorsWith((string) ($current + 1), '1'), 'Nem ano depois do atual');
        $this->assertArrayNotHasKey($year, $errorsWith('1500', '1'), 'O ano 1500 vale');
        $errors = $errorsWith('', '');
        $this->assertArrayNotHasKey($year, $errors, 'Vazio não é ano errado');
        $this->assertArrayNotHasKey($editions, $errors);

        $errors = $errorsWith($current, '-2');
        $this->assertArrayNotHasKey($year, $errors, 'O ano atual vale');
        $this->assertContains('Informe ao menos uma edição', $errors[$editions] ?? []);
    }

    function testTheApprovedVersionKeepsEveryAnswerAndTheFiles()
    {
        $profile = $this->newField('agent-owner-field', ['entityField' => 'nomeCompleto']);
        $opportunity = $profile->owner;
        $law = new RegistrationFileConfiguration;
        $law->owner = $opportunity;
        $law->step = $opportunity->registrationSteps[0];
        $law->title = 'Lei';
        $this->app->disableAccessControl();
        $profile->save(true);
        $law->save(true);
        $this->app->enableAccessControl();
        $file = (int) $this->app->conn->fetchOne(
            "INSERT INTO file (id, md5, mime_type, name, object_type, object_id, create_timestamp, grp, private) VALUES (nextval('file_id_seq'), 'x', 'application/pdf', 'lei.pdf', ?, ?, now(), ?, true) RETURNING id",
            [Registration::class, $this->registrationId, $law->fileGroupName]
        );
        $this->answer([FestivityFields::SIZE => 'Micro', FestivityFields::CULTURE_POINT => 'Não']);

        $this->approve();
        $version = $this->approvedVersion();

        $this->assertSame('Micro', $version['answers'][$this->fields[FestivityFields::SIZE]] ?? null);
        $this->assertSame(self::NAME, $version['answers'][$this->festivityName] ?? null);
        $this->assertArrayHasKey($this->document, $version['answers'], 'Também o que não vai ao evento');
        $this->assertArrayNotHasKey($profile->fieldName, $version['answers'], 'Sem os campos do perfil');
        $this->assertSame([$law->fileGroupName => ['id' => $file, 'name' => 'lei.pdf']], $version['files'], 'Com a referência do anexo');

        // Nem quem vê os dados privados da inscrição recebe a versão pela API.
        $this->login($this->app->repo('User')->find($this->registration()->owner->user->id));
        $found = (new ApiQuery(Registration::class, ['id' => "EQ({$this->registrationId})", '@select' => 'id,' . ApprovedVersion::FESTIVITY . ',' . $this->document]))->findOne();
        $this->assertSame($this->registrationId, $found['id'] ?? null, 'A dona acha a inscrição');
        $this->assertArrayHasKey($this->document, $found, 'Com as respostas');
        $this->assertNull($found[ApprovedVersion::FESTIVITY] ?? null, 'Mas não a versão');
        $all = (new ApiQuery(Registration::class, ['id' => "EQ({$this->registrationId})", '@select' => '*']))->findOne();
        $this->assertNull($all[ApprovedVersion::FESTIVITY] ?? null, 'Nem com todos os campos');

        $this->expectException(PropertyDoesNotExists::class);
        new ApiQuery(Registration::class, ['id' => "EQ({$this->registrationId})", ApprovedVersion::FESTIVITY => 'LIKE(*Micro*)']);
    }
}
