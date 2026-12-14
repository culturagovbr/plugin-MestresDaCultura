// Liberação e período da atualização do cadastro aprovado na configuração da fase de moderação do programa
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
