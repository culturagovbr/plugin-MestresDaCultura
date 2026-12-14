// Na inscrição do programa, o "Sair" do formulário leva ao painel quando a página da oportunidade não abre.
(function () {
    const exit = app.component('registration-actions')?.methods?.exit;

    if (!exit) {
        return;
    }

    app.component('registration-actions').methods.exit = function () {
        const panel = $MAPAS.config.mdcRegistrationExit;

        if (panel && !this.registration.opportunity?.singleUrl) {
            window.location.href = panel;
            return;
        }

        exit.call(this);
    };
})();
