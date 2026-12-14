# Componente `<mdc-portfolio-pages>`

Folhas do portfólio da mestra (`mdc/portfolio/{id}`): põe o QR code do perfil na folha "Quem é" e, na largura A4, leva para folhas de continuação o que não cabe numa folha.

- As folhas vêm com `v-pre` (`views/mdc/portfolio.php`); o QR code é desenhado pelo componente e copiado para `.mdc-portfolio__qrcode`.
- Na tela estreita as folhas viram coluna; na impressão, tomam a largura A4 e são paginadas, e a coluna volta depois.
- O visual fica no tema MestresDaCultura (`_mdc-portfolio.scss`).

### Importando componente

```PHP
<?php $this->import('mdc-portfolio-pages'); ?>
```

### Usando o componente

```HTML
<mdc-portfolio-pages profile-url="https://.../agente/1/"></mdc-portfolio-pages>
```
