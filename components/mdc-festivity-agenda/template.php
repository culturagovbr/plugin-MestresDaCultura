<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

$this->import('
    entity-field
    entity-location
    mc-alert
    mc-icon
    mc-loading
');
?>
<div class="mdc-festivity-agenda" role="group" :aria-label="fieldLabel || undefined">
    <ol v-if="periods.length" class="mdc-festivity-agenda__list">
        <li v-for="(period, index) in periods" :key="index" class="mdc-festivity-agenda__item">
            <div class="mdc-festivity-agenda__when">
                <strong>{{describe(period)}}</strong>
                <span>{{labelOf(placeOf(period.local))}}</span>
            </div>
            <button v-if="!disabled" type="button" :ref="'remove-' + index" class="button button--text button--sm button--icon" :aria-label="text('remover') + ' ' + describe(period)" @click="remove(index)">
                <mc-icon name="trash"></mc-icon> {{text('remover')}}
            </button>
        </li>
    </ol>
    <p v-else class="mdc-festivity-agenda__empty">{{text('vazia')}}</p>

    <template v-if="!disabled">
        <mc-loading :condition="loading">{{text('carregando')}}</mc-loading>
        <mc-alert v-if="failed" type="warning">{{text('falha leitura')}}</mc-alert>

        <div v-if="adding" class="mdc-festivity-agenda__new">
            <div class="mdc-festivity-agenda__dates">
                <div class="field">
                    <label class="field__title" :for="ids + '-inicio'">{{text('inicio')}}</label>
                    <input :id="ids + '-inicio'" :aria-invalid="invalid === 'inicio' || undefined" :aria-describedby="invalid === 'inicio' ? ids + '-erro' : undefined" required type="date" v-model="startsOn">
                </div>
                <div class="field">
                    <label class="field__title" :for="ids + '-fim'">{{text('fim')}}</label>
                    <input :id="ids + '-fim'" :aria-invalid="invalid === 'fim' || undefined" :aria-describedby="invalid === 'fim' ? ids + '-erro' : undefined" type="date" v-model="until" :min="startsOn">
                </div>
                <div class="field">
                    <label class="field__title" :for="ids + '-hora-inicio'">{{text('horario inicio')}}</label>
                    <input :id="ids + '-hora-inicio'" :aria-invalid="invalid === 'hora-inicio' || undefined" :aria-describedby="invalid === 'hora-inicio' ? ids + '-erro' : undefined" required type="time" v-model="startsAt">
                </div>
                <div class="field">
                    <label class="field__title" :for="ids + '-hora-fim'">{{text('horario fim')}}</label>
                    <input :id="ids + '-hora-fim'" :aria-invalid="invalid === 'hora-fim' || undefined" :aria-describedby="invalid === 'hora-fim' ? ids + '-erro' : undefined" type="time" v-model="endsAt">
                </div>
            </div>

            <div class="field">
                <label class="field__title" :for="ids + '-local'">{{text('local')}}</label>
                <select :id="ids + '-local'" :aria-invalid="invalid === 'local' || undefined" :aria-describedby="invalid === 'local' ? ids + '-erro' : undefined" v-model="placeKey" @change="choosePlace">
                    <option value="">{{text('escolha o local')}}</option>
                    <option v-for="place in choices" :key="place.chave" :value="place.chave">{{labelOf(place)}}</option>
                    <option value="novo">{{text('novo local')}}</option>
                </select>
            </div>

            <div v-if="placeKey === 'novo' && newPlace" class="mdc-festivity-agenda__place">
                <entity-field :entity="newPlace" prop="name" :label="text('nome do local')" :field-description="text('nome do local dica')"></entity-field>
                <entity-location :entity="newPlace" editable hide-label></entity-location>
            </div>

            <p v-if="error" :id="ids + '-erro'" class="field__error" role="alert">{{error}}</p>

            <div class="mdc-festivity-agenda__actions">
                <button type="button" class="button button--primary-outline button--sm" @click="cancel">{{text('cancelar')}}</button>
                <button type="button" class="button button--primary button--sm" :aria-describedby="ids + '-dica'" @click="add">{{text('adicionar')}}</button>
            </div>
            <small :id="ids + '-dica'" class="mdc-festivity-agenda__hint">{{text('dica adicionar')}}</small>
        </div>
        <button v-else-if="!loading" ref="start" type="button" class="button button--primary-outline button--icon mdc-festivity-agenda__start" @click="start">
            <mc-icon name="add"></mc-icon> {{text('novo periodo')}}
        </button>
    </template>
    <p class="sr-only" role="status">{{announcement}}</p>
</div>
