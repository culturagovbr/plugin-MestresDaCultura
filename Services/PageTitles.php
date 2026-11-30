<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\i;

/**
 * O título da aba das telas do subsite dos Mestres que não têm título próprio, no formato "Tela - nome do site".
 */
class PageTitles
{
    /**
     * O título da tela, ou null para manter o do core.
     *
     * @param array<int|string,mixed> $data os parâmetros da tela
     */
    static function of(string $controller, string $action, array $data = [], bool $festivity = false): ?string
    {
        $program = ProgramVocabulary::appliesTo(App::i()->user);

        $title = match ("{$controller}.{$action}") {
            'mdc.masters' => i::__('Rede Nacional de Mestras e Mestres'),
            'mdc.festivities' => i::__('Festejos Populares'),
            'mdc.festivity' => i::__('Cadastrar festejo'),
            'mdc.editFestivity' => i::__('Editar festejo'),
            'mdc.places' => i::__('Meus locais'),
            'mdc.portfolio' => i::__('Portfólio'),
            'mdc.idCard' => i::__('Carteirinha'),
            'mdc.myFestivities' => i::__('Meus festejos'),
            'panel.my-account' => i::__('Conta e Privacidade'),
            'seal.sealRelation' => i::__('Certificado'),
            'auth.index' => i::__('Entrar'),
            'auth.register' => i::__('Criar conta'),
            'faq.index' => i::__('Dúvidas frequentes'),
            'lgpd.view' => match ($data[0] ?? null) {
                'termsOfUsage' => i::__('Termos e Condições de Uso'),
                'privacyPolicy' => i::__('Política de Privacidade'),
                'termsUse' => i::__('Autorização de Uso de Imagem'),
                default => null,
            },
            'registration.single', 'registration.view' => $program ? ($festivity ? i::__('Ficha do festejo') : i::__('Ficha do cadastro')) : i::__('Inscrição'),
            'registration.edit', 'registration.registrationEdit' => $program ? ($festivity ? i::__('Formulário do festejo') : i::__('Formulário de cadastro')) : i::__('Inscrição'),
            'registration.evaluation' => $program ? ($festivity ? i::__('Moderação do festejo') : i::__('Moderação do cadastro')) : i::__('Avaliação'),
            'panel.mdc-tree-curation' => CurationTrees::of(CurationTrees::requested($data['tree'] ?? null))['title'],
            'site.error' => match ((int) ($data['code'] ?? 0)) {
                403 => i::__('Acesso negado'),
                404 => i::__('Página não encontrada'),
                default => null,
            },
            default => null,
        };

        return $title === null ? null : "{$title} - " . App::i()->siteName;
    }
}
