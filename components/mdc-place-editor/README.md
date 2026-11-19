# Componente `<mdc-place-editor>`

A janela de cadastrar ou editar um local de festejo: o nome e o endereço (`entity-location` do core). Usada em "Meus
locais" (`mdc-places`).

- `open(id)` carrega o local, rascunho incluído, e abre a janela; gravar segue a regra do core: só a dona.
- `create()` abre a janela vazia para um local novo de quem cadastra, em rascunho.
- Ao salvar, emite `saved` com o local; os festejos dele atualizam a UF e a cidade no servidor.

## Eventos

- **saved** - o local (Entity) depois de gravado.
