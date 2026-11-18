<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;

/**
 * Campo das mestras e dos mestres da Rede no festejo: os agentes escolhidos, levados ao evento como "|12|34|". Só entra
 * quem tem o selo do programa; quem já estava na versão aprovada fica mesmo sem ele.
 */
class FestivityMastersField
{
    const SLUG = 'mdc-festejo-mestres';

    const COPIED_EVENT_KEYS = [FestivityFields::MASTERS];

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Mestras e mestres da Rede no festejo'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [self::class, 'unserialize'],
        ];
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    // Os ids inteiros e positivos (soltos ou em `{id}`), sem repetição, na ordem da escolha; sem nenhum, nulo.
    static function serialize(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $value = is_array($value) ? $value : [];
        $ids = array_map(fn ($item) => is_bool($item) ? false : filter_var(is_array($item) ? ($item['id'] ?? null) : $item, FILTER_VALIDATE_INT), $value);
        $ids = array_filter($ids, fn ($id) => $id !== false && $id > 0);

        return $ids ? json_encode(array_values(array_unique($ids))) : null;
    }

    /** @return ?list<int> */
    static function unserialize(mixed $value): ?array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? array_values(array_map('intval', $decoded)) : null;
    }

    // Quem não estava na versão aprovada precisa ser agente publicado com o selo do programa; sem erro, null.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        $ids = is_array($value) ? array_map('intval', $value) : (array) self::unserialize($value);
        $newcomers = array_values(array_diff($ids, self::approved($registration, $fieldName)));

        if (!$newcomers) {
            return null;
        }

        $published = array_map('intval', App::i()->conn->fetchFirstColumn(
            'SELECT id FROM agent WHERE id IN (:ids) AND status >= :enabled',
            ['ids' => $newcomers, 'enabled' => Agent::STATUS_ENABLED],
            ['ids' => ArrayParameterType::INTEGER]
        ));

        return count(array_intersect((new ProgramSeal)->givenAmong($newcomers), $published)) < count($newcomers)
            ? i::__('Escolha só mestras e mestres da Rede')
            : null;
    }

    /** @return array<string, string> o vínculo para o evento; vazio sem ninguém */
    static function eventFields(mixed $value): array
    {
        $ids = is_array($value) ? array_values(array_filter(array_map('intval', $value))) : [];

        return [FestivityFields::MASTERS => $ids ? '|' . implode('|', $ids) . '|' : ''];
    }

    /** @return array<string, string> a chave do evento limpa, para o campo escondido */
    static function clearedEventFields(): array
    {
        return [FestivityFields::MASTERS => ''];
    }

    // Os nomes públicos (o artístico ou o nome), com quem perdeu o selo e o agente removido marcados.
    static function toText(array $value): string
    {
        $ids = array_values(array_filter(array_map('intval', $value)));

        if (!$ids) {
            return '';
        }

        $conn = App::i()->conn;
        $agents = $conn->fetchAllAssociativeIndexed(
            "SELECT a.id, a.name, a.status, m.value AS artistic FROM agent a
               LEFT JOIN agent_meta m ON m.object_id = a.id AND m.key = :knownAs
              WHERE a.id IN (:ids)",
            ['ids' => $ids, 'knownAs' => MasterPublicData::KNOWN_AS],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $sealed = (new ProgramSeal)->givenAmong($ids);

        return implode('; ', array_map(function (int $id) use ($agents, $sealed) {
            $agent = $agents[$id] ?? null;

            if (!$agent || (int) $agent['status'] < Agent::STATUS_DRAFT) {
                return i::__('agente removido');
            }

            $name = trim((string) $agent['artistic']) ?: (string) $agent['name'];

            return in_array($id, $sealed, true) ? $name : sprintf(i::__('%s (sem o selo)'), $name);
        }, $ids));
    }

    // A resposta numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return self::toText($value);
    }

    // A resposta em texto, para o parecer da comissão.
    static function toHtml(array $value): string
    {
        return htmlspecialchars(self::toText($value), ENT_QUOTES);
    }

    // A resposta em texto, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        $text = self::toText((array) self::unserialize($value));

        return $text !== '' ? $text : null;
    }

    /** @return list<int> os agentes do campo na versão aprovada da inscrição */
    private static function approved(Registration $registration, string $fieldName): array
    {
        $stored = $registration->id ? App::i()->conn->fetchOne(
            'SELECT value FROM registration_meta WHERE object_id = :id AND key = :key',
            ['id' => $registration->id, 'key' => FestivityPublication::APPROVED]
        ) : false;
        $answer = json_decode((string) $stored, true)['answers'][$fieldName] ?? [];

        return array_map('intval', is_array($answer) ? $answer : (array) self::unserialize($answer));
    }
}
