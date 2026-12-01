app.component('mdc-certificate-actions', {
    template: $TEMPLATES['mdc-certificate-actions'],

    setup() {
        const text = Utils.getTexts('mdc-certificate-actions');
        // Aberta em aba nova, sem página anterior: o botão fecha a aba.
        const alone = window.history.length <= 1;

        return { text, alone };
    },

    methods: {
        back() {
            if (!this.alone) {
                window.history.back();
                return;
            }

            window.close();
            // Se o navegador não fechar a aba, vai para a página inicial.
            setTimeout(() => { window.location.href = Utils.createUrl('site', 'index'); }, 300);
        },

        // A folha de impressão do tema deixa só o certificado, o portfólio ou a carteirinha na página.
        print() {
            window.print();
        },
    },
});
