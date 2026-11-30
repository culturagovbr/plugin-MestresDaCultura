# Componente `<mdc-acting-list>`

Uma lista da árvore de atuação: o título do nível com o "?" da explicação, os itens, cada um numa linha `.check-row`, o "Não identificado" (Subtipologia e Atividade) e o campo aberto no padrão `.field`. Abaixo de item marcado, de texto preenchido e de "Não identificado" marcado, até a Atividade, abre uma `.subtipologia-box` com outro `<mdc-acting-list>`.

Não guarda estado: lê e altera a seleção pelo `<mdc-acting-field>` que o contém (`inject: ['acting']`). Só funciona dentro dele, que é também quem o importa.

## Propriedades
- *String **at*** - A lista, como no `more` de `ActingField`: `n12` abaixo do item 12; cada `.t` ou `.u`, abaixo do texto ou do "Não identificado";
- *Number **level*** - 2 Tipologia, 3 Subtipologia, 4 Atividade;
- *String **label*** - Nome do que abriu a lista, no título;
- *Array **items** = []* - Itens da árvore nesta lista (`{id, name, children}`, como vem de `GET mdc/tree`).

### Usando o componente

```HTML
<mdc-acting-list :at="'n' + segment.id" :level="2" :label="segment.name" :items="segment.children"></mdc-acting-list>
```
