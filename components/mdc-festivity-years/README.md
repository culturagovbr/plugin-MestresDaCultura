# Componente `<mdc-festivity-years>`

Os anos em que o festejo recebeu recursos de uma fonte, marcados em botões, dentro do `entity-field` do campo `mdc-festejo-anos`.

- Os botões vão do ano atual até o ano da primeira realização respondido na inscrição; sem ele, até 1500.
- Emite o texto em ordem ("2023, 2024"); o servidor confere a faixa (`MDC\Services\FestivityYearsField`).

## Propriedades

- *Entity **entity*** - a inscrição.
- *String **prop*** - o campo dos anos.
- *Boolean **disabled*** - só leitura.
- *String **fieldLabel*** - o rótulo do grupo.

## Eventos

- **change** - o texto dos anos, ou `null` sem nenhum.
