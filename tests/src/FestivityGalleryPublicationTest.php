<?php

namespace Tests\MDC;

use MapasCulturais\Entities\EventFile;
use MDC\Services\FestivityFiles;
use MDC\Services\FestivityPhotosField;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * Na aprovação, as fotos do festejo vão para a galeria do evento, uma cópia por foto; a foto que saiu sai.
 */
class FestivityGalleryPublicationTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UploadsFestivityPhotos;
    use UserDirector;

    private string $photos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
        $this->photos = $this->addFestivityField(FestivityPhotosField::SLUG, visible: true);
    }

    /** @return EventFile[] as fotos da galeria do evento, em ordem de id */
    private function gallery(): array
    {
        return $this->app->repo('EventFile')->findBy(['owner' => $this->event(), 'group' => 'gallery', 'parent' => null], ['id' => 'ASC']);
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
}
