<?php
/**
 * "Meus festejos" (Controller::GET_myFestivities, `/meus-festejos/`): as inscrições de festejo de quem tem a conta,
 * no painel.
 *
 * @var \MapasCulturais\App $app
 * @var \MapasCulturais\Themes\BaseV2\Theme $this
 */

use MapasCulturais\i;

$this->import('
    mc-icon
    mdc-my-festivities
');

$this->breadcrumb = [
    ['label' => i::__('Painel de Controle'), 'url' => $app->createUrl('panel', 'index')],
    ['label' => i::__('Meus festejos')],
];
?>
<div class="panel-page">
    <header class="panel-page__header">
        <div class="panel-page__header-title">
            <div class="title">
                <div class="title__icon event__background"><mc-icon name="event"></mc-icon></div>
                <h1 class="title__title"><?php i::_e('Meus festejos') ?></h1>
            </div>
        </div>
        <p class="panel-page__header-subtitle">
            <?php i::_e('Os festejos que você cadastrou no Calendário, com a situação na moderação. O festejo aprovado aparece publicado.') ?>
        </p>
    </header>

    <mdc-my-festivities></mdc-my-festivities>
</div>
