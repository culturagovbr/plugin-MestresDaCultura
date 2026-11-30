<?php
/**
 * Carteirinha da mestra ou do mestre (Controller::GET_idCard), frente e verso lado a lado numa folha A4. O visual fica
 * no tema MestresDaCultura (`_mdc-id-card.scss` e `img/portfolio`).
 *
 * @var \MapasCulturais\App $app
 * @var \MapasCulturais\Themes\BaseV2\Theme $this
 * @var array<string, mixed> $card os dados da pessoa (MDC\Services\MasterPortfolio::identityOf)
 */

use MapasCulturais\i;

$this->import('mdc-certificate-actions');

$e = fn ($text): string => htmlspecialchars((string) $text, ENT_QUOTES);
$art = fn (string $name, string $class): string => '<img class="mdc-id-card__art mdc-id-card__art--' . $class . '" src="' . $e($this->asset("img/portfolio/{$name}.svg", false)) . '" alt="">';

$signature = function (string $logo) use ($app, $e): string {
    return '<span class="mdc-id-card__signature"><img src="' . $e($this->asset("img/{$logo}.svg", false)) . '" alt=""><span>'
        . $e($app->config['logo.title']) . '<strong>' . nl2br($e($app->config['logo.subtitle']), false) . '</strong></span></span>';
};

$length = mb_strlen($card['name']);
$size = $length > 40 ? ' mdc-id-card__name--small' : ($length > 24 ? ' mdc-id-card__name--medium' : '');
$profile = rtrim((string) preg_replace('#^https?://(www\.)?#i', '', $card['profileUrl']), '/');
?>
<div class="main-app mdc-id-card">
    <mdc-certificate-actions></mdc-certificate-actions>

    <?php // `v-pre`: o texto da pessoa sai como está, sem passar pelo Vue. ?>
    <div v-pre class="mdc-id-card__sheet">
        <h1><?php i::_e('Minha carteirinha') ?></h1>
        <p class="mdc-id-card__help"><?php i::_e('Imprima em tamanho real (100%), recorte na linha de fora e dobre no meio.') ?></p>

        <div class="mdc-id-card__pair">
            <section class="mdc-id-card__side mdc-id-card__side--front">
                <?= $art('espiral', 'spiral') . $art('seixo-claro', 'pebble') . $art('estrela-clara', 'star') ?>
                <?php if ($card['photo']): ?>
                    <div class="mdc-id-card__portrait"><img src="<?= $e($card['photo']) ?>" alt="<?= $e($card['name']) ?>"></div>
                <?php endif ?>
                <?= $signature('logo-footer') ?>

                <div class="mdc-id-card__person">
                    <p class="mdc-id-card__kicker"><?php i::_e('REDE NACIONAL DE MESTRAS E MESTRES') ?></p>
                    <p class="mdc-id-card__name<?= $size ?>"><?= $e($card['name']) ?></p>
                    <?php if ($card['activities']): ?><p class="mdc-id-card__activities"><?= $e(implode(' · ', $card['activities'])) ?></p><?php endif ?>
                    <?php if ($card['city']): ?><p class="mdc-id-card__city"><?= $e($card['city']) ?></p><?php endif ?>
                </div>
            </section>

            <section class="mdc-id-card__side mdc-id-card__side--back">
                <?= $art('trama', 'weave') . $art('planta-ocre', 'plant') ?>
                <h2><?php i::_e('Rede Nacional de Mestras e Mestres') ?></h2>

                <dl>
                    <dt><?php i::_e('Cadastro') ?></dt>
                    <dd><?= $e($card['number']) ?></dd>
                    <dt><?php i::_e('Na Rede desde') ?></dt>
                    <dd><?= $e($card['since']) ?></dd>
                    <dt><?php i::_e('Confira em') ?></dt>
                    <dd><?= $e($profile) ?></dd>
                </dl>

                <footer>
                    <?= $signature('logo-site') ?>
                    <small><?php i::_e('Identificação da Rede.') ?><br><?php i::_e('Não substitui documento de identidade.') ?></small>
                </footer>
            </section>
        </div>
    </div>
</div>
