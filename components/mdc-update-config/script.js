// Liberação e período da atualização do festejo aprovado na configuração da fase de moderação dos festejos
// (ver Services\ApprovedUpdate::window).
app.component('mdc-update-config', {
    template: $TEMPLATES['mdc-update-config'],

    props: {
        entity: {
            type: Entity,
            required: true,
        },
    },
});
