<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MDC\Services\AddressRegion;
use MDC\Services\FestivityAgendaField;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPeriodField;
use MDC\Services\ApprovedVersion;
use MDC\Services\FestivityPublication;
use MDC\Services\Moderation;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * Formulário do festejo: a localização no modelo da Rede, numa etapa, e o período com a agenda na etapa Calendário e
 * Agenda; o território "Outro" passa a "Outro (informar)" nas respostas, nos eventos e na versão aprovada.
 */
class FestivityLocationStepTest extends TestCase
{
    use BuildsFestivities;
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: separa a localização da agenda no formulário do festejo';

    private const TERRITORIES = ['Urbano', 'Rural', 'Comunidade Quilombola', 'Território Indígena', 'Território Tradicional de Matriz Africana', 'Periferia Urbana'];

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
                ->createStep('Apresentação do Festejo', 0)
                    ->createField('nome', 'text', title: 'Nome do festejo')
                ->createStep('Localização e agenda', 1)
                    ->createField('secao', 'section', title: 'Quando e onde acontece')
                    ->createField('periodo', FestivityPeriodField::SLUG, title: 'Quando o festejo costuma acontecer')
                    ->createField('agenda', FestivityAgendaField::SLUG, title: 'Agenda do festejo', required: true)
                    ->createField('local', 'select', title: 'Onde o festejo é realizado', required: true, options: ['Espaço público', 'Itinerante'], config: [FestivityPublication::EVENT_KEY => FestivityFields::VENUE])
                    ->createField('territorio', 'select', title: 'Território em que o festejo é realizado', required: true, options: [...self::TERRITORIES, 'Outro'], config: [FestivityPublication::EVENT_KEY => FestivityFields::TERRITORY])
                ->createStep('Impacto Cultural, Social e Econômico', 2)
                    ->createField('impacto', 'text', title: 'Impacto')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        // A ordem do formulário, que o montador não grava.
        foreach (['nome' => 1, 'secao' => 10, 'periodo' => 11, 'agenda' => 12, 'local' => 13, 'territorio' => 14, 'impacto' => 14] as $name => $order) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $order, 'id' => $this->id($name)]);
        }

        $this->app->conn->executeStatement('UPDATE opportunity SET avaliable_evaluation_fields = :fields WHERE id = :id', [
            'fields' => json_encode([$this->fieldName('agenda') => 'true']),
            'id' => $this->opportunity->id,
        ]);

        $this->useAsProgram($this->opportunity->id);
    }

    private function id(string $name): int
    {
        return (int) substr($this->fieldName($name), 6);
    }

    private function fieldName(string $name): string
    {
        return $this->opportunityBuilder->getFieldName($name, $this->opportunity);
    }

    private function split(): array
    {
        return $this->runUpdate(self::UPDATE, $this->opportunity, FestivityOpportunity::CONFIG_KEY);
    }

    /** @return list<string> as etapas com nome, na ordem; o montador cria uma sem nome */
    private function steps(): array
    {
        return $this->app->conn->fetchFirstColumn("SELECT name FROM registration_step WHERE opportunity_id = :id AND name <> '' ORDER BY display_order, id", ['id' => $this->opportunity->id]);
    }

    /** @return array<string, list<array<string, mixed>>> as perguntas de cada etapa, na ordem, pelo título */
    private function form(): array
    {
        $rows = $this->app->conn->fetchAllAssociative(
            'SELECT s.name AS step, f.id, f.display_order, f.title, f.field_type, f.required, f.conditional, f.conditional_field, f.conditional_value, f.config, f.field_options, f.max_size
                FROM registration_field_configuration f JOIN registration_step s ON s.id = f.step_id
                WHERE f.opportunity_id = :id ORDER BY s.display_order, f.display_order',
            ['id' => $this->opportunity->id]
        );
        $form = [];

        foreach ($rows as $row) {
            $config = json_decode((string) $row['config'], true) ?: [];
            ksort($config);
            $form[$row['step']][$row['title']] = [
                'id' => (int) $row['id'],
                'order' => (int) $row['display_order'],
                'type' => $row['field_type'],
                'required' => (bool) $row['required'],
                'condition' => $row['conditional'] ? [$row['conditional_field'], $row['conditional_value']] : null,
                'config' => $config,
                'options' => json_decode((string) $row['field_options'], true),
                'maxSize' => $row['max_size'] === null || $row['max_size'] === '' ? null : (int) $row['max_size'],
            ];
        }

        return $form;
    }

    // Anexo na etapa dada, na posição dada; devolve o id.
    private function file(string $step, int $order): int
    {
        $id = (int) $this->app->conn->fetchOne("SELECT nextval('registration_file_configuration_id_seq')");
        $this->app->conn->insert('registration_file_configuration', [
            'id' => $id, 'opportunity_id' => $this->opportunity->id, 'title' => "Anexo {$step}", 'description' => '', 'required' => 'false',
            'categories' => '[]', 'display_order' => $order, 'conditional' => 'false',
            'step_id' => $this->app->conn->fetchOne('SELECT id FROM registration_step WHERE opportunity_id = :id AND name = :name', ['id' => $this->opportunity->id, 'name' => $step]),
        ]);

        return $id;
    }

    /** @return array{step: string, order: int} */
    private function fileAt(int $id): array
    {
        $row = $this->app->conn->fetchAssociative('SELECT s.name, f.display_order FROM registration_file_configuration f JOIN registration_step s ON s.id = f.step_id WHERE f.id = :id', ['id' => $id]);

        return ['step' => $row['name'], 'order' => (int) $row['display_order']];
    }

    function testSplitsTheLocationFromTheCalendarAndAgenda()
    {
        $locationFile = $this->file('Localização e agenda', 15);
        $impactFile = $this->file('Impacto Cultural, Social e Econômico', 16);

        $this->assertSame([], $this->split());

        $this->assertSame(['Apresentação do Festejo', 'Localização', 'Calendário e Agenda', 'Impacto Cultural, Social e Econômico'], $this->steps());

        $form = $this->form();
        $location = $form['Localização'];
        $this->assertSame(
            ['Onde acontece o seu Festejo', 'País', 'Informe o país', 'Região', 'Estado e cidade', 'Território', 'Informe o Território', 'Local de realização do Festejo'],
            array_keys($location)
        );
        $this->assertSame(range(10, 17), array_column($location, 'order'), 'Posições seguidas, a partir da primeira da etapa');
        $this->assertSame(['step' => 'Localização', 'order' => 18], $this->fileAt($locationFile), 'O anexo da etapa fica na Localização, depois do local');
        $this->assertSame(['Calendário e Agenda', 'Quando o festejo costuma acontecer', 'Agenda do festejo'], array_keys($form['Calendário e Agenda']));
        $this->assertSame([19, 20, 21], array_column($form['Calendário e Agenda'], 'order'));
        $this->assertSame(22, $form['Impacto Cultural, Social e Econômico']['Impacto']['order'], 'A etapa seguinte desce para depois da agenda, mesmo empatada');
        $this->assertSame(['step' => 'Impacto Cultural, Social e Econômico', 'order' => 24], $this->fileAt($impactFile), 'E os anexos dela também');
        $this->assertSame([$this->id('secao'), $this->id('periodo'), $this->id('agenda')], array_column($form['Calendário e Agenda'], 'id'), 'As mesmas perguntas, movidas');

        $country = "field_{$location['País']['id']}";
        $territory = "field_{$this->id('territorio')}";
        $expected = [
            'Onde acontece o seu Festejo' => ['section', false, null, [], [], null],
            'País' => ['select', true, null, ['mdcBlock' => 'endereco', 'viewMode' => 'select'], ['Brasil', 'Outro (informar)'], null],
            'Informe o país' => ['text', true, [$country, 'Outro (informar)'], [], [], 56],
            'Região' => ['select', true, [$country, 'Brasil'], [AddressRegion::MARK => AddressRegion::REGION, 'mdcBlock' => 'endereco'], AddressRegion::REGIONS, null],
            'Estado e cidade' => ['municipio', true, [$country, 'Brasil'], [AddressRegion::MARK => 'city', 'mdcBlock' => 'endereco'], [], null],
            'Território' => ['select', true, null, [FestivityPublication::EVENT_KEY => FestivityFields::TERRITORY], [...self::TERRITORIES, 'Outro (informar)'], null],
            'Informe o Território' => ['text', true, [$territory, 'Outro (informar)'], [], [], 255],
            'Local de realização do Festejo' => ['select', true, null, [FestivityPublication::EVENT_KEY => FestivityFields::VENUE], ['Espaço público', 'Itinerante'], null],
        ];

        foreach ($expected as $title => [$type, $required, $condition, $config, $options, $maxSize]) {
            $field = $location[$title];
            $this->assertSame([$type, $required, $condition, $config, $options, $maxSize], [$field['type'], $field['required'], $field['condition'], $field['config'], $field['options'], $field['maxSize']], $title);
        }

        $visible = json_decode((string) $this->app->conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', ['id' => $this->opportunity->id]), true);
        ksort($visible);
        $expectedVisible = [$this->fieldName('agenda') => 'true', $country => 'true', "field_{$location['Estado e cidade']['id']}" => 'true'];
        ksort($expectedVisible);
        $this->assertSame($expectedVisible, $visible, 'A comissão vê País e Estado e cidade');

        $this->app->em->clear();
        $opportunity = $this->app->repo('Opportunity')->find($this->opportunity->id);
        $city = "field_{$location['Estado e cidade']['id']}";
        $reopened = Moderation::fieldsToReopen($opportunity, [$city]);
        sort($reopened);
        $expectedReopened = [$country, "field_{$location['Informe o país']['id']}", "field_{$location['Região']['id']}", $city];
        sort($expectedReopened);
        $this->assertSame($expectedReopened, $reopened, 'Recusar a cidade reabre o endereço inteiro');

        $territoryField = $this->app->repo('RegistrationFieldConfiguration')->find($this->id('territorio'));
        $this->assertSame([], $territoryField->validationErrors, 'O território segue gravável, com as opções do festejo');

        $this->assertSame([], $this->split());
        $this->assertSame($form, $this->form(), 'Rodar de novo não muda nada');
        $this->assertCount(4, $this->steps());
    }

    function testWithoutTheAgendaOnlyWarns()
    {
        $this->app->conn->executeStatement('DELETE FROM registration_field_configuration WHERE id = :id', ['id' => $this->id('agenda')]);
        $before = $this->form();

        $this->assertSame(['mdc: formulário do festejo sem a seção, a agenda, o período, o território ou o local; localização não separada'], $this->split());
        $this->assertSame($before, $this->form());
        $this->assertCount(3, $this->steps());
    }

    function testOtherBecomesOtherToInformAndOpenUpdatesGetTheNewQuestions()
    {
        $territory = $this->fieldName('territorio');
        [$approved, $corrected, $other] = $this->registrationDirector->createDraftRegistrations($this->opportunity, 3);

        foreach ([$approved, $corrected, $other] as $registration) {
            $this->answer($registration, $territory, 'Outro');
        }

        $this->app->conn->executeStatement('UPDATE registration SET status = :status, editable_fields = :fields WHERE id = :id', [
            'status' => Registration::STATUS_APPROVED, 'fields' => json_encode([$this->fieldName('nome'), $territory]), 'id' => $approved->id,
        ]);
        $this->app->conn->executeStatement('UPDATE registration SET status = :status, editable_fields = :fields WHERE id = :id', [
            'status' => Registration::STATUS_SENT, 'fields' => json_encode([$territory]), 'id' => $corrected->id,
        ]);
        $this->answer($approved, ApprovedVersion::FESTIVITY, json_encode([
            'evaluatedAt' => '2026-11-12 09:13:38',
            'fields' => ['name' => 'Reisado', FestivityFields::TERRITORY => 'Outro'],
            'answers' => [$territory => 'Outro', $this->fieldName('nome') => 'Outro'],
        ], JSON_UNESCAPED_UNICODE));

        $eventId = $this->draft()->id;
        $this->app->conn->insert('event_meta', ['object_id' => $eventId, 'key' => FestivityFields::TERRITORY, 'value' => 'Outro']);

        $this->assertSame([], $this->split());
        $location = $this->form()['Localização'];

        foreach ([$approved, $corrected, $other] as $registration) {
            $this->assertSame('Outro (informar)', $this->meta('registration_meta', $registration->id, $territory));
        }

        $this->assertSame('Outro (informar)', $this->meta('event_meta', $eventId, FestivityFields::TERRITORY));

        $version = json_decode((string) $this->meta('registration_meta', $approved->id, ApprovedVersion::FESTIVITY), true);
        $this->assertSame('Outro (informar)', $version['fields'][FestivityFields::TERRITORY]);
        $this->assertSame('Outro (informar)', $version['answers'][$territory]);
        $this->assertSame('Outro', $version['answers'][$this->fieldName('nome')], 'Só o território muda');
        $this->assertSame('2026-11-12 09:13:38', $version['evaluatedAt']);

        $new = fn (string ...$titles) => array_map(fn ($title) => "field_{$location[$title]['id']}", $titles);
        $this->assertSame(
            [$this->fieldName('nome'), $territory, ...$new('País', 'Informe o país', 'Região', 'Estado e cidade', 'Informe o Território')],
            $this->editableFields($approved),
            'A atualização aberta ganha as perguntas novas'
        );
        $this->assertSame([$territory, ...$new('Informe o Território')], $this->editableFields($corrected), 'A correção ganha só o que depende do território');
        $this->assertNull($this->editableFields($other));

        $this->assertSame([], $this->split());
        $this->assertSame([$territory, ...$new('Informe o Território')], $this->editableFields($corrected), 'Rodar de novo não repete');
    }

    function testThePeriodAndTheAgendaGetTheNewNotes()
    {
        $describe = fn (string $name, string $text) => $this->app->conn->executeStatement('UPDATE registration_field_configuration SET description = :text WHERE id = :id', ['text' => $text, 'id' => $this->id($name)]);
        $description = fn (string $name) => $this->app->conn->fetchOne('SELECT description FROM registration_field_configuration WHERE id = :id', ['id' => $this->id($name)]);
        $describe('periodo', 'A periodicidade e o mês, ou os meses, de sempre.');
        $describe('agenda', 'Os períodos em que o festejo acontece, cada um com a data, o horário e o local.');

        $this->assertSame([], $this->runUpdate('mdc: explica o período e a agenda do festejo', $this->opportunity, FestivityOpportunity::CONFIG_KEY));

        $this->assertSame('Indique a periodicidade de realização do festejo.', $description('periodo'));
        $this->assertSame(
            "Apresente na Agenda de Festejo a programação composta por data, horário e local de realização do seu Festejo. Se o seu festejo acontece mensalmente, indique a programação de cada mês*.\n\n"
            . "Mantenha a sua agenda sempre atualizada, isso conta para o engajamento do seu festejo no nosso calendário.\n\n"
            . '*Você poderá reprogramar ou ajustar a agenda sempre que necessário.',
            $description('agenda')
        );

        $describe('periodo', 'Nota escrita pela gestão.');
        $describe('agenda', '');
        $this->runUpdate('mdc: explica o período e a agenda do festejo', $this->opportunity, FestivityOpportunity::CONFIG_KEY);
        $this->assertSame('Nota escrita pela gestão.', $description('periodo'), 'Nota escrita de outro jeito fica');
        $this->assertStringStartsWith('Apresente na Agenda de Festejo', $description('agenda'), 'Nota vazia ganha o texto');
    }

    function testTheSendRefusesACityOutsideTheRegion()
    {
        $this->split();
        $location = $this->form()['Localização'];
        $answers = [
            "field_{$location['País']['id']}" => 'Brasil',
            "field_{$location['Estado e cidade']['id']}" => json_encode('Crato, CE'),
        ];
        $region = "field_{$location['Região']['id']}";

        $wrong = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0];
        $right = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0];

        foreach ($answers + [$region => 'Sul'] as $key => $value) {
            $this->answer($wrong, $key, $value);
        }

        foreach ($answers + [$region => 'Nordeste'] as $key => $value) {
            $this->answer($right, $key, $value);
        }

        $this->app->em->clear();
        [$wrong, $right] = array_map(fn ($registration) => $this->app->repo('Registration')->find($registration->id), [$wrong, $right]);
        $wrong->registerFieldsMetadata();
        $right->registerFieldsMetadata();
        $this->assertSame([AddressRegion::mismatch()], $wrong->getSendValidationErrors()[$region] ?? null);
        $this->assertArrayNotHasKey($region, $right->getSendValidationErrors());
    }

    private function answer(Registration $registration, string $key, string $value): void
    {
        $this->app->conn->insert('registration_meta', [
            'id' => $this->app->conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
            'object_id' => $registration->id,
            'key' => $key,
            'value' => $value,
        ]);
    }

    private function meta(string $table, int $id, string $key): string|false
    {
        return $this->app->conn->fetchOne("SELECT value FROM {$table} WHERE object_id = ? AND key = ?", [$id, $key]);
    }

    /** @return ?list<string> */
    private function editableFields(Registration $registration): ?array
    {
        return json_decode((string) $this->app->conn->fetchOne('SELECT editable_fields FROM registration WHERE id = ?', [$registration->id]), true);
    }
}
