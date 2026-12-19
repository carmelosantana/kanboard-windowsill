<?php
/**
 * The place search: its field, an error on the field, and the places a search found. The settings page includes it
 * and a scripted search swaps it in place, so both get the same markup.
 *
 * $query string, $places ?array (null before any search), $search_error ?string, $autofocus bool.
 */
$described = 'aria-describedby="windowsill-search-desc'.($search_error !== null ? ' windowsill-search-error' : '').'"';
$attributes = ['required', 'minlength="2"', 'maxlength="100"', 'enterkeyhint="search"', 'autocapitalize="words"', 'spellcheck="false"', $described];
if ($search_error !== null) {
    $attributes[] = 'aria-invalid="true"';
}
if ($autofocus) {
    $attributes[] = 'autofocus';
}
?>
<section data-slot="settings-section" data-own-actions data-windowsill-search>
    <header><h3><?= t('Find a place') ?></h3></header>
    <form data-part="body" method="post" action="<?= $this->url->href('WindowsillController', 'search', ['plugin' => 'Windowsill']) ?>" autocomplete="off" data-windowsill-invalid="<?= $this->text->e(t('Enter 2 to 100 characters.')) ?>">
        <?= $this->form->csrf() ?>
        <div data-slot="setting" data-width="md">
            <?= $this->form->label(t('City or town'), 'q') ?>
            <p class="form-help" data-part="desc" id="windowsill-search-desc"><?= t('Search by name, then pick from the places found.') ?></p>
            <div data-part="control">
                <div class="windowsill-search-row">
                    <?= $this->form->text('q', ['q' => $query], [], $attributes) ?>
                    <button type="submit" class="btn btn-blue" data-windowsill-busy-label="<?= $this->text->e(t('Searching…')) ?>"><?= t('Search') ?></button>
                </div>
                <p data-part="error" id="windowsill-search-error"<?= $search_error === null ? ' hidden' : '' ?>><?= $search_error === null ? '' : $this->text->e($search_error) ?></p>
            </div>
        </div>
    </form>
    <?php if ($places !== null): ?>
        <div data-part="body" data-windowsill-results>
            <?php if ($places === []): ?>
                <p class="windowsill-results-status" role="status" tabindex="-1"><?= $this->text->e(t('No places found for “%s”. Check the spelling or try a larger town nearby.', $query)) ?></p>
            <?php else: ?>
                <p class="windowsill-results-status" role="status" tabindex="-1"><?= $this->text->e(count($places) === 1 ? t('1 place for “%s”', $query) : t('%d places for “%s”', count($places), $query)) ?></p>
                <div class="windowsill-results-list" data-slot="record-list">
                    <?php foreach ($places as $place): ?>
                        <div class="windowsill-place" data-part="record">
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
                                    <button type="submit" class="btn" data-windowsill-busy-label="<?= $this->text->e(t('Saving…')) ?>"><?= t('Use this place') ?></button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>
    <?php endif ?>
</section>
