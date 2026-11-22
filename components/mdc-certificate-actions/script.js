app.component('mdc-certificate-actions', {
    template: $TEMPLATES['mdc-certificate-actions'],

    setup() {
        const text = Utils.getTexts('mdc-certificate-actions');

        return { text };
    },

    methods: {
        back() {
            window.history.back();
        },

        // A folha de impressão do tema deixa só o certificado, o portfólio ou a carteirinha na página.
        print() {
            window.print();
        },
    },
});
