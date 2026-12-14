// Perguntas e anexos do programa, no editor do formulário: selo com o motivo e sem duplicar nem excluir.
(function () {
    const style = document.createElement('style');
    style.textContent = '.mdc-program-field .btn-group .btn.add, .mdc-program-field .btn-group .btn.delete { display: none; }'
        + '.mdc-program-badge { display: inline-block; margin-left: 8px; padding: 2px 8px; border-radius: 10px;'
        + ' background: #fff1d6; color: #6b4000; font-size: 11px; font-weight: 600; }';
    document.head.appendChild(style);

    function mark() {
        const reasons = window.MapasCulturais?.mdcProgramFields || {};

        document.querySelectorAll('li[ng-repeat^="field in data.fields"]:not([data-mdc-program])').forEach((item) => {
            const field = window.angular?.element(item).scope()?.field;
            const reason = field && reasons[field.groupName || field.fieldName];

            if (!reason) {
                return;
            }

            const badge = document.createElement('span');
            badge.className = 'mdc-program-badge';
            badge.textContent = `Pergunta do programa: ${reason}`;
            badge.title = 'Não pode ser excluída, duplicada nem mudar de tipo.';

            item.dataset.mdcProgram = '';
            item.classList.add('mdc-program-field');
            (item.querySelector('.label') || item).appendChild(badge);
        });
    }

    let scheduled = false;
    new MutationObserver(() => {
        if (!scheduled) {
            scheduled = true;
            requestAnimationFrame(() => {
                scheduled = false;
                mark();
            });
        }
    }).observe(document.documentElement, { childList: true, subtree: true });

    mark();
})();
