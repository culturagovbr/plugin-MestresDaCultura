# Componente `<mdc-my-festivities>`

A lista das inscrições de festejo de quem tem a conta, em "Meus festejos" (`/meus-festejos/`) e no bloco de festejos de "Meus cadastros".

- Em "Meus festejos", abas Rascunhos, Devolvidos, Em moderação e Aprovados, com a quantidade de cada uma (`$MAPAS.config.mdcMyFestivities`); em "Meus cadastros", uma lista só, nas props `festivities` e `more`.
- A lista vem do servidor (`MDC\Services\FestivityList::page`), 20 por vez: nome do festejo, situação na moderação, campos a corrigir, se é rascunho, link do festejo publicado e da inscrição.
- "Carregar mais" busca a página seguinte em `/mdc/myFestivitiesPage/offset:N/`, com `tab:<aba>` nas abas.
- O rascunho tem "Excluir", com confirmação; quem pode excluir é a regra de inscrição do core (o dono, só no rascunho).
- "Abrir cadastro" leva à inscrição (`/editar-festejo/{número}/`), que abre o formulário, a correção ou a ficha.
