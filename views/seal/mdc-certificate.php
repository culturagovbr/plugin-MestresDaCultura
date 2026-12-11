<?php
/**
 * Certificado da mestra ou do mestre (selo do programa) e do festejo (selo dos festejos), cada um na sua arte numa
 * folha A4 deitada. A arte fica no tema MestresDaCultura (`_mdc-certificate.scss` e `img/certificado`); os dados
 * entram nos espaços dela.
 *
 * @var \MapasCulturais\App $app
 * @var \MapasCulturais\Themes\BaseV2\Theme $this
 * @var array<string, mixed> $certificate os dados (MasterPortfolio::certificateOf ou FestivityProfile::certificateOf)
 */

use MapasCulturais\i;

// A impressão abre em A4 deitado, sem margem, pela regra no head da página.
$app->hook('template(seal.sealRelation.head):end', function () {
    echo '<style>@page { size: A4 landscape; margin: 0; }</style>';
});

$e = fn ($text): string => htmlspecialchars((string) $text, ENT_QUOTES);
$festivity = ($certificate['variant'] ?? '') === 'festivity';
// A faixa de tamanho do texto: a maior cujo limite de caracteres ele passa.
$size = function (string $class, $text, array $limits): string {
    $passed = array_filter($limits, fn (int $limit): bool => mb_strlen((string) $text) > $limit);

    return $passed ? " {$class}--" . array_key_last($passed) : '';
};
$nameSize = $size('mdc-certificate__name', $certificate['name'], $festivity ? ['long' => 34, 'longer' => 42, 'longest' => 48, 'max' => 198] : ['long' => 34, 'longer' => 40, 'longest' => 48, 'max' => 184]);
$art = $festivity ? 'img/certificado/fundo-festejo.png' : 'img/certificado/fundo.png';
$statement = $festivity ? i::__('Festejos Populares do Brasil. O Ministério da Cultura, por meio da Secretaria de Cidadania e Diversidade Cultural, declara o registro desta expressão cultural no cadastro nacional do Programa Festejos Populares do Brasil (Portaria MinC nº 281/2026), de acordo com os critérios e normativas da Política Nacional para as Culturas Tradicionais e Populares (Decreto nº 12.981/2026).') : i::__('Rede Nacional de Mestras e Mestres das Culturas Tradicionais e Populares. O Ministério da Cultura, por meio da Secretaria de Cidadania e Diversidade Cultural, declara sua integração à Rede Nacional de Mestras e Mestres das Culturas Tradicionais e Populares (Portaria MinC nº 283/2026), de acordo com os critérios e normativas da Política Nacional para as Culturas Tradicionais e Populares (Decreto nº 12.981/2026).');
?>
<div class="main-app mdc-certificate<?= $festivity ? ' mdc-certificate--festivity' : '' ?>">
    <div class="mdc-certificate__sheet">
        <img class="mdc-certificate__art" src="<?= $e($this->asset($art, false)) ?>" alt="<?= $e($statement) ?>">

        <?php // `v-pre`: o texto da pessoa sai como está, sem passar pelo Vue. ?>
        <div v-pre>
            <h1 class="mdc-certificate__name<?= $nameSize ?>"><?= $e($certificate['name']) ?></h1>
            <?php if (!$festivity): ?>
                <p class="mdc-certificate__full-name<?= $size('mdc-certificate__full-name', $certificate['fullName'], ['long' => 45, 'longer' => 55, 'max' => 134]) ?>"><?= $e($certificate['fullName']) ?></p>
            <?php endif ?>
            <p class="mdc-certificate__network-id"><?= $e(sprintf(i::__('ID: %s'), $certificate['networkId'])) ?></p>
            <p class="mdc-certificate__value mdc-certificate__value--city"><?= $e($certificate['city']) ?></p>
            <p class="mdc-certificate__value mdc-certificate__value--issued"><?= $e($certificate['issuedAt']) ?></p>
        </div>

        <a class="mdc-certificate__profile" href="<?= $e($certificate['profileUrl']) ?>"><?php i::_e('Ver perfil') ?></a>
        <div class="mdc-certificate__qrcode" title="<?= $e($certificate['profileUrl']) ?>">
            <vue-qrcode value="<?= $e($certificate['profileUrl']) ?>" :options="{ width: 240, margin: 0, color: { dark: '#141c2e', light: '#ffffff' } }" tag="svg"></vue-qrcode>
        </div>
        <p class="mdc-certificate__help"><?php i::_e('Clique no botão ou escaneie o QR code para ver o perfil completo') ?></p>
    </div>
</div>
