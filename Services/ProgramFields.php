<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\Entities\RegistrationFileConfiguration;
use MapasCulturais\Entities\RegistrationStep;
use MapasCulturais\i;

/**
 * As perguntas, os anexos e as etapas do formulário das oportunidades do programa de que o fluxo depende. As perguntas
 * do portfólio têm marca, mas seguem livres para excluir.
 */
class ProgramFields
{
    // Marcas na configuração da pergunta, com o motivo mostrado na tela.
    const MARKS = [
        FestivityPublication::EVENT_KEY => 'vai para a página do festejo',
        'mdcRole' => 'ID do painel',
        Moderation::BLOCK => 'reabre junto na correção',
        AddressRegion::MARK => 'endereço da mestra',
    ];

    // O motivo de cada valor da marca de endereço.
    const ADDRESS_REASONS = [
        AddressRegion::REGION => 'filtra os estados pela região',
        MasterAddress::CITY => 'cidade do perfil',
    ];

    // Tipos próprios que existem uma vez só no formulário.
    const UNIQUE_TYPES = [
        ActingField::SLUG,
        FestivityField::SLUG,
        FestivityAgendaField::SLUG,
        FestivityClassificationField::SLUG,
        FestivityEconomyField::SLUG,
        FestivityAccessibilityField::SLUG,
        FestivityShelterField::SLUG,
        FestivityMastersField::SLUG,
        FestivityPeriodField::SLUG,
        FestivityPhotosField::SLUG,
        FestivityVideoField::SLUG,
    ];

    // O campo do perfil que grava a lista inteira de links.
    const LINKS = '@links';

    function __construct(private ProgramOpportunities $program)
    {
    }

    // O motivo de a pergunta ser do programa; null para pergunta comum.
    function fieldReason(RegistrationFieldConfiguration $field): ?string
    {
        if (!$this->isProgramForm($field->owner)) {
            return null;
        }

        foreach (self::MARKS as $mark => $reason) {
            $value = ((array) $field->config)[$mark] ?? null;

            if ($value !== null) {
                return i::__($mark === AddressRegion::MARK ? (self::ADDRESS_REASONS[$value] ?? $reason) : $reason);
            }
        }

        if (in_array($field->fieldType, [...self::UNIQUE_TYPES, FestivityYearsField::SLUG], true)) {
            return i::__('tipo próprio do programa');
        }

        if (!$this->program->isFestivityOpportunity($field->owner) && MasterAddress::isCity($field)) {
            return i::__(self::ADDRESS_REASONS[MasterAddress::CITY]);
        }

        return null;
    }

    // O motivo de o anexo ser do programa; null para anexo comum.
    function fileReason(RegistrationFileConfiguration $file, ?array $marked = null): ?string
    {
        if (!$this->isProgramForm($file->owner) || !$file->id) {
            return null;
        }

        $marked ??= FestivityFiles::marked($file->owner);

        return isset($marked[$file->fileGroupName])
            ? i::__('vai para a página do festejo')
            : null;
    }

    // A etapa tem pergunta ou anexo do programa.
    function stepHasProgramFields(RegistrationStep $step): bool
    {
        return $step->id && in_array($step->id, array_column($this->reasonsWithStep($step->opportunity), 'step'), true);
    }

    /** @return array<string, string> o motivo de cada pergunta (`field_N`) e anexo (`rfc_N`) do programa */
    function reasons(?Opportunity $opportunity): array
    {
        return array_column($this->reasonsWithStep($opportunity), 'reason', 'name');
    }

    /** @return array<string, mixed> a configuração sem as marcas do programa e do portfólio */
    static function withoutMarks(array $config): array
    {
        return array_diff_key($config, self::MARKS, [MasterPortfolio::MARK => true]);
    }

    /** @return array<string, mixed> só as marcas do programa e do portfólio da configuração */
    static function marksOf(array $config): array
    {
        return array_intersect_key($config, self::MARKS + [MasterPortfolio::MARK => true]);
    }

    // Erro quando a pergunta nova repete uma do programa que só existe uma vez.
    function repeatError(RegistrationFieldConfiguration $field): ?string
    {
        if (!$this->isProgramForm($field->owner)) {
            return null;
        }

        $isUnique = fn (RegistrationFieldConfiguration $other) => in_array($other->fieldType, self::UNIQUE_TYPES, true)
            || (((array) $other->config)['entityField'] ?? null) === self::LINKS;

        if (!$isUnique($field) || ($field->id && !$this->changedKind($field))) {
            return null;
        }

        foreach ($field->owner->registrationFieldConfigurations as $other) {
            if ($other->id !== $field->id && $isUnique($other) && $other->fieldType === $field->fieldType
                && (((array) $other->config)['entityField'] ?? null) === (((array) $field->config)['entityField'] ?? null)) {
                return i::__('Esta pergunta do programa já existe no formulário e não pode ser repetida.');
            }
        }

        return null;
    }

    // Erro quando muda o tipo gravado de uma pergunta do programa.
    function typeError(RegistrationFieldConfiguration $field): ?string
    {
        if (!$field->id || !$this->isProgramForm($field->owner)) {
            return null;
        }

        $stored = $this->stored($field);

        if (!$stored || $stored['field_type'] === $field->fieldType) {
            return null;
        }

        $original = clone $field;
        $original->fieldType = $stored['field_type'];

        return $this->fieldReason($original)
            ? i::__('O tipo desta pergunta do programa não pode ser mudado.')
            : null;
    }

    // A pergunta gravada passa a ter outro tipo ou outro campo do perfil.
    private function changedKind(RegistrationFieldConfiguration $field): bool
    {
        $stored = $this->stored($field);
        $entityField = ((array) json_decode((string) ($stored['config'] ?? ''), true))['entityField'] ?? null;

        return !$stored || $stored['field_type'] !== $field->fieldType
            || $entityField !== (((array) $field->config)['entityField'] ?? null);
    }

    /** @return array{field_type: string, config: ?string}|null o tipo e a configuração gravados */
    private function stored(RegistrationFieldConfiguration $field): ?array
    {
        return App::i()->conn->fetchAssociative(
            'SELECT field_type, config FROM registration_field_configuration WHERE id = :id',
            ['id' => $field->id]
        ) ?: null;
    }

    // O formulário é o da fase de cadastro de uma oportunidade do programa.
    private function isProgramForm(?Opportunity $opportunity): bool
    {
        return $this->program->registrationPhaseOf($opportunity) !== null;
    }

    /** @return list<array{name: string, reason: string, step: ?int}> */
    private function reasonsWithStep(?Opportunity $opportunity): array
    {
        if (!$this->isProgramForm($opportunity)) {
            return [];
        }

        $items = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            if ($reason = $this->fieldReason($field)) {
                $items[] = ['name' => $field->fieldName, 'reason' => $reason, 'step' => $field->step?->id];
            }
        }

        $marked = FestivityFiles::marked($opportunity);

        foreach ($opportunity->registrationFileConfigurations as $file) {
            if ($reason = $this->fileReason($file, $marked)) {
                $items[] = ['name' => $file->fileGroupName, 'reason' => $reason, 'step' => $file->step?->id];
            }
        }

        return $items;
    }
}
