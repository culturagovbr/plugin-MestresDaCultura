// Na lista de estados da cidade da mestra, só os da região escolhida; a cidade de fora da região é limpa.
import { patchTemplate } from './lib/patch-template';

(function () {
    const component = app.component('select-municipio');

    if (!component?.methods?.loadStates) {
        return;
    }

    const loadStates = component.methods.loadStates;

    component.methods.loadStates = function () {
        loadStates.call(this);
        this.mdcFilterStates();
    };

    component.methods.mdcFilterStates = function () {
        const ufs = ($MAPAS.config.mdcAddressRegions ?? {})[this.mdcRegion];
        const all = Object.values(this.ibge);

        this.states = ufs ? all.filter((state) => ufs.includes(state.sigla)) : all;

        if (ufs && this.selectedState && !ufs.includes(this.selectedState)) {
            this.selectedState = null;
            this.selectedCity = null;
            this.cities = [];
            this.$emit('change', null);
        }
    };

    // A lista de estados é recriada a cada região, como a de municípios a cada estado.
    patchTemplate('select-municipio', [['<mc-select placeholder', `<mc-select :key="'state-select-' + (mdcRegion || '')" placeholder`]], {
        computed: {
            // A resposta da pergunta da região, só na pergunta da cidade da mestra; as duas achadas pela marca.
            mdcRegion() {
                const fields = $MAPAS.config.registrationForm?.fields ?? [];
                const city = fields.find((item) => item.fieldName === this.prop)?.config?.mdcAddress === 'city';
                const region = fields.find((item) => item.config?.mdcAddress === 'region');

                return city && region ? this.entity[region.fieldName] : null;
            },
        },

        watch: {
            mdcRegion() {
                this.mdcFilterStates();
            },
        },
    });
})();
