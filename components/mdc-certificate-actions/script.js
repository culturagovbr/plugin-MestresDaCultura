// O tempo para o navegador fechar a aba antes de ir para a página inicial.
const CLOSE_WAIT_MS = 300;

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
            setTimeout(() => { window.location.href = Utils.createUrl('site', 'index'); }, CLOSE_WAIT_MS);
        },

        // A folha de impressão do tema deixa só o certificado, o portfólio ou a carteirinha na página.
        print() {
            window.print();
        },
    },
});
