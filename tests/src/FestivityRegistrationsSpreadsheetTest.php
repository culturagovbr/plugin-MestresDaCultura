<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MDC\Services\FestivityPublication;
use MDC\Services\RegistrationsTable;
use Tests\Builders\PhasePeriods\Open;

/**
 * Os testes de RegistrationsSpreadsheetTest na oportunidade dos festejos, e as colunas próprias da planilha dos
 * festejos: ordem do formulário, perguntas por tipo de realizador numa coluna e situação da moderação.
 */
class FestivityRegistrationsSpreadsheetTest extends RegistrationsSpreadsheetTest
{
    use FestivityAsProgram;

    /** Festejo com as perguntas por tipo de realizador e o "Outro" do gênero, em duas etapas fora de ordem. */
    private function festivity(): Registration
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Marcadores', 2)
                    ->createField('genero', 'select', title: 'Gênero', options: ['Mulher', 'Outro'])
                    ->createField('generoOutro', 'text', title: 'Gênero', field_condition: 'genero:Outro')
                ->createStep('Realizador', 1)
                    ->createField('tipo', 'select', title: 'Tipo de realizador', options: ['Empresa', 'Grupo'])
                    ->createField('cnpjEmpresa', 'text', title: 'CNPJ', field_condition: 'tipo:Empresa')
                    ->createField('pontoEmpresa', 'select', title: 'É Ponto de Cultura?', options: ['Sim', 'Não'], field_condition: 'tipo:Empresa')
                    ->createField('pontoGrupo', 'select', title: 'É Ponto de Cultura?', options: ['Sim', 'Não'], field_condition: 'tipo:Grupo')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->useAsProgram($opportunity->id);

        $registration = $this->registrationDirector->createDraftRegistrations($opportunity, 1)[0];
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();

        return $registration;
    }

    private function select(string ...$identifiers): string
    {
        return implode(',', ['number', RegistrationsTable::MODERATION, 'status', ...array_map(fn ($id) => $this->opportunityBuilder->getFieldName($id), $identifiers)]);
    }

    function testTheColumnsFollowTheFormAndTheRepeatedQuestionsOfEachKindOfProducerBecomeOne()
    {
        $registration = $this->festivity();
        $field = fn ($id) => $this->opportunityBuilder->getFieldName($id);
        $columns = $this->columns($this->job($registration, $this->select('generoOutro', 'pontoGrupo', 'genero', 'cnpjEmpresa', 'tipo', 'pontoEmpresa')));

        $this->assertSame('Número do festejo', $columns['number']);
        $this->assertArrayNotHasKey(RegistrationsTable::CITY, $columns, 'A cidade fica só na coluna da pergunta Estado e cidade');
        $this->assertSame(
            [$field('tipo'), $field('cnpjEmpresa'), $field('pontoEmpresa'), $field('genero'), $field('generoOutro')],
            array_values(array_filter(array_keys($columns), fn ($key) => str_starts_with($key, 'field_'))),
            'Na ordem das etapas e do formulário, com o Ponto de Cultura numa coluna só'
        );
        $this->assertSame('Gênero (Outro)', $columns[$field('generoOutro')]);
    }

    function testTheRowsBringTheModerationSituationAndTheMergedAnswer()
    {
        $registration = $this->festivity();
        $field = fn ($id) => $this->opportunityBuilder->getFieldName($id);
        $registration->{$field('tipo')} = 'Grupo';
        $registration->{$field('pontoGrupo')} = 'Sim';
        $registration->save(true);
        $registration->send();
        $this->app->em->clear();

        $job = $this->job($this->app->repo('Registration')->find($registration->id), $this->select('tipo', 'pontoEmpresa', 'pontoGrupo'));
        $this->columns($job);
        $row = $this->batch($job)[0];

        $this->assertSame('Aguardando moderação', $row[RegistrationsTable::MODERATION]);
        $this->assertSame('Sim', $row[$field('pontoEmpresa')], 'A resposta do tipo escolhido na coluna que ficou');
        $this->assertArrayNotHasKey(RegistrationsTable::CITY, $row);
    }

    function testBringsThePublicationOnlyWhenTheColumnIsChosen()
    {
        $published = $this->festivity();
        $none = $this->registrationDirector->createDraftRegistrations($published->opportunity, 1)[0];
        $published->send();
        $none->send();
        $this->app->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), ?, ?, ?)",
            [$published->id, FestivityPublication::STATE, json_encode(['situacao' => 'publicada'])]
        );

        $job = $this->job($published, 'number,' . RegistrationsTable::PUBLICATION);
        $columns = $this->columns($job);
        $rows = array_column($this->batch($job), null, 'id');

        $this->assertArrayHasKey(RegistrationsTable::PUBLICATION, $columns);
        $this->assertSame('Publicada', $rows[$published->id][RegistrationsTable::PUBLICATION] ?? null);
        $this->assertSame('', $rows[$none->id][RegistrationsTable::PUBLICATION] ?? null, 'Sem publicação, a célula fica vazia');
        $this->assertArrayNotHasKey(RegistrationsTable::PUBLICATION, $this->columns($this->job($published, 'number')), 'Desmarcada, a coluna fica de fora');
    }
}
