# Componente `<mdc-festivity-publication>`

A situação da publicação do festejo na ficha da inscrição, só para a gestão (admin do subsite e saasSuperAdmin), acima
das abas. Com "falhou", mostra o passo e o botão "Publicar de novo", que chama `POST mdc/republish` e mostra a
situação devolvida.

## Propriedades

- *Object **publication*** - `{id, situacao, texto}`: o id da inscrição, a situação (`publicada` ou `falhou`) e o texto
  fixo (`MDC\Services\FestivityPublication::view`).
