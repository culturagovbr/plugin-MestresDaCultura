// Ao aceitar o contato público, o campo público vazio recebe o valor do privado.
(function () {
    const form = app.component('registration-form');

    if (!form) {
        return;
    }

    const PRIVATE = { emailPublico: 'emailPrivado', telefonePublico: 'telefone1' };
    const accepted = (value) => value === true || value === 'true' || value === '1';

    form.mixins = [...(form.mixins ?? []), {
        mounted() {
            const fields = $MAPAS.config.registrationForm.fields;
            const nameOf = (entityField) => fields.find((field) => field.config?.entityField === entityField)?.fieldName;

            fields.forEach((consent) => {
                const key = consent.config?.mdcPortfolio;

                if (consent.fieldType !== 'checkbox' || !PRIVATE[key]) {
                    return;
                }

                const publicName = nameOf(key);
                const privateName = nameOf(PRIVATE[key]);

                if (!publicName || !privateName) {
                    return;
                }

                // Preenche só quando a caixa passa a marcada.
                this.$watch(() => this.registration[consent.fieldName], (now, before) => {
                    if (accepted(now) && !accepted(before) && !this.registration[publicName] && !this.isDisabled({ fieldName: publicName })) {
                        this.registration[publicName] = this.registration[privateName] || null;
                    }
                });
            });
        },
    }];
})();
