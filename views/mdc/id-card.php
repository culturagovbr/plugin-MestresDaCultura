<?php
/**
 * Carteirinha da mestra ou do mestre (Controller::GET_idCard), frente e verso lado a lado numa folha A4. A arte fica no
 * tema MestresDaCultura (`_mdc-id-card.scss` e `img/carteirinha`); os dados entram nas faixas dela.
 *
 * @var \MapasCulturais\App $app
 * @var \MapasCulturais\Themes\BaseV2\Theme $this
 * @var array<string, mixed> $card os dados da pessoa (MDC\Services\MasterPortfolio::cardOf)
 */

use MapasCulturais\i;

$this->import('mdc-certificate-actions');

$e = fn ($text): string => htmlspecialchars((string) $text, ENT_QUOTES);
$side = fn (string $name): string => '<img class="mdc-id-card__art" src="' . $e($this->asset("img/carteirinha/{$name}.png", false)) . '" alt="">';
$value = function (string $class, string $text) use ($e): string {
    $length = mb_strlen($text);
    $size = $length > 46 ? ' mdc-id-card__value--longer' : ($length > 34 ? ' mdc-id-card__value--long' : '');

    return '<p class="mdc-id-card__value mdc-id-card__value--' . $class . $size . '">' . $e($text) . '</p>';
};
?>
<div class="main-app mdc-id-card">
    <mdc-certificate-actions></mdc-certificate-actions>

    <div class="mdc-id-card__sheet">
        <h1><?php i::_e('Carteirinha') ?></h1>
        <p class="mdc-id-card__help"><?php i::_e('Imprima em tamanho real (100%), recorte na linha de fora e dobre no meio.') ?></p>

        <div class="mdc-id-card__pair">
            <?php // `v-pre`: o texto da pessoa sai como está, sem passar pelo Vue. ?>
            <section v-pre class="mdc-id-card__side mdc-id-card__side--front" aria-label="<?php i::esc_attr_e('Frente') ?>">
                <?= $side('frente') ?>
                <?php if ($card['photo']): ?>
                    <div class="mdc-id-card__portrait"><img src="<?= $e($card['photo']) ?>" alt="<?= $e($card['name']) ?>"></div>
                <?php endif ?>
                <?= $value('name', $card['name']) ?>
                <?= $value('activities', $card['activitiesLine']) ?>
                <?= $value('city', $card['city']) ?>
                <?= $value('network-id', $card['networkId']) ?>
            </section>

            <section class="mdc-id-card__side mdc-id-card__side--back" aria-label="<?php i::esc_attr_e('Verso') ?>">
                <?= $side('verso') ?>
                <div class="mdc-id-card__qrcode" title="<?= $e($card['profileUrl']) ?>">
                    <vue-qrcode value="<?= $e($card['profileUrl']) ?>" :options="{ width: 240, margin: 0, color: { dark: '#141c2e', light: '#fefdfd' } }" tag="svg"></vue-qrcode>
                </div>
                <div v-pre>
                    <?= $value('full-name', $card['fullName']) ?>
                    <?= $value('cpf', $card['cpf']) ?>
                    <?= $value('birth', $card['birth']) ?>
                    <?= $value('issued', $card['issuedAt']) ?>
                    <?= $value('valid', $card['validUntil']) ?>
                </div>
            </section>
        </div>
    </div>
</div>
