// Uma ação de concluir, enviar ou reabrir a avaliação por vez; até a anterior terminar, a classe esmaece e bloqueia os
// botões (tema, _evaluation-actions.scss).
(function () {
    const component = app.component('evaluation-actions');

    if (!component?.methods) {
        return;
    }

    let busy = false;
    let release = null;

    // O elemento raiz do componente: o `$el` ou, quando ele é nó de texto, o elemento seguinte.
    const rootOf = (vm) => vm.$el?.nodeType === Node.ELEMENT_NODE ? vm.$el : vm.$el?.nextElementSibling;

    function guard(original) {
        return function (...args) {
            if (busy) {
                return;
            }

            busy = true;
            const root = rootOf(this);
            root?.classList.add('evaluation-actions--busy');

            const finish = () => {
                clearTimeout(release);
                busy = false;
                root?.classList.remove('evaluation-actions--busy');
            };

            clearTimeout(release);
            // Libera os botões depois de 10 segundos sem resposta.
            release = setTimeout(finish, 10000);

            let result;
            try {
                result = original.apply(this, args);
            } catch (error) {
                finish();
                throw error;
            }

            // Com erro de validação, nada é enviado: libera os botões na hora.
            if (this.globalState?.validateEvaluationErrors) {
                finish();
                return result;
            }

            Promise.resolve(result).then(finish, finish);
            return result;
        };
    }

    // Conclui a avaliação contando uma vez só no resumo da tela.
    component.methods.finishEvaluation = async function () {
        this.dispatchErrors();
        await this.saveEvaluation({ finish: true });
    };

    // Passa para a próxima inscrição só com o parecer enviado (2) ou concluído (1); recusado, fica na tela com o erro.
    function nextWhen(vm, status) {
        if (vm.currentEvaluation?.status == status && vm.lastRegistration?.registrationid != vm.entity.id && !vm.globalState.validateEvaluationErrors) {
            vm.next();
        }
    }

    component.methods.finishEvaluationSend = async function () {
        this.dispatchErrors();
        await this.sendEvaluation();
        nextWhen(this, 2);
    };

    component.methods.finishEvaluationSendLater = async function () {
        this.dispatchErrors();
        await this.saveEvaluation({ finish: true });
        nextWhen(this, 1);
    };

    component.methods.finishEvaluation = guard(component.methods.finishEvaluation);
    component.methods.finishEvaluationSend = guard(component.methods.finishEvaluationSend);
    component.methods.finishEvaluationSendLater = guard(component.methods.finishEvaluationSendLater);
    component.methods.reopen = guard(component.methods.reopen);
})();
