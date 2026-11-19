<?php

namespace Tests\MDC;

use MDC\Services\FestivityPublication;
use MDC\Services\RegistrationsSpreadsheet;
use MDC\Services\RegistrationsTable;

/**
 * Os testes de RegistrationsTableTest na oportunidade dos festejos: a situação da moderação e as colunas do
 * programa valem também nela, com a situação da publicação para a gestão.
 */
class FestivityRegistrationsTableTest extends RegistrationsTableTest
{
    use FestivityAsProgram;

    protected function returnedLabel(): string
    {
        return 'Devolvido ao dono';
    }

    protected function hasPublicationColumn(): bool
    {
        return true;
    }

    private function storeState(int $registrationId, array $state): void
    {
        $this->app->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), ?, ?, ?)",
            [$registrationId, FestivityPublication::STATE, json_encode($state)]
        );
    }

    function testTheManagementSeesThePublicationOfEachFestivity()
    {
        $manager = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($manager);
        $festivities = $this->createOpportunity($manager);
        $this->useAsProgram($festivities->id);

        $published = $this->sentRegistration($festivities);
        $failed = $this->sentRegistration($festivities);
        $none = $this->sentRegistration($festivities);
        $this->storeState($published->id, ['situacao' => 'publicada', 'avisado' => true, 'gestao' => true]);
        $this->storeState($failed->id, ['situacao' => 'falhou', 'passo' => 'arquivos', 'avisado' => false]);

        $rows = $this->listRows($manager, $festivities);

        $this->assertSame('Publicada', $rows[$published->id][RegistrationsTable::PUBLICATION] ?? null);
        $this->assertSame('Falhou: ' . FestivityPublication::stepText('arquivos'), $rows[$failed->id][RegistrationsTable::PUBLICATION] ?? null);
        $this->assertSame('', $rows[$none->id][RegistrationsTable::PUBLICATION] ?? null);
    }

    function testTheOwnerOfTheOpportunityWhoIsNotTheManagementGetsNoPublication()
    {
        $owner = $this->userDirector->createUser();
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $festivities = $this->createOpportunity($owner);
        $this->useAsProgram($festivities->id);
        $registration = $this->sentRegistration($festivities);
        $this->storeState($registration->id, ['situacao' => 'falhou', 'passo' => 'evento']);

        $rows = $this->listRows($owner, $festivities);

        $this->assertArrayHasKey($registration->id, $rows, 'Quem controla a oportunidade vê a lista');
        $this->assertArrayNotHasKey(RegistrationsTable::PUBLICATION, $rows[$registration->id], 'Mas não a situação da publicação');
    }

    function testThePublicationTextIsEscaped()
    {
        $this->assertSame('Publicada', RegistrationsTable::publicationLabel(['situacao' => 'publicada']));
        $this->assertSame('', RegistrationsTable::publicationLabel(['avisado' => false]), 'Sem situação');
        $this->assertSame(htmlspecialchars('Falhou: ' . FestivityPublication::stepText('inesperado'), ENT_QUOTES), RegistrationsTable::publicationLabel(['situacao' => 'falhou', 'passo' => '<script>']), 'Passo desconhecido vira o texto fixo, escapado');
    }

    function testThePublicationIsNotExported()
    {
        $manager = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($manager);
        $festivities = $this->createOpportunity($manager);
        $this->useAsProgram($festivities->id);
        $header = ['number' => 'Inscrição', RegistrationsTable::PUBLICATION => 'Publicação'];

        (new RegistrationsSpreadsheet)->removeEmptyColumns($festivities, $header);

        $this->assertSame(['number' => 'Inscrição'], $header);
    }
}
