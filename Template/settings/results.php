<div class="page-header">
    <h2><?= t('Weather') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split" data-scope="user">
    <div data-slot="settings-intro">
        <p><?= t('Results for') ?> <strong><?= $this->text->e($query) ?></strong></p>
    </div>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Find a place') ?></h3></header>
        <form data-part="body" method="post" action="<?= $this->url->href('WindowsillController', 'search', ['plugin' => 'Windowsill']) ?>" autocomplete="off">
            <?= $this->form->csrf() ?>
            <div data-slot="setting" data-width="md">
                <?= $this->form->label(t('City or town'), 'q') ?>
                <p class="form-help" data-part="desc" id="windowsill-search-desc"><?= t('City or town, 2 to 100 characters.') ?></p>
                <div data-part="control">
                    <?= $this->form->text('q', ['q' => $query], [], ['required', 'minlength="2"', 'maxlength="100"', 'aria-describedby="windowsill-search-desc"']) ?>
                    <p data-part="error" id="windowsill-search-error" hidden></p>
                    <button type="submit" class="btn btn-blue"><?= t('Search') ?></button>
                </div>
            </div>
        </form>
    </section>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Places') ?></h3></header>
        <div data-part="body">
            <?php if (empty($places)): ?>
                <p class="alert"><?= t('No places found.') ?></p>
            <?php else: ?>
                <div data-slot="record-list">
                    <?php foreach ($places as $place): ?>
                        <div data-part="record">
                            <?php $rest = array_filter([$place['admin1'], $place['country_code']], fn ($part) => $part !== '') ?>
                            <div data-part="title">
                                <span><strong><?= $this->text->e($place['name']) ?></strong><?php foreach ($rest as $part): ?>, <?= $this->text->e($part) ?><?php endforeach ?></span>
                            </div>
                            <div data-part="actions">
                                <form method="post" action="<?= $this->url->href('WindowsillController', 'save', ['plugin' => 'Windowsill']) ?>" autocomplete="off">
                                    <?= $this->form->csrf() ?>
                                    <?php foreach (['name', 'admin1', 'country_code', 'lat', 'lon'] as $field): ?>
                                        <input type="hidden" name="<?= $field ?>" value="<?= $this->text->e($place[$field]) ?>">
                                    <?php endforeach ?>
                                    <?php $default = strtoupper($place['country_code']) === 'US' ? 'us' : 'metric' ?>
                                    <select name="units" aria-label="<?= $this->text->e(t('Units')) ?>">
                                        <?php foreach ($unit_options as $value => $label): ?>
                                            <option value="<?= $value ?>"<?= $value === $default ? ' selected="selected"' : '' ?>><?= $this->text->e($label) ?></option>
                                        <?php endforeach ?>
                                    </select>
                                    <button type="submit" class="btn btn-blue"><?= t('Use this place') ?></button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>
    </section>

    <p><?= $this->url->link(t('Back'), 'WindowsillController', 'settings', ['plugin' => 'Windowsill']) ?></p>
</div>
