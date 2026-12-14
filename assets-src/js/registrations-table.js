// Padrão de colunas da lista de cadastros do programa (ver Services\RegistrationsTable): o do core sem as colunas que o
// programa não usa e com as novas no lugar; o padrão salvo da oportunidade vale, com as colunas novas que não conhece.
// Na coluna de status, só o cadastro recusado mostra a recusa entre as opções, e o seletor é refeito com o status gravado
// a cada troca.
import { patchTemplate } from './lib/patch-template';

if ($MAPAS.config.mdcRegistrationsTable) {
    patchTemplate('opportunity-registrations-table', [
        ['<mc-select v-if="!statusNotEditable" small', '<mc-select v-if="!statusNotEditable" :key="`${entity.id}-${mdcRenders[entity.id] || 0}`" small'],
        ['@change-option="setStatus($event, entity)"', '@change-option="mdcSetStatus($event, entity)"'],
        [/v-for="item in (statusOptions\(entity\)|statusDict)"/, 'v-for="item in mdcStatusOptions(entity)"'],
    ], {
        data() {
            return { mdcRenders: {} };
        },
        methods: {
            mdcSetStatus(selected, entity) {
                const url = Utils.createUrl('registration', 'setStatusTo', { id: entity.id });

                new API().POST(url, { status: selected.value }).then((res) => res.json()).then((response) => {
                    if (response.error) {
                        this.messages.error(this.text(response.data));
                    } else {
                        entity.status = selected.value;
                        this.messages.success(this.text('status alterado com sucesso'));
                    }

                    this.mdcRenders[entity.id] = (this.mdcRenders[entity.id] || 0) + 1;
                });
            },
            mdcStatusOptions(entity) {
                const refused = $MAPAS.config.mdcRegistrationsTable.refused;
                const options = this.statusOptions ? this.statusOptions(entity) : this.statusDict;

                return options.filter((item) => item.value !== refused || entity.status === refused);
            },
        },
    });
}

(function () {
    const config = $MAPAS.config.mdcRegistrationsTable;
    const tables = $MAPAS.config.entityTable?.columnsConfig?.tables;
    const core = tables?.['opportunity-findRegistrations-registrationsList'];
    const key = `opportunity-findRegistrations-${$MAPAS.requestedEntity?.id}-registrationsList`;

    if (!config || !core) {
        return;
    }

    // No padrão salvo da oportunidade, a coluna nova que ele não conhece entra no lugar dela.
    if (tables[key]) {
        const saved = tables[key];

        for (const slug of config.added || []) {
            if ((saved.known || []).includes(slug) || (saved.order || []).includes(slug)) {
                continue;
            }

            for (const list of [saved.visible, saved.order]) {
                if (Array.isArray(list) && !list.includes(slug)) {
                    const index = list.indexOf(config.after[slug]);
                    list.splice(index < 0 ? list.length : index + 1, 0, slug);
                }
            }
        }

        return;
    }

    const place = (slugs) => {
        let result = slugs.filter((slug) => !config.hidden.includes(slug));

        for (const [slug, after] of Object.entries(config.after)) {
            result = result.filter((item) => item !== slug);
            const index = result.indexOf(after);
            result.splice(index < 0 ? result.length : index + 1, 0, slug);
        }

        return result;
    };

    // `known`: as escondidas ficam fora da lista de visíveis do componente.
    tables[key] = { visible: place(core.visible || []), order: place(core.order || []), known: config.hidden };
})();
