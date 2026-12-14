<?php

namespace Tests\MDC;

use MDC\Services\ActingField;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\RegistrationStep;
use MapasCulturais\Entities\User;
use MapasCulturais\Exceptions\PermissionDenied;
use MDC\Services\FestivityFiles;
use MapasCulturais\Entities\RegistrationFileConfiguration;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

// O formulário do programa segue o core, menos para as perguntas e etapas de que o fluxo depende, travadas para todos.
class ProgramFormTest extends TestCase
{
    use MastersAsProgram;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private Opportunity $program;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($this->superAdmin);
        $this->program = $this->opportunityBuilder
            ->reset(owner: $this->superAdmin->profile, owner_entity: $this->superAdmin->profile)
            ->fillRequiredProperties()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        $this->useAsProgram($this->program->id);
    }

    private function step(): RegistrationStep
    {
        return $this->program->refreshed()->registrationSteps[0];
    }

    private function addField(string $type, array $config = [], ?RegistrationStep $step = null): RegistrationFieldConfiguration
    {
        $field = new RegistrationFieldConfiguration;
        $field->owner = $this->program;
        $field->step = $step ?? $this->step();
        $field->fieldType = $type;
        $field->title = "Pergunta $type";
        $field->config = $config;
        $field->save(true);

        return $field;
    }

    private function post(string $action, array $url, array $data): int
    {
        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registrationfieldconfiguration', $action, $url, $data), false);

        return $this->app->response->getStatusCode();
    }

    private function configOf(int $id): array
    {
        $stored = $this->app->conn->fetchOne('SELECT config FROM registration_field_configuration WHERE id = :id', ['id' => $id]);

        return (array) json_decode((string) $stored, true);
    }

    function testNoOneRemovesAProgramQuestionButAPlainOneGoes()
    {
        $city = $this->addField('municipio');
        $prizeId = $this->addField('text', ['mdcRole' => 'prize-id']);
        $plain = $this->addField('text');

        $this->assertException(PermissionDenied::class, fn () => $city->refreshed()->delete(true), 'Nem o saasSuperAdmin exclui a cidade');
        $this->assertException(PermissionDenied::class, fn () => $prizeId->refreshed()->delete(true), 'Nem o ID do painel');

        $id = $plain->id;
        $plain->refreshed()->delete(true);
        $this->assertNull($this->app->repo('RegistrationFieldConfiguration')->find($id), 'Pergunta comum sai');
    }

    function testNoOneRemovesAStepWithAProgramQuestion()
    {
        $withActing = new RegistrationStep;
        $withActing->opportunity = $this->program;
        $withActing->name = 'Atuação';
        $withActing->save(true);
        $this->addField(ActingField::SLUG, step: $withActing);

        $empty = new RegistrationStep;
        $empty->opportunity = $this->program;
        $empty->name = 'Vazia';
        $empty->save(true);

        $this->assertException(PermissionDenied::class, fn () => $withActing->refreshed()->delete(true), 'A etapa com a atuação fica');
        $this->app->reset();
        $this->app->run($this->requestFactory->DELETE('registrationstep', 'single', [$withActing->id]), false);
        $this->assertSame(403, $this->app->response->getStatusCode(), 'Nem pela rota, fora do cache de permissão');
        $this->assertCount(1, $this->app->repo('RegistrationFieldConfiguration')->findBy(['step' => $withActing->id]));

        $id = $empty->id;
        $empty->refreshed()->delete(true);
        $this->assertNull($this->app->repo('RegistrationStep')->find($id), 'Etapa sem pergunta do programa sai');
    }

    function testTheScreenCopyComesWithoutTheMarksAndAUniqueQuestionIsNotRepeated()
    {
        $this->addField(ActingField::SLUG);
        $base = ['ownerId' => $this->program->id, 'step' => $this->step()->id, 'title' => 'Cópia'];

        $status = $this->post('index', [], $base + ['fieldType' => 'text', 'config' => ['mdcRole' => 'prize-id', 'maxLength' => '9']]);
        $this->assertSame(200, $status, (string) $this->app->response->getBody());
        $copy = json_decode((string) $this->app->response->getBody(), true);
        $this->assertSame(['maxLength' => '9'], $this->configOf($copy['id']), 'A cópia nasce sem a marca e com o resto');

        $this->assertSame(400, $this->post('index', [], $base + ['fieldType' => ActingField::SLUG]), 'Segunda atuação é recusada');
        $this->assertSame(200, $this->post('index', [], $base + ['fieldType' => 'municipio']), 'Primeira cidade passa');
        $this->assertSame(200, $this->post('index', [], $base + ['fieldType' => 'municipio', 'config' => ['mdcAddress' => 'city']]), 'Segunda cidade passa, como a do festejo');
        $second = json_decode((string) $this->app->response->getBody(), true);
        $this->assertSame([], $this->configOf($second['id']), 'Sem a marca de cidade da mestra');
    }

    function testTheTypeOfAProgramQuestionStaysAndTheTextChanges()
    {
        $city = $this->addField('municipio');
        $plain = $this->addField('text');

        $city = $city->refreshed();
        $city->fieldType = 'text';
        $this->assertArrayHasKey('fieldType', $city->validationErrors, 'A cidade não vira texto');

        $city->fieldType = 'municipio';
        $city->title = 'Cidade onde mora';
        $this->assertEmpty($city->validationErrors, 'O título muda');

        $plain = $plain->refreshed();
        $plain->fieldType = 'textarea';
        $this->assertEmpty($plain->validationErrors, 'Pergunta comum muda de tipo');
    }

    function testTheStoredMarksWinOnEveryEdit()
    {
        $prizeId = $this->addField('text', ['mdcRole' => 'prize-id']);
        $plain = $this->addField('text');
        $data = $prizeId->jsonSerialize();
        $data['title'] = 'ID do painel';
        $data['config'] = ['maxLength' => '9', 'mdcRole' => null];
        $data['step'] = $prizeId->step->id;

        $this->assertSame(200, $this->post('single', [$prizeId->id], $data), (string) $this->app->response->getBody());
        $config = $this->configOf($prizeId->id);
        ksort($config);
        $this->assertSame(['maxLength' => '9', 'mdcRole' => 'prize-id'], $config, 'A marca não sai pela tela');

        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registrationfieldconfiguration', 'single', [$prizeId->id], ['config' => []]), false);
        $this->assertSame(['mdcRole' => 'prize-id'], $this->configOf($prizeId->id), 'Nem por PATCH');

        $this->app->reset();
        $this->app->run($this->requestFactory->POST('registrationfieldconfiguration', 'index', [$prizeId->id], ['config' => []]), false);
        $this->assertSame(['mdcRole' => 'prize-id'], $this->configOf($prizeId->id), 'Nem pelo POST com id');

        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('registrationfieldconfiguration', 'single', [$plain->id], ['config' => ['mdcPortfolio' => 'recognized']]), false);
        $this->assertSame([], $this->configOf($plain->id), 'E não entra em pergunta comum');
    }

    function testAPlainQuestionDoesNotTurnIntoAUniqueOne()
    {
        $this->addField(ActingField::SLUG);
        $plain = $this->addField('text')->refreshed();

        $plain->fieldType = ActingField::SLUG;
        $this->assertArrayHasKey('fieldType', $plain->validationErrors, 'Nem vira segunda atuação');
    }

    function testTheManagerDoesNotRemoveAProgramQuestionNorAMarkedAttachment()
    {
        $city = $this->addField('municipio');
        $attachment = new RegistrationFileConfiguration;
        $attachment->owner = $this->program;
        $attachment->step = $this->step();
        $attachment->title = 'Foto';
        $attachment->save(true);
        $this->app->conn->executeStatement(
            "INSERT INTO opportunity_meta (id, object_id, key, value) VALUES (nextval('opportunity_meta_id_seq'), :id, :key, :value)",
            ['id' => $this->program->id, 'key' => FestivityFiles::MARK, 'value' => json_encode([$attachment->fileGroupName => 'avatar'])]
        );

        $this->login($this->userDirector->createUser('admin'));
        $this->assertException(PermissionDenied::class, fn () => $city->refreshed()->delete(true), 'O gestor não exclui a cidade');
        $this->assertException(PermissionDenied::class, fn () => $attachment->refreshed()->delete(true), 'Nem o anexo que vai ao festejo');
    }

    function testImportingOverTheProgramFormIsRefused()
    {
        $this->addField('text');

        try {
            $this->program->refreshed()->importFields((object) ['fields' => []]);
            $this->fail('A importação passou');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('formulário do programa já existe', $e->getMessage(), get_class($e) . ' ' . $e->getMessage() . ' ' . $e->getTraceAsString());
        }

        $this->app->reset();
        $this->app->run($this->requestFactory->POST('opportunity', 'importFields', [$this->program->id]), false);
        $this->assertSame(403, $this->app->response->getStatusCode(), 'Pela tela também');
    }
}
