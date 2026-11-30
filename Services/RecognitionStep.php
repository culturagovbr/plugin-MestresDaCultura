<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\i;

/**
 * A etapa de reconhecimento do formulário das mestras: no notório saber, a instituição e a data no lugar da descrição;
 * os comprovantes com títulos próprios, que dão o nome do arquivo enviado. As perguntas são achadas pelas marcas do
 * portfólio e os anexos pela pergunta de que dependem.
 */
class RecognitionStep
{
    const INSTITUTION = 'Qual o nome da Instituição de Ensino Superior que o/a titulou ou certificou com o Notório Saber?';

    const INSTITUTION_NOTE = 'Exemplo: Universidade Federal do Oeste – UFOE ou Instituto Federal do Oeste – IFOE';

    const DATE = 'Informe a data da sua titulação ou certificação.';

    const DATE_NOTE = 'Verifique a data no seu comprovante do Notório Saber.';

    const RECOGNITION_FILE = 'Comprovação reconhecimento';

    const KNOWLEDGE_FILE = 'Comprovação notório saber';

    private const OLD_DESCRIPTION = 'Descrição curta do reconhecimento';

    private const OLD_FILE = 'Anexar documento comprobatório';

    /** @return list<string> o que não foi achado como esperado */
    static function apply(Opportunity $opportunity): array
    {
        $conn = App::i()->conn;
        $rows = $conn->fetchAllAssociativeIndexed(
            'SELECT id, field_type, title, config, conditional_field, display_order, step_id FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        );
        $marked = [];

        foreach ($rows as $id => $row) {
            $config = json_decode((string) $row['config'], true);

            if (is_array($config) && is_string($config[MasterPortfolio::MARK] ?? null)) {
                $marked[$config[MasterPortfolio::MARK]] ??= $id;
            }
        }

        $missing = [];
        $knowledge = $marked['knowledge'] ?? null;
        $dependents = fn (?int $parent) => $parent ? array_keys(array_filter($rows, fn ($row) => $row['conditional_field'] === "field_{$parent}")) : [];
        $institution = $marked['knowledgeText'] ?? (array_values(array_filter($dependents($knowledge), fn ($id) => in_array($rows[$id]['field_type'], ['text', 'textarea'], true)))[0] ?? null);

        if (!$knowledge || !$institution) {
            $missing[] = 'knowledgeInstitution';
        } elseif (trim((string) $rows[$institution]['title']) === self::OLD_DESCRIPTION) {
            $config = json_decode((string) $rows[$institution]['config'], true);
            $conn->executeStatement(
                "UPDATE registration_field_configuration SET field_type = 'text', title = :title, description = :description, config = :config WHERE id = :id",
                [
                    'id' => $institution,
                    'title' => i::__(self::INSTITUTION),
                    'description' => i::__(self::INSTITUTION_NOTE),
                    'config' => json_encode([...(is_array($config) ? $config : []), MasterPortfolio::MARK => 'knowledgeText']),
                ]
            );
        } elseif (trim((string) $rows[$institution]['title']) !== i::__(self::INSTITUTION)) {
            $missing[] = 'knowledgeInstitution';
        }

        if (!in_array('knowledgeInstitution', $missing, true) && !isset($marked['knowledgeDate'])) {
            self::createDate($opportunity, $institution, $rows[$institution]);
        }

        foreach (['recognized' => self::RECOGNITION_FILE, 'knowledge' => self::KNOWLEDGE_FILE] as $key => $title) {
            $files = isset($marked[$key]) ? $conn->fetchAllKeyValue(
                'SELECT id, title FROM registration_file_configuration WHERE opportunity_id = :opportunity AND conditional_field = :parent',
                ['opportunity' => $opportunity->id, 'parent' => "field_{$marked[$key]}"]
            ) : [];

            if (count($files) !== 1) {
                $missing[] = "{$key}File";
                continue;
            }

            $id = array_key_first($files);

            if (trim((string) $files[$id]) === self::OLD_FILE) {
                $conn->executeStatement('UPDATE registration_file_configuration SET title = :title WHERE id = :id', ['id' => $id, 'title' => i::__($title)]);
            } elseif (trim((string) $files[$id]) !== i::__($title)) {
                $missing[] = "{$key}File";
            }
        }

        return $missing;
    }

    /** @return list<string> os grupos dos comprovantes de reconhecimento e de notório saber ("rfc_41") */
    static function proofGroups(Opportunity $opportunity): array
    {
        $parents = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            if (in_array(((array) $field->config)[MasterPortfolio::MARK] ?? null, ['recognized', 'knowledge'], true)) {
                $parents[] = $field->fieldName;
            }
        }

        return array_values(array_map(
            fn ($file) => $file->fileGroupName,
            array_filter($opportunity->registrationFileConfigurations, fn ($file) => in_array($file->conditionalField, $parents, true))
        ));
    }

    // A data logo depois da instituição, com a mesma condição; o que vem depois na etapa desce uma posição.
    private static function createDate(Opportunity $opportunity, int $institution, array $row): void
    {
        $conn = App::i()->conn;
        $order = (int) $row['display_order'] + 1;
        $where = 'opportunity_id = :opportunity AND step_id = :step AND display_order >= :order';
        $params = ['opportunity' => $opportunity->id, 'step' => $row['step_id'], 'order' => $order];
        $conn->executeStatement("UPDATE registration_field_configuration SET display_order = display_order + 1 WHERE {$where}", $params);
        $conn->executeStatement("UPDATE registration_file_configuration SET display_order = display_order + 1 WHERE {$where}", $params);

        $conn->executeStatement(
            "INSERT INTO registration_field_configuration
                (id, opportunity_id, title, description, categories, required, field_type, field_options, max_size, display_order,
                 config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id)
             SELECT nextval('registration_field_configuration_id_seq'), opportunity_id, :title, :description, categories, TRUE, 'date', '[]', NULL, :order,
                 :config, conditional, conditional_field, conditional_value, registration_ranges, proponent_types, step_id
             FROM registration_field_configuration WHERE id = :institution",
            [
                'institution' => $institution,
                'title' => i::__(self::DATE),
                'description' => i::__(self::DATE_NOTE),
                'order' => $order,
                'config' => json_encode([MasterPortfolio::MARK => 'knowledgeDate']),
            ]
        );
    }
}
