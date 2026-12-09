<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services\AgentLinks;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityPhotosField;
use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFile;
use MapasCulturais\Exceptions\PermissionDenied;
use MapasCulturais\Exceptions\SaveFileError;
use MapasCulturais\i;

/**
 * A galeria do festejo: as fotos (Services\FestivityPhotosField) só na inscrição de festejo, até o limite, com as
 * miniaturas e o retrato em dia; o vídeo só do YouTube ou do Vimeo.
 */
final class FestivityGallery
{
    const LOCK = "hashtext('mdc.festivityPhotos'), :id";

    static function register(Plugin $plugin): void
    {
        $app = App::i();

        // No envio pela tela, uma foto por vez em cada inscrição: trava, confere o limite e grava antes de soltar; a
        // recusa volta com a mensagem.
        $app->hook('entity(RegistrationFile).upload.filesSave:before', function (RegistrationFile $file) use ($plugin) {
            $locked = self::lock($file);

            if ($error = self::refusal($plugin, $file)) {
                $locked && self::unlock($file);
                throw new SaveFileError($error);
            }
        });

        $app->hook('entity(RegistrationFile).upload.filesSave:after', function (RegistrationFile $file) use ($app) {
            if (self::isGalleryOfARegistration($file)) {
                $app->em->flush();
                self::unlock($file);
            }
        });

        // Em qualquer outro caminho de gravação, a mesma recusa.
        $app->hook('entity(RegistrationFile).insert:before', function () use ($app, $plugin) {
            /** @var RegistrationFile $this */
            if (self::refusal($plugin, $this)) {
                throw new PermissionDenied($app->user, $this, 'create');
            }
        });

        $app->hook('entity(Registration).file(' . FestivityPhotosField::GROUP . ').insert:after', function () {
            /** @var RegistrationFile $this */
            foreach (FestivityPhotosField::TRANSFORMATIONS as $transformation) {
                $this->transform($transformation);
            }
        });

        $app->hook('entity(RegistrationFile).<<insert|remove>>:after', function () {
            /** @var RegistrationFile $this */
            if ($this->group === FestivityPhotosField::GROUP && $this->owner instanceof Registration) {
                FestivityPhotosField::refresh($this->owner);
            }
        });

        // O campo do vídeo aceita só um link do YouTube ou do Vimeo.
        $app->hook('entity(Registration).<<validationErrors|sendValidationErrors>>', function (array &$errors) {
            /** @var Registration $this */
            foreach (FestivityFields::videoFields($this->opportunity) as $field) {
                $url = trim((string) $this->{$field->fieldName});

                if ($url !== '' && (!AgentLinks::isWebAddress($url) || !AgentLinks::isVideo($url))) {
                    $errors[$field->fieldName] = [i::__('Informe um link do YouTube ou do Vimeo.')];
                }
            }
        });
    }

    private static function isGalleryOfARegistration(RegistrationFile $file): bool
    {
        return $file->group === FestivityPhotosField::GROUP && $file->owner instanceof Registration && $file->owner->id;
    }

    // Trava as fotos da inscrição até a gravação; fora da galeria de uma inscrição, não trava.
    private static function lock(RegistrationFile $file): bool
    {
        if (!self::isGalleryOfARegistration($file)) {
            return false;
        }

        App::i()->conn->executeQuery('SELECT pg_advisory_lock(' . self::LOCK . ')', ['id' => $file->owner->id]);

        return true;
    }

    private static function unlock(RegistrationFile $file): void
    {
        App::i()->conn->executeQuery('SELECT pg_advisory_unlock(' . self::LOCK . ')', ['id' => $file->owner->id]);
    }

    // Foto fora da inscrição de festejo ou além do limite; sem recusa, null.
    private static function refusal(Plugin $plugin, RegistrationFile $file): ?string
    {
        if ($file->group !== FestivityPhotosField::GROUP) {
            return null;
        }

        $registration = $file->owner;

        if (!$registration instanceof Registration || !$plugin->programOpportunities()->isFestivityOpportunity($registration->opportunity)) {
            return i::__('As fotos só podem ser enviadas no cadastro do festejo.');
        }

        if (count(FestivityPhotosField::photoIds($registration->id)) >= FestivityPhotosField::MAX) {
            return sprintf(i::__('Envie no máximo %d fotos.'), FestivityPhotosField::MAX);
        }

        return null;
    }
}
