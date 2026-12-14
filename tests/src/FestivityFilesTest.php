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
use MDC\Services\ApprovedUpdate;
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

    // Um anexo, condicional ao "Sim" da pergunta da lei ou sem condição; devolve o grupo do anexo.
    private function addAttachment(string $title, bool $conditional = true): string
    {
        $opportunity = $this->registration()->opportunity;
        $attachment = new RegistrationFileConfiguration;
        $attachment->owner = $opportunity;
        $attachment->step = $opportunity->registrationSteps[0];
        $attachment->title = $title;
        $attachment->conditional = $conditional;

        if ($conditional) {
            $attachment->conditionalField = $this->question;
            $attachment->conditionalValue = 'Sim';
        }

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
        $this->setStatus('setStatusToInvalid');

        $this->approveAgain();

        $kept = $this->lawsOfTheEvent();
        $this->assertSame([$law], array_map(fn ($file) => $file->id, $kept));
        $this->assertFalse($kept[0]->private, 'Pública, com o festejo no ar');
    }

    // Um JPEG como o de um celular: deitado, com a orientação girada e a latitude do GPS no EXIF.
    private function photoFromAPhone(int $width, int $height): string
    {
        $image = new \Imagick;
        $image->newImage($width, $height, 'red');
        $image->setImageFormat('jpeg');
        $jpeg = $image->getImageBlob();
        $ifd = pack('v', 2) . pack('vvVvv', 0x0112, 3, 1, 6, 0) . pack('vvVV', 0x8825, 4, 1, 38) . pack('V', 0);
        $gps = pack('v', 1) . pack('vvVa4', 0x0001, 2, 2, "S\0\0\0") . pack('V', 0);
        $tiff = "II*\0" . pack('V', 8) . $ifd . $gps;

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff . substr($jpeg, 2);
    }

    /** @return list<string> os três anexos de portfólio, marcados para os arquivos para baixar do evento */
    private function addPortfolio(): array
    {
        $this->createFestivityRegistration();
        $portfolio = array_map(fn ($n) => $this->addAttachment("Portfólio {$n}", conditional: false), [1, 2, 3]);
        $this->mark(array_fill_keys($portfolio, 'downloads'));

        return $portfolio;
    }

    /** @return EventFile[] os arquivos do grupo dado no evento, em ordem de id */
    private function filesOfTheEvent(string $group): array
    {
        return $this->app->repo('EventFile')->findBy(['owner' => $this->event(), 'group' => $group], ['id' => 'ASC']);
    }

    function testThePhotoIsRewrittenUprightWithoutMetadataAndLimited()
    {
        $this->createFestivityRegistration();
        $photo = $this->addAttachment('Foto do festejo', conditional: false);
        $this->mark([$photo => 'avatar']);
        $this->upload($photo, $this->photoFromAPhone(3000, 1000), 'foto.jpg');

        $this->approve();
        $copied = new \Imagick($this->filesOfTheEvent('avatar')[0]->path);

        $this->assertSame([667, 2000], [$copied->getImageWidth(), $copied->getImageHeight()], 'De pé e com no máximo 2000 px');
        $this->assertContains($copied->getImageOrientation(), [\Imagick::ORIENTATION_UNDEFINED, \Imagick::ORIENTATION_TOPLEFT]);
        $this->assertSame([], $copied->getImageProperties('exif:*'), 'Sem os metadados da câmera');
    }

    function testThePhotoAndItsThumbnailsArePrivateOffTheAir()
    {
        $this->createFestivityRegistration();
        $photo = $this->addAttachment('Foto do festejo', conditional: false);
        $this->mark([$photo => 'avatar']);
        $this->upload($photo, base64_decode(self::PNG), 'foto.png');
        $this->approve();
        $files = fn () => [$this->filesOfTheEvent('avatar')[0], ...$this->filesOfTheEvent('avatar')[0]->getChildren()];

        $this->assertNotSame([], $this->filesOfTheEvent('avatar')[0]->getChildren(), 'Com as miniaturas');
        $this->setStatus('setStatusToNotApproved');
        $this->assertSame([true], array_values(array_unique(array_map(fn ($file) => $file->private, $files()))), 'Fora do ar, tudo privado');
        $this->assertSame([true], array_values(array_unique(array_map(fn ($file) => file_exists($file->path), $files()))), 'Na pasta privada');
        $this->setStatus('setStatusToApproved');
        $this->assertSame([false], array_values(array_unique(array_map(fn ($file) => $file->private, $files()))), 'De volta, tudo público');
    }

    function testThreePortfolioFilesLiveTogetherAndOnlyTheChangedOneIsReplaced()
    {
        $portfolio = $this->addPortfolio();
        foreach ($portfolio as $n => $attachment) {
            $this->upload($attachment, "%PDF-1.4 portfólio {$n}");
        }
        $this->approve();
        $before = $this->filesOfTheEvent('downloads');

        $this->assertSame(['Portfólio 1', 'Portfólio 2', 'Portfólio 3'], array_map(fn ($file) => $file->description, $before), 'Com o título do anexo');
        foreach ($before as $n => $file) {
            $this->assertMatchesRegularExpression('/^portfolio-do-festejo-' . ($n + 1) . '(-\\d+)?\\.pdf$/', $file->name);
        }

        $this->upload($portfolio[1], '%PDF-1.4 portfólio novo');
        $this->approveAgain();
        $after = $this->filesOfTheEvent('downloads');

        $this->assertCount(3, $after);
        $this->assertSame([$before[0]->id, $before[2]->id], [$after[0]->id, $after[1]->id], 'Os outros ficam');
        $this->assertSame('%PDF-1.4 portfólio novo', file_get_contents($after[2]->path));
    }

    // Desmarcado o primeiro, a cópia nova do terceiro leva o número da cópia mantida do segundo.
    function testAPortfolioReplacedAfterGoingOffTheAirKeepsEveryFile()
    {
        $portfolio = $this->addPortfolio();
        foreach ($portfolio as $n => $attachment) {
            $this->upload($attachment, "%PDF-1.4 portfólio {$n}");
        }
        $this->approve();
        $this->setStatus('setStatusToInvalid');

        $this->mark(array_fill_keys([$portfolio[1], $portfolio[2]], 'downloads'));
        $this->upload($portfolio[2], '%PDF-1.4 portfólio novo');
        $this->approveAgain();
        $files = $this->filesOfTheEvent('downloads');
        $contents = array_map(fn ($file) => file_get_contents($file->path), $files);
        sort($contents);

        $this->assertSame(['%PDF-1.4 portfólio 1', '%PDF-1.4 portfólio novo'], $contents);
        $this->assertSame([false, false], array_map(fn ($file) => $file->private, $files));
    }

    function testARetryAfterAFailedRemovalNeitherDuplicatesNorOrphansTheCopy()
    {
        $portfolio = $this->addPortfolio();
        foreach ($portfolio as $n => $attachment) {
            $this->upload($attachment, "%PDF-1.4 portfólio {$n}");
        }
        $this->approve();
        $this->upload($portfolio[1], '%PDF-1.4 portfólio novo');

        $armed = true;
        $this->app->hook('entity(EventFile).remove:before', function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('falha simulada');
            }
        });

        try {
            $this->approveAgain();
        } finally {
            $armed = false;
        }

        $this->assertSame('arquivos', FestivityPublication::stateOf($this->registrationId)['passo'] ?? null);
        $origins = (array) json_decode((string) $this->meta('event_meta', $this->event()->id, FestivityFiles::COPIES), true);
        $this->assertContains($this->app->repo('RegistrationFile')->findOneBy(['owner' => $this->registration(), 'group' => $portfolio[1]], ['id' => 'DESC'])->id, array_column($origins, 'file'), 'A origem da cópia nova já está gravada');

        $this->approveWithoutEvaluation();
        $contents = array_map(fn ($file) => file_get_contents($file->path), $this->filesOfTheEvent('downloads'));
        sort($contents);

        $this->assertSame(['%PDF-1.4 portfólio 0', '%PDF-1.4 portfólio 2', '%PDF-1.4 portfólio novo'], $contents, 'Três arquivos, sem duplicar a cópia nova');
        $this->assertSame('publicada', FestivityPublication::stateOf($this->registrationId)['situacao'] ?? null);
    }

    function testAFileUploadedToThePortfolioOfTheEventStays()
    {
        $portfolio = $this->addPortfolio();
        $this->upload($portfolio[0], '%PDF-1.4 portfólio');
        $this->approve();
        $path = sys_get_temp_dir() . '/mdc-portfolio-' . uniqid();
        file_put_contents($path, '%PDF-1.4 do superadmin');
        $direct = new EventFile(['error' => UPLOAD_ERR_OK, 'name' => 'programa.pdf', 'tmp_name' => $path, 'size' => 22]);
        $direct->owner = $this->event();
        $direct->group = 'downloads';
        $this->app->disableAccessControl();
        $direct->save(true);
        $this->app->enableAccessControl();

        $this->upload($portfolio[0], '%PDF-1.4 portfólio novo');
        $this->approveAgain();

        $this->assertContains($direct->id, array_map(fn ($file) => $file->id, $this->filesOfTheEvent('downloads')));
    }

    function testAtMostThreePortfolioAttachmentsAndOnePhotoAreMarked()
    {
        $portfolio = $this->addPortfolio();
        $fourth = $this->addAttachment('Portfólio 4', conditional: false);
        $photos = [$this->addAttachment('Foto 1', conditional: false), $this->addAttachment('Foto 2', conditional: false)];
        $this->mark(array_fill_keys([...$portfolio, $fourth], 'downloads') + array_fill_keys($photos, 'avatar'));

        $this->assertSame(
            array_fill_keys($portfolio, 'downloads') + [$photos[0] => 'avatar'],
            FestivityFiles::marked($this->registration()->opportunity)
        );
    }

    private function addPhoto(): string
    {
        $this->createFestivityRegistration();
        $photo = $this->addAttachment('Foto do festejo', conditional: false);
        $this->mark([$photo => FestivityFiles::PHOTO_GROUP]);

        return $photo;
    }

    function testReplacingThePhotoLeavesOnePhotoWithItsThumbnailsAndRemovingItTakesItOff()
    {
        $photo = $this->addPhoto();
        $this->upload($photo, base64_decode(self::PNG), 'foto.png');
        $this->approve();
        $first = $this->filesOfTheEvent(FestivityFiles::PHOTO_GROUP)[0];

        $this->upload($photo, $this->photoFromAPhone(300, 100), 'foto.jpg');
        $this->approveAgain();
        $photos = $this->filesOfTheEvent(FestivityFiles::PHOTO_GROUP);

        $this->assertCount(1, $photos);
        $this->assertNotSame($first->id, $photos[0]->id);
        $this->assertSame('image/jpeg', $photos[0]->mimeType);
        $this->assertMatchesRegularExpression('/^foto-do-festejo(-\\d+)?\\.jpg$/', $photos[0]->name);
        $this->assertNull($this->app->repo('EventFile')->find($first->id), 'A foto anterior sai');

        $this->app->disableAccessControl();
        foreach ($this->app->repo('RegistrationFile')->findBy(['owner' => $this->registration(), 'group' => $photo]) as $file) {
            $file->delete(true);
        }
        $this->app->enableAccessControl();
        $this->approveAgain();

        $this->assertSame([], $this->filesOfTheEvent(FestivityFiles::PHOTO_GROUP), 'Sem a foto na inscrição, sai do evento');
    }

    function testAPngPhotoKeepsItsTransparency()
    {
        $photo = $this->addPhoto();
        $image = new \Imagick;
        $image->newImage(40, 40, 'transparent');
        $image->setImageFormat('png');
        $this->upload($photo, $image->getImageBlob(), 'foto.png');

        $this->approve();
        $copied = new \Imagick($this->filesOfTheEvent(FestivityFiles::PHOTO_GROUP)[0]->path);

        $this->assertSame('PNG', $copied->getImageFormat());
        $this->assertTrue((bool) $copied->getImageAlphaChannel(), 'Com a transparência');
    }

    function testRemarkingTheAttachmentToAnotherGroupMovesTheCopy()
    {
        $photo = $this->addPhoto();
        $this->mark([$photo => 'downloads']);
        $this->upload($photo, base64_decode(self::PNG), 'foto.png');
        $this->approve();

        $this->mark([$photo => FestivityFiles::PHOTO_GROUP]);
        $this->approveAgain();

        $this->assertSame([], $this->filesOfTheEvent('downloads'));
        $this->assertCount(1, $this->filesOfTheEvent(FestivityFiles::PHOTO_GROUP));
    }

    function testAFailedAttachmentDoesNotStopTheOthers()
    {
        $portfolio = $this->addPortfolio();
        $this->upload($portfolio[0], 'texto sem formato de portfólio');
        $this->upload($portfolio[1], '%PDF-1.4 portfólio');

        $this->approve();

        $this->assertSame(['%PDF-1.4 portfólio'], array_map(fn ($file) => file_get_contents($file->path), $this->filesOfTheEvent('downloads')));
        $this->assertTrue($this->log->hasErrorThatContains('tipo recusado: text/plain'));
        $this->assertNull($this->approvedVersion(), 'A versão fica para a próxima aprovação');
    }

    function testAnOversizedPhotoIsRefusedBeforeBeingRead()
    {
        $photo = $this->addPhoto();
        $image = new \Imagick;
        $image->newImage(13000, 10, 'red');
        $image->setImageFormat('png');
        $this->upload($photo, $image->getImageBlob(), 'foto.png');

        $this->approve();

        $this->assertSame([], $this->filesOfTheEvent(FestivityFiles::PHOTO_GROUP));
        $this->assertTrue($this->log->hasErrorThatContains('a imagem tem 13000x10 pixels'));
    }

    // Na atualização aberta, o dono troca o anexo; o evento só recebe o novo com o "ok".
    function testAFileReplacedInTheUpdateReachesTheEventOnlyWhenApproved()
    {
        $this->addLaw();
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->fill($this->question, 'Sim');
        $first = $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->releaseToCommittee($this->law);
        $this->approve();
        $owner = $this->registration()->owner->user;
        $this->login($this->app->repo('User')->find($owner->id));
        $this->assertFalse($this->app->repo('RegistrationFile')->find($first)->canUser('remove'), 'Fechado, o dono não troca');

        $this->assertTrue(ApprovedUpdate::open($this->registration()));
        $this->login($this->app->repo('User')->find($owner->id));
        $copy = (int) $this->app->conn->fetchOne('SELECT id FROM file WHERE object_id = ? AND grp = ? AND parent_id IS NULL', [$this->registrationId, $this->law]);
        $file = $this->app->repo('RegistrationFile')->find($copy);
        $this->assertTrue($file->owner->canUser('sendEditableFields'));
        $file->owner->canUser('modify');
        $this->assertTrue($file->canUser('remove'), 'Aberto, o dono troca');
        $second = $this->upload($this->law, '%PDF-1.4 lei nova');
        $this->assertSame(200, $this->resendAs($owner));
        $this->assertStringContainsString('lei municipal', file_get_contents($this->lawsOfTheEvent()[0]->path), 'Até o ok, a aprovada');

        $this->approveAgain();

        $this->assertNotSame($first, $second);
        $this->assertStringContainsString('lei nova', file_get_contents($this->lawsOfTheEvent()[0]->path));
        $this->assertCount(1, $this->lawsOfTheEvent());
    }

    // Ao abrir a alteração, o anexo e a foto aprovados ficam guardados com o mesmo id e a pessoa edita cópias idênticas.
    function testOpeningTheUpdateKeepsTheApprovedFilesAndGivesIdenticalPrivateCopies()
    {
        $this->addLaw();
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->fill($this->question, 'Sim');
        $law = $this->upload($this->law, '%PDF-1.4 lei municipal');
        $photo = $this->upload(\MDC\Services\FestivityPhotosField::GROUP, base64_decode(self::PNG), 'foto.png');
        $this->releaseToCommittee($this->law);
        $this->approve();
        $answers = $this->app->conn->fetchAllKeyValue("SELECT key, value FROM registration_meta WHERE object_id = ? AND key LIKE 'field_%'", [$this->registrationId]);
        $owner = $this->registration()->owner->user;

        $this->assertTrue(ApprovedUpdate::open($this->registration()));

        $file = fn (int $id) => $this->app->conn->fetchAssociative('SELECT grp, md5, private FROM file WHERE id = ?', [$id]);
        $copy = fn (string $group) => $this->app->conn->fetchAssociative('SELECT id, md5, private FROM file WHERE object_id = ? AND grp = ? AND parent_id IS NULL', [$this->registrationId, $group]);

        foreach ([$law => $this->law, $photo => \MDC\Services\FestivityPhotosField::GROUP] as $id => $group) {
            $this->assertSame(\MDC\Services\ApprovedUpdateCopy::keptGroup($group), $file($id)['grp'], "O original de {$group} fica guardado com o mesmo id");
            $this->assertNotSame($id, $copy($group)['id']);
            $this->assertSame($file($id)['md5'], $copy($group)['md5'], 'A cópia é idêntica');
            $this->assertTrue((bool) $copy($group)['private'], 'E privada');
        }

        $kept = json_decode((string) $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, \MDC\Services\ApprovedUpdateCopy::META]), true);
        $this->assertSame([$this->law => [$law], \MDC\Services\FestivityPhotosField::GROUP => [$photo]], $kept['arquivos']);
        $this->assertEquals($answers, array_intersect_key(array_filter($kept['respostas'], 'is_string'), $answers), 'As respostas guardadas como estavam');

        $this->login($this->app->repo('User')->find($owner->id));
        $this->assertFalse($this->app->repo('RegistrationFile')->find($law)->canUser('remove'), 'O guardado não sai');

        $this->assertSame(200, $this->resendAs($owner));
        $this->assertSame([], \MDC\Services\ApprovedChange::of($this->registration())['changed'] ?? null, 'Sem mexer, nada aparece como alterado');
    }

    // O "não ok" devolve o anexo e as fotos aprovados como estavam; o "ok" apaga os guardados.
    function testARefusedUpdateGivesBackTheApprovedFilesAndAnApprovedOneDiscardsTheKept()
    {
        $this->addLaw();
        $this->fill($this->document, '123');
        $this->fill($this->name, 'Celina');
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->upload(\MDC\Services\FestivityPhotosField::GROUP, base64_decode(self::PNG), 'foto.png');
        $this->releaseToCommittee($this->law);
        $this->approve();
        $files = fn () => $this->app->conn->fetchAllAssociative('SELECT id, grp, md5, private, parent_id FROM file WHERE object_type = ? AND object_id = ? ORDER BY id', [\MapasCulturais\Entities\Registration::class, $this->registrationId]);
        $before = $files();
        $answers = fn () => $this->app->conn->fetchAllKeyValue("SELECT key, value FROM registration_meta WHERE object_id = ? AND key LIKE 'field_%' ORDER BY key", [$this->registrationId]);
        $approvedAnswers = $answers();
        $owner = $this->registration()->owner->user;

        $this->assertTrue(ApprovedUpdate::open($this->registration()));
        $this->upload($this->law, '%PDF-1.4 lei nova');
        $this->upload(\MDC\Services\FestivityPhotosField::GROUP, base64_decode(self::PNG), 'outra.png');
        $this->fill($this->name, 'Celina de Iansã');
        $this->assertSame(200, $this->resendAs($owner));
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);

        $this->assertEquals($before, $files(), 'Os arquivos voltam com o mesmo id, grupo, conteúdo e privacidade');
        $this->assertEquals($approvedAnswers, $answers(), 'As respostas voltam');
        foreach ($before as $file) {
            $this->assertFileExists($this->app->repo('RegistrationFile')->find($file['id'])->path, 'E seguem no disco');
        }
        $this->assertStringContainsString('lei municipal', file_get_contents($this->lawsOfTheEvent()[0]->path), 'O evento segue com a aprovada');

        $this->assertTrue(ApprovedUpdate::open($this->registration()));
        $kept = (int) $this->app->conn->fetchOne('SELECT id FROM file WHERE object_id = ? AND grp = ?', [$this->registrationId, \MDC\Services\ApprovedUpdateCopy::keptGroup($this->law)]);
        $keptPath = $this->app->repo('RegistrationFile')->find($kept)->path;
        $this->assertSame(200, $this->resendAs($owner));
        $this->approveAgain();

        $this->assertSame(0, (int) $this->app->conn->fetchOne("SELECT count(*) FROM file WHERE object_id = ? AND grp LIKE 'mdc-guardado:%'", [$this->registrationId]), 'O ok apaga os guardados');
        $this->assertFileDoesNotExist($keptPath, 'Também no disco');
        $this->assertFalse($this->app->conn->fetchOne('SELECT 1 FROM registration_meta WHERE object_id = ? AND key = ?', [$this->registrationId, \MDC\Services\ApprovedUpdateCopy::META]));
    }

    function testTheTrashHidesTheCopiedFiles()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->approve();
        $event = $this->event()->id;
        $registration = $this->registration();
        $this->asSystem(fn () => $registration->delete(true));

        $this->assertSame([true], array_map('boolval', $this->app->conn->fetchFirstColumn("SELECT private FROM file WHERE object_type = ? AND object_id = ? AND grp = ?", [\MapasCulturais\Entities\Event::class, $event, FestivityFields::LAW_FILE])));
    }

    function testOnlyTheReopenedAttachmentIsReplaced()
    {
        $this->addLaw();
        $this->fill($this->document, '123');
        $this->fill($this->question, 'Sim');
        $law = $this->upload($this->law, '%PDF-1.4 lei municipal');
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $owner = $this->registration()->owner->user->id;
        $this->login($this->app->repo('User')->find($owner));
        $file = $this->app->repo('RegistrationFile')->find($law);
        $new = new RegistrationFile(['error' => UPLOAD_ERR_OK, 'name' => 'lei.pdf', 'tmp_name' => __FILE__, 'size' => 1]);
        $new->owner = $file->owner;
        $new->group = $this->law;

        $this->assertTrue($file->owner->canUser('modify'), 'A correção está aberta');
        $this->assertFalse($file->canUser('remove'), 'O anexo ok não sai');
        $this->assertThrows403(fn () => $new->save(true), 'Nem é trocado');
        $file->owner->editableFields = ['rfc_x'];
        $file->group = 'rfc_x';
        $this->assertFalse($file->canUser('modify'), 'Nem vai para o grupo reaberto');

        $this->app->conn->executeStatement('UPDATE registration SET editable_fields = ? WHERE id = ?', [json_encode([$this->law]), $this->registrationId]);
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($owner));
        $file = $this->app->repo('RegistrationFile')->find($law);
        $file->owner->canUser('modify');
        $this->assertTrue($file->canUser('remove'), 'O reaberto sai');
    }

    private function assertThrows403(callable $write, string $message): void
    {
        try {
            $write();
        } catch (\MapasCulturais\Exceptions\PermissionDenied) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($message);
    }

    function testAnImageInAnyGroupLosesTheCameraData()
    {
        $this->addLaw();
        $this->fill($this->question, 'Sim');
        $image = new \Imagick;
        $image->newImage(20, 20, 'white');
        $image->setImageFormat('jpeg');
        $image->commentImage('GPS -12.6181 -38.9558');
        $this->upload($this->law, $image->getImageBlob(), 'lei.jpg');

        $this->approve();

        $copied = $this->lawsOfTheEvent();
        $this->assertCount(1, $copied);
        $this->assertStringContainsString('GPS', $image->getImageBlob(), 'A original tem o dado');
        $this->assertStringNotContainsString('GPS', file_get_contents($copied[0]->path));
    }
}
