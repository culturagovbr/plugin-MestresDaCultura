<?php

namespace Tests\MDC;

use MapasCulturais\Entities\EventFile;
use MapasCulturais\Entities\RegistrationFile;
use MapasCulturais\Entities\RegistrationFileConfiguration;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityFiles;
use MDC\Services\FestivityProfile;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivitySeal;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Os anexos da inscrição de festejo que vão ao evento na aprovação: o arquivo da lei, pela marca da oportunidade.
 */
class FestivityFilesTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private string $question;
    private string $law;

    // A pergunta da lei marcada e o anexo da lei, condicional ao "Sim" e marcado para o grupo da lei do evento.
    private function addLaw(): void
    {
        $this->createFestivityRegistration();
        $this->question = $this->addFestivityField('select', visible: true, config: [FestivityPublication::EVENT_KEY => FestivityFields::LAW], options: ['Sim', 'Não']);
        $this->law = $this->addAttachment('Arquivo da lei');
        $this->mark([$this->law => FestivityFields::LAW_FILE]);
    }

    // Um anexo condicional ao "Sim" da pergunta da lei; devolve o grupo do anexo.
    private function addAttachment(string $title): string
    {
        $opportunity = $this->registration()->opportunity;
        $attachment = new RegistrationFileConfiguration;
        $attachment->owner = $opportunity;
        $attachment->step = $opportunity->registrationSteps[0];
        $attachment->title = $title;
        $attachment->conditional = true;
        $attachment->conditionalField = $this->question;
        $attachment->conditionalValue = 'Sim';
        $this->app->disableAccessControl();

        try {
            $attachment->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        return $attachment->fileGroupName;
    }

    /** @param array<string, string> $mark */
    private function mark(array $mark): void
    {
        $this->app->conn->executeStatement(
            "INSERT INTO opportunity_meta (id, object_id, key, value) VALUES (nextval('opportunity_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $this->registration()->opportunity->id, 'key' => FestivityFiles::MARK, 'value' => json_encode($mark)]
        );
    }

    // O nome da lei no evento; o storage acrescenta um número quando o nome já existe na pasta do evento.
    private const LAW_NAME = '/^lei-do-festejo(-\\d+)?\\.pdf$/';

    // Um PNG de 1x1.
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private function upload(string $group, string $content, string $name = 'lei.pdf'): int
    {
        $path = sys_get_temp_dir() . '/mdc-lei-' . uniqid();
        file_put_contents($path, $content);
        $file = new RegistrationFile(['error' => UPLOAD_ERR_OK, 'name' => $name, 'tmp_name' => $path, 'size' => strlen($content)]);
        $file->owner = $this->registration();
        $file->group = $group;
        $this->app->disableAccessControl();

        try {
            $file->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        return $file->id;
    }

    /** @return EventFile[] os arquivos do grupo da lei no evento */
    private function lawsOfTheEvent(): array
    {
        return $this->app->repo('EventFile')->findBy(['owner' => $this->event(), 'group' => FestivityFields::LAW_FILE]);
    }

    private function setStatus(string $method): void
    {
        $this->app->em->clear();
        $registration = $this->app->repo('Registration')->find($this->registrationId);
        $this->app->disableAccessControl();

        try {
            $registration->$method();
        } finally {
            $this->app->enableAccessControl();
        }
    }

    function testTheApprovedLawReachesThePublishedEventWithoutTheRegistrationNumber()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');

        $this->approve();
        $laws = $this->lawsOfTheEvent();
        $profile = (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($this->event());

        $this->assertCount(1, $laws);
        $this->assertSame('%PDF-1.4 lei municipal', file_get_contents($laws[0]->path), 'Com o conteúdo do anexo');
        $this->assertFalse($laws[0]->private, 'Pública');
        $this->assertMatchesRegularExpression(self::LAW_NAME, $laws[0]->name, 'Sem o número da inscrição');
        $this->assertSame($laws[0]->url, $profile['lawUrl'], 'A página abre a lei copiada');
    }

    function testApprovingAgainKeepsOneLawAndANewFileReplacesIt()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 primeira');
        $this->approve();
        $first = $this->lawsOfTheEvent()[0]->id;

        $this->approveAgain();
        $this->assertSame([$first], array_map(fn ($file) => $file->id, $this->lawsOfTheEvent()), 'O mesmo arquivo não duplica');

        $this->upload($this->law, '%PDF-1.4 segunda');
        $this->approveAgain();
        $laws = $this->lawsOfTheEvent();

        $this->assertCount(1, $laws, 'Substitui, não acumula');
        $this->assertNotSame($first, $laws[0]->id);
        $this->assertSame('%PDF-1.4 segunda', file_get_contents($laws[0]->path));
        $this->assertMatchesRegularExpression(self::LAW_NAME, $laws[0]->name);
        $this->assertNull($this->app->repo('EventFile')->find($first), 'A lei anterior sai');
    }

    function testNoTakesTheLawOffTheEvent()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->approve();

        $this->fill($this->question, 'Não');
        $this->approveAgain();

        $this->assertSame([], $this->lawsOfTheEvent());
    }

    function testAnUnmarkedAttachmentNeverReachesTheEvent()
    {
        $this->addLaw();
        $organizer = $this->addAttachment('Comprovante de organizador');
        $this->fill($this->question, 'Sim');
        $this->upload($organizer, '%PDF-1.4 comprovante');

        $this->approve();

        $this->assertSame([], $this->lawsOfTheEvent());
        $this->assertSame([], $this->app->repo('EventFile')->findBy(['owner' => $this->event()]), 'Nenhum arquivo no evento');
    }

    function testTheLawIsPrivateWhileTheFestivityIsOffTheAir()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->approve();

        $public = $this->lawsOfTheEvent()[0]->url;

        $this->setStatus('setStatusToNotApproved');
        $law = $this->lawsOfTheEvent()[0];
        $this->assertTrue($law->private, 'Fora do ar, privada');
        $this->assertNotSame($public, $law->url, 'O endereço público não serve mais');

        $this->setStatus('setStatusToApproved');
        $this->assertSame([false, $public], [$this->lawsOfTheEvent()[0]->private, $this->lawsOfTheEvent()[0]->url], 'De volta ao ar, pública');
    }

    function testAnImageLawKeepsItsExtension()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, base64_decode(self::PNG), 'lei.png');

        $this->approve();

        $this->assertMatchesRegularExpression('/^lei-do-festejo(-\\d+)?\\.png$/', $this->lawsOfTheEvent()[0]->name);
    }

    function testALawUploadedToTheEventStaysWhenNothingIsCopied()
    {
        $this->addLaw();
        $this->fill($this->question, 'Não');
        $this->approve();
        $path = sys_get_temp_dir() . '/mdc-lei-' . uniqid();
        file_put_contents($path, '%PDF-1.4 lei do superadmin');
        $direct = new EventFile(['error' => UPLOAD_ERR_OK, 'name' => 'lei.pdf', 'tmp_name' => $path, 'size' => 26]);
        $direct->owner = $this->event();
        $direct->group = FestivityFields::LAW_FILE;
        $this->app->disableAccessControl();
        $direct->save(true);
        $this->app->enableAccessControl();

        $this->approveAgain();

        $this->assertSame([$direct->id], array_map(fn ($file) => $file->id, $this->lawsOfTheEvent()));
    }

    function testUnmarkingTheAttachmentTakesItsCopyOff()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->approve();

        $this->mark([]);
        $this->approveAgain();

        $this->assertSame([], $this->lawsOfTheEvent());
    }

    function testOnlyOneAttachmentGoesToEachGroupOfTheEvent()
    {
        $this->addLaw();
        $second = $this->addAttachment('Outra lei');
        $this->mark([$this->law => FestivityFields::LAW_FILE, $second => FestivityFields::LAW_FILE]);

        $this->assertSame([$this->law => FestivityFields::LAW_FILE], FestivityFiles::marked($this->registration()->opportunity));
    }

    function testAFileOfAnotherRegistrationIsNeverCopied()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->approve();
        $foreign = (int) $this->app->conn->fetchOne(
            "INSERT INTO file (id, md5, mime_type, name, object_type, object_id, create_timestamp, grp, private) VALUES (nextval('file_id_seq'), 'x', 'application/pdf', 'lei.pdf', ?, ?, now(), ?, true) RETURNING id",
            [\MapasCulturais\Entities\Registration::class, $this->registrationId + 1, $this->law]
        );

        try {
            (new FestivityFiles)->publish($this->registration(), $this->event(), [$this->law => ['id' => $foreign, 'name' => 'lei.pdf']]);
            $this->fail('A cópia de arquivo de outra inscrição é recusada');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->lawsOfTheEvent());
    }

    function testTheOriginOfTheCopiesDoesNotComeFromARequest()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->approve();
        $event = $this->event();
        $before = $this->meta('event_meta', $event->id, FestivityFiles::COPIES);

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->run($this->requestFactory->PATCH('event', 'single', [$event->id], [FestivityFiles::COPIES => ['1' => ['rfc' => $this->law, 'file' => 1]], 'shortDescription' => 'Samba']), false);

        $this->app->em->clear();
        $this->assertSame('Samba', $this->app->repo('Event')->find($event->id)->shortDescription, 'A requisição gravou');
        $this->assertSame($before, $this->meta('event_meta', $event->id, FestivityFiles::COPIES));
    }

    // Aprovada com a lei, troca o anexo por um arquivo novo; devolve o id da lei do evento e o arquivo novo.
    private function approvedWithANewFile(string $content): array
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->approve();
        $law = $this->lawsOfTheEvent()[0]->id;

        return [$law, $this->app->repo('RegistrationFile')->find($this->upload($this->law, $content))];
    }

    function testAMissingSourceKeepsTheLawAndTheNextApprovalCopies()
    {
        [$law, $new] = $this->approvedWithANewFile('%PDF-1.4 nova');
        $path = $new->path;
        unlink($path);

        $this->approveAgain();

        $this->assertSame([$law], array_map(fn ($file) => $file->id, $this->lawsOfTheEvent()), 'A lei atual fica');
        $this->assertTrue($this->log->hasErrorThatContains('não foi lido'), 'A falha vai ao log');
        $this->assertNotSame($new->id, $this->approvedVersion()['files'][$this->law]['id'] ?? null, 'Sem gravar a versão nova');

        file_put_contents($path, '%PDF-1.4 nova');
        $this->approveAgain();

        $this->assertSame('%PDF-1.4 nova', file_get_contents($this->lawsOfTheEvent()[0]->path), 'A aprovação seguinte copia');
        $this->assertSame($new->id, $this->approvedVersion()['files'][$this->law]['id'] ?? null, 'E grava a versão');
    }

    function testARefusedTypeKeepsTheLaw()
    {
        [$law] = $this->approvedWithANewFile('texto sem formato de lei');

        $this->approveAgain();

        $this->assertSame([$law], array_map(fn ($file) => $file->id, $this->lawsOfTheEvent()));
        $this->assertTrue($this->log->hasErrorThatContains('tipo recusado: text/plain'));
    }

    function testACopyDeletedOnTheEventComesBackOnApprovingAgain()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->approve();
        $this->app->disableAccessControl();
        $this->lawsOfTheEvent()[0]->delete(true);
        $this->app->enableAccessControl();

        $this->approveAgain();

        $this->assertSame('%PDF-1.4 lei municipal', file_get_contents($this->lawsOfTheEvent()[0]->path));
    }

    function testAFailedFirstCopyLeavesNoVersionAndTheNextApprovalCompletes()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $path = $this->app->repo('RegistrationFile')->find($this->upload($this->law, '%PDF-1.4 lei municipal'))->path;
        unlink($path);

        $this->approve();

        $this->assertNull($this->approvedVersion(), 'Sem a versão, a próxima aprovação tenta de novo');
        $this->assertSame([], $this->lawsOfTheEvent(), 'O festejo fica no ar sem a lei até lá');

        file_put_contents($path, '%PDF-1.4 lei municipal');
        $this->approve();

        $this->assertNotNull($this->approvedVersion());
        $this->assertSame('%PDF-1.4 lei municipal', file_get_contents($this->lawsOfTheEvent()[0]->path));
    }

    function testALawKeptAfterAFailureIsPublicWithTheFestivityBackOnTheAir()
    {
        [$law] = $this->approvedWithANewFile('texto sem formato de lei');
        $this->setStatus('setStatusToNotApproved');

        $this->approveAgain();

        $kept = $this->lawsOfTheEvent();
        $this->assertSame([$law], array_map(fn ($file) => $file->id, $kept));
        $this->assertFalse($kept[0]->private, 'Pública, com o festejo no ar');
    }
}
