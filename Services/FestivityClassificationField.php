<?php

namespace MDC\Services;

use MapasCulturais\Definitions\Metadata as MetadataDefinition;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;
use MDC\Entities\Node;

/**
 * Campo da classificação do festejo: um segmento, até duas tipologias dele e uma outra tipologia, que conta como uma.
 * Grava o espelho da árvore da classificação (TreeMirror); a outra tipologia é o "Outro" de pai no segmento.
 */
class FestivityClassificationField
{
    const SLUG = 'mdc-festejo-classificacao';

    const MAX_TYPOLOGIES = 2;

    // As chaves do evento que a classificação aprovada preenche.
    const COPIED_EVENT_KEYS = [FestivityFields::SEGMENT, FestivityFields::TYPOLOGIES, FestivityFields::OTHER_TYPOLOGY, FestivityFields::NODES];

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Classificação do festejo'),
            'viewTemplate' => 'registration-field-types/' . self::SLUG,
            'configTemplate' => 'registration-field-types/' . self::SLUG . '-config',
            'serialize' => [self::class, 'serialize'],
            'unserialize' => [TreeMirror::class, 'unserialize'],
            'validations' => [
                '\MDC\Services\TreeMirror::isValid($value)' => self::invalidMessage(),
            ],
        ];
    }

    static function invalidMessage(): string
    {
        return i::__('A classificação tem itens inválidos. Recarregue a página e confira a seleção.');
    }

    /** @return RegistrationFieldConfiguration[] campos deste tipo que a inscrição exibe */
    static function fieldsOf(Registration $registration): array
    {
        return TreeMirror::fieldsOf($registration, self::SLUG);
    }

    static function serialize(mixed $value, mixed $owner = null, ?MetadataDefinition $definition = null): ?string
    {
        return self::mirror()->serialize($value, $owner, $definition);
    }

    /**
     * O erro da classificação gravada na inscrição; sem erro, null. No rascunho, recusa item desativado ou que mudou
     * de segmento; depois do envio, só o desativado que não estava no espelho gravado.
     */
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        if (!TreeMirror::isValid($value)) {
            return self::invalidMessage();
        }

        if (!self::followsTheRules($value)) {
            return sprintf(i::__('Escolha um segmento e de 1 a %d tipologias dele; a outra tipologia conta como uma.'), self::MAX_TYPOLOGIES);
        }

        $removed = self::mirror()->removedSinceStored($registration, $fieldName, $value);
        $moved = $removed ? [] : self::mirror()->movedFromTree($registration, $value);

        return match (true) {
            (bool) $removed => sprintf(i::__('Saíram da lista de classificação: %s. Recarregue a página e confira a seleção.'), implode(', ', $removed)),
            (bool) $moved => sprintf(i::__('Mudaram de segmento na lista de classificação: %s. Recarregue a página e confira a seleção.'), implode(', ', $moved)),
            default => null,
        };
    }

    /**
     * As chaves do evento pela classificação aprovada: o segmento, os nomes das tipologias e a outra tipologia.
     * @return array<string, string|string[]> vazio quando não há resposta
     */
    static function eventFields(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        [$segment, $typologies, $other] = self::parts($value);

        return [
            FestivityFields::SEGMENT => $segment,
            FestivityFields::TYPOLOGIES => $typologies,
            FestivityFields::OTHER_TYPOLOGY => $other,
            FestivityFields::NODES => self::nodesOf($value),
        ];
    }

    /** @return array<string, string|string[]> as chaves do evento limpas, para o campo escondido */
    static function clearedEventFields(): array
    {
        return [FestivityFields::SEGMENT => '', FestivityFields::TYPOLOGIES => [], FestivityFields::OTHER_TYPOLOGY => '', FestivityFields::NODES => ''];
    }

    // A resposta em linhas, com o separador dado.
    static function toText(array $value, string $separator = "\n"): string
    {
        return implode($separator, self::lines($value));
    }

    // A resposta numa linha só, para a célula da planilha de inscrições.
    static function toCell(array $value): string
    {
        return self::toText($value, ' | ');
    }

    // A resposta em texto, para o PDF da ficha.
    static function unserializeAsText(mixed $value): ?string
    {
        $mirror = TreeMirror::unserialize($value);

        return $mirror ? self::toText($mirror) : null;
    }

    // A resposta em lista, montada só com o espelho, para o parecer da comissão.
    static function toHtml(array $value): string
    {
        $items = array_map(fn ($line) => '<li>' . htmlspecialchars($line, ENT_QUOTES) . '</li>', self::lines($value));

        return $items ? '<ul class="mdc-festivity-tree-view">' . implode('', $items) . '</ul>' : '';
    }

    /** @return string[] o segmento, as tipologias e a outra tipologia, uma por linha, só as preenchidas */
    private static function lines(array $value): array
    {
        [$segment, $typologies, $other] = self::parts($value);

        if ($segment === '' && !$typologies && $other === '') {
            return [];
        }

        $lines = [sprintf(i::__('Segmento: %s'), $segment)];

        if ($typologies) {
            $lines[] = sprintf(i::__('Tipologias: %s'), implode(', ', $typologies));
        }

        if ($other !== '') {
            $lines[] = sprintf(i::__('Outra tipologia: %s'), $other);
        }

        return $lines;
    }

    // Um segmento na raiz, as tipologias e a outra tipologia abaixo dele, e de uma a duas ao todo.
    private static function followsTheRules(array $value): bool
    {
        $roots = array_filter($value['nodes'], fn ($node) => ($node['parent'] ?? null) === null);

        if (count($roots) !== 1) {
            return false;
        }

        $segment = reset($roots)['id'];

        foreach ([...$value['nodes'], ...$value['others']] as $item) {
            if (($item['id'] ?? null) !== $segment && ($item['parent'] ?? null) !== $segment) {
                return false;
            }
        }

        $typologies = count($value['nodes']) - 1 + count($value['others']);

        return $typologies >= 1 && $typologies <= self::MAX_TYPOLOGIES && count($value['others']) <= 1;
    }

    /** @return array{0: string, 1: string[], 2: string} segmento, tipologias e outra tipologia, como gravados */
    private static function parts(array $value): array
    {
        $segment = '';
        $typologies = [];

        foreach ($value['nodes'] ?? [] as $node) {
            if (($node['parent'] ?? null) === null) {
                $segment = (string) $node['name'];
            } else {
                $typologies[] = (string) $node['name'];
            }
        }

        $other = (string) ($value['others'][0]['text'] ?? '');

        return [$segment, $typologies, $other];
    }

    // Os itens marcados, como "|1|4|".
    private static function nodesOf(array $value): string
    {
        $ids = array_filter(array_map('intval', array_column((array) ($value['nodes'] ?? []), 'id')));

        return $ids ? '|' . implode('|', $ids) . '|' : '';
    }

    private static function mirror(): TreeMirror
    {
        return new TreeMirror(Node::TREE_FESTIVITY_CLASSIFICATION);
    }
}
