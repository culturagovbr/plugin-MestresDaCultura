# Componente `<mdc-festivity-agenda>`

A agenda do festejo, dentro do `entity-field` do campo `mdc-festejo-agenda` da inscrição.

- Cada período tem data, hora e local. O local é um dos publicados do dono da inscrição no subsite dos locais de
  festejo (`$MAPAS.config.mdcFestivityAgenda.subsiteId`) ou um local novo, com o endereço pelo `entity-location` do
  core sobre um espaço que não é gravado.
- Emite `{locais, periodos}`; não grava espaço nem ocorrência. O servidor confere tudo e monta a regra e o texto de
  cada período (`MDC\Services\FestivityAgendaField`).

## Propriedades

- *Entity **entity*** - a inscrição.
- *String **prop*** - o campo da agenda.
- *Boolean **disabled*** - só leitura.
- *String **fieldLabel*** - o rótulo do grupo.

## Eventos

- **change** - `{locais, periodos}`, ou `null` sem período.
