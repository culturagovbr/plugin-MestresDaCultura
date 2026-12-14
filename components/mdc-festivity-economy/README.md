# Componente `<mdc-festivity-economy>`

Campo da economia criativa do festejo na inscrição: atividades de um ou mais segmentos e uma outra atividade, geral. É o campo do tipo `mdc-festejo-economia` (`MDC\Services\FestivityEconomyField`).

- Não é usado direto nas telas: o plugin o injeta no `<entity-field>` pelo gancho `template(<<*>>.<<*>>.entity-field-label):after`. Rótulo, descrição, obrigatoriedade e erros vêm do `<entity-field>`.
- A árvore vem da rota `GET mdc/tree?tree=festejos-economia`, só com os itens ativos.
- A resposta é o espelho do que foi escolhido: `{nodes: [{id, parent, name}], others: [{parent: null, text}]}`. O segmento entra uma vez, antes das suas atividades, e sai com a última delas; sem nada marcado, `null`. Os nomes gravados vêm sempre do servidor.
- **Rascunho** segue a árvore atual: a atividade que saiu da lista é desmarcada ao abrir, com aviso.
- **Inscrição enviada** mostra o espelho gravado, mesmo que a árvore tenha mudado depois.
- O visual fica no tema MestresDaCultura (`.mdc-festivity-choices`, `.check-row`).

## Propriedades
- *Entity **entity*** - Inscrição que guarda a resposta;
- *String **prop*** - Nome do campo na inscrição (`field_<id>`);
- *Boolean **disabled** = false* - Só exibe, sem permitir mudanças;
- *String **fieldLabel*** - Rótulo do `<entity-field>`, que nomeia o grupo.

## Eventos
- **change** - Valor novo, no formato acima. O `<entity-field>` o recebe como `change({ target: { value } }, true)`.
