// Troca trechos do template de um componente do core e injeta o mixin; avisa no console o trecho que não achar.
export function patchTemplate(name, replacements, mixin = null) {
    const component = app.component(name);

    if (!component || typeof component.template !== 'string') {
        return null;
    }

    for (const [from, to] of replacements) {
        const patched = component.template.replace(from, to);

        if (patched === component.template) {
            console.warn(`[MDC] trecho não achado no template de ${name}:`, from);
        }

        component.template = patched;
    }

    if (mixin) {
        component.mixins = [...(component.mixins ?? []), mixin];
    }

    return component;
}

// Marca da avaliação e da impressão de cadastro do programa.
export const programSummary = {
    computed: {
        mdcSummary() {
            return Boolean($MAPAS.config?.mdcProgramSummary);
        },
    },
};
