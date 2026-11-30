// Nos anexos dos formulários do programa, o arquivo escolhido aparece no lugar do título do arquivo, e os comprovantes
// das mestras trazem o próprio texto no botão.
(function () {
    const component = app.component('entity-file');

    if (!component || typeof component.template !== 'string') {
        return;
    }

    component.template = component.template
        .replace(
            '<div v-if="!disableName" class="col-12 field">',
            '<p v-if="mdcFiles && newFile?.name" class="col-12 mdc-chosen-file">{{ mdcFiles.chosen }} <strong>{{ newFile.name }}</strong></p>'
            + '<div v-if="!disableName && !mdcFiles" class="col-12 field">'
        )
        .replace('{{ buttonTextValue }}', '{{ mdcFiles?.buttons?.[groupName] || buttonTextValue }}');

    component.mixins = [...(component.mixins ?? []), {
        computed: {
            // A configuração dos anexos dos formulários do programa; null fora deles.
            mdcFiles() {
                return this.groupName?.startsWith('rfc_') ? ($MAPAS.config.mdcRegistrationFiles ?? null) : null;
            },
        },
    }];
})();
