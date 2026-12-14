<?php

namespace Tests\MDC;

use MapasCulturais\Entities\EventFile;
use MapasCulturais\Entities\MetaList;
use MDC\Services\AgentLinks;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityFiles;
use MDC\Services\FestivityPhotosField;
use MDC\Services\FestivityVideoField;
use MDC\Services\RegistrationsSpreadsheet;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Na aprovação, as fotos do festejo vão para a galeria do evento, uma cópia por foto, e o vídeo, os links e os vídeos
 * da resposta vão para as listas do evento; o que a publicação criou e saiu da resposta sai, e o que a gestão pôs fica.
 */
class FestivityGalleryPublicationTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UploadsFestivityPhotos;
    use UserDirector;

    private string $photos;
    private string $links;
    private string $video;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->photos = $this->addFestivityField(FestivityPhotosField::SLUG, visible: true);
        $this->video = $this->addFestivityField(FestivityVideoField::SLUG, visible: true, config: ['mdcRole' => FestivityFields::VIDEO_ROLE]);
        $this->links = $this->addFestivityField('links', visible: true, config: ['title' => 'true']);
    }

    /** @return EventFile[] as fotos da galeria do evento, em ordem de id */
    private function gallery(): array
    {
        return $this->app->repo('EventFile')->findBy(['owner' => $this->event(), 'group' => 'gallery', 'parent' => null], ['id' => 'ASC']);
    }

    /** @return array<string, list<string>> grupo => endereços, nas listas de links e de vídeos do evento */
    private function lists(): array
    {
        $rows = $this->app->conn->fetchAllAssociative(
            "SELECT grp, value FROM metalist WHERE object_type = ? AND object_id = ? AND grp IN ('links', 'videos') ORDER BY grp, value",
            [\MapasCulturais\Entities\Event::class, $this->event()->id]
        );
        $lists = ['links' => [], 'videos' => []];

        foreach ($rows as $row) {
            $lists[$row['grp']][] = $row['value'];
        }

        return $lists;
    }

    private function answerLinks(array $items): void
    {
        $registration = $this->registration();
        $registration->{$this->links} = array_map(fn ($url) => ['title' => "Sobre {$url}", 'value' => $url], $items);
        $this->asSystem(fn () => $registration->save(true));
    }

    private function setStatus(string $method): void
    {
        $registration = $this->registration();
        $this->asSystem(fn () => $registration->$method());
    }

    function testTheApprovalCopiesEachPhotoToTheEventGallery()
    {
        $photos = [$this->uploadPhoto('Cortejo na praça'), $this->uploadPhoto()];

        $this->approve();

        $gallery = $this->gallery();
        $this->assertCount(2, $gallery);
        $this->assertSame(['Cortejo na praça', ''], array_map(fn ($file) => (string) $file->description, $gallery), 'Com a legenda da foto');
        $this->assertSame([false, false], array_map(fn ($file) => $file->private, $gallery));
        $this->assertNotSame([], $gallery[0]->getChildren(), 'Com as miniaturas do evento');
        $this->assertSame($photos, array_column($this->approvedVersion()['photos'], 'id'), 'A versão guarda as fotos');
    }

    function testApprovingAgainKeepsTheCopyAndDropsTheRemovedPhoto()
    {
        $kept = $this->uploadPhoto('Fica');
        $removed = $this->uploadPhoto('Sai');
        $this->approve();
        $copies = array_map(fn ($file) => $file->id, $this->gallery());

        $this->removePhoto($removed);
        $this->uploadPhoto('Nova');
        $this->approveAgain();

        $gallery = $this->gallery();
        $this->assertSame(['Fica', 'Nova'], array_map(fn ($file) => (string) $file->description, $gallery));
        $this->assertSame($copies[0], $gallery[0]->id, 'A cópia da foto que ficou é a mesma');
        $this->assertNotNull($this->app->repo('RegistrationFile')->find($kept));
    }

    function testEachCopyKeepsItsOwnName()
    {
        $first = $this->uploadPhoto('Primeira');
        $this->uploadPhoto('Segunda');
        $this->approve();

        $this->removePhoto($first);
        $this->uploadPhoto('Terceira');
        $this->approveAgain();

        $names = array_map(fn ($file) => $file->name, $this->gallery());
        $this->assertCount(2, $names);
        $this->assertSame($names, array_values(array_unique($names)));
    }

    function testAVersionWithoutPhotosLeavesTheCopies()
    {
        $this->uploadPhoto();
        $this->approve();
        $event = $this->event();
        $registration = $this->registration();

        $this->asSystem(fn () => (new FestivityFiles)->publish($registration, $event, []));

        $this->assertCount(1, $this->gallery());
    }

    function testOffTheAirThePhotosArePrivate()
    {
        $this->uploadPhoto();
        $this->approve();

        $this->setStatus('setStatusToNotApproved');
        $this->assertSame([true], array_values(array_unique(array_map(fn ($file) => $file->private, $this->gallery()))));

        $this->setStatus('setStatusToApproved');
        $this->assertSame([false], array_values(array_unique(array_map(fn ($file) => $file->private, $this->gallery()))));
    }

    function testTheLinksAndVideosFollowTheAnswerAndKeepWhatTheManagementAdded()
    {
        $this->answerLinks(['https://www.youtube.com/watch?v=samba', 'https://jornal.example/materia']);
        $this->approve();

        $this->assertSame(['links' => ['https://jornal.example/materia'], 'videos' => ['https://www.youtube.com/watch?v=samba']], $this->lists());

        $event = $this->event();
        $this->asSystem(function () use ($event) {
            $item = new MetaList;
            $item->owner = $event;
            $item->group = 'links';
            $item->title = 'Prefeitura';
            $item->value = 'https://prefeitura.example';
            $item->save(true);
        });

        $this->answerLinks(['https://www.youtube.com/watch?v=samba', 'https://blog.example/festa']);
        $this->approveAgain();

        $this->assertSame(
            ['links' => ['https://blog.example/festa', 'https://prefeitura.example'], 'videos' => ['https://www.youtube.com/watch?v=samba']],
            $this->lists(),
            'A matéria que saiu da resposta sai; o link da gestão fica'
        );
    }

    function testTheVideosGoToTheEventVideos()
    {
        $registration = $this->registration();
        $registration->{$this->video} = [
            ['value' => 'https://vimeo.com/123', 'title' => 'A história da festa'],
            ['value' => 'https://youtu.be/cortejo', 'title' => 'O cortejo'],
        ];
        $this->asSystem(fn () => $registration->save(true));
        $this->answerLinks(['https://jornal.example/materia']);

        $this->approve();

        $this->assertSame(
            ['links' => ['https://jornal.example/materia'], 'videos' => ['https://vimeo.com/123', 'https://youtu.be/cortejo']],
            $this->lists()
        );
        $this->assertSame(['A história da festa', 'O cortejo'], $this->app->conn->fetchFirstColumn(
            "SELECT title FROM metalist WHERE object_type = ? AND object_id = ? AND grp = 'videos' ORDER BY title",
            [\MapasCulturais\Entities\Event::class, $this->event()->id]
        ), 'Cada vídeo vai com o título dado no cadastro');
    }

    function testTheModerationShowsTheVideosAsThumbnailsWithTheTitles()
    {
        $registration = $this->registration();
        $controller = $this->app->controller('embedtools');
        $controller->action = 'registrationview';
        $this->app->view->controller = $controller;
        $result = [$this->video => [
            ['value' => 'https://www.youtube.com/watch?v=historia', 'title' => 'A história da festa'],
            ['value' => 'https://vimeo.com/456', 'title' => 'O cortejo'],
        ]];

        $this->app->applyHookBoundTo($registration, 'entity(Registration).jsonSerialize', [&$result]);

        $this->assertStringContainsString('<img src="https://img.youtube.com/vi/historia/', $result[$this->video]);
        $this->assertStringContainsString('A história da festa', $result[$this->video]);
        $this->assertStringContainsString('<img src="https://vumbnail.com/456.jpg"', $result[$this->video]);
        $this->assertStringContainsString('O cortejo', $result[$this->video]);
    }

    function testTheSpreadsheetListsThePhotosTheVideosAndTheLinks()
    {
        $photo = $this->uploadPhoto('Cortejo');
        $registration = $this->registration();
        $registration->{$this->video} = [
            ['value' => 'https://vimeo.com/123', 'title' => 'A história da festa'],
            ['value' => 'https://youtu.be/cortejo', 'title' => 'O cortejo'],
        ];
        $this->asSystem(fn () => $registration->save(true));
        $this->answerLinks(['https://jornal.example/materia']);
        $this->setStatus('send');
        $file = $this->app->repo('RegistrationFile')->find($photo);
        $select = "number,{$this->photos},{$this->video},{$this->links}";

        $row = $this->asSystem(function () use ($registration, $select) {
            $job = $this->app->enqueueOrReplaceJob(RegistrationsSpreadsheet::JOB, [
                'owner' => $registration->opportunity,
                'authenticatedUser' => $this->app->user,
                'extension' => 'csv',
                'entityClassName' => \MapasCulturais\Entities\Registration::class,
                'query' => ['@select' => $select, '@opportunity' => $registration->opportunity->id],
            ]);
            $type = $this->app->getRegisteredJobType(RegistrationsSpreadsheet::JOB);
            (new \ReflectionProperty($type, 'page'))->setValue($type, 1);

            return array_column($type->getBatch($job), null, 'number')[$registration->number] ?? [];
        });

        $this->assertSame("Cortejo: {$file->url}", $row[$this->photos] ?? null, 'Como a galeria das Mestras e Mestres');
        $this->assertSame('A história da festa: https://vimeo.com/123 | O cortejo: https://youtu.be/cortejo', $row[$this->video] ?? null, 'Como os vídeos das Mestras e Mestres');
        $this->assertSame('Sobre https://jornal.example/materia: https://jornal.example/materia', $row[$this->links] ?? null, 'Como os links das Mestras e Mestres');
    }

    function testEachVideoTakesOnlyYouTubeOrVimeoWithATitle()
    {
        $registration = $this->registration();
        $samba = ['value' => 'https://youtu.be/samba', 'title' => 'Samba'];
        $registration->{$this->video} = [$samba, ['value' => 'https://jornal.example/materia', 'title' => 'Matéria']];

        $this->assertSame(['Informe um link do YouTube ou do Vimeo.'], $registration->getValidationErrors()[$this->video] ?? null, 'Nem no segundo vídeo');

        $registration->{$this->video} = [['value' => 'javascript:alert("youtube")', 'title' => 'Samba']];
        $this->assertSame(['Informe um link do YouTube ou do Vimeo.'], $registration->getValidationErrors()[$this->video] ?? null);

        foreach (['https://exemplo.com/youtube', 'https://youtube.exemplo.com/samba', 'https://exemplo.com/?v=vimeo.com'] as $url) {
            $registration->{$this->video} = [['value' => $url, 'title' => 'Samba']];
            $this->assertSame(['Informe um link do YouTube ou do Vimeo.'], $registration->getValidationErrors()[$this->video] ?? null, $url);
        }

        $registration->{$this->video} = [['value' => 'https://m.youtube.com/watch?v=samba', 'title' => 'Samba'], ['value' => 'https://player.vimeo.com/video/123', 'title' => 'Cortejo']];
        $this->assertArrayNotHasKey($this->video, $registration->getValidationErrors(), 'Subdomínio do YouTube e do Vimeo');

        $registration->{$this->video} = [$samba, ['value' => 'https://vimeo.com/123', 'title' => '']];
        $this->assertSame(['Informe o título do vídeo.'], $registration->getValidationErrors()[$this->video] ?? null);

        $registration->{$this->video} = [$samba, ['value' => 'https://vimeo.com/123', 'title' => 'Cortejo']];
        $this->assertArrayNotHasKey($this->video, $registration->getValidationErrors());
    }

    function testOnlyWebAddressesGoToTheEvent()
    {
        $registration = $this->registration();
        $registration->{$this->video} = [['value' => 'javascript:alert("youtube")', 'title' => 'Samba']];
        $this->asSystem(fn () => $registration->save(true));
        $this->answerLinks(['javascript:alert(1)', 'https://jornal.example/materia']);

        $this->approve();

        $this->assertSame(['links' => ['https://jornal.example/materia'], 'videos' => []], $this->lists());
    }

    function testTheAnswerOfAHiddenFieldStaysOut()
    {
        $question = $this->addFestivityField('select', visible: true, options: ['Sim', 'Não']);
        $hidden = $this->addFestivityField('links', visible: true, condition: [$question, 'Sim'], config: ['title' => 'true']);
        $registration = $this->registration();
        $registration->{$question} = 'Não';
        $registration->{$hidden} = [['title' => 'Escondido', 'value' => 'https://escondido.example']];
        $this->asSystem(fn () => $registration->save(true));
        $this->answerLinks(['https://jornal.example/materia']);

        $this->approve();

        $this->assertSame(['links' => ['https://jornal.example/materia'], 'videos' => []], $this->lists());
    }

    function testALinkChangedByTheManagementStaysOnANewApproval()
    {
        $this->answerLinks(['https://jornal.example/materia']);
        $this->approve();
        $this->app->conn->executeStatement(
            "UPDATE metalist SET title = 'Matéria do jornal' WHERE object_type = ? AND object_id = ? AND grp = 'links'",
            [\MapasCulturais\Entities\Event::class, $this->event()->id]
        );
        $this->app->em->clear();

        $this->answerLinks(['https://blog.example/festa']);
        $this->approveAgain();

        $this->assertSame(['links' => ['https://blog.example/festa', 'https://jornal.example/materia'], 'videos' => []], $this->lists());
    }

    function testEachCreatedLinkIsStoredRightAway()
    {
        $this->approve();
        $event = $this->event();
        $stored = [];

        $this->asSystem(function () use ($event, &$stored) {
            AgentLinks::sync(
                $event,
                [['title' => 'Um', 'value' => 'https://um.example'], ['title' => 'Dois', 'value' => 'https://dois.example']],
                [],
                function (array $mine) use (&$stored) {
                    $stored[] = array_column($mine, 'value');
                }
            );
        });

        $this->assertSame([[], ['https://um.example'], ['https://um.example', 'https://dois.example']], $stored);
    }
}
