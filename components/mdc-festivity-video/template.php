<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

use MapasCulturais\i;

$this->import('
    mc-confirm-button
    mc-icon
    mc-popover
');
?>
<div class="entity-gallery mdc-festivity-video">
    <label class="entity-gallery__title"><?php i::_e('Galeria de vídeo') ?></label>

    <div v-if="videos.length" class="entity-gallery__list">
        <div v-for="(video, index) in videos" :key="index" class="entity-gallery__list--video">
            <a :href="video.value" target="_blank" rel="noopener noreferrer">
                <div class="entity-gallery__list--video-img">
                    <img v-if="thumbnail(video)" :src="thumbnail(video)" :alt="video.title">
                </div>
                <p class="entity-gallery__list--video-label">{{ video.title }}</p>
            </a>
            <div v-if="!disabled" class="entity-gallery__list--video-actions">
                <mc-popover openside="down-right">
                    <template #button="popover">
                        <a @click="edit(index); popover.toggle()" :aria-label="text('editar titulo') + ': ' + video.title"><mc-icon name="edit"></mc-icon></a>
                    </template>
                    <template #default="popover">
                        <form @submit.prevent="save(popover)">
                            <div class="grid-12">
                                <div class="col-12">
                                    <div class="field">
                                        <label><?php i::_e('Título do vídeo') ?></label>
                                        <input v-model="draft.title" type="text">
                                    </div>
                                </div>
                                <button class="col-6 button button--text" type="reset" @click="popover.close()"><?php i::_e('Cancelar') ?></button>
                                <button class="col-6 button button--primary" type="submit"><?php i::_e('Confirmar') ?></button>
                            </div>
                        </form>
                    </template>
                </mc-popover>
                <mc-confirm-button @confirm="remove(index)">
                    <template #button="{ open }">
                        <a @click="open()" :aria-label="text('remover') + ': ' + video.title"><mc-icon name="trash"></mc-icon></a>
                    </template>
                    <template #message>
                        <?php i::_e('Deseja remover este vídeo?') ?>
                    </template>
                </mc-confirm-button>
            </div>
        </div>
    </div>

    <div v-if="!disabled" class="entity-gallery__addNew">
        <mc-popover openside="right-up" title="<?php i::esc_attr_e('Adicionar vídeo') ?>">
            <template #button="popover">
                <a @click="edit(null); popover.toggle()" class="button button--primary button--icon button--primary-outline">
                    <mc-icon name="add"></mc-icon>
                    <?php i::_e('Adicionar vídeo') ?>
                </a>
            </template>
            <template #default="popover">
                <form @submit.prevent="save(popover)">
                    <div class="grid-12">
                        <div class="col-12">
                            <div class="field">
                                <label><?php i::_e('URL do vídeo') ?></label>
                                <input v-model="draft.value" type="url">
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="field">
                                <label><?php i::_e('Título do vídeo') ?></label>
                                <input v-model="draft.title" type="text">
                            </div>
                        </div>
                        <button class="col-6 button button--text" type="reset" @click="popover.close()"><?php i::_e('Cancelar') ?></button>
                        <button class="col-6 button button--primary" type="submit"><?php i::_e('Confirmar') ?></button>
                    </div>
                </form>
            </template>
        </mc-popover>
    </div>
</div>
