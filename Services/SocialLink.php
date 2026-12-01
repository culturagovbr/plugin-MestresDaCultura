<?php

namespace MDC\Services;

use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;

/**
 * Redes sociais do cadastro: a rede de cada pergunta (pela marca do perfil, nas mestras, ou pela chave do evento, nos
 * festejos) e o link do perfil, montado como no `Utils.buildSocialMediaLink` do core; endereço completo fica como veio.
 */
final class SocialLink
{
    const NETWORKS = ['instagram', 'twitter', 'facebook', 'vimeo', 'youtube', 'linkedin', 'spotify', 'pinterest', 'tiktok', 'fediverso'];

    // O endereço de cada rede no core; o X segue no endereço dele.
    private const BASES = [
        'twitter' => 'https://x.com/',
        'vimeo' => 'https://vimeo.com/',
        'linkedin' => 'https://www.linkedin.com/in/',
    ];

    // Onde a rede é informada: muda o aviso do link de vídeo do YouTube.
    const IN_MASTERS_FORM = 'masters';
    const IN_FESTIVITY_FORM = 'festivity';
    const IN_PROFILE = 'profile';

    // O aviso para o link que viraria link quebrado (vídeo, publicação, empresa, pin ou link curto); null quando passa.
    static function refusal(string $network, mixed $value, string $where): ?string
    {
        $rules = [
            'youtube' => '~(youtu\.be/|youtube\.com/(watch|shorts/|embed/|live/|playlist|v/))~i',
            'instagram' => '~instagram\.com/(p|reel|reels|tv|stories)/~i',
            'linkedin' => '~linkedin\.com/(company|school|showcase|posts|feed|pulse)/~i',
            'pinterest' => '~pinterest\.[a-z.]+/pin/~i',
            'tiktok' => '~(vm|vt)\.tiktok\.com/~i',
        ];

        if (!isset($rules[$network]) || !is_string($value) || !preg_match($rules[$network], $value)) {
            return null;
        }

        return match ($network) {
            'youtube' => match ($where) {
                self::IN_MASTERS_FORM => i::__('Informe só o nome do canal, como @seucanal. Link de vídeo vai na pergunta “Coloque aqui um vídeo contando a sua história”.'),
                self::IN_FESTIVITY_FORM => i::__('Informe só o nome do canal, como @seucanal, e não o link de um vídeo.'),
                default => i::__('Informe só o nome do canal, como @seucanal. Para mostrar um vídeo, use a galeria de vídeos do perfil.'),
            },
            'instagram' => i::__('Informe só o nome do perfil, como @seuperfil, e não o link de uma publicação.'),
            'linkedin' => i::__('Informe o seu perfil pessoal, como linkedin.com/in/seuperfil.'),
            'pinterest' => i::__('Informe só o nome do perfil, como seuperfil, e não o link de um pin.'),
            'tiktok' => i::__('Informe só o nome do perfil, como @seuperfil, e não um link curto.'),
        };
    }

    // A rede da pergunta, ou null quando ela não é de rede social.
    static function networkOf(RegistrationFieldConfiguration $field): ?string
    {
        $config = (array) $field->config;
        $network = match ($field->fieldType) {
            'agent-owner-field' => $config['entityField'] ?? null,
            'text' => $config[FestivityPublication::EVENT_KEY] ?? null,
            default => null,
        };

        return in_array($network, self::NETWORKS, true) ? $network : null;
    }

    // O link do perfil; null quando não dá para montar.
    static function url(string $network, string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }

        // Endereço sem o https, como facebook.com/seuperfil.
        if (preg_match('#^(www\.)?[a-z0-9-]+(\.[a-z0-9-]+)+/#i', $value)) {
            return 'https://' . $value;
        }

        if ($network === 'fediverso') {
            return null;
        }

        if ($network === 'spotify') {
            $parts = explode(':', $value);

            return count($parts) === 2 ? "https://open.spotify.com/{$parts[0]}/{$parts[1]}" : "https://open.spotify.com/user/{$value}";
        }

        $handle = ltrim($value, '@');

        return match ($network) {
            'youtube' => 'https://www.youtube.com/' . $value,
            'tiktok' => "https://www.tiktok.com/@{$handle}",
            default => (self::BASES[$network] ?? "https://www.{$network}.com/") . $handle,
        };
    }

    // O valor como link do perfil, escapado; sem endereço, só o texto.
    static function html(string $network, string $value): string
    {
        $text = htmlspecialchars($value, ENT_QUOTES);
        $url = self::url($network, $value);

        return $url === null ? $text : sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', htmlspecialchars($url, ENT_QUOTES), $text);
    }
}
