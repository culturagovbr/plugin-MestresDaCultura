# Componente `<mdc-festivity-masters>`

As mestras e os mestres da Rede no festejo, dentro do `entity-field` do campo `mdc-festejo-mestres` da inscrição, que
aparece no "Sim" da pergunta das mestras (`mdcFestejoComMestres`).

- A busca é a da API de agentes, só com quem tem o selo do programa (`$MAPAS.config.mdcFestivityMasters.sealId`), e por
  nome também acha o nome artístico, como a busca de Mestras e Mestres.
- Emite a lista de ids. Quem perdeu o selo aparece marcado "(sem o selo)", e o agente que não abre, como "Agente
  removido", os dois com o botão de remover. O servidor recusa quem entra sem o selo (`MDC\Services\FestivityMastersField`).

## Propriedades

- *Entity **entity*** - a inscrição.
- *String **prop*** - o campo das mestras.
- *Boolean **disabled*** - só leitura.
- *String **fieldLabel*** - o rótulo do grupo.

## Eventos

- **change** - a lista de ids, ou `null` sem ninguém.
