<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

use MapasCulturais\i;
use MDC\Services\FestivityUpdate;

$this->import('
    entity-field
');
?>
<section class="mdc-moderation-queue-config mdc-festivity-update-config">
    <h4 class="mdc-moderation-queue-config__title"><?= i::__('Atualização do festejo aprovado') ?></h4>
    <p class="mdc-moderation-queue-config__description"><?= i::__('Libera ou fecha o botão "Atualizar festejo" para os donos de festejos aprovados. Sem datas, vale enquanto estiver liberada. A atualização já aberta e a correção da devolvida seguem liberadas.') ?></p>

    <entity-field :entity="entity" prop="<?= FestivityUpdate::OPEN_KEY ?>" type="checkbox" :autosave="300"></entity-field>
    <div v-if="entity.<?= FestivityUpdate::OPEN_KEY ?>" class="mdc-festivity-update-config__period">
        <entity-field :entity="entity" prop="<?= FestivityUpdate::FROM_KEY ?>" :autosave="300"></entity-field>
        <entity-field :entity="entity" prop="<?= FestivityUpdate::UNTIL_KEY ?>" :autosave="300"></entity-field>
    </div>
</section>
