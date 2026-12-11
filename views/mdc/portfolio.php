<?php
/**
 * Portfólio da mestra ou do mestre (Controller::GET_portfolio), em folhas A4 para imprimir ou salvar em PDF. O visual
 * fica no tema MestresDaCultura (`_mdc-portfolio.scss` e `img/portfolio`).
 *
 * @var \MapasCulturais\App $app
 * @var \MapasCulturais\Themes\BaseV2\Theme $this
 * @var array<string, mixed> $portfolio os dados da folha (MDC\Services\MasterPortfolio)
 */

use MapasCulturais\i;
use MDC\Services\MasterPortfolio;

$this->import('mdc-certificate-actions mdc-portfolio-pages');

$e = fn ($text): string => htmlspecialchars((string) $text, ENT_QUOTES);
$art = fn (string $name, string $class): string => '<img class="mdc-portfolio__art mdc-portfolio__art--' . $class . '" src="' . $e($this->asset("img/portfolio/{$name}.svg", false)) . '" alt="">';
$shown = fn (string $url): string => rtrim((string) preg_replace('#^https?://(www\.)?#i', '', $url), '/');

// Régua de logos do governo no pé de cada folha.
$footer = '<footer class="mdc-portfolio__footer"><img src="' . $e($this->asset('img/barra-assinaturas.png', false)) . '" alt="'
    . $e(i::__('Política Nacional para as Culturas Tradicionais & Populares, Sistema Nacional de Cultura, Ministério da Cultura e Governo do Brasil'))
    . '"></footer>';

// Na capa escura: o símbolo e o nome da Política como no rodapé do tema, e a régua para fundo escuro.
$cover_footer = '<footer class="mdc-portfolio__footer mdc-portfolio__footer--dark"><span class="mdc-portfolio__brand"><img src="'
    . $e($this->asset('img/logo-footer.svg', false)) . '" alt=""><span>' . $e($app->config['logo.title']) . '<strong>'
    . nl2br($e($app->config['logo.subtitle']), false) . '</strong></span></span><img src="'
    . $e($this->asset('img/barra-assinaturas-escura.png', false)) . '" alt="'
    . $e(i::__('Sistema Nacional de Cultura, Ministério da Cultura e Governo do Brasil')) . '"></footer>';

$short = mb_strlen($portfolio['story']) <= MasterPortfolio::SHORT_STORY;
$name_size = match (true) {
    mb_strlen($portfolio['name']) > 40 => ' class="mdc-portfolio__longer-name"',
    mb_strlen($portfolio['name']) > 18 => ' class="mdc-portfolio__long-name"',
    default => '',
};
// Links e redes sociais: até doze links por folha; as redes, na primeira.
$link_pages = array_chunk($portfolio['links'], 12) ?: ($portfolio['networks'] ? [[]] : []);

// Atuação cultural.
$acting = function () use ($portfolio, $e): void {
    if (!$portfolio['acting']) {
        return;
    } ?>
                <div class="mdc-portfolio__acting">
                    <h3><?php i::_e('Atuação cultural') ?></h3>
                    <?php foreach ($portfolio['acting'] as $segment => $items): ?>
                        <p class="mdc-portfolio__segment"><?= $e($segment) ?></p>
                        <?php if ($items): ?>
                            <ul class="mdc-portfolio__tags">
                                <?php foreach ($items as $item): ?><li><?= $e($item) ?></li><?php endforeach ?>
                            </ul>
                        <?php endif ?>
                    <?php endforeach ?>
                </div>
<?php };

// Na Rede e contato.
$network = function () use ($portfolio, $e): void { ?>
                <div class="mdc-portfolio__network">
                    <h3><?php i::_e('Na Rede') ?></h3>
                    <p><?= sprintf(i::__('Integra a Rede Nacional de Mestras e Mestres das Culturas Tradicionais e Populares desde %s.'), '<strong>' . $e($portfolio['since']) . '</strong>') ?></p>

                    <?php if ($portfolio['contacts']): ?>
                        <h3 class="mdc-portfolio__contact"><?php i::_e('Contato') ?></h3>
                        <?php foreach ($portfolio['contacts'] as $contact): ?><p><?= $e($contact) ?></p><?php endforeach ?>
                    <?php endif ?>
                </div>
<?php };
?>
<div class="main-app mdc-portfolio">
    <mdc-certificate-actions></mdc-certificate-actions>
    <mdc-portfolio-pages profile-url="<?= $e($portfolio['profileUrl']) ?>"></mdc-portfolio-pages>

    <?php // `v-pre`: o texto da pessoa sai como está, sem passar pelo Vue. ?>
    <div v-pre class="mdc-portfolio__sheets">
        <section class="mdc-portfolio__sheet mdc-portfolio__sheet--cover">
            <?= $art('espiral', 'spiral') ?>
            <?= $art('seixo-claro', 'pebble') . $art('estrela-azul', 'star-blue') . $art('estrela-clara', 'star') ?>
            <?php if ($portfolio['photo']): ?>
                <div class="mdc-portfolio__portrait"><img src="<?= $e($portfolio['photo']) ?>" alt="<?= $e($portfolio['name']) ?>"></div>
            <?php endif ?>

            <div class="mdc-portfolio__title">
                <p class="mdc-portfolio__kicker"><?php i::_e('Portfólio') ?></p>
                <h1<?= $name_size ?>><?= $e($portfolio['name']) ?></h1>
                <p class="mdc-portfolio__subtitle">
                    <?php if ($portfolio['activities']): ?><span class="mdc-portfolio__activities"><?= $e(implode(' · ', $portfolio['activities'])) ?></span><?php endif ?>
                    <span><?= $e($portfolio['city']) ?></span>
                </p>
            </div>

            <p class="mdc-portfolio__since"><?= nl2br($e(sprintf(i::__("Rede Nacional de\nMestras e Mestres\ndesde %s"), $portfolio['since'])), false) ?></p>

            <?= $cover_footer ?>
        </section>

        <section class="mdc-portfolio__sheet <?= $short ? 'mdc-portfolio__sheet--short' : 'mdc-portfolio__sheet--long' ?>">
            <?= $art('trama', 'weave') . $art('bloco', 'blob') . ($short ? $art('circulos', 'circles') . $art('estrela', 'star-rust') . $art('seixo', 'pebble-ochre') : '') ?>

            <div class="mdc-portfolio__story">
                <h2><?= $portfolio['story'] ? i::__('Quem é') : $e($portfolio['name']) ?></h2>
                <?php foreach (preg_split('/\R+/u', $portfolio['story'], -1, PREG_SPLIT_NO_EMPTY) as $paragraph): ?>
                    <p><?= $e($paragraph) ?></p>
                <?php endforeach ?>
            </div>

            <div class="mdc-portfolio__facts">
                <?php $acting() ?>
                <?php $network() ?>
            </div>

            <div class="mdc-portfolio__profile">
                <p><?php i::_e('Perfil completo') ?></p>
                <div class="mdc-portfolio__qrcode" title="<?= $e($portfolio['profileUrl']) ?>"></div>
            </div>

            <?= $footer ?>
        </section>

        <?php if ($portfolio['milestones']): ?>
            <section class="mdc-portfolio__sheet mdc-portfolio__sheet--path">
                <?= $art('planta-terra', 'leaf') . $art('seixo', 'pebble-path') ?>
                <h2><?php i::_e('Trajetória') ?></h2>

                <ol class="mdc-portfolio__path">
                    <?php foreach ($portfolio['milestones'] as $block): ?>
                        <li>
                            <h3><?= $e($block['title']) ?></h3>
                            <?php foreach ($block['lines'] as $line): ?><p><?= nl2br($e($line), false) ?></p><?php endforeach ?>
                        </li>
                    <?php endforeach ?>
                </ol>

                <?= $footer ?>
            </section>
        <?php endif ?>

        <?php // Fotos em folhas de até quatro. ?>
        <?php foreach (array_chunk($portfolio['photos'], 4, true) as $page => $photos): ?>
            <section class="mdc-portfolio__sheet mdc-portfolio__sheet--work">
                <?php if (!$page): ?><h2><?php i::_e('O trabalho') ?></h2><?php endif ?>

                <div class="mdc-portfolio__photos">
                    <?php foreach ($photos as $number => $photo): ?>
                        <figure>
                            <img src="<?= $e($photo['url']) ?>" alt="<?= $e($photo['caption'] ?: sprintf(i::__('Foto do trabalho %d'), $number + 1)) ?>">
                            <?php if ($photo['caption']): ?><figcaption><?= $e($photo['caption']) ?></figcaption><?php endif ?>
                        </figure>
                    <?php endforeach ?>
                </div>

                <?= $footer ?>
            </section>
        <?php endforeach ?>

        <?php foreach ($link_pages as $page => $links): ?>
            <section class="mdc-portfolio__sheet mdc-portfolio__sheet--links">
                <?= $art('planta-ocre', 'plant') . $art('planta-oliva', 'plant-olive') ?>

                <div class="mdc-portfolio__columns">
                    <?php if ($links): ?>
                        <div>
                            <h3><?php i::_e('Vídeos e links') ?></h3>
                            <ul class="mdc-portfolio__list">
                                <?php foreach ($links as $link): ?>
                                    <li><?php if ($link['title']): ?><strong><?= $e($link['title']) ?></strong><?php endif ?><a href="<?= $e($link['url']) ?>"><?= $e($shown($link['url'])) ?></a></li>
                                <?php endforeach ?>
                            </ul>
                        </div>
                    <?php endif ?>

                    <?php if (!$page && $portfolio['networks']): ?>
                        <div>
                            <h3><?php i::_e('Redes sociais') ?></h3>
                            <ul class="mdc-portfolio__list">
                                <?php foreach ($portfolio['networks'] as $network => $account): ?>
                                    <li><strong><?= $e($network) ?></strong><span><?= $e($shown($account)) ?></span></li>
                                <?php endforeach ?>
                            </ul>
                        </div>
                    <?php endif ?>
                </div>

                <?= $footer ?>
            </section>
        <?php endforeach ?>
    </div>
</div>
