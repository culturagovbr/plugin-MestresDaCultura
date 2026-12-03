<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    mc-accordion
    mc-alert
    mc-icon
    mdc-selected-tree
    mc-loading
');
?>
<div class="mdc-festivity-classification mdc-festivity-choices" role="group" :aria-label="fieldLabel || undefined">
    <mc-loading :condition="loading">{{text('carregando')}}</mc-loading>
    <mc-alert v-if="failed" type="danger">{{text('falha')}}</mc-alert>
    <mc-alert v-if="removed.length" type="warning">{{format('removidos', removed.join(', '))}}</mc-alert>
    <mc-alert v-if="moved.length" type="warning">{{format('movidos', moved.join(', '))}}</mc-alert>

    <template v-if="tree">
        <div class="mdc-festivity-choices__selected">
            <span class="mdc-festivity-choices__selected-title">{{text('selecionados')}}</span>
            <mdc-selected-tree :items="selected" :empty="text('nenhum')" :disabled="disabled"></mdc-selected-tree>
        </div>

        <!-- Um segmento só, pelo rádio; a chave muda com a escolha, e o acordeão abre junto. -->
        <mc-accordion v-for="(item, index) in tree" :key="item.id + (segment === item.id ? '-marcado' : '')" :open="segment === item.id" class="mdc-festivity-choices__segment">
            <template #title>
                <label class="mdc-festivity-choices__segment-title" @click.stop>
                    <input type="radio" :name="'mdc-festivity-segment-' + uid" :ref="'segment-' + item.id" :checked="segment === item.id" :disabled="disabled" @change="chooseSegment(item)">
                    {{index + 1}}. {{item.name}}
                </label>
            </template>
            <template #content>
                <div v-if="segment === item.id" class="mdc-festivity-choices__list">
                    <p class="mdc-festivity-choices__hint">{{text('ate duas')}}</p>
                    <template v-for="typology in item.children" :key="typology.id">
                        <label class="check-row" :class="{ selected: typologies.includes(typology.id) }">
                            <input type="checkbox" :checked="typologies.includes(typology.id)" :disabled="disabled || (isFull && !typologies.includes(typology.id))" @change="toggle(typology.id)">
                            {{typology.name}}
                        </label>

                        <!-- As subtipologias da tipologia marcada, no molde das listas da Atuação. -->
                        <div v-if="typologies.includes(typology.id) && typology.children?.length" class="subtipologia-box">
                            <div class="mdc-acting-list" role="group" :aria-labelledby="'mdc-festivity-below-' + uid + '-' + typology.id">
                                <span class="mdc-acting-list__title">
                                    <span :id="'mdc-festivity-below-' + uid + '-' + typology.id">{{format('titulo subtipologias', typology.name)}}</span>
                                    <button type="button" class="mdc-help" :aria-expanded="helpOpen[typology.id] ? 'true' : 'false'" :aria-controls="'mdc-festivity-below-help-' + uid + '-' + typology.id"
                                        :title="text('ver explicacao')" :aria-label="text('ver explicacao')" @click.prevent.stop="helpOpen[typology.id] = !helpOpen[typology.id]">?</button>
                                </span>
                                <p v-if="helpOpen[typology.id]" :id="'mdc-festivity-below-help-' + uid + '-' + typology.id" class="field__description mdc-help-text">{{text('ajuda subtipologia')}}</p>

                                <label v-for="child in typology.children" :key="child.id" class="check-row" :class="{ selected: choiceOf(typology.id).ids.includes(child.id) }">
                                    <input type="checkbox" :checked="choiceOf(typology.id).ids.includes(child.id)" :disabled="disabled" @change="toggleBelow(typology.id, child.id)">
                                    {{child.name}}
                                </label>
                                <label class="check-row" :class="{ selected: choiceOf(typology.id).unidentified }">
                                    <input type="checkbox" :checked="choiceOf(typology.id).unidentified" :disabled="disabled" @change="setUnidentified(typology.id, $event.target.checked)">
                                    {{text('nao identificado')}}
                                </label>
                                <label class="check-row" :class="{ selected: choiceOf(typology.id).open || choiceOf(typology.id).text }">
                                    <input type="checkbox" :checked="choiceOf(typology.id).open || !!choiceOf(typology.id).text" :disabled="disabled" @change="setBelowOpen(typology.id, $event.target.checked); focusOn($event.target.checked, 'mdc-festivity-below-other-' + uid + '-' + typology.id)">
                                    {{text('outro informar')}}
                                </label>
                                <div v-if="choiceOf(typology.id).open || choiceOf(typology.id).text" class="field mdc-acting-list__other">
                                    <label :for="'mdc-festivity-below-other-' + uid + '-' + typology.id">{{text('informe subtipologia')}} <span class="required">{{text('obrigatorio')}}</span></label>
                                    <input type="text" :id="'mdc-festivity-below-other-' + uid + '-' + typology.id" :value="choiceOf(typology.id).text" :maxlength="otherMaxLength" :disabled="disabled" aria-required="true" @change="setBelowText(typology.id, $event.target.value)">
                                </div>
                            </div>
                        </div>
                    </template>
                    <label class="check-row" :class="{ selected: unidentified }">
                        <input type="checkbox" :checked="unidentified" :disabled="disabled" @change="setTypologyUnidentified($event.target.checked)">
                        {{text('nao identificado')}}
                    </label>
                    <label class="check-row" :class="{ selected: otherOpen }">
                        <input type="checkbox" :checked="otherOpen" :disabled="disabled || (isFull && !otherOpen)" @change="setOtherOpen($event.target.checked); focusOn($event.target.checked, 'mdc-festivity-typology-other-' + uid)">
                        {{text('outro informar')}}
                    </label>
                    <div v-if="otherOpen" class="field mdc-acting-list__other">
                        <label :for="'mdc-festivity-typology-other-' + uid">{{text('informe tipologia')}} <span class="required">{{text('obrigatorio')}}</span></label>
                        <input type="text" :id="'mdc-festivity-typology-other-' + uid" :value="other" :maxlength="otherMaxLength" :disabled="disabled" aria-required="true" @change="setOther($event.target.value)">
                    </div>

                    <!-- Abaixo da tipologia escrita, só "Outro (informar)". -->
                    <div v-if="other" class="subtipologia-box">
                        <div class="mdc-acting-list" role="group" :aria-labelledby="'mdc-festivity-below-' + uid + '-outra'">
                            <span class="mdc-acting-list__title">
                                <span :id="'mdc-festivity-below-' + uid + '-outra'">{{format('titulo subtipologias', other)}}</span>
                            </span>
                            <label class="check-row" :class="{ selected: otherBelowOpen || otherBelow }">
                                <input type="checkbox" :checked="otherBelowOpen || !!otherBelow" :disabled="disabled" @change="setOtherBelowOpen($event.target.checked); focusOn($event.target.checked, 'mdc-festivity-below-other-' + uid + '-outra')">
                                {{text('outro informar')}}
                            </label>
                            <div v-if="otherBelowOpen || otherBelow" class="field mdc-acting-list__other">
                                <label :for="'mdc-festivity-below-other-' + uid + '-outra'">{{text('informe subtipologia')}} <span class="required">{{text('obrigatorio')}}</span></label>
                                <input type="text" :id="'mdc-festivity-below-other-' + uid + '-outra'" :value="otherBelow" :maxlength="otherMaxLength" :disabled="disabled" aria-required="true" @change="setOtherBelow($event.target.value)">
                            </div>
                        </div>
                    </div>
                </div>
                <p v-else class="mdc-festivity-choices__empty">{{format('fechado', item.children.length)}}</p>
            </template>
        </mc-accordion>
    </template>
</div>
