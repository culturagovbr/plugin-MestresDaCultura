<?php

namespace MDC\Services;

use MapasCulturais\Entities\Opportunity;

/**
 * A etapa de reconhecimento do formulário das mestras: os títulos da instituição e da data do notório saber e os grupos
 * dos comprovantes: os das mestras (reconhecimento, notório saber e premiação sem o ID) e o da lei do festejo, achados
 * pela pergunta de que dependem, e o do responsável pelo festejo, achado pelo título.
 */
class RecognitionStep
{
    const INSTITUTION = 'Qual o nome da Instituição de Ensino Superior que o/a titulou ou certificou com o Notório Saber?';

    const DATE = 'Informe a data da sua titulação ou certificação.';

    const RESPONSIBLE_PROOF = 'Comprovação responsável pelo festejo';

    /** @return list<string> os grupos dos comprovantes ("rfc_41") */
    static function proofGroups(Opportunity $opportunity): array
    {
        $parents = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            $config = (array) $field->config;

            if (in_array($config[MasterPortfolio::MARK] ?? null, ['recognized', 'knowledge'], true)
                || ($config[FestivityPublication::EVENT_KEY] ?? null) === FestivityFields::LAW
                || ($config['mdcRole'] ?? null) === PrizeId::ROLE_NOT_FOUND) {
                $parents[] = $field->fieldName;
            }
        }

        return array_values(array_map(
            fn ($file) => $file->fileGroupName,
            array_filter(
                $opportunity->registrationFileConfigurations,
                fn ($file) => in_array($file->conditionalField, $parents, true) || trim((string) $file->title) === self::RESPONSIBLE_PROOF
            )
        ));
    }
}
