<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;

/**
 * A seção de endereço do formulário das mestras como "Onde você vive", com as perguntas curtas. Cada pergunta é achada
 * pelo tipo e pelo título antigo; a que já tem outro título fica como está.
 */
class AddressQuestions
{
    // chave => [tipo, título antigo, título novo]
    private const RENAMES = [
        'secao' => ['section', 'Endereço', 'Onde você vive'],
        'pais' => ['select', 'Qual País você vive?', 'País'],
        'municipio' => ['municipio', 'Qual Cidade você vive?', 'Estado e cidade'],
        'territorio' => ['select', 'Qual Território você vive?', 'Território'],
    ];

    /** @return list<string> as perguntas não achadas com o título antigo nem já com o novo */
    static function rename(Opportunity $opportunity): array
    {
        $missing = [];

        foreach (self::RENAMES as $key => [$type, $old, $new]) {
            $fields = array_filter($opportunity->registrationFieldConfigurations, fn ($field) => $field->fieldType === $type);
            $titles = array_map(fn ($field) => trim((string) $field->title), $fields);
            $found = array_keys($titles, $old, true);

            if (count($found) !== 1) {
                if (!in_array($new, $titles, true)) {
                    $missing[] = $key;
                }
                continue;
            }

            $field = $fields[$found[0]];
            $field->title = $new;
            App::i()->conn->executeStatement('UPDATE registration_field_configuration SET title = :title WHERE id = :id', ['id' => $field->id, 'title' => $new]);
        }

        return $missing;
    }
}
