<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\i;

/**
 * A etapa de premiações e benefícios do formulário das mestras: o exemplo de preenchimento nos editais estadual e
 * municipal, achados pelas marcas do portfólio, e o complemento da legenda do benefício social, achada pela frase de
 * hoje. Nota escrita de outro jeito fica como está.
 */
class PrizesStep
{
    const CALL_NOTE = 'Exemplo: Edital de Mestres da Cultura – 2009.';

    private const SOCIAL_OLD = 'gerenciados pelo Cadastro Único (CadÚnico) ou da Assistência Social (SUAS).';

    private const SOCIAL_NEW = 'gerenciados pelo Cadastro Único (CadÚnico) ou da Assistência Social (SUAS), como por exemplo: Bolsa Família, BPC, entre outros.';

    /** @return list<string> o que não foi achado como esperado */
    static function apply(Opportunity $opportunity): array
    {
        $conn = App::i()->conn;
        $rows = $conn->fetchAllAssociativeIndexed(
            'SELECT id, config, description FROM registration_field_configuration WHERE opportunity_id = :id',
            ['id' => $opportunity->id]
        );
        $update = fn (int $id, string $description) => $conn->executeStatement(
            'UPDATE registration_field_configuration SET description = :description WHERE id = :id',
            ['id' => $id, 'description' => $description]
        );
        $missing = [];

        foreach (['stateCall', 'cityCall'] as $key) {
            $found = array_keys(array_filter($rows, fn ($row) => (json_decode((string) $row['config'], true)[MasterPortfolio::MARK] ?? null) === $key));
            $note = i::__(self::CALL_NOTE);

            if (count($found) !== 1) {
                $missing[] = $key;
            } elseif (trim((string) $rows[$found[0]]['description']) === '') {
                $update($found[0], $note);
            } elseif (trim((string) $rows[$found[0]]['description']) !== $note) {
                $missing[] = $key;
            }
        }

        $old = array_keys(array_filter($rows, fn ($row) => str_ends_with(trim((string) $row['description']), self::SOCIAL_OLD)));
        $new = array_filter($rows, fn ($row) => str_ends_with(trim((string) $row['description']), self::SOCIAL_NEW));

        if (count($old) === 1) {
            $update($old[0], substr(trim((string) $rows[$old[0]]['description']), 0, -strlen(self::SOCIAL_OLD)) . self::SOCIAL_NEW);
        } elseif (!$new) {
            $missing[] = 'socialLegend';
        }

        return $missing;
    }
}
