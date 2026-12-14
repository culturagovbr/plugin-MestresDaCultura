<?php
/**
 * Cadastro do programa fora do ar (Controller::GET_index e GET_festivity): período fechado, oportunidade não publicada
 * ou não configurada. O motivo fica no log; a pessoa vê só o aviso e o contato do suporte.
 *
 * @var \MapasCulturais\Themes\BaseV2\Theme $this
 * @var bool $festivity o cadastro de festejo
 */

use MapasCulturais\i;

$this->layout = 'default';

$this->import('
    mc-link
');
?>
<div class="error-page mdc-unavailable">
    <div class="error-card">
        <div class="content">
            <div class="left">
                <h1 class="left__title"><?= i::__('Cadastro indisponível') ?></h1>
                <div class="error-footer">
                    <div class="message-error">
                        <p class="text"><?= empty($festivity)
                            ? i::__('O cadastro na Rede Nacional de Mestras e Mestres não está aberto neste momento. Tente novamente mais tarde.')
                            : i::__('O cadastro de festejos no Calendário não está aberto neste momento. Tente novamente mais tarde.') ?></p>
                        <p class="text"><?= sprintf(i::__('Se precisar de ajuda, escreva para %s.'), '<a href="mailto:suporte.mapa@cultura.gov.br">suporte.mapa@cultura.gov.br</a>') ?></p>
                    </div>
                    <div class="btn">
                        <mc-link route="panel/index" class="button button--primary btn-error"><?= i::__('Voltar ao Painel de controle') ?></mc-link>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
