app.component('mdc-festivity-agenda', {
    template: $TEMPLATES['mdc-festivity-agenda'],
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
        const text = Utils.getTexts('mdc-festivity-agenda');
        // Troca cada `%s` do texto pelo próximo valor.
        const format = (key, ...values) => values.reduce((s, v) => s.replace('%s', v), text(key));
        return { text, format, config: $MAPAS.config.mdcFestivityAgenda, statesAndCities: $MAPAS.config.statesAndCities || {} };
    },

    data() {
        const stored = this.storedValue();

        return {
            places: stored.locais,
            periods: stored.periodos,
            // Os locais publicados do dono da inscrição, para escolher.
            ownPlaces: [],
            adding: false,
            placeKey: '',
            newPlace: null,
            startsOn: '',
            until: '',
            startsAt: '',
            endsAt: '',
            error: '',
            // O campo do formulário com problema, que o erro descreve.
            invalid: '',
            loading: true,
            failed: false,
            announcement: '',
        };
    },

    computed: {
        ids() {
            return `${this.prop}-agenda`;
        },

        // Os locais para escolher: os da agenda que seguem disponíveis e os publicados do dono, sem repetir o id nem o nome
        // de um local novo da agenda.
        choices() {
            const listed = this.places.filter((place) => place.id).map((place) => place.id);
            const available = this.places.filter((place) => place.nome);
            const added = available.filter((place) => !place.id).map((place) => this.labelOf(place));
            const own = this.ownPlaces
                .filter((space) => !listed.includes(space.id))
                .map((space) => ({ chave: `l${space.id}`, id: space.id, nome: space.name, cidade: space.En_Municipio, uf: space.En_Estado }))
                .filter((place) => !added.includes(this.labelOf(place)));

            return [...available, ...own];
        },
    },

    async created() {
        if (this.disabled) {
            this.loading = false;
            return;
        }

        try {
            const owner = Number(this.entity.owner?.id ?? this.entity.owner);
            this.ownPlaces = owner ? await new API('space').find({
                '@select': 'id,name,En_Municipio,En_Estado',
                owner: `EQ(${owner})`,
                status: 'EQ(1)',
                subsite: `EQ(${Number(this.config?.subsiteId)})`,
                '@order': 'name ASC',
            }) : [];
        } catch {
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },

    methods: {
        // A resposta gravada: o objeto, ou o texto JSON dele.
        storedValue() {
            let value = this.entity[this.prop];

            if (typeof value === 'string') {
                try {
                    value = JSON.parse(value);
                } catch {
                    value = null;
                }
            }

            return {
                locais: Array.isArray(value?.locais) ? value.locais : [],
                periodos: Array.isArray(value?.periodos) ? value.periodos : [],
            };
        },

        placeOf(key) {
            return this.choices.find((place) => place.chave === key) ?? this.places.find((place) => place.chave === key);
        },

        labelOf(place) {
            if (!place?.nome) {
                return this.text(this.disabled ? 'local indisponivel' : 'local removido');
            }

            const region = [place.cidade, place.uf].filter(Boolean).join('/');

            return region ? `${place.nome} · ${region}` : place.nome;
        },

        // O texto do período, sem repetir o mês e o ano iguais: "3 a 5 de dezembro de 2026".
        describe(period) {
            const start = new Date(`${period.inicio}T12:00:00`);
            const end = period.fim && period.fim !== period.inicio ? new Date(`${period.fim}T12:00:00`) : null;
            const full = (date) => date.toLocaleDateString('pt-BR', { day: 'numeric', month: 'long', year: 'numeric' });
            let first = full(start);

            if (end && end.getFullYear() === start.getFullYear()) {
                first = end.getMonth() === start.getMonth()
                    ? String(start.getDate())
                    : start.toLocaleDateString('pt-BR', { day: 'numeric', month: 'long' });
            }

            const days = end ? this.format('de a', first, full(end)) : first;
            const hours = period.horaFim ? this.format('das as', period.horaInicio, period.horaFim) : this.format('a partir das', period.horaInicio);

            return `${days}, ${hours}`;
        },

        start() {
            this.adding = true;
            this.placeKey = this.choices.length === 1 ? this.choices[0].chave : '';
            this.choosePlace();
            this.$nextTick(() => document.getElementById(`${this.ids}-inicio`)?.focus());
        },

        // O local novo fica numa entidade sem gravar, só para o endereço e o CEP.
        choosePlace() {
            this.newPlace = null;

            if (this.placeKey === 'novo') {
                const place = new Entity('space');
                place.currentUserPermissions = { '@control': true };
                this.newPlace = place;
            }
        },

        cancel() {
            this.adding = false;
            this.error = '';
            this.invalid = '';
            this.placeKey = '';
            this.newPlace = null;
            this.startsOn = this.until = this.startsAt = this.endsAt = '';
            this.$nextTick(() => this.$refs.start?.focus());
        },

        // O primeiro problema do período: [mensagem, sufixo do campo]; sem problema, vazio.
        problem() {
            const place = this.newPlace;
            const cities = this.statesAndCities[place?.En_Estado]?.cities;

            if (!this.startsOn) {
                return [this.text('falta data'), 'inicio'];
            }
            if (!this.startsAt) {
                return [this.text('falta data'), 'hora-inicio'];
            }
            if (this.until && this.until < this.startsOn) {
                return [this.text('fim antes'), 'fim'];
            }
            if (this.endsAt && this.endsAt === this.startsAt) {
                return [this.text('termino igual'), 'hora-fim'];
            }
            if (!this.placeKey) {
                return [this.text('falta local'), 'local'];
            }
            if (this.placeKey === 'novo' && (!place.name?.trim() || !place.En_Estado || !place.En_Municipio)) {
                return [this.text('falta endereco'), 'local'];
            }
            if (this.placeKey === 'novo' && cities && !cities.includes(place.En_Municipio)) {
                return [this.text('cidade fora da lista'), 'local'];
            }

            const chosen = this.placeOf(this.placeKey);
            if (chosen?.id && (!chosen.uf || !chosen.cidade)) {
                return [this.text('local sem endereco'), 'local'];
            }

            return [];
        },

        // O local novo com o endereço e o ponto que o CEP trouxe.
        newPlaceValue() {
            const place = this.newPlace;
            const point = place.location;
            const hasPoint = point && Number(point.lat) && Number(point.lng);

            return {
                chave: `n${Date.now()}`,
                nome: place.name.trim(),
                cep: place.En_CEP || null,
                logradouro: place.En_Nome_Logradouro || null,
                numero: place.En_Num || null,
                complemento: place.En_Complemento || null,
                bairro: place.En_Bairro || null,
                cidade: place.En_Municipio,
                uf: place.En_Estado,
                lat: hasPoint ? Number(point.lat) : null,
                lng: hasPoint ? Number(point.lng) : null,
            };
        },

        // Com problema, o foco vai ao campo, descrito pelo erro.
        add() {
            const [error = '', field = ''] = this.problem();
            this.error = error;
            this.invalid = field;

            if (error) {
                this.$nextTick(() => document.getElementById(`${this.ids}-${field}`)?.focus());
                return;
            }

            let key = this.placeKey;

            if (key === 'novo') {
                const place = this.newPlaceValue();
                this.places.push(place);
                key = place.chave;
            } else if (!this.places.some((place) => place.chave === key)) {
                this.places.push({ ...this.placeOf(key) });
            }

            const period = { inicio: this.startsOn, fim: this.until || null, horaInicio: this.startsAt, horaFim: this.endsAt || null, local: key };
            this.periods.push(period);
            this.periods.sort((a, b) => a.inicio.localeCompare(b.inicio));
            this.emit();
            this.announcement = this.format('adicionado', this.describe(period));
            this.cancel();
        },

        // O foco vai para o remover vizinho, ou para o botão de adicionar no último.
        remove(index) {
            const [removed] = this.periods.splice(index, 1);
            const used = this.periods.map((period) => period.local);
            this.places = this.places.filter((place) => used.includes(place.chave));
            this.emit();
            this.announcement = this.format('removido', this.describe(removed));

            const next = Math.min(index, this.periods.length - 1);
            this.$nextTick(() => (next >= 0 ? this.$refs['remove-' + next]?.[0] : this.$refs.start)?.focus());
        },

        // Os locais e os períodos; sem período, nulo.
        emit() {
            this.$emit('change', this.periods.length ? { locais: this.places, periodos: this.periods } : null);
        },
    },
});
