// Liberação e período da atualização do festejo aprovado na configuração da fase de moderação dos festejos
// (ver Services\FestivityUpdate::window).
app.component('mdc-festivity-update-config', {
    template: $TEMPLATES['mdc-festivity-update-config'],

    props: {
        entity: {
            type: Entity,
            required: true,
        },
    },
});
