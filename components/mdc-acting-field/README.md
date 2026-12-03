# Componente `<mdc-acting-field>`

Campo da pergunta "Atuação Cultural" do cadastro: a árvore Segmento › Tipologia › Subtipologia › Atividade, com seleção múltipla. Toda lista abaixo do segmento tem "Não identificado" e "Outro (informar)". Abaixo de um item da lista, o caminho vai até a Atividade. É o campo do tipo `mdc-atuacao` (`MDC\Services\ActingField`).

- Não é usado direto nas telas: o plugin o injeta no `<entity-field>` pelo gancho `template(<<*>>.<<*>>.entity-field-label):after` quando o campo é do tipo `mdc-atuacao`. Rótulo, descrição, obrigatoriedade e erros continuam vindo do `<entity-field>`.
- A árvore vem da rota `GET mdc/tree`, só quando o campo aparece.
- Marcar um item marca os pais; desmarcar leva o que está abaixo dele e os "Outro" de dentro.
- Abaixo de todo item marcado e de todo texto escrito abre a lista do nível seguinte, até a Atividade. Abaixo de texto, a lista só tem "Outro (informar)"; sem marcá-lo, o caminho termina no texto.
- "Não identificado" encerra o caminho e fica sozinho na lista: marcado, tira os itens e o texto dela; marcar um item ou "Outro (informar)" o tira.
- "Outro (informar)" marcado mostra o campo obrigatório; desmarcado, apaga o texto e o que estava abaixo dele.
- Um segmento por `<mc-accordion>`, aberto quando marcado; cada nível abaixo é um `<mdc-acting-list>`, com título e "?" que abre a explicação do nível.
- A resposta é um espelho do que foi escolhido, para não depender da árvore viva: `{nodes: [{id, parent, name}], others: [{parent, text}], more: [{at, text} | {at, unidentified: true}]}`, ou `null` quando não há nada marcado (é o que faz a obrigatoriedade do core funcionar). `more` guarda o "Não identificado" e os textos abaixo de texto (formato em `ActingField`). `parent: null` em `others` é o "Outro" geral antigo: o formulário não o oferece mais, só o mostra no "Selecionados" para ser removido. Os nomes gravados vêm sempre do servidor.
- **Rascunho** segue a árvore atual: nomes atualizados; o que a curadoria tirou da lista é desmarcado ao abrir, com o que estava abaixo, e um aviso diz o que saiu; item mudado de lugar continua marcado, com o caminho novo.
- **Inscrição enviada** mostra o espelho gravado, mesmo que a árvore tenha mudado depois.
- **Campo editável** (rascunho, ou reaberto na correção e na atualização) tira ao abrir o que só a regra antiga aceitava (algo abaixo de "Não identificado", "Não identificado" abaixo de texto), com aviso.
- O visual fica no tema MestresDaCultura (`_mdc-acting-field.scss`, `_check-row.scss`, `_subtipologia-box.scss`).

## Propriedades
- *Entity **entity*** - Inscrição que guarda a resposta;
- *String **prop*** - Nome do campo na inscrição (`field_<id>`);
- *Boolean **disabled** = false* - Só exibe, sem permitir mudanças.

## Eventos
- **change** - Valor novo, no formato acima. O `<entity-field>` o recebe como `change({ target: { value } }, true)` e segue com o salvamento automático.

### Importando componente

```PHP
<?php $this->import('mdc-acting-field'); ?>
```

### Usando o componente

```HTML
<mdc-acting-field :entity="registration" prop="field_326" @change="..."></mdc-acting-field>
```
