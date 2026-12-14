// Quantos anos aparecem de início; cada "Anos anteriores" dobra.
const MDC_YEARS_PAGE = 15;

app.component('mdc-festivity-years', {
    template: $TEMPLATES['mdc-festivity-years'],
    emits: ['change'],

    props: {
        entity: {
            type: Entity,
            required: true,
        },
        prop: {
            type: String,
            required: true,
        },
        disabled: {
            type: Boolean,
            default: false,
        },
        // O rótulo do `entity-field`, que nomeia o grupo.
        fieldLabel: {
            type: String,
            default: '',
        },
    },

    setup() {
        const text = Utils.getTexts('mdc-festivity-years');
        return { text, config: $MAPAS.config.mdcFestivityYears };
    },

    data() {
        return {
            shown: MDC_YEARS_PAGE,
        };
    },

    computed: {
        selected() {
            return (String(this.entity[this.prop] || '').match(/\d{4}/g) || []).map(Number);
        },

        // O ano da primeira realização respondido e válido, ou o mínimo.
        first() {
            const field = ($MAPAS.config.registrationForm?.fields || []).find(item => item.config?.mdcEventKey === this.config.firstYearKey);
            const first = Number(field ? this.entity[field.fieldName] : NaN);

            return Number.isInteger(first) && first >= this.config.min && first <= this.config.current ? first : this.config.min;
        },

        // Do ano atual para trás, até o primeiro ano; um ano marcado fora da faixa fica à vista.
        years() {
            const from = Math.max(this.first, this.config.current - this.shown + 1);
            const years = new Set(this.selected);

            for (let year = this.config.current; year >= from; year--) {
                years.add(year);
            }

            return [...years].sort((a, b) => b - a);
        },

        hasEarlier() {
            return this.config.current - this.shown + 1 > this.first;
        },
    },

    methods: {
        toggle(year) {
            if (this.disabled) {
                return;
            }

            const selected = this.selected.includes(year)
                ? this.selected.filter(item => item !== year)
                : [...this.selected, year];

            this.$emit('change', selected.length ? selected.sort((a, b) => a - b).join(', ') : null);
        },
    },
});
