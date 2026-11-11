<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * Os e-mails e os avisos do sino do programa (templates/pt_BR), escolhidos pela oportunidade da inscrição: os da Rede
 * nas mestras e os do Calendário nos festejos. As outras oportunidades seguem com os do core.
 */
class ProgramMails
{
    const STARTED = 'mdc_cadastro_iniciado';

    const SENT = 'mdc_cadastro_enviado';

    /** O template do core => o da Rede. A fase de coleta de dados (start_data_collection_phase) segue a do core. */
    const REPLACES = ['start_registration' => self::STARTED, 'send_registration' => self::SENT];

    /** O modelo das mestras => o dos festejos. */
    const FESTIVITY_TEMPLATES = [
        self::STARTED => 'mdc_festejo_iniciado',
        self::SENT => 'mdc_festejo_enviado',
        Moderation::MAIL_RETURNED => 'mdc_festejo_pendente',
        Moderation::MAIL_RESENT => 'mdc_festejo_reenviado',
        Moderation::MAIL_CORRECTION_RECEIVED => 'mdc_festejo_correcao_recebida',
        Moderation::MAIL_APPROVED => 'mdc_festejo_aprovado',
    ];

    function __construct(private ProgramOpportunities $program = new ProgramOpportunities())
    {
    }

    /** @return array<string, string> o modelo => o título do e-mail */
    static function titles(): array
    {
        return [
            self::STARTED => i::__('[Rede de Mestras e Mestres] Seu cadastro foi iniciado'),
            self::SENT => i::__('[Rede de Mestras e Mestres] Recebemos o seu cadastro'),
            Moderation::MAIL_RETURNED => i::__('[Rede de Mestras e Mestres] Seu cadastro está pendente'),
            Moderation::MAIL_RESENT => i::__('[Rede de Mestras e Mestres] Cadastro corrigido para nova análise'),
            Moderation::MAIL_CORRECTION_RECEIVED => i::__('[Rede de Mestras e Mestres] Recebemos a sua correção'),
            Moderation::MAIL_APPROVED => i::__('[Rede de Mestras e Mestres] Seu cadastro foi aprovado'),
            'mdc_festejo_iniciado' => i::__('[Calendário de Festejos Populares] O cadastro do seu festejo foi iniciado'),
            'mdc_festejo_enviado' => i::__('[Calendário de Festejos Populares] Recebemos o cadastro do seu festejo'),
            'mdc_festejo_pendente' => i::__('[Calendário de Festejos Populares] O cadastro do seu festejo está pendente'),
            'mdc_festejo_reenviado' => i::__('[Calendário de Festejos Populares] Festejo corrigido para nova análise'),
            'mdc_festejo_correcao_recebida' => i::__('[Calendário de Festejos Populares] Recebemos a correção do seu festejo'),
            'mdc_festejo_aprovado' => i::__('[Calendário de Festejos Populares] O cadastro do seu festejo foi aprovado'),
        ];
    }

    // Registra os modelos do programa no mailer do core.
    static function register(): void
    {
        $app = App::i();

        foreach (self::titles() as $template => $title) {
            $app->config['mailer.templates'][$template] = ['title' => $title, 'template' => "{$template}.html"];
        }
    }

    // O modelo da inscrição: o dos festejos na oportunidade dos festejos; senão, o das mestras recebido.
    function template(Registration $registration, string $masters): string
    {
        return $this->isFestivity($registration) ? self::FESTIVITY_TEMPLATES[$masters] : $masters;
    }

    /** O aviso do sino do tipo de e-mail (o modelo das mestras), com os `%s` na mesma ordem nas duas oportunidades. */
    function notice(Registration $registration, string $masters): string
    {
        $festivity = $this->isFestivity($registration);

        return match ($masters) {
            Moderation::MAIL_RETURNED => $festivity
                ? i::__('O cadastro do seu festejo está pendente: um ou mais dados não foram comprovados. <a href="%s">Veja o motivo e reenvie</a>.')
                : i::__('Seu cadastro está pendente: um ou mais dados não foram comprovados. <a href="%s">Veja o motivo e reenvie</a>.'),
            Moderation::MAIL_RESENT => $festivity
                ? i::__('O cadastro do festejo %s foi corrigido e reenviado. <a href="%s">Avalie de novo</a>.')
                : i::__('O cadastro %s foi corrigido e reenviado pelo mestre. <a href="%s">Avalie de novo</a>.'),
            Moderation::MAIL_CORRECTION_RECEIVED => $festivity
                ? i::__('Recebemos a correção do cadastro do seu festejo, que volta para a moderação. <a href="%s">Acompanhe o cadastro</a>.')
                : i::__('Recebemos a correção do seu cadastro, que volta para a moderação. <a href="%s">Acompanhe o seu cadastro</a>.'),
            Moderation::MAIL_APPROVED => $festivity
                ? i::__('O cadastro do seu festejo no Calendário de Festejos Populares foi aprovado. <a href="%s">Veja o cadastro</a>.')
                : i::__('Seu cadastro na Rede de Mestras e Mestres foi aprovado. <a href="%s">Veja o seu cadastro</a>.'),
        };
    }

    private function isFestivity(Registration $registration): bool
    {
        return $this->program->of($registration->opportunity) instanceof FestivityOpportunity;
    }
}
