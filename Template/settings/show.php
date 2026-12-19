<div class="page-header">
    <h2><?= t('Weather') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split" data-scope="user">
    <div data-slot="settings-intro">
        <?php if ($location): ?>
            <p><?= t('Your location:') ?> <strong><?= $this->text->e($location['label']) ?></strong></p>
        <?php else: ?>
            <p><?= t('No location set. Search for a place to show the weather on your dashboard.') ?></p>
        <?php endif ?>
    </div>

    <?php if ($location): ?>
        <form method="post" action="<?= $this->url->href('WindowsillController', 'units', ['plugin' => 'Windowsill']) ?>" data-settings-form autocomplete="off">
            <?= $this->form->csrf() ?>
            <section data-slot="settings-section">
                <header><h3><?= t('Location') ?></h3></header>
                <div data-part="body">
                    <div data-slot="setting" data-width="sm">
                        <?= $this->form->label(t('Units'), 'units') ?>
                        <p class="form-help" data-part="desc" id="windowsill-units-desc"><?= t('How the dashboard widget shows temperature and wind.') ?></p>
                        <div data-part="control">
                            <?= $this->form->select('units', $unit_options, ['units' => $location['units']], [], ['aria-describedby="windowsill-units-desc"']) ?>
                            <p data-part="error" id="windowsill-units-error" hidden></p>
                        </div>
                    </div>
                </div>
            </section>
            <section data-slot="settings-section">
                <header><h3><?= t('Card') ?></h3></header>
                <div data-part="body">
                    <div data-slot="setting" data-width="sm">
                        <?= $this->form->label(t('Card art'), 'art') ?>
                        <p class="form-help" data-part="desc" id="windowsill-art-desc"><?= t('The pictures behind the dashboard card. None shows a plain card.') ?></p>
                        <div data-part="control">
                            <?= $this->form->select('art', $art_options, ['art' => $art], [], ['aria-describedby="windowsill-art-desc"']) ?>
                            <p data-part="error" id="windowsill-art-error" hidden></p>
                        </div>
                    </div>
                </div>
            </section>
            <div class="form-actions" data-slot="save-bar">
                <span data-part="state" role="status"><?= t('All changes saved') ?></span>
                <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
                <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
            </div>
        </form>
    <?php endif ?>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Find a place') ?></h3></header>
        <form data-part="body" method="post" action="<?= $this->url->href('WindowsillController', 'search', ['plugin' => 'Windowsill']) ?>" autocomplete="off">
            <?= $this->form->csrf() ?>
            <div data-slot="setting" data-width="md">
                <?= $this->form->label(t('City or town'), 'q') ?>
                <p class="form-help" data-part="desc" id="windowsill-search-desc"><?= t('City or town, 2 to 100 characters.') ?></p>
                <div data-part="control">
                    <?= $this->form->text('q', [], [], ['required', 'minlength="2"', 'maxlength="100"', 'aria-describedby="windowsill-search-desc"']) ?>
                    <p data-part="error" id="windowsill-search-error" hidden></p>
                    <button type="submit" class="btn btn-blue"><?= t('Search') ?></button>
                </div>
            </div>
        </form>
    </section>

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
                            <button type="submit" class="btn btn-red"><?= t('Remove location') ?></button>
                        </form>
                    </div>
                </div>
            </div>
        </section>
    <?php endif ?>

    <p class="form-help"><a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Weather data by Open-Meteo.com</a></p>
</div>
