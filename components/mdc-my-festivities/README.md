# Componente `<mdc-my-festivities>`

A lista das inscrições de festejo de quem tem a conta, em "Meus festejos" (`/meus-festejos/`) e no bloco de festejos de "Meus cadastros".

- A lista vem do servidor (`MDC\Services\FestivityList::of`), na prop `festivities` ou em `$MAPAS.config.mdcMyFestivities`: nome do festejo, situação na moderação, campos a corrigir, link do festejo publicado e da inscrição.
- "Abrir cadastro" leva à inscrição (`/editar-festejo/{número}/`), que abre o formulário, a correção ou a ficha.
