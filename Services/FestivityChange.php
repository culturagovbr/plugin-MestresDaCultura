<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;

/**
 * A alteração do festejo já aprovado, reconhecida pela versão aprovada guardada na inscrição
 * (FestivityPublication::APPROVED) e pelo envio da alteração: as datas do cadastro, da última aprovação e do envio
 * da alteração, e as perguntas e anexos que diferem da versão aprovada.
 */
final class FestivityChange
{
    /**
     * @return ?array{registeredAt: ?string, approvedAt: ?string, sentAt: ?string, changed: list<string>} fora da
     *     alteração ou dos festejos, null
     */
    static function of(Registration $registration): ?array
    {
        if (!$registration->id || !(new ProgramOpportunities)->isFestivityOpportunity($registration->opportunity)
            || !(self::isChange([$registration->id])[$registration->id] ?? false)) {
            return null;
        }

        $stored = App::i()->conn->fetchOne(
            'SELECT value FROM registration_meta WHERE object_id = :id AND key = :key',
            ['id' => $registration->id, 'key' => FestivityPublication::APPROVED]
        );
        $version = $stored === false ? null : json_decode((string) $stored, true);

        if (!is_array($version)) {
            return null;
        }

        $approvedAt = $version['evaluatedAt'] ?? null;

        return [
            'registeredAt' => $registration->sentTimestamp?->format('d/m/Y H:i'),
            'approvedAt' => $approvedAt ? date('d/m/Y H:i', strtotime($approvedAt)) : null,
            'sentAt' => $registration->editSentTimestamp?->format('d/m/Y H:i'),
            'changed' => self::changed($registration, $version),
        ];
    }

    /**
     * @param int[] $registrationIds
     * @return array<int, bool> inscrição => se está em alteração de cadastro aprovado
     */
    static function isChange(array $registrationIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $registrationIds)));

        if (!$ids) {
            return [];
        }

        // Já aprovada uma vez e não parada na primeira aprovação: alteração enviada, aprovada ou devolvida.
        $approved = App::i()->conn->fetchFirstColumn(
            'SELECT m.object_id FROM registration_meta m JOIN registration r ON r.id = m.object_id
                WHERE m.key = :key AND m.object_id IN (:ids) AND NOT (r.status = :approved AND r.edit_sent_timestamp IS NULL)',
            ['key' => FestivityPublication::APPROVED, 'ids' => $ids, 'approved' => Registration::STATUS_APPROVED],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );
        $approved = array_flip(array_map('intval', $approved));

        return array_combine($ids, array_map(fn ($id) => isset($approved[$id]), $ids));
    }

    /**
     * @return list<string> os títulos, na ordem do formulário, das perguntas e anexos que diferem da versão aprovada;
     *     para a comissão, só os liberados a ela (Registration::canSee)
     */
    private static function changed(Registration $registration, array $version): array
    {
        $app = App::i();
        $opportunity = $registration->opportunity;
        $all = $opportunity->canUser('@control');
        $app->disableAccessControl();

        try {
            $items = self::differences($registration, $version);
        } finally {
            $app->enableAccessControl();
        }

        $items = array_filter($items, fn ($item) => $all || $registration->canSee($item[3]));
        usort($items, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($items, 2);
    }

    /** @return list<array{0: ?int, 1: ?int, 2: string, 3: string}> etapa, ordem, título e nome de cada diferença */
    private static function differences(Registration $registration, array $version): array
    {
        $opportunity = $registration->opportunity;
        $registration->registerFieldsMetadata();
        $items = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            if (!$registration->isFieldVisisble($field) || in_array($field->fieldType, FestivityPublication::ENTITY_FIELD_TYPES, true)) {
                continue;
            }

            $approved = $version['answers'][$field->fieldName] ?? null;

            if (self::normalized($registration->{$field->fieldName}) !== self::normalized($approved)) {
                $items[] = [$field->step?->displayOrder, $field->displayOrder, (string) $field->title, $field->fieldName];
            }
        }

        $files = $registration->files;

        foreach ($opportunity->registrationFileConfigurations as $configuration) {
            $group = $configuration->fileGroupName;
            $current = $registration->isFieldVisisble($configuration) ? ($files[$group] ?? null)?->id : null;

            if ((int) $current !== (int) ($version['files'][$group]['id'] ?? 0)) {
                $items[] = [$configuration->step?->displayOrder, $configuration->displayOrder, (string) $configuration->title, $group];
            }
        }

        return $items;
    }

    // A resposta em texto comparável: vazio é vazio, e objeto e lista valem pelo conteúdo.
    private static function normalized(mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        return is_scalar($value) ? trim((string) $value) : (string) json_encode(json_decode((string) json_encode($value), true));
    }
}
