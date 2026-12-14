<?php

namespace Tests\MDC;

use MapasCulturais\Entities\RegistrationFile;
use MDC\Services\FestivityPhotosField;

/**
 * Fotos do festejo na galeria da inscrição de teste. Requer o FestivityRegistration.
 */
trait UploadsFestivityPhotos
{
    private function newPhoto(string $description = ''): RegistrationFile
    {
        $image = new \Imagick;
        $image->newImage(4, 3, 'white');
        $image->setImageFormat('png');
        $path = sys_get_temp_dir() . '/mdc-foto-' . uniqid();
        file_put_contents($path, $image->getImageBlob());
        $file = new RegistrationFile(['error' => UPLOAD_ERR_OK, 'name' => 'foto.png', 'tmp_name' => $path, 'size' => filesize($path)]);
        $file->owner = $this->registration();
        $file->group = FestivityPhotosField::GROUP;
        $file->description = $description;

        return $file;
    }

    private function uploadPhoto(string $description = ''): int
    {
        $file = $this->newPhoto($description);
        $this->app->disableAccessControl();

        try {
            $file->save(true);
        } finally {
            $this->app->enableAccessControl();
        }

        return $file->id;
    }

    // Envia como a rota de upload do core: o gancho de antes, a gravação, o de depois e a gravação no fim.
    private function sendPhotoFromTheScreen(string $description = ''): int
    {
        $file = $this->newPhoto($description);
        $this->app->disableAccessControl();

        try {
            $this->app->applyHook('entity(RegistrationFile).upload.filesSave:before', [$file]);
            $file->save();
            $this->app->applyHook('entity(RegistrationFile).upload.filesSave:after', [$file]);
            $this->app->em->flush();
        } finally {
            $this->app->enableAccessControl();
        }

        return $file->id;
    }

    private function removePhoto(int $id): void
    {
        $file = $this->app->repo('RegistrationFile')->find($id);
        $this->app->disableAccessControl();

        try {
            $file->delete(true);
        } finally {
            $this->app->enableAccessControl();
        }
    }
}
