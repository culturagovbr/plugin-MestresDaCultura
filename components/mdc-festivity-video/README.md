# Componente `<mdc-festivity-video>`

Os vídeos do festejo, dentro do `entity-field` do campo `mdc-festejo-video` da inscrição: a mesma galeria de vídeo das
Mestras e Mestres (`entity-gallery-video`), com vídeos de endereço e título.

- O servidor aceita só YouTube ou Vimeo e pede o título (`MDC\Services\FestivityVideoField`).

## Propriedades

- *Entity **entity*** - a inscrição.
- *String **prop*** - o campo dos vídeos.
- *Boolean **disabled*** - só leitura.

## Eventos

- **change** - a lista `[{ value, title }]` depois de adicionar, editar ou remover.
