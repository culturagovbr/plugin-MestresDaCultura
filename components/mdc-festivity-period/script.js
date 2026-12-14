app.component('mdc-festivity-period', {
    template: $TEMPLATES['mdc-festivity-period'],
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
        const text = Utils.getTexts('mdc-festivity-period');
        return { text, config: $MAPAS.config.mdcFestivityPeriod };
    },

    data() {
        return {
            // Os meses de cada seletor, na posição em que foram escolhidos.
            slots: [],
        };
    },

    computed: {
        name() {
            return `mdc-festivity-period-${this.entity.id || this.entity.__objectId}-${this.prop}`;
        },

        // A resposta gravada, em objeto ou em texto JSON.
        value() {
            const value = this.entity[this.prop];

            if (typeof value === 'string') {
                try {
                    return JSON.parse(value) || {};
                } catch {
                    return {};
                }
            }

            return value || {};
        },

        periodicity() {
            return this.value.periodicidade || '';
        },

        count() {
            return this.config.periodicities.find(item => item.key === this.periodicity)?.months || 0;
        },
    },

    watch: {
        value: {
            immediate: true,
            handler(value) {
                const chosen = (value.meses || []).map(Number);
                const filled = this.slots.filter(Boolean);

                if (filled.length !== chosen.length || filled.some(month => !chosen.includes(month))) {
                    this.slots = chosen;
                }
            },
        },
    },

    methods: {
        month(index) {
            return this.slots[index] || '';
        },

        monthLabel(index) {
            if (this.count === 1) {
                return this.text('mes');
            }

            return index === 0 ? this.text('primeiro mes') : this.text('segundo mes');
        },

        // O mês escolhido no outro seletor.
        taken(index, number) {
            return this.slots.some((month, other) => other !== index && month === Number(number));
        },

        choose(periodicity) {
            const count = this.config.periodicities.find(item => item.key === periodicity)?.months || 0;
            this.slots = this.slots.slice(0, count);
            this.emit(periodicity);
        },

        setMonth(index, month) {
            const slots = Array.from({ length: this.count }, (_, slot) => this.slots[slot] || null);
            slots[index] = month ? Number(month) : null;
            this.slots = slots;
            this.emit(this.periodicity);
        },

        emit(periodicity) {
            this.$emit('change', periodicity ? { periodicidade: periodicity, meses: this.slots.filter(Boolean) } : null);
        },
    },
});
