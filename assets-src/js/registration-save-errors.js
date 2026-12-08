// No formulário de inscrição, cada erro de salvamento diz a etapa e o campo: "Etapa › Campo: mensagem".
(function () {
    const normalize = Entity.normalizeValidationMessages;
    const fields = new Map();

    for (const field of $MAPAS.registrationFields || []) {
        const key = field.groupName?.replace(/^rfc_/, 'file_') || field.fieldName;
        fields.set(key, [field.step?.name, field.title?.replace(/[.:]\s*$/, '')].filter(Boolean).join(' › '));
    }

    const keys = [...fields.keys()];
    const position = ([key]) => fields.has(key) ? keys.indexOf(key) : keys.length;

    Entity.normalizeValidationMessages = function (errors) {
        if (!errors || typeof errors !== 'object' || Array.isArray(errors)) {
            return normalize.call(this, errors);
        }

        const entries = Object.entries(errors).sort((a, b) => position(a) - position(b));

        const messages = entries.flatMap(([key, value]) => {
            const label = fields.get(key);

            return normalize.call(this, value).map(message => label ? `${label}: ${message}` : message);
        });

        return [...new Set(messages)];
    };
})();
