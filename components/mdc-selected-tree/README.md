# Componente `<mdc-selected-tree>`

O que está marcado numa das árvores do formulário, em árvore como no perfil público: um quadro por item de cima, com os
de baixo recuados por nível, e o x de cada um, que desmarca. Usado pela atuação cultural (`mdc-acting-field`) e pelas
listas do festejo (`mdc-festivity-classification`, `mdc-festivity-economy` e `mdc-festivity-checklist`).

O visual fica no tema MestresDaCultura (`_mdc-selected-tree.scss`).

## Propriedades

- *Array **items*** - `[{key, label, parent, plain, remove}]`: `parent` é a chave do item de cima (`null` no de cima);
  `plain` põe a linha fora dos quadros, como o "Outro" geral; `remove` é a função do x.
- *String **empty*** - o texto sem nada marcado.
- *Boolean **disabled*** - sem os x.

### Importando componente

```PHP
<?php $this->import('mdc-selected-tree'); ?>
```

### Usando o componente

```HTML
<mdc-selected-tree :items="selected" :empty="text('nenhum')" :disabled="disabled"></mdc-selected-tree>
```
