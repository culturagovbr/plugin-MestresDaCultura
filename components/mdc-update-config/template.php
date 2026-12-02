<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

use MapasCulturais\i;
use MDC\Services\ApprovedUpdate;

$this->import('
    entity-field
');
?>
<section class="mdc-moderation-queue-config mdc-update-config">
    <h4 class="mdc-moderation-queue-config__title"><?= i::__('Atualização do festejo aprovado') ?></h4>
    <p class="mdc-moderation-queue-config__description"><?= i::__('Libera ou fecha o botão "Atualizar festejo" para os donos de festejos aprovados. Sem datas, vale enquanto estiver liberada. A atualização já aberta e a correção da devolvida seguem liberadas.') ?></p>

    <entity-field :entity="entity" prop="<?= ApprovedUpdate::OPEN_KEY ?>" type="checkbox" :autosave="300"></entity-field>
    <div v-if="entity.<?= ApprovedUpdate::OPEN_KEY ?>" class="mdc-update-config__period">
        <entity-field :entity="entity" prop="<?= ApprovedUpdate::FROM_KEY ?>" :autosave="300"></entity-field>
        <entity-field :entity="entity" prop="<?= ApprovedUpdate::UNTIL_KEY ?>" :autosave="300"></entity-field>
    </div>
</section>
