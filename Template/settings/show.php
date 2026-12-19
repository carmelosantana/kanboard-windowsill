<?php
use Kanboard\Plugin\Windowsill\Helper\WindowsillHelper as H;
?>
<div class="page-header">
    <h2><?= t('Weather') ?></h2>
</div>

<div class="windowsill-settings" data-slot="settings-page" data-layout="split" data-scope="user">
    <div data-slot="settings-intro">
        <?php if ($location): ?>
            <p><?= t('Your location:') ?> <strong><?= $this->text->e($location['label']) ?></strong> · <?= $this->url->link(t('See it on your dashboard'), 'DashboardController', 'show') ?></p>
        <?php else: ?>
            <p><?= t('No location set. Search for a place to show the weather on your dashboard.') ?></p>
        <?php endif ?>
    </div>

    <?php if ($location): ?>
        <form method="post" action="<?= $this->url->href('WindowsillController', 'units', ['plugin' => 'Windowsill']) ?>" data-settings-form autocomplete="off">
            <?= $this->form->csrf() ?>
            <section data-slot="settings-section">
                <header><h3><?= t('Dashboard card') ?></h3></header>
                <div data-part="body">
                    <div data-slot="setting" data-width="sm">
                        <?= $this->form->label(t('Units'), 'units') ?>
                        <p class="form-help" data-part="desc" id="windowsill-units-desc"><?= t('How the dashboard widget shows temperature and wind.') ?></p>
                        <div data-part="control">
                            <?= $this->form->select('units', $unit_options, ['units' => $location['units']], [], ['aria-describedby="windowsill-units-desc"']) ?>
                            <p data-part="error" id="windowsill-units-error" hidden></p>
                        </div>
                    </div>
                    <div data-slot="setting" data-kind="radio" data-width="full">
                        <span class="windowsill-setting-label" data-part="label" id="windowsill-art-label"><?= t('Card art') ?></span>
                        <p class="form-help" data-part="desc" id="windowsill-art-desc"><?= t('The pictures behind the dashboard card. None shows a plain card.') ?></p>
                        <div data-part="control">
                            <div class="windowsill-art-choices" role="radiogroup" aria-labelledby="windowsill-art-label" aria-describedby="windowsill-art-desc">
                                <?php foreach ($art_options as $value => $label): ?>
                                    <?php $sample = H::artPath($value, 'partly-cloudy-day') ?>
                                    <label class="windowsill-art-choice">
                                        <input type="radio" name="art" value="<?= $this->text->e($value) ?>"<?= $value === $art ? ' checked' : '' ?>>
                                        <?php if ($sample !== null): ?>
                                            <img class="windowsill-art-sample" src="<?= $this->text->e($this->windowsill->asset($sample)) ?>" alt="" width="1200" height="500" decoding="async">
                                        <?php else: ?>
                                            <span class="windowsill-art-sample windowsill-art-sample-plain" aria-hidden="true"></span>
                                        <?php endif ?>
                                        <span class="windowsill-art-name"><?= $this->text->e($label) ?></span>
                                    </label>
                                <?php endforeach ?>
                            </div>
                            <p data-part="error" id="windowsill-art-error" hidden></p>
                        </div>
                    </div>
                </div>
            </section>
            <div class="form-actions" data-slot="save-bar">
                <span data-part="state" role="status"><?= t('All changes saved') ?></span>
                <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
                <button type="submit" class="btn btn-blue" data-windowsill-busy-label="<?= $this->text->e(t('Saving…')) ?>"><?= t('Save') ?></button>
            </div>
        </form>
    <?php endif ?>

    <?= $this->render('Windowsill:settings/search', [
        'query' => $query, 'places' => $places, 'search_error' => $search_error,
        // Focus goes to the field when searching is the next thing to do: no place yet, or a search to correct.
        'autofocus' => $search_error !== null || (!$location && $places === null),
    ]) ?>

    <?php if ($location): ?>
        <section data-slot="settings-section" data-own-actions>
            <header><h3><?= t('Remove location') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-kind="action">
                    <span data-part="label"><?= t('Location') ?></span>
                    <p class="form-help" data-part="desc"><?= t('The dashboard stops showing the weather until you pick a place again.') ?></p>
                    <div data-part="control">
                        <form method="post" action="<?= $this->url->href('WindowsillController', 'remove', ['plugin' => 'Windowsill']) ?>">
                            <?= $this->form->csrf() ?>
                            <button type="submit" class="btn btn-red" data-windowsill-busy-label="<?= $this->text->e(t('Removing…')) ?>"><?= t('Remove location') ?></button>
                        </form>
                    </div>
                </div>
            </div>
        </section>
    <?php endif ?>

    <p class="form-help"><a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Weather data by Open-Meteo.com</a></p>
</div>
