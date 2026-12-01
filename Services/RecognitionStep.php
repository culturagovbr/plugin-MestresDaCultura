<?php

namespace MDC\Services;

use MapasCulturais\Entities\Opportunity;

/**
 * A etapa de reconhecimento do formulário das mestras: os títulos da instituição e da data do notório saber e os grupos
 * dos comprovantes, das mestras e da lei do festejo, achados pela pergunta de que dependem.
 */
class RecognitionStep
{
    const INSTITUTION = 'Qual o nome da Instituição de Ensino Superior que o/a titulou ou certificou com o Notório Saber?';

    const DATE = 'Informe a data da sua titulação ou certificação.';

    /** @return list<string> os grupos dos comprovantes de reconhecimento, de notório saber e da lei do festejo ("rfc_41") */
    static function proofGroups(Opportunity $opportunity): array
    {
        $parents = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            $config = (array) $field->config;

            if (in_array($config[MasterPortfolio::MARK] ?? null, ['recognized', 'knowledge'], true)
                || ($config[FestivityPublication::EVENT_KEY] ?? null) === FestivityFields::LAW) {
                $parents[] = $field->fieldName;
            }
        }

        return array_values(array_map(
            fn ($file) => $file->fileGroupName,
            array_filter($opportunity->registrationFileConfigurations, fn ($file) => in_array($file->conditionalField, $parents, true))
        ));
    }
}
