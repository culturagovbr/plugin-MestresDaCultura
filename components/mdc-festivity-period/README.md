# Componente `<mdc-festivity-period>`

Quando o festejo costuma acontecer, dentro do `entity-field` do campo `mdc-festejo-periodo`.

- A periodicidade em botões de opção: mensal, semestral ou anual.
- Um seletor de mês para cada mês que a periodicidade pede (semestral, dois; anual, um; mensal, nenhum); o mês já
  escolhido num seletor fica indisponível no outro.
- O servidor confere a periodicidade e os meses (`MDC\Services\FestivityPeriodField`).

## Propriedades

- *Entity **entity*** - a inscrição.
- *String **prop*** - o campo da resposta.
- *Boolean **disabled*** - só leitura.
- *String **fieldLabel*** - o rótulo do grupo.

## Eventos

- **change** - `{ periodicidade, meses }`, ou `null` sem periodicidade.
