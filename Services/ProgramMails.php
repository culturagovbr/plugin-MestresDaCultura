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

    /** O aviso do sino da recusa desfeita para rascunho; o e-mail é o mesmo da recusa desfeita. */
    const UNREFUSED_DRAFT = 'mdc_recusa_desfeita_rascunho';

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
        Moderation::MAIL_REFUSED => 'mdc_festejo_recusado',
        Moderation::MAIL_UNREFUSED => 'mdc_festejo_recusa_desfeita',
        Moderation::MAIL_UPDATE_RECEIVED => 'mdc_festejo_alteracao_recebida',
        Moderation::MAIL_UPDATE_TO_REVIEW => 'mdc_festejo_alteracao_para_analise',
        Moderation::MAIL_UPDATE_APPROVED => 'mdc_festejo_alteracao_aprovada',
        Moderation::MAIL_UPDATE_REFUSED => 'mdc_festejo_alteracao_reprovada',
    ];

    function __construct(private ProgramOpportunities $program = new ProgramOpportunities())
    {
    }

    /** @return array<string, string> o modelo => o título do e-mail */
    static function titles(): array
    {
        return [
            self::STARTED => i::__('[Rede Nacional de Mestras e Mestres] Seu cadastro foi iniciado'),
            self::SENT => i::__('[Rede Nacional de Mestras e Mestres] Recebemos o seu cadastro'),
            Moderation::MAIL_RETURNED => i::__('[Rede Nacional de Mestras e Mestres] Seu cadastro está pendente'),
            Moderation::MAIL_RESENT => i::__('[Rede Nacional de Mestras e Mestres] Cadastro corrigido para nova análise'),
            Moderation::MAIL_CORRECTION_RECEIVED => i::__('[Rede Nacional de Mestras e Mestres] Recebemos a sua correção'),
            Moderation::MAIL_APPROVED => i::__('[Rede Nacional de Mestras e Mestres] Seu cadastro foi aprovado'),
            Moderation::MAIL_REFUSED => i::__('[Rede Nacional de Mestras e Mestres] Seu cadastro foi recusado'),
            'mdc_festejo_iniciado' => i::__('[Calendário de Festejos Populares] O cadastro do seu festejo foi iniciado'),
            'mdc_festejo_enviado' => i::__('[Calendário de Festejos Populares] Recebemos o cadastro do seu festejo'),
            'mdc_festejo_pendente' => i::__('[Calendário de Festejos Populares] O cadastro do seu festejo está pendente'),
            'mdc_festejo_reenviado' => i::__('[Calendário de Festejos Populares] Festejo corrigido para nova análise'),
            'mdc_festejo_correcao_recebida' => i::__('[Calendário de Festejos Populares] Recebemos a correção do seu festejo'),
            'mdc_festejo_aprovado' => i::__('[Calendário de Festejos Populares] O cadastro do seu festejo foi aprovado'),
            'mdc_festejo_recusado' => i::__('[Calendário de Festejos Populares] O cadastro do seu festejo foi recusado'),
            Moderation::MAIL_UNREFUSED => i::__('[Rede Nacional de Mestras e Mestres] A recusa do seu cadastro foi desfeita'),
            'mdc_festejo_recusa_desfeita' => i::__('[Calendário de Festejos Populares] A recusa do seu festejo foi desfeita'),
            Moderation::MAIL_UPDATE_RECEIVED => i::__('[Rede Nacional de Mestras e Mestres] Recebemos a sua alteração'),
            Moderation::MAIL_UPDATE_TO_REVIEW => i::__('[Rede Nacional de Mestras e Mestres] Alteração de cadastro para análise'),
            Moderation::MAIL_UPDATE_APPROVED => i::__('[Rede Nacional de Mestras e Mestres] Sua alteração foi aprovada'),
            Moderation::MAIL_UPDATE_REFUSED => i::__('[Rede Nacional de Mestras e Mestres] Sua alteração foi reprovada'),
            'mdc_festejo_alteracao_recebida' => i::__('[Calendário de Festejos Populares] Recebemos a alteração do seu festejo'),
            'mdc_festejo_alteracao_para_analise' => i::__('[Calendário de Festejos Populares] Alteração de festejo para análise'),
            'mdc_festejo_alteracao_aprovada' => i::__('[Calendário de Festejos Populares] A alteração do seu festejo foi aprovada'),
            'mdc_festejo_alteracao_reprovada' => i::__('[Calendário de Festejos Populares] A alteração do seu festejo foi reprovada'),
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
        return $this->program->isFestivityOpportunity($registration->opportunity) ? self::FESTIVITY_TEMPLATES[$masters] : $masters;
    }

    /** O aviso do sino do tipo de e-mail (o modelo das mestras), com os `%s` na mesma ordem nas duas oportunidades. */
    function notice(Registration $registration, string $masters): string
    {
        $festivity = $this->program->isFestivityOpportunity($registration->opportunity);

        return match ($masters) {
            Moderation::MAIL_RETURNED => $festivity
                ? i::__('O cadastro do seu festejo está pendente: um ou mais dados não foram comprovados. <a href="%s">Veja o motivo e reenvie</a>.')
                : i::__('Seu cadastro está pendente: um ou mais dados não foram comprovados. <a href="%s">Veja o motivo e reenvie</a>.'),
            Moderation::MAIL_RESENT => $festivity
                ? i::__('O cadastro do festejo %s foi corrigido e reenviado. <a href="%s">Avalie de novo</a>.')
                : i::__('O cadastro %s foi corrigido e reenviado pela Mestra ou pelo Mestre. <a href="%s">Avalie de novo</a>.'),
            Moderation::MAIL_CORRECTION_RECEIVED => $festivity
                ? i::__('Recebemos a correção do cadastro do seu festejo, que volta para a moderação. <a href="%s">Acompanhe o cadastro</a>.')
                : i::__('Recebemos a correção do seu cadastro, que volta para a moderação. <a href="%s">Acompanhe o seu cadastro</a>.'),
            Moderation::MAIL_APPROVED => $festivity
                ? i::__('O cadastro do seu festejo no Calendário de Festejos Populares foi aprovado. <a href="%s">Veja o cadastro</a>.')
                : i::__('Seu cadastro na Rede Nacional de Mestras e Mestres foi aprovado. <a href="%s">Veja o seu cadastro</a>.'),
            Moderation::MAIL_REFUSED => $festivity
                ? i::__('O cadastro do seu festejo foi recusado pela moderação. <a href="%s">Veja o cadastro</a>.')
                : i::__('Seu cadastro na Rede Nacional de Mestras e Mestres foi recusado pela moderação. <a href="%s">Veja o seu cadastro</a>.'),
            Moderation::MAIL_UNREFUSED => $festivity
                ? i::__('A recusa do seu festejo foi desfeita, e o cadastro voltou para análise. <a href="%s">Acompanhe o cadastro</a>.')
                : i::__('A recusa do seu cadastro foi desfeita, e ele voltou para análise. <a href="%s">Acompanhe o seu cadastro</a>.'),
            Moderation::MAIL_UPDATE_RECEIVED => $festivity
                ? i::__('Recebemos a alteração do cadastro do seu festejo, que vai para a moderação. O festejo segue no ar como foi aprovado. <a href="%s">Acompanhe o cadastro</a>.')
                : i::__('Recebemos a alteração do seu cadastro, que vai para a moderação. Seu perfil segue na Rede como foi aprovado. <a href="%s">Acompanhe o seu cadastro</a>.'),
            Moderation::MAIL_UPDATE_TO_REVIEW => $festivity
                ? i::__('O festejo %s enviou uma alteração do cadastro aprovado. <a href="%s">Avalie a alteração</a>.')
                : i::__('O cadastro %s enviou uma alteração do cadastro aprovado. <a href="%s">Avalie a alteração</a>.'),
            Moderation::MAIL_UPDATE_APPROVED => $festivity
                ? i::__('A alteração do cadastro do seu festejo foi aprovada e já está no Calendário. <a href="%s">Veja o cadastro</a>.')
                : i::__('A alteração do seu cadastro foi aprovada e já está no seu perfil na Rede. <a href="%s">Veja o seu cadastro</a>.'),
            Moderation::MAIL_UPDATE_REFUSED => $festivity
                ? i::__('A alteração do cadastro do seu festejo foi reprovada; o festejo segue como foi aprovado. <a href="%s">Veja os motivos</a>.')
                : i::__('A alteração do seu cadastro foi reprovada; o cadastro segue como foi aprovado. <a href="%s">Veja os motivos</a>.'),
            self::UNREFUSED_DRAFT => $festivity
                ? i::__('A recusa do seu festejo foi desfeita, e o cadastro voltou para você completar e enviar de novo. <a href="%s">Abra o cadastro</a>.')
                : i::__('A recusa do seu cadastro foi desfeita, e ele voltou para você completar e enviar de novo. <a href="%s">Abra o seu cadastro</a>.'),
        };
    }
}
