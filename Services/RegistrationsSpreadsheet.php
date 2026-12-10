<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Definitions\Metadata as MetadataDefinition;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;

/**
 * Planilha de inscrições do core: atuação, classificação e festejo em texto; no programa, mídias, links e caixas,
 * listas com o texto do formulário, com status e agentes na consulta, sem as colunas vazias e, nas mestras, a idade
 * depois do nascimento.
 */
class RegistrationsSpreadsheet
{
    const JOB = 'registrations-spreadsheets';

    /** Pedidos em toda consulta da planilha do programa; o arquivo é escrito pelo cabeçalho, sem eles. */
    private const ALWAYS_SELECTED = ['status', 'agentsData'];

    private const AGE_COLUMN = 'mdcAge';

    // A coluna da data de nascimento, lida no cabeçalho e usada em cada lote.
    private ?string $birthColumn = null;

    private bool $exporting = false;

    /** @var array<string, list<string>> nos festejos, a coluna que fica => as de mesmo título que ela junta */
    private array $merged = [];

    // A oportunidade do lote, para a situação da moderação e a cidade do festejo.
    private ?Opportunity $batchOpportunity = null;

    /** @var array<string,array{MetadataDefinition, ?callable}> campo => [definição, leitura original] */
    private array $replaced = [];

    function __construct(private ProgramOpportunities $program = new ProgramOpportunities())
    {
    }

    /**
     * Tira do cabeçalho, e assim da planilha, o nome do projeto, o nome e a cidade do festejo e as seções do formulário
     * de todas as fases.
     *
     * @param array<string,string> $header coluna => título
     */
    function removeEmptyColumns(Opportunity $opportunity, array &$header): void
    {
        if (!$this->program->matches($opportunity)) {
            return;
        }

        // Tira o projeto e o nome e a cidade do festejo.
        unset($header['projectName'], $header[RegistrationsTable::FESTIVITY], $header[RegistrationsTable::CITY]);

        for ($phase = $opportunity; $phase; $phase = $phase->previousPhase) {
            foreach ($phase->registrationFieldConfigurations as $field) {
                if ($field->fieldType === 'section') {
                    unset($header[$field->fieldName]);
                }
            }
        }
    }

    /**
     * Nos festejos: os campos na ordem do formulário, cada pergunta repetida por tipo de realizador numa coluna só, o
     * "Outro" com o nome da opção e o "Número do festejo".
     *
     * @param array<string,string> $header coluna => título
     */
    function arrangeFestivityColumns(Opportunity $opportunity, array &$header): void
    {
        $this->merged = [];

        if (!($this->program->registrationPhaseOf($opportunity) instanceof FestivityOpportunity)) {
            return;
        }

        $fields = $opportunity->registrationFieldConfigurations;
        usort($fields, fn ($a, $b) => [$a->step?->displayOrder, $a->displayOrder, $a->id] <=> [$b->step?->displayOrder, $b->displayOrder, $b->id]);
        $byName = array_column(array_map(fn ($field) => [$field->fieldName, $field], $fields), 1, 0);
        $first = [];
        $columns = [];

        foreach ($fields as $field) {
            $name = $field->fieldName;

            if (!isset($header[$name])) {
                continue;
            }

            $parent = $field->conditional ? ($byName[$field->conditionalField] ?? null) : null;

            // A mesma pergunta em cada tipo de realizador: a primeira fica e recebe as respostas das outras.
            if ($parent) {
                $key = $field->conditionalField . '|' . mb_strtolower(trim($field->title));

                if (isset($first[$key])) {
                    $this->merged[$first[$key]][] = $name;
                    unset($header[$name]);
                    continue;
                }

                $first[$key] = $name;
            }

            $title = $header[$name];

            if ($parent && mb_strtolower(trim($parent->title)) === mb_strtolower(trim($field->title))) {
                $title = sprintf('%s (%s)', $title, $field->conditionalValue);
            }

            $columns[$name] = $title;
            unset($header[$name]);
        }

        $before = [];

        foreach ($header as $key => $title) {
            $before[$key] = $key === 'number' ? i::__('Número do festejo') : $title;
        }

        $header = $before + $columns;
    }

    /** @param array<string,string> $header coluna => título */
    function addAgeColumn(Opportunity $opportunity, array &$header): void
    {
        $this->birthColumn = null;

        // A idade só na planilha das mestras.
        $candidate = $this->program->of($opportunity);

        if (!$candidate || $candidate instanceof FestivityOpportunity) {
            return;
        }

        foreach ($opportunity->firstPhase->registrationFieldConfigurations as $field) {
            if (($field->config['entityField'] ?? null) === 'dataDeNascimento' && isset($header[$field->fieldName])) {
                $this->birthColumn = $field->fieldName;
            }
        }

        if (!$this->birthColumn) {
            return;
        }

        $position = array_search($this->birthColumn, array_keys($header), true) + 1;
        $header = array_slice($header, 0, $position, true) + [self::AGE_COLUMN => i::__('Idade')] + array_slice($header, $position, null, true);
    }

    /** @param array<array<string,mixed>> $rows */
    function fillAge(array &$rows): void
    {
        if (!$this->birthColumn) {
            return;
        }

        $today = new \DateTimeImmutable('today');

        foreach ($rows as &$row) {
            $row[self::AGE_COLUMN] = self::age($row[$this->birthColumn] ?? null, $today);
        }
    }

    // Anos completos na data; a data vem como texto ("1958-03-20") ou já como data.
    static function age(mixed $birth, \DateTimeInterface $on): ?int
    {
        if ($birth instanceof \DateTimeInterface) {
            $date = $birth;
        } elseif (is_string($birth) && ($parsed = date_create_immutable(substr($birth, 0, 10)))) {
            $date = $parsed;
        } else {
            return null;
        }

        return $date > $on ? null : $date->diff($on)->y;
    }

    function startBatch(Opportunity $opportunity, array &$query): void
    {
        $this->exporting = true;
        $this->batchOpportunity = $opportunity;

        if ($this->program->matches($opportunity)) {
            $select = array_values(array_filter(array_map('trim', explode(',', $query['@select'] ?? ''))));
            $query['@select'] = implode(',', array_unique([...$select, ...self::ALWAYS_SELECTED]));
        }
    }

    // Troca, durante o lote, a leitura dos campos da fase pela de texto de célula.
    function readAsCells(Opportunity $phase): void
    {
        if (!$this->exporting) {
            return;
        }

        $definitions = App::i()->getRegisteredMetadata(Registration::class);

        foreach ($phase->registrationFieldConfigurations as $field) {
            $definition = $definitions[$field->fieldName] ?? null;
            $cell = $this->cellFor($field, $phase);

            if (!$definition || !$cell || isset($this->replaced[$field->fieldName])) {
                continue;
            }

            $original = $definition->unserialize;
            $this->replaced[$field->fieldName] = [$definition, $original];

            $definition->unserialize = fn ($value, ...$args) => $cell($original ? $original($value, ...$args) : $value, ...$args);
        }
    }

    /**
     * A situação da moderação e a data da última atualização aprovada, como na lista da gestão, e, nos festejos, a
     * situação da publicação e as respostas das perguntas juntadas.
     *
     * @param array<array<string,mixed>> $rows
     */
    function fillProgramCells(array &$rows): void
    {
        $opportunity = $this->batchOpportunity;
        $candidate = $opportunity ? $this->program->of($opportunity) : null;
        $ids = array_values(array_filter(array_map(fn ($row) => (int) ($row['id'] ?? 0), $rows)));

        if (!$candidate || !$ids) {
            return;
        }

        $festivity = $candidate instanceof FestivityOpportunity;
        $states = App::i()->conn->fetchAllAssociativeIndexed(
            'SELECT id, status, editable_fields, edit_sent_timestamp FROM registration WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $updated = ApprovedVersion::updatedAtOf($ids);
        $marks = ApprovedUpdate::marksOf($ids);
        $publications = $festivity ? FestivityPublication::statesOf($ids) : [];

        foreach ($rows as &$row) {
            $id = (int) ($row['id'] ?? 0);
            $state = $states[$id] ?? null;

            if ($state) {
                $fields = json_decode((string) $state['editable_fields'], true);
                $situation = ['status' => $state['status'], 'editableFields' => $fields, 'editSentTimestamp' => $state['edit_sent_timestamp']];
                $row[RegistrationsTable::MODERATION] = RegistrationsTable::label($situation, $festivity);
                $row[RegistrationsTable::CHANGE] = RegistrationsTable::changeLabel($marks[$id] ?? null, $situation);
            }

            $row[RegistrationsTable::UPDATED] = $updated[$id] ?? '';

            if ($festivity) {
                $row[RegistrationsTable::PUBLICATION] = RegistrationsTable::publicationLabel($publications[$id] ?? null);
            }

            foreach ($this->merged as $kept => $others) {
                foreach ($others as $other) {
                    if (($row[$kept] ?? null) === null || $row[$kept] === '') {
                        $row[$kept] = $row[$other] ?? $row[$kept] ?? null;
                    }
                }
            }
        }
    }

    // Devolve a leitura original dos campos.
    function finishBatch(): void
    {
        foreach ($this->replaced as [$definition, $original]) {
            $definition->unserialize = $original;
        }

        $this->exporting = false;
        $this->replaced = [];
        $this->batchOpportunity = null;
    }

    // As fotos da galeria do dono da inscrição, vinda como entidade ou como linha da consulta do lote.
    static function galleryCell(array $photos, mixed $registration = null): string
    {
        return AgentMediaView::photosAsCell($photos, self::ownerIdOf($registration));
    }

    // O agente dono: da entidade, da linha (o lote da fase traz o id em `owner`) ou, nas fases anteriores, do banco.
    private static function ownerIdOf(mixed $registration): ?int
    {
        if ($registration instanceof Registration) {
            return $registration->owner?->id;
        }

        if (!is_object($registration)) {
            return null;
        }

        if (is_numeric($registration->owner ?? null)) {
            return (int) $registration->owner;
        }

        $id = (int) ($registration->id ?? 0);

        return $id ? ((int) App::i()->conn->fetchOne('SELECT agent_id FROM registration WHERE id = :id', ['id' => $id]) ?: null) : null;
    }

    private function cellFor(RegistrationFieldConfiguration $field, Opportunity $phase): ?\Closure
    {
        // Valor fora do formato esperado segue como veio.
        $list = fn (callable $format) => fn ($value, ...$args) => is_array($value) ? $format($value, ...$args) : $value;

        foreach (OwnFields::TYPES as $type) {
            if ($field->fieldType === $type::SLUG) {
                return $list([$type, 'toCell']);
            }
        }

        // O festejo do Calendário pelo nome, e não pelo id.
        if ($field->fieldType === FestivityField::SLUG) {
            return FestivityField::toText(...);
        }

        if (!$this->program->matches($phase)) {
            return null;
        }

        // A caixa desmarcada é gravada como '': é a resposta "Não", e não uma célula em branco.
        if ($field->fieldType === 'checkbox') {
            return fn ($value) => $value === null ? null : (filter_var($value, FILTER_VALIDATE_BOOLEAN) ? i::__('Sim') : i::__('Não'));
        }

        if ($field->fieldType === 'links') {
            return $list([AgentMediaView::class, 'linksAsCell']);
        }

        if ($labels = self::optionLabels($field)) {
            $label = fn ($value) => is_string($value) ? ($labels[$value] ?? $value) : $value;

            return fn ($value) => is_array($value) ? array_map($label, $value) : $label($value);
        }

        return match ($field->config['entityField'] ?? null) {
            AgentMediaView::GALLERY => $list([self::class, 'galleryCell']),
            AgentMediaView::VIDEOS, AgentMediaView::LINKS => $list([AgentMediaView::class, 'linksAsCell']),
            default => null,
        };
    }

    /** @return array<string,string> valor gravado => texto do formulário, das opções escritas como "valor:texto" */
    private static function optionLabels(RegistrationFieldConfiguration $field): array
    {
        $labels = [];

        foreach ((array) $field->fieldOptions as $option) {
            $parts = explode(':', (string) $option, 2);

            if (count($parts) === 2) {
                $labels[$parts[0]] = $parts[1];
            }
        }

        return $labels;
    }
}
