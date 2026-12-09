<?php

namespace MDC\Services;

use MapasCulturais\Entities\MetaList;
use MapasCulturais\Entity;

/**
 * Links do agente gravados pelo campo `@links` do cadastro: só o grupo de links muda. Endereço de vídeo (YouTube,
 * Vimeo) vai para os vídeos, como no core, sem duplicar o que já está lá. No festejo, links e vídeos seguem a lista,
 * mexendo só nos itens que ela mesma criou.
 */
final class AgentLinks
{
    /** @param array|object|string|null $value a lista do campo, em arrays ou objetos com `value` e `title` */
    static function save(Entity $owner, $value): void
    {
        $wanted = self::items($value);

        foreach ($owner->getMetaLists('links') as $saved) {
            if (!isset($wanted[$saved->value])) {
                $saved->delete(true);
                continue;
            }
            if ($saved->title !== $wanted[$saved->value]) {
                $saved->title = $wanted[$saved->value];
                $saved->save(true);
            }
            unset($wanted[$saved->value]);
        }

        foreach ($owner->getMetaLists('videos') as $video) {
            unset($wanted[$video->value]);
        }

        foreach ($wanted as $url => $title) {
            $item = new MetaList;
            $item->owner = $owner;
            $item->group = self::groupOf($url);
            $item->title = $title;
            $item->value = $url;
            $item->save(true);
        }
    }

    /**
     * Põe no dono os links e os vídeos da lista: tira e atualiza só os itens que ela criou e que seguem como ela os
     * gravou; o item mudado por outra pessoa passa a ser dela. Sem duplicar endereço que já está no dono.
     *
     * @param array|object|string|null $value a lista, em arrays ou objetos com `value` e `title`
     * @param array<int, array{value: string, title: string}> $created id => item, como a lista o gravou
     * @param callable(array): void $store grava os itens da lista, no mesmo formato, a cada mudança
     */
    static function sync(Entity $owner, $value, array $created, callable $store): void
    {
        $wanted = self::items($value);
        $mine = [];

        foreach (['links', 'videos'] as $group) {
            foreach ($owner->getMetaLists($group) as $saved) {
                $item = ['value' => (string) $saved->value, 'title' => (string) $saved->title];

                if (($created[$saved->id] ?? null) !== $item) {
                    unset($wanted[$item['value']]);
                    continue;
                }

                if (!isset($wanted[$item['value']]) || $group !== self::groupOf($item['value'])) {
                    $saved->delete(true);
                    continue;
                }

                if ($item['title'] !== $wanted[$item['value']]) {
                    $saved->title = $item['title'] = $wanted[$item['value']];
                    $saved->save(true);
                }

                $mine[$saved->id] = $item;
                unset($wanted[$item['value']]);
            }
        }

        $store($mine);

        foreach ($wanted as $url => $title) {
            $item = new MetaList;
            $item->owner = $owner;
            $item->group = self::groupOf($url);
            $item->title = $title;
            $item->value = $url;
            $item->save(true);
            $mine[$item->id] = ['value' => (string) $url, 'title' => (string) $title];
            $store($mine);
        }
    }

    /** @return list<array{title: string, value: string}> a resposta do campo sem os itens sem endereço e sem os vídeos */
    static function answer($value): array
    {
        $answer = [];

        foreach (self::items($value) as $url => $title) {
            if (!self::isVideo($url)) {
                $answer[] = ['title' => $title, 'value' => $url];
            }
        }

        return $answer;
    }

    /** @return array<string, string> endereço => título, sem os itens sem endereço */
    private static function items($value): array
    {
        if (is_string($value)) {
            $value = json_decode($value);
        }

        $items = [];
        foreach ((array) $value as $item) {
            $item = (array) $item;
            $url = trim((string) ($item['value'] ?? ''));
            if ($url !== '') {
                $items[$url] = (string) ($item['title'] ?? '');
            }
        }

        return $items;
    }

    // O grupo do dono que recebe o endereço.
    private static function groupOf(string $url): string
    {
        return self::isVideo($url) ? 'videos' : 'links';
    }

    // Endereço da web, com http ou https.
    static function isWebAddress(string $url): bool
    {
        return (bool) preg_match('#^https?://#i', $url);
    }

    // A mesma regra do core para o endereço que vira vídeo.
    static function isVideo(string $url): bool
    {
        return strpos($url, 'youtube') > 0 || strpos($url, 'youtu.be') > 0 || strpos($url, 'vimeo') > 0;
    }
}
