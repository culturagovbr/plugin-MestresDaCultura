<?php

namespace MDC\Services;

use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;

/**
 * Campo dos vídeos do festejo: vídeos do YouTube ou do Vimeo com título, na galeria de vídeo como a das Mestras e
 * Mestres. A resposta é a lista `[{value, title}]`; o campo leva também o papel FestivityFields::VIDEO_ROLE.
 */
class FestivityVideoField
{
    const SLUG = 'mdc-festejo-video';

    static function definition(): array
    {
        return [
            'slug' => self::SLUG,
            'name' => i::__('Vídeos do festejo'),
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

    /**
     * Os vídeos da resposta, gravada ou não, sem os que vêm sem endereço.
     *
     * @return list<array{value: string, title: string}>
     */
    static function of(mixed $value): array
    {
        $videos = is_string($value) ? json_decode($value, true) : $value;
        $list = [];

        foreach (is_array($videos) ? $videos : [] as $video) {
            $url = is_array($video) ? trim((string) ($video['value'] ?? '')) : '';

            if ($url !== '') {
                $list[] = ['value' => $url, 'title' => trim((string) ($video['title'] ?? ''))];
            }
        }

        return $list;
    }

    static function serialize(mixed $value): ?string
    {
        $videos = self::of($value);

        return $videos ? json_encode($videos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    }

    /** @return list<array{value: string, title: string}> */
    static function unserialize(mixed $value): array
    {
        return self::of($value);
    }

    // Cada vídeo só do YouTube ou do Vimeo, com título.
    static function error(Registration $registration, string $fieldName, mixed $value): ?string
    {
        foreach (self::of($value) as $video) {
            if (!AgentLinks::isWebAddress($video['value']) || !self::isVideoSite($video['value'])) {
                return i::__('Informe um link do YouTube ou do Vimeo.');
            }

            if ($video['title'] === '') {
                return i::__('Informe o título do vídeo.');
            }
        }

        return null;
    }

    // O endereço é do YouTube ou do Vimeo, pelo site, com os subdomínios.
    private static function isVideoSite(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach (['youtube.com', 'youtu.be', 'vimeo.com'] as $site) {
            if ($host === $site || str_ends_with($host, ".{$site}")) {
                return true;
            }
        }

        return false;
    }

    // Os vídeos para a planilha e o PDF: "título: endereço", como a galeria do agente.
    static function toCell(array $value, mixed $registration = null): string
    {
        return AgentMediaView::linksAsCell(self::of($value));
    }

    // As miniaturas, para o parecer da comissão.
    static function toHtml(array $value, mixed $registration = null): string
    {
        $videos = self::of($value);

        return $videos ? AgentMediaView::videos($videos) : '';
    }

    // Os vídeos em texto, para o PDF.
    static function unserializeAsText(mixed $value, mixed $registration = null): string
    {
        return self::toCell(self::of($value));
    }
}
