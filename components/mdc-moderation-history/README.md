# Componente `<mdc-moderation-history>`

O caminho do cadastro na moderação, no ponto da fase de moderação da linha do tempo da inscrição: o último passo à vista e os anteriores em "Ver histórico". Troca também o selo da fase pela situação do aviso da moderação.

- Os dados vêm do plugin em `$MAPAS.config.mdcModerationHistory` (`MDC\Services\Moderation::history`), só para o dono e para quem controla a oportunidade.
- Não é usado direto nas telas: o plugin o põe no gancho `component(opportunity-phases-timeline).registration:end`.
- O visual fica no tema MestresDaCultura (`_mdc-moderation-history.scss`).
