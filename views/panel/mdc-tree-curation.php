<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 * @var string $tree
 */

use MapasCulturais\i;
use MDC\Services\CurationTrees;

$this->import('
    mc-icon
    mdc-tree-curation
');

$definition = CurationTrees::of($tree);
?>

<div class="panel-page">
    <header class="panel-page__header">
        <div class="panel-page__header-title">
            <div class="title">
                <div class="title__icon primary__background">
                    <mc-icon name="mdc-tree"></mc-icon>
                </div>
                <h1 class="title__title"><?= htmlspecialchars($definition['title']) ?></h1>
            </div>
        </div>
        <p class="panel-page__header-subtitle"><?= htmlspecialchars($definition['subtitle']) ?></p>

        <nav class="mdc-tree-curation__trees" aria-label="<?php i::esc_attr_e('Árvores da curadoria') ?>">
            <?php foreach (CurationTrees::all() as $key => $item): ?>
                <a class="button button--sm <?= $key === $tree ? 'button--primary' : 'button--primary-outline' ?>" href="<?= htmlspecialchars($app->createUrl('panel', 'mdc-tree-curation', ['tree' => $key])) ?>" <?= $key === $tree ? 'aria-current="page"' : '' ?>><?= htmlspecialchars($item['root']) ?></a>
            <?php endforeach ?>
        </nav>
    </header>

    <mdc-tree-curation></mdc-tree-curation>
</div>
