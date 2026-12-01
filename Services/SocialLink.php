<?php

namespace MDC\Services;

use MapasCulturais\Entities\RegistrationFieldConfiguration;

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
