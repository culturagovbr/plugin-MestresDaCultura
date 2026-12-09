<?php
/**
 * Certificado da mestra ou do mestre (selo do programa), na arte da Rede numa folha A4 deitada. A arte fica no tema
 * MestresDaCultura (`_mdc-certificate.scss` e `img/certificado`); os dados entram nos espaços dela.
 *
 * @var \MapasCulturais\App $app
 * @var \MapasCulturais\Themes\BaseV2\Theme $this
 * @var array<string, mixed> $certificate os dados da pessoa (MDC\Services\MasterPortfolio::certificateOf)
 */

use MapasCulturais\i;

// A impressão abre em A4 deitado, sem margem, pela regra no head da página.
$app->hook('template(seal.sealRelation.head):end', function () {
    echo '<style>@page { size: A4 landscape; margin: 0; }</style>';
});

$e = fn ($text): string => htmlspecialchars((string) $text, ENT_QUOTES);
$length = mb_strlen((string) $certificate['name']);
$size = $length > 34 ? ' mdc-certificate__name--longest' : ($length > 26 ? ' mdc-certificate__name--longer' : ($length > 18 ? ' mdc-certificate__name--long' : ''));
$statement = i::__('Rede Nacional de Mestras e Mestres das Culturas Tradicionais e Populares. O Ministério da Cultura - MinC, por meio da Diretoria de Promoção das Culturas Tradicionais e Populares - DPCTP da Secretaria de Cidadania e Diversidade Cultural - SCDC, declara que a Mestra/Mestre integra a Rede Nacional de Mestras e Mestres das Culturas Tradicionais e Populares (Portaria MinC nº 283/2026), de acordo com os critérios e normativas da Política Nacional para as Culturas Tradicionais e Populares (Decreto nº 12.981/2026).');
?>
<div class="main-app mdc-certificate">
    <div class="mdc-certificate__sheet">
        <img class="mdc-certificate__art" src="<?= $e($this->asset('img/certificado/fundo.png', false)) ?>" alt="<?= $e($statement) ?>">

        <?php // `v-pre`: o texto da pessoa sai como está, sem passar pelo Vue. ?>
        <div v-pre>
            <h1 class="mdc-certificate__name<?= $size ?>"><?= $e($certificate['name']) ?></h1>
            <p class="mdc-certificate__full-name"><?= $e($certificate['fullName']) ?></p>
            <p class="mdc-certificate__network-id"><?= $e(sprintf(i::__('ID: %s'), $certificate['networkId'])) ?></p>
            <p class="mdc-certificate__value mdc-certificate__value--city"><?= $e($certificate['city']) ?></p>
            <p class="mdc-certificate__value mdc-certificate__value--cpf"><?= $e($certificate['cpf']) ?></p>
            <p class="mdc-certificate__value mdc-certificate__value--issued"><?= $e($certificate['issuedAt']) ?></p>
        </div>

        <a class="mdc-certificate__profile" href="<?= $e($certificate['profileUrl']) ?>"><?php i::_e('Ver perfil') ?></a>
        <div class="mdc-certificate__qrcode" title="<?= $e($certificate['profileUrl']) ?>">
            <vue-qrcode value="<?= $e($certificate['profileUrl']) ?>" :options="{ width: 240, margin: 0, color: { dark: '#141c2e', light: '#ffffff' } }" tag="svg"></vue-qrcode>
        </div>
        <p class="mdc-certificate__help"><?php i::_e('Clique no botão ou escaneie o QR code para ver o perfil completo') ?></p>
    </div>
</div>
