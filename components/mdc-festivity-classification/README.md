# Componente `<mdc-festivity-classification>`

Campo da classificação do festejo na inscrição: um segmento e uma ou duas tipologias dele; "Outro (informar)" conta como uma. Abaixo de cada tipologia marcada que tem subtipologias abre a lista delas, com "Outro (informar)", no molde das listas da Atuação; o envio cobra uma resposta ali. Abaixo da tipologia escrita abre a subtipologia só com "Outro (informar)", opcional. "Outro (informar)" marcado mostra o campo obrigatório; desmarcado, apaga o texto e o que está abaixo. É o campo do tipo `mdc-festejo-classificacao` (`MDC\Services\FestivityClassificationField`).

- Não é usado direto nas telas: o plugin o injeta no `<entity-field>` pelo gancho `template(<<*>>.<<*>>.entity-field-label):after`. Rótulo, descrição, obrigatoriedade e erros vêm do `<entity-field>`.
- A árvore vem da rota `GET mdc/tree?tree=festejos-classificacao`, só com os itens ativos.
- A resposta é o espelho do que foi escolhido: `{nodes: [{id, parent, name}], others: [{parent, text}], more?: [{at, unidentified} | {at, text}]}`, com o segmento na raiz, a outra tipologia como "Outro" do segmento, a outra subtipologia como "Outro" da tipologia e, no `more`, o "Não identificado" da resposta antiga (`at` = `n<id do segmento ou da tipologia>`) e a subtipologia escrita abaixo da tipologia escrita (`at` = `n<id do segmento>.t`), ou `null` sem segmento. Os nomes gravados vêm sempre do servidor.
- **Rascunho** segue a árvore atual: o que saiu da lista é desmarcado ao abrir, com aviso.
- **Campo editável** tira ao abrir o "Não identificado" da resposta antiga, com aviso.
- **Inscrição enviada** mostra o espelho gravado, mesmo que a árvore tenha mudado depois.
- O visual fica no tema MestresDaCultura (`.mdc-festivity-choices`, `.check-row`).

## Propriedades
- *Entity **entity*** - Inscrição que guarda a resposta;
- *String **prop*** - Nome do campo na inscrição (`field_<id>`);
- *Boolean **disabled** = false* - Só exibe, sem permitir mudanças;
- *String **fieldLabel*** - Rótulo do `<entity-field>`, que nomeia o grupo.

## Eventos
- **change** - Valor novo, no formato acima. O `<entity-field>` o recebe como `change({ target: { value } }, true)`.
