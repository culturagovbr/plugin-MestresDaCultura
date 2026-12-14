# Componente `<mdc-festivity-checklist>`

Campo das listas fixas do festejo na inscrição, com caixas de marcar e um "Outro": requisitos de acessibilidade, agrupados por tipo (`mdc-festejo-acessibilidade`), e espaços de acolhimento (`mdc-festejo-acolhimento`). Ver `MDC\Services\FestivityChoiceListField`.

- Não é usado direto nas telas: o plugin o injeta no `<entity-field>` pelo gancho `template(<<*>>.<<*>>.entity-field-label):after`. Rótulo, descrição, obrigatoriedade e erros vêm do `<entity-field>`.
- Os grupos vêm de `$MAPAS.config.mdcFestivityChecklist[list]` (`init.php`). O grupo com nome vira um acordeão numerado, aberto se já tem item marcado; o grupo sem nome fica aberto.
- A resposta é `{items: [nomes], other: texto}`, ou `null` sem nada marcado nem escrito.
- O visual fica no tema MestresDaCultura (`.mdc-festivity-choices`, `.check-row`).

## Propriedades
- *Entity **entity*** - Inscrição que guarda a resposta;
- *String **prop*** - Nome do campo na inscrição (`field_<id>`);
- *String **list*** - A lista: `accessibility` ou `shelter`;
- *Boolean **disabled** = false* - Só exibe, sem permitir mudanças;
- *String **fieldLabel*** - Rótulo do `<entity-field>`, que nomeia o grupo.

## Eventos
- **change** - Valor novo, no formato acima. O `<entity-field>` o recebe como `change({ target: { value } }, true)`.
