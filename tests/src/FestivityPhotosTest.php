<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Exceptions\PermissionDenied;
use MapasCulturais\Exceptions\SaveFileError;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPhotosField;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * As fotos do festejo: a galeria da própria inscrição, privada com as miniaturas, até o limite, só no festejo, com a
 * resposta tirada da galeria e trocada na correção só com o campo de fotos reaberto.
 */
class FestivityPhotosTest extends TestCase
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

    private function answer(): mixed
    {
        $value = $this->meta('registration_meta', $this->registrationId, $this->photos);

        return $value === false ? null : json_decode($value, true);
    }

    private function assertRefused(callable $write, string $message): void
    {
        try {
            $write();
        } catch (PermissionDenied) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($message);
    }

    function testThePhotosArePrivateWithTheThumbnailsAndAnswerTheField()
    {
        $first = $this->uploadPhoto();
        $second = $this->uploadPhoto();

        $this->assertSame([$first, $second], $this->answer());
        $files = $this->app->conn->fetchAllKeyValue(
            'SELECT grp, bool_and(private) FROM file WHERE object_type = ? AND object_id = ? GROUP BY grp',
            [Registration::class, $this->registrationId]
        );
        $this->assertEquals(['gallery' => true, 'img:galleryThumb' => true, 'img:galleryFull' => true], $files);

        $this->removePhoto($first);

        $this->assertSame([$second], $this->answer(), 'A foto removida sai da resposta');
    }

    function testTheAnswerComesFromTheGallery()
    {
        $photo = $this->uploadPhoto();
        $other = $this->uploadPhoto();
        $this->app->conn->executeStatement('UPDATE file SET object_id = 1 WHERE id = ?', [$other]);

        $this->fill($this->photos, json_encode([$other, 999999]));

        $this->assertSame([$photo], $this->answer());
        $this->assertStringContainsString('<img', FestivityPhotosField::toHtml($this->answer(), $this->registration()));
        $this->assertSame([], FestivityPhotosField::photos([$other], $this->registration()), 'Foto de outra inscrição não aparece');
        $this->assertSame('', FestivityPhotosField::toHtml([$photo]), 'Sem a inscrição, nenhuma foto');
    }

    function testTheEleventhPhotoIsRefused()
    {
        for ($i = 0; $i < FestivityPhotosField::MAX; $i++) {
            $this->uploadPhoto();
        }

        $this->assertRefused(fn () => $this->uploadPhoto(), 'A 11ª foto é recusada');
        $this->assertCount(FestivityPhotosField::MAX, FestivityPhotosField::photoIds($this->registrationId));
    }

    function testTheScreenSendsOnePhotoAtATimeAndRefusesTheEleventhWithTheMessage()
    {
        $held = fn () => (int) $this->app->conn->fetchOne(
            "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND granted"
        );

        for ($i = 0; $i < FestivityPhotosField::MAX; $i++) {
            $this->sendPhotoFromTheScreen();
        }

        $this->assertSame(0, $held(), 'Cada envio solta a trava');

        try {
            $this->sendPhotoFromTheScreen();
            $this->fail('A 11ª foto passou');
        } catch (SaveFileError $error) {
            $this->assertSame('Envie no máximo 10 fotos.', $error->getMessage());
        }

        $this->assertSame(0, $held(), 'A recusa solta a trava');
        $this->assertCount(FestivityPhotosField::MAX, FestivityPhotosField::photoIds($this->registrationId));
    }

    function testAPhotoOutsideTheFestivityIsRefused()
    {
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $this->masters;

        $this->assertRefused(fn () => $this->uploadPhoto(), 'Fora do festejo, a foto é recusada');
    }

    function testOnlyTheReopenedPhotosChange()
    {
        $this->fill($this->document, '123');
        $photo = $this->uploadPhoto();
        $this->moderate([$this->document => 'valid', $this->name => 'invalid']);
        $owner = $this->registration()->owner->user->id;
        $this->login($this->app->repo('User')->find($owner));
        $file = $this->app->repo('RegistrationFile')->find($photo);

        $this->assertTrue($file->owner->canUser('modify'), 'A correção está aberta');
        $this->assertFalse($file->canUser('remove'), 'A foto fora da correção não sai');
        $this->assertRefused(fn () => $this->newPhoto()->save(true), 'Nem entra outra');

        $this->app->conn->executeStatement('UPDATE registration SET editable_fields = ? WHERE id = ?', [json_encode([$this->photos]), $this->registrationId]);
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($owner));
        $file = $this->app->repo('RegistrationFile')->find($photo);
        $file->owner->canUser('modify');

        $this->assertTrue($file->canUser('remove'), 'Com as fotos reabertas, a foto sai');
        $new = $this->newPhoto();
        $new->save(true);
        $this->assertSame([$photo, $new->id], $this->answer(), 'E entra outra');
    }
}
