<?php

namespace Tests\MDC;

use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPublication;

/**
 * O arquivo de importação dos festejos e os campos dele montados na oportunidade da inscrição de festejo de teste.
 * Requer o FestivityRegistration.
 */
trait FestivityFormFile
{
    private function festivityFormFile(): array
    {
        $path = dirname((new \ReflectionClass(FestivityOpportunity::class))->getFileName(), 2) . '/data/festejos-oportunidade.json';

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Cria na oportunidade de teste os campos do arquivo e depois as condições entre eles, em qualquer ordem do arquivo;
     * nome e "Sobre" já existem.
     *
     * @return array<string, string> chave do evento, tipo próprio do programa (`mdc-…`) ou o marcador `FIELD(..)` do
     *     arquivo => nome do campo
     */
    private function addFieldsFromTheFormFile(): array
    {
        $opportunity = $this->registration()->opportunity;
        $step = $opportunity->registrationSteps[0];
        $existing = ['name' => $this->festivityName, 'longDescription' => $this->about];
        $names = [];
        $fields = [];
        $conditional = [];

        $this->app->disableAccessControl();

        try {
            foreach ($this->festivityFormFile()['phases'][0]['form']['fields'] as $reference => $item) {
                $key = $item['config'][FestivityPublication::EVENT_KEY] ?? null;

                if (isset($existing[$key])) {
                    $names[$reference] = $fields[$key] = $existing[$key];
                    continue;
                }

                $field = new RegistrationFieldConfiguration;
                $field->owner = $opportunity;
                $field->step = $step;
                $field->title = $item['title'];
                $field->required = $item['required'];
                $field->fieldType = $item['fieldType'];
                $field->fieldOptions = $item['fieldOptions'];
                $field->config = $item['config'];

                $field->save(true);
                $names[$reference] = $fields[$key ?? $reference] = $field->fieldName;

                if (str_starts_with($item['fieldType'], 'mdc-')) {
                    $fields[$item['fieldType']] ??= $field->fieldName;
                }

                if ($item['conditional']) {
                    $conditional[] = [$field, $item];
                }
            }

            foreach ($conditional as [$field, $item]) {
                $field->conditional = true;
                $field->conditionalField = $names[$item['conditionalField']];
                $field->conditionalValue = $item['conditionalValue'];
                $field->save(true);
            }
        } finally {
            $this->app->enableAccessControl();
        }

        $this->app->em->clear();
        $this->registration()->opportunity->registerRegistrationMetadata();

        return $fields;
    }
}
