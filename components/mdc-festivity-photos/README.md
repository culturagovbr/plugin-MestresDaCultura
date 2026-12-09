# Componente `<mdc-festivity-photos>`

As fotos do festejo, dentro do `entity-field` do campo `mdc-festejo-fotos` da inscrição: a galeria do core
(`entity-gallery`), a mesma das fotos das Mestras e Mestres, com as fotos no grupo `gallery` da própria inscrição.

- O servidor recusa a foto além do limite e grava a resposta a partir da galeria (`MDC\Services\FestivityPhotosField`).

## Propriedades

- *Entity **entity*** - a inscrição.
- *Boolean **disabled*** - só leitura.

## Eventos

- **change** - a lista de ids das fotos, ou `null` sem foto.
