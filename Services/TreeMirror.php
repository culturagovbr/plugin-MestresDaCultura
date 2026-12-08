<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Definitions\Metadata as MetadataDefinition;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;
use MDC\Entities\Node;

/**
 * Espelho dos itens marcados numa árvore e de cada "Outro": `{nodes: [{id, parent, name}], others: [{parent, text}]}`.
 * Até o envio, os nomes seguem a árvore atual; depois dele, o que foi gravado não muda mais.
 */
final class TreeMirror
{
    const OTHER_MAX_LENGTH = 255;

    function __construct(private readonly string $tree)
    {
    }

    // Os nomes vêm do banco, nunca do navegador. Depois do envio, o que já estava gravado é mantido.
    function serialize(mixed $value, mixed $owner = null, ?MetadataDefinition $definition = null): ?string
    {
        $chosen = self::normalize($value);

        if (!$chosen) {
            return null;
        }

        $sent = $owner instanceof Registration && $owner->status !== Registration::STATUS_DRAFT;
        $kept = $sent && $definition ? self::unserialize($owner->getMetadata($definition->key)) : null;

        return json_encode($this->snapshot($chosen, $kept), JSON_UNESCAPED_UNICODE);
    }

    /** @return RegistrationFieldConfiguration[] campos do tipo `$slug` que a inscrição exibe */
    static function fieldsOf(Registration $registration, string $slug): array
    {
        return array_filter(
            $registration->opportunity->registrationFieldConfigurations,
            fn ($field) => $field->fieldType === $slug && $registration->isFieldVisisble($field)
        );
    }

    static function unserialize(mixed $value): ?array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Nomes gravados do que saiu da árvore atual: nó desativado, a subárvore abaixo dele e os "Outro" de dentro.
     * @return string[]
     */
    function removedFromTree(array $value): array
    {
        $current = $this->currentNodes(array_filter(array_column($value['nodes'] ?? [], 'id'), 'is_int'));

        $gone = [];
        foreach ($value['nodes'] ?? [] as $node) {
            if (!($current[$node['id']]['enabled'] ?? false)) {
                $gone[$node['id']] = $node['name'];
            }
        }

        // Marca os descendentes dos removidos, em qualquer ordem do espelho.
        do {
            $changed = false;

            foreach ($value['nodes'] ?? [] as $node) {
                if (!isset($gone[$node['id']]) && isset($gone[$node['parent']])) {
                    $gone[$node['id']] = $node['name'];
                    $changed = true;
                }
            }
        } while ($changed);

        $removed = array_values($gone);

        foreach ($value['others'] ?? [] as $other) {
            if (isset($gone[$other['parent']])) {
                $removed[] = sprintf(i::__('Outro: %s'), $other['text']);
            }
        }

        return $removed;
    }

    /**
     * Nomes dos itens ativos do rascunho que estão com outro pai na árvore atual; depois do envio, nenhum.
     * @return string[]
     */
    function movedFromTree(Registration $registration, array $value): array
    {
        if ($registration->status !== Registration::STATUS_DRAFT) {
            return [];
        }

        $current = $this->currentNodes(array_filter(array_column($value['nodes'] ?? [], 'id'), 'is_int'));

        return array_values(array_map(fn ($node) => $node['name'], array_filter(
            $value['nodes'] ?? [],
            fn ($node) => ($current[$node['id']]['enabled'] ?? false) && $current[$node['id']]['parent'] !== ($node['parent'] ?? null)
        )));
    }

    /**
     * Nomes do que saiu da árvore atual: no rascunho, em todo o espelho; depois do envio, só no que não estava gravado.
     * @return string[]
     */
    function removedSinceStored(Registration $registration, string $fieldName, array $value): array
    {
        if ($registration->status === Registration::STATUS_DRAFT) {
            return $this->removedFromTree($value);
        }

        $stored = self::unserialize(App::i()->conn->fetchOne(
            'SELECT value FROM registration_meta WHERE object_id = ? AND key = ?',
            [$registration->id, $fieldName]
        ));
        $kept = array_column($stored['nodes'] ?? [], 'id');
        $new = array_filter($value['nodes'] ?? [], fn ($node) => !in_array($node['id'], $kept, true));

        return $this->removedFromTree(['nodes' => array_values($new), 'others' => []]);
    }

    // A requisição grava a inscrição (PATCH, PUT ou POST em `registration/single`).
    static function isSaving(): bool
    {
        $controller = App::i()->view->controller ?? null;

        return $controller?->id === 'registration' && $controller->action === 'single';
    }

    // O campo em preenchimento: no rascunho ou reaberto na correção e na atualização.
    static function isBeingFilled(Registration $registration, string $fieldName): bool
    {
        return $registration->status === Registration::STATUS_DRAFT || in_array($fieldName, ApprovedUpdate::writable($registration), true);
    }

    // Confere só a estrutura do espelho.
    static function isValid(mixed $value): bool
    {
        $nodes = $value['nodes'] ?? null;
        $others = $value['others'] ?? null;

        if (!is_array($nodes) || !is_array($others)) {
            return false;
        }

        $parent_of = [];

        foreach ($nodes as $node) {
            $id = $node['id'] ?? null;
            $parent = $node['parent'] ?? null;

            if (!is_int($id) || array_key_exists($id, $parent_of) || !is_string($node['name'] ?? null)) {
                return false;
            }

            if ($parent !== null && !is_int($parent)) {
                return false;
            }

            $parent_of[$id] = $parent;
        }

        foreach ($parent_of as $parent) {
            if ($parent !== null && !array_key_exists($parent, $parent_of)) {
                return false;
            }
        }

        foreach ($others as $other) {
            $text = $other['text'] ?? null;
            $parent = $other['parent'] ?? null;

            if (!is_string($text) || mb_strlen($text) > self::OTHER_MAX_LENGTH) {
                return false;
            }

            if ($parent !== null && (!is_int($parent) || !array_key_exists($parent, $parent_of))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ids escolhidos e "Outro" preenchidos, aceitando ids soltos ou entradas do espelho. Só arruma a forma.
     *
     * @return ?array{nodes: array, others: array}
     */
    private static function normalize(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        // Converte objeto e stdClass em array.
        $value = json_decode(json_encode($value), true);

        if (!is_array($value)) {
            return null;
        }

        $ids = [];
        foreach ((array) ($value['nodes'] ?? []) as $node) {
            $id = is_array($node) ? ($node['id'] ?? null) : $node;
            $ids[] = is_numeric($id) ? (int) $id : $id;
        }

        $others = [];
        foreach ((array) ($value['others'] ?? []) as $other) {
            $text = is_array($other) && is_string($other['text'] ?? null) ? trim($other['text']) : '';

            if ($text === '') {
                continue;
            }

            $parent = $other['parent'] ?? null;
            $others[] = ['parent' => is_numeric($parent) ? (int) $parent : $parent, 'text' => $text];
        }

        if (!$ids && !$others) {
            return null;
        }

        return ['nodes' => array_values(array_unique($ids, SORT_REGULAR)), 'others' => $others];
    }

    // O que está em `$kept` fica como foi gravado; o resto vem da árvore atual, e o id inexistente fica sem nome.
    private function snapshot(array $chosen, ?array $kept): array
    {
        $kept_entry = [];
        foreach ($kept['nodes'] ?? [] as $entry) {
            $kept_entry[$entry['id']] = $entry;
        }

        $new = array_filter($chosen['nodes'], fn ($id) => is_int($id) && !isset($kept_entry[$id]));
        $current = $this->currentNodes($new);

        $nodes = [];

        foreach ($chosen['nodes'] as $id) {
            if (is_int($id) && isset($kept_entry[$id])) {
                $nodes[] = $kept_entry[$id];
            } elseif (is_int($id) && isset($current[$id])) {
                $nodes[] = ['id' => $id, 'parent' => $current[$id]['parent'], 'name' => $current[$id]['name']];
            } else {
                $nodes[] = ['id' => $id, 'parent' => null, 'name' => null];
            }
        }

        return ['nodes' => $nodes, 'others' => $chosen['others']];
    }

    /** @return array<int,array{parent: ?int, name: string, enabled: bool}> */
    private function currentNodes(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        $rows = App::i()->em->getConnection()->fetchAllAssociative(
            'SELECT id, parent_id, name, status FROM mdc_tree_node WHERE id IN (?) AND tree = ?',
            [array_values($ids), $this->tree],
            [ArrayParameterType::INTEGER]
        );

        $nodes = [];

        foreach ($rows as $row) {
            $nodes[(int) $row['id']] = [
                'parent' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
                'name' => $row['name'],
                'enabled' => (int) $row['status'] === Node::STATUS_ENABLED,
            ];
        }

        return $nodes;
    }

    /**
     * O espelho gravado lido na árvore atual: cada item com o nome e o pai de hoje (o juntado vira o que ficou, o
     * desativado fica como foi gravado), com os pais novos de quem mudou de lugar e sem o pai antigo que ficou sem nada
     * abaixo. Os "Outro" e o `more` acompanham o item juntado.
     *
     * @param array<int, array{parent: ?int, name: string, enabled: bool}> $tree
     * @param array<int, int> $equivalent item => item que ficou
     */
    static function onCurrentTree(?array $mirror, array $tree, array $equivalent): ?array
    {
        if ($mirror === null) {
            return null;
        }

        $current = function (int $id) use ($tree, $equivalent): ?int {
            if ($tree[$id]['enabled'] ?? false) {
                return $id;
            }

            $reference = $equivalent[$id] ?? null;

            return $reference !== null && ($tree[$reference]['enabled'] ?? false) ? $reference : null;
        };
        $follow = fn (mixed $id) => $id === null ? null : ($current((int) $id) ?? (int) $id);

        $nodes = [];
        $hadBelow = [];

        foreach ($mirror['nodes'] ?? [] as $node) {
            $id = (int) $node['id'];
            $parent = $node['parent'] === null ? null : (int) $node['parent'];
            $active = $current($id);
            $parent !== null && $hadBelow[$parent] = true;
            $entry = $active === null
                ? ['id' => $id, 'parent' => $parent, 'name' => (string) $node['name']]
                : ['id' => $active, 'parent' => $tree[$active]['parent'], 'name' => $tree[$active]['name']];
            $nodes[$entry['id']] ??= $entry;
        }

        foreach (array_keys($nodes) as $id) {
            if (!($tree[$id]['enabled'] ?? false)) {
                continue;
            }

            for ($parent = $tree[$id]['parent']; $parent !== null && !isset($nodes[$parent]) && ($tree[$parent]['enabled'] ?? false); $parent = $tree[$parent]['parent']) {
                $nodes[$parent] = ['id' => $parent, 'parent' => $tree[$parent]['parent'], 'name' => $tree[$parent]['name']];
            }
        }

        $others = array_map(fn (array $other) => ['parent' => $follow($other['parent'] ?? null)] + $other, (array) ($mirror['others'] ?? []));
        $more = array_map(
            fn (array $entry) => ['at' => preg_replace_callback('/^n(\d+)/', fn ($match) => 'n' . $follow($match[1]), (string) ($entry['at'] ?? ''))] + $entry,
            array_filter((array) ($mirror['more'] ?? []), 'is_array')
        );

        $hasBelow = fn (int $id, array $nodes) => (bool) array_filter($nodes, fn (array $node) => $node['parent'] === $id)
            || in_array($id, array_column($others, 'parent'), true)
            || (bool) array_filter($more, fn (array $entry) => (bool) preg_match('/^n' . $id . '(\D|$)/', $entry['at']));

        do {
            $dropped = false;

            foreach ($nodes as $id => $node) {
                if (isset($hadBelow[$id]) && !$hasBelow($id, $nodes)) {
                    unset($nodes[$id]);
                    $dropped = true;
                }
            }
        } while ($dropped);

        return ['nodes' => array_values($nodes), 'others' => $others] + ($more ? ['more' => array_values($more)] : []) + $mirror;
    }
}
