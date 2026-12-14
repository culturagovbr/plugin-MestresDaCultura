<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;

/**
 * A alteração do cadastro já aprovado (festejo ou mestra), reconhecida pela versão aprovada guardada na inscrição
 * (ApprovedVersion) e pelo envio da alteração: as datas do cadastro, da última aprovação e do envio
 * da alteração, e as perguntas e anexos que diferem da versão aprovada.
 */
final class ApprovedChange
{
    /**
     * @return ?array{registeredAt: ?string, approvedAt: ?string, sentAt: ?string, changed: list<string>} fora da
     *     alteração ou do programa, null
     */
    static function of(Registration $registration): ?array
    {
        if (!$registration->id || !(new ProgramOpportunities)->includes($registration)
            || !(self::isChange([$registration->id])[$registration->id] ?? false)) {
            return null;
        }

        $version = ApprovedVersion::read($registration->id, ApprovedVersion::keyOf($registration));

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

        // Com a marca de uma alteração enviada, aprovada ou reprovada.
        $marks = ApprovedUpdate::marksOf($ids);
        $sent = [ApprovedUpdate::MARK_SENT, ApprovedUpdate::MARK_APPROVED, ApprovedUpdate::MARK_REFUSED];

        return array_combine($ids, array_map(fn ($id) => in_array($marks[$id]['situacao'] ?? null, $sent, true), $ids));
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
            if (!$registration->isFieldVisisble($field) || in_array($field->fieldType, ApprovedVersion::ENTITY_FIELD_TYPES, true)) {
                continue;
            }

            $approved = $version['answers'][$field->fieldName] ?? null;
            $current = $registration->{$field->fieldName};

            // Compara as fotos pelo conteúdo.
            if ($field->fieldType === FestivityPhotosField::SLUG) {
                [$current, $approved] = [self::contents((array) $current), self::contents((array) $approved)];
            }

            if (self::normalized($current) !== self::normalized($approved)) {
                $items[] = [$field->step?->displayOrder, $field->displayOrder, (string) $field->title, $field->fieldName];
            }
        }

        $files = $registration->files;

        foreach ($opportunity->registrationFileConfigurations as $configuration) {
            $group = $configuration->fileGroupName;
            $current = $registration->isFieldVisisble($configuration) ? ($files[$group] ?? null)?->id : null;

            // Compara o anexo pelo conteúdo.
            if (self::contents([$current]) !== self::contents([$version['files'][$group]['id'] ?? null])) {
                $items[] = [$configuration->step?->displayOrder, $configuration->displayOrder, (string) $configuration->title, $group];
            }
        }

        return $items;
    }

    /** @return list<string> o md5 de cada arquivo, na ordem dada; sem arquivo, vazio */
    private static function contents(array $ids): array
    {
        $md5 = ApprovedUpdateCopy::md5Of($ids);

        return array_values(array_filter(array_map(fn ($id) => $md5[(int) $id] ?? null, $ids)));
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
