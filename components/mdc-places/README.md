# Componente `<mdc-places>`

A lista de "Meus locais" (`/meus-locais/`), só para leitura: os locais da pessoa, com o endereço, a situação e os festejos que os usam.

- A lista vem do servidor (`MDC\Services\FestivityPlace::pageOfUser`, por `$MAPAS.config.mdcPlaces`): só os locais da pessoa no subsite, fora da lixeira, nas abas Publicados e Em rascunho, 20 por vez.
- "Carregar mais" busca a página seguinte da aba em `/mdc/placesPage/offset:N/tab:<aba>/`.
- O local novo entra pela agenda do festejo aprovado (`MDC\Services\FestivityAgenda`).
- A situação (Rascunho ou Publicado) segue o festejo (`FestivityPlace::syncStatus`).
