<?php
use Kanboard\Plugin\Windowsill\Helper\WindowsillHelper as H;
use Kanboard\Plugin\Windowsill\Model\WeatherCodes;

if (empty($windowsill)) {
    return;
}

$vm = $windowsill;
$state = $vm['state'];
$forecast = $vm['forecast'];
$units = ($vm['location']['units'] ?? 'us') === 'metric' ? 'metric' : 'us';
$metric = $units === 'metric';
$art = in_array($vm['art'] ?? 'realistic', ['realistic', 'toon', 'none'], true) ? ($vm['art'] ?? 'realistic') : 'realistic';
$settingsLink = $this->url->link(t('Weather settings'), 'WindowsillController', 'settings', ['plugin' => 'Windowsill'], false, 'windowsill-settings');
$deg = fn (float $t): string => (int) round($t).'°';
$icon = fn (string $slug, string $class = 'windowsill-icon'): string =>
    '<img class="'.$class.'" src="'.$this->text->e($this->windowsill->asset(H::iconPath($slug))).'" alt="" aria-hidden="true" width="64" height="64">';
$dash = '—';

if ($forecast !== null) {
    // The location's own date and time, not the server's: a cached forecast must never call yesterday "Today".
    $localNow = gmdate('Y-m-d\TH:i', $vm['now'] + $forecast['utc_offset']);
    $today = substr($localNow, 0, 10);
    $minutes = (int) substr($localNow, 11, 2) * 60 + (int) substr($localNow, 14, 2);
    $days = array_values(array_filter($forecast['days'], fn ($day) => $day['date'] >= $today));
    $hours = H::visibleHours($forecast['hours'], $localNow);
    $current = $forecast['current'];
    $now = WeatherCodes::describe($current['code'], $current['is_day']);
    $todayRow = ($days[0]['date'] ?? null) === $today ? $days[0] : null;
    $scene = WeatherCodes::scene($current['code'], $current['is_day']);
    $heroArt = H::artPath($art, $scene);
    $aqi = $forecast['aqi'];
    $aqiCategory = $aqi === null ? null : WeatherCodes::aqiCategory($aqi['scale'], $aqi['value']);
    $daylight = $todayRow === null ? null : H::daylight($todayRow['sunrise'], $todayRow['sunset'], $minutes);
    $dayLength = $todayRow === null ? null : H::dayLength($todayRow['sunrise'], $todayRow['sunset']);
    $scale = H::weekScale($days);
    $almanac = $vm['almanac'] ?? null;
}
?>
<section class="windowsill" data-windowsill-state="<?= $this->text->e($state) ?>"<?php if ($state === 'pending'): ?> data-windowsill-refresh="<?= $this->text->e($windowsill_refresh_url ?? '') ?>"<?php if ($vm['retry_after'] > 0): ?> data-windowsill-retry-after="<?= (int) $vm['retry_after'] ?>"<?php endif ?><?php endif ?> data-windowsill-art="<?= $this->text->e($art) ?>"<?php if ($state === 'pending' && $forecast === null): ?> aria-busy="true"<?php endif ?>>
<?php if ($state === 'unset'): ?>
    <div class="windowsill-empty">
        <?= $icon('partly-cloudy-day', 'windowsill-icon windowsill-icon-now') ?>
        <p class="windowsill-empty-text"><?= t('Set your location to see the weather.') ?></p>
        <?= $this->url->link(t('Choose a place'), 'WindowsillController', 'settings', ['plugin' => 'Windowsill'], false, 'btn btn-blue') ?>
    </div>
<?php elseif ($forecast !== null): ?>
    <div class="windowsill-hero<?= $heroArt !== null ? ' windowsill-has-art' : '' ?>">
        <?php if ($heroArt !== null): ?>
            <img class="windowsill-hero-art" src="<?= $this->text->e($this->windowsill->asset($heroArt)) ?>" alt="" aria-hidden="true" width="1200" height="500" decoding="async">
        <?php endif ?>
        <header class="windowsill-header">
            <span class="windowsill-label"><?= $this->text->e($vm['location']['label']) ?></span>
            <?php if ($vm['aged']): ?>
                <span class="windowsill-aged"><?= t('as of %s', $this->dt->time($vm['fetched_at'])) ?></span>
            <?php endif ?>
        </header>
        <div class="windowsill-now windowsill-glass">
            <?= $icon(WeatherCodes::icon($current['code'], $current['is_day']), 'windowsill-icon windowsill-icon-now') ?>
            <span class="windowsill-temp"><?= (int) round($current['temp']) ?><?= $metric ? '°C' : '°F' ?></span>
            <span class="windowsill-now-text">
                <span class="windowsill-condition"><?= $this->text->e($now['label']) ?></span>
                <span class="windowsill-feels"><?= t('Feels like %d°', (int) round($current['feels'])) ?></span>
            </span>
            <?php if ($todayRow !== null): ?>
                <span class="windowsill-today">
                    <span class="windowsill-low"><?= $deg($todayRow['min']) ?></span>
                    <span class="windowsill-range-bar" role="img" aria-label="<?= $this->text->e(t('Today: low %s, high %s, now %s', $deg($todayRow['min']), $deg($todayRow['max']), $deg($current['temp']))) ?>">
                        <span class="windowsill-range-marker" style="--pct: <?= H::percent($current['temp'], $todayRow['min'], $todayRow['max']) ?>%"></span>
                    </span>
                    <span class="windowsill-high"><?= $deg($todayRow['max']) ?></span>
                </span>
            <?php endif ?>
        </div>
        <ul class="windowsill-gauges">
            <li class="windowsill-gauge windowsill-glass" data-windowsill-gauge="humidity">
                <?php if ($current['humidity'] !== null): ?>
                    <span class="windowsill-ring" style="--pct: <?= (int) $current['humidity'] ?>%"><?= $icon('humidity') ?></span>
                    <span class="windowsill-gauge-value"><?= (int) $current['humidity'] ?>%</span>
                <?php else: ?>
                    <span class="windowsill-ring" style="--pct: 0%"><?= $icon('humidity') ?></span>
                    <span class="windowsill-gauge-value"><?= $dash ?></span>
                <?php endif ?>
                <span class="windowsill-gauge-label"><?= t('Humidity') ?></span>
            </li>
            <li class="windowsill-gauge windowsill-glass" data-windowsill-gauge="uv">
                <?php if ($current['uv'] !== null): ?>
                    <span class="windowsill-ring" style="--pct: <?= H::uvFill($current['uv']) ?>%"><?= $icon('uv') ?></span>
                    <span class="windowsill-gauge-value"><?= (int) round($current['uv']) ?></span>
                    <span class="windowsill-gauge-label"><?= t('UV index') ?> · <?= $this->text->e(H::uvLevel($current['uv'])) ?></span>
                <?php else: ?>
                    <span class="windowsill-ring" style="--pct: 0%"><?= $icon('uv') ?></span>
                    <span class="windowsill-gauge-value"><?= $dash ?></span>
                    <span class="windowsill-gauge-label"><?= t('UV index') ?></span>
                <?php endif ?>
            </li>
            <li class="windowsill-gauge windowsill-glass" data-windowsill-gauge="aqi"<?php if ($aqiCategory !== null): ?> data-windowsill-level="<?= (int) $aqiCategory['level'] ?>" title="<?= $this->text->e($aqi['scale'] === 'eu' ? t('European AQI') : t('US AQI')) ?>"<?php endif ?>>
                <?php if ($aqi !== null): ?>
                    <span class="windowsill-ring" style="--pct: <?= WeatherCodes::aqiFill($aqi['scale'], $aqi['value']) ?>%"><?= $icon('aqi') ?></span>
                    <span class="windowsill-gauge-value"><?= (int) $aqi['value'] ?></span>
                    <?php // "AQI · Fair" fits one line beside the other tiles; the scale's name stays for a screen reader and on hover. ?>
                    <span class="windowsill-gauge-label"><span class="windowsill-sr"><?= $aqi['scale'] === 'eu' ? t('European') : t('US') ?></span> <?= t('AQI') ?> · <?= $this->text->e($aqiCategory['label']) ?></span>
                <?php else: ?>
                    <span class="windowsill-ring" style="--pct: 0%"><?= $icon('aqi') ?></span>
                    <span class="windowsill-gauge-value"><?= $dash ?></span>
                    <span class="windowsill-gauge-label"><?= t('Air quality') ?></span>
                <?php endif ?>
            </li>
            <li class="windowsill-gauge windowsill-glass" data-windowsill-gauge="wind">
                <span class="windowsill-ring windowsill-ring-plain"><?= $icon('wind') ?></span>
                <span class="windowsill-gauge-value"><?= (int) round($current['wind']) ?> <?= $metric ? 'km/h' : 'mph' ?></span>
                <span class="windowsill-gauge-label"><?= t('Wind') ?></span>
            </li>
            <li class="windowsill-gauge windowsill-gauge-wide windowsill-glass" data-windowsill-gauge="daylight">
                <?php if ($daylight !== null): ?>
                    <span class="windowsill-daylight" data-slot="progress">
                        <span class="windowsill-daylight-track" data-slot="progress-track"><span style="--pct: <?= $daylight ?>%"></span></span>
                        <span class="windowsill-daylight-labels" data-slot="progress-labels">
                            <span><?= $icon('sunrise', 'windowsill-icon windowsill-icon-sm') ?><?= $this->text->e(H::clockLabel($todayRow['sunrise'], $units)) ?></span>
                            <span><?= $this->text->e(H::clockLabel($todayRow['sunset'], $units)) ?><?= $icon('sunset', 'windowsill-icon windowsill-icon-sm') ?></span>
                        </span>
                    </span>
                <?php else: ?>
                    <span class="windowsill-gauge-value"><?= $dash ?></span>
                <?php endif ?>
                <span class="windowsill-gauge-label"><?= t('Daylight') ?><?= $daylight !== null && $dayLength !== null ? ' · '.$this->text->e($dayLength) : '' ?></span>
            </li>
        </ul>
    </div>

    <div class="windowsill-tabs" role="tablist" aria-label="<?= t('Forecast views') ?>" hidden>
        <button type="button" role="tab" id="windowsill-tab-hourly" aria-controls="windowsill-panel-hourly" aria-selected="true" data-windowsill-tab="hourly"><?= t('Hourly') ?></button>
        <button type="button" role="tab" id="windowsill-tab-days" aria-controls="windowsill-panel-days" aria-selected="false" tabindex="-1" data-windowsill-tab="days"><?= t('7 days') ?></button>
        <button type="button" role="tab" id="windowsill-tab-almanac" aria-controls="windowsill-panel-almanac" aria-selected="false" tabindex="-1" data-windowsill-tab="almanac"><?= t('Almanac') ?></button>
    </div>

    <div class="windowsill-panel" id="windowsill-panel-hourly" role="tabpanel" aria-labelledby="windowsill-tab-hourly">
        <h3 class="windowsill-panel-title"><?= t('Hourly') ?></h3>
        <?php if ($hours !== []): ?>
            <ol class="windowsill-hours" tabindex="0" aria-label="<?= $this->text->e(t('Next 24 hours')) ?>">
                <?php foreach ($hours as $i => $hour): ?>
                    <li class="windowsill-hour" data-windowsill-time="<?= $this->text->e($hour['time']) ?>">
                        <span class="windowsill-hour-time"><?= $i === 0 && substr($hour['time'], 0, 13) === substr($localNow, 0, 13) ? t('Now') : $this->text->e(H::hourLabel($hour['time'], $units)) ?></span>
                        <?= $icon(WeatherCodes::icon($hour['code'], $hour['is_day'])) ?>
                        <span class="windowsill-hour-temp"><?= $deg($hour['temp']) ?></span>
                        <span class="windowsill-pop"><?= $hour['pop'] !== null && $hour['pop'] > 0 ? (int) $hour['pop'].'%' : '' ?></span>
                        <span class="windowsill-sr"><?= $this->text->e(WeatherCodes::describe($hour['code'], $hour['is_day'])['label']) ?></span>
                    </li>
                <?php endforeach ?>
            </ol>
        <?php else: ?>
            <p class="windowsill-message"><?= $dash ?></p>
        <?php endif ?>
    </div>

    <div class="windowsill-panel" id="windowsill-panel-days" role="tabpanel" aria-labelledby="windowsill-tab-days">
        <h3 class="windowsill-panel-title"><?= t('7 days') ?></h3>
        <?php if ($days !== []): ?>
            <ol class="windowsill-days">
                <?php foreach ($days as $i => $day): ?>
                    <?php $d = WeatherCodes::describe($day['code']); $dayArt = H::artPath($art, WeatherCodes::scene($day['code'], true)); ?>
                    <li class="windowsill-day" data-windowsill-date="<?= $this->text->e($day['date']) ?>">
                        <?php if ($dayArt !== null): ?>
                            <img class="windowsill-day-art" src="<?= $this->text->e($this->windowsill->asset($dayArt)) ?>" alt="" aria-hidden="true" width="1200" height="500" loading="lazy" decoding="async">
                        <?php endif ?>
                        <span class="windowsill-day-name"><?= $day['date'] === $today ? t('Today') : t(gmdate('D', strtotime($day['date'].' 00:00:00 UTC'))) ?></span>
                        <?= $icon(WeatherCodes::icon($day['code'], true)) ?>
                        <span class="windowsill-sr windowsill-day-condition"><?= $this->text->e($d['label']) ?></span>
                        <span class="windowsill-pop"><?= $day['pop'] !== null ? (int) $day['pop'].'%' : '' ?></span>
                        <span class="windowsill-low"><?= $deg($day['min']) ?></span>
                        <span class="windowsill-range-bar"><span class="windowsill-range-fill" style="--from: <?= $scale[$i][0] ?>%; --to: <?= $scale[$i][1] ?>%"></span></span>
                        <span class="windowsill-high"><?= $deg($day['max']) ?></span>
                    </li>
                <?php endforeach ?>
            </ol>
        <?php endif ?>
    </div>

    <div class="windowsill-panel" id="windowsill-panel-almanac" role="tabpanel" aria-labelledby="windowsill-tab-almanac">
        <h3 class="windowsill-panel-title"><?= t('Almanac') ?></h3>
        <?php if ($almanac !== null): ?>
            <table class="windowsill-almanac">
                <thead>
                    <tr><th scope="col"><?= t('On this date') ?></th><th scope="col"><?= t('High') ?></th><th scope="col"><?= t('Low') ?></th><th scope="col"><?= t('High vs today') ?></th></tr>
                </thead>
                <tbody>
                    <?php if ($todayRow !== null): ?>
                        <tr class="windowsill-almanac-today"><th scope="row"><?= t('Today') ?></th><td><?= $deg($todayRow['max']) ?></td><td><?= $deg($todayRow['min']) ?></td><td></td></tr>
                    <?php endif ?>
                    <?php foreach ($almanac['years'] as $row): ?>
                        <tr data-windowsill-ago="<?= (int) $row['ago'] ?>">
                            <th scope="row"><?= $row['ago'] === 1 ? t('1 year ago') : t('%d years ago', (int) $row['ago']) ?> <span class="windowsill-year">(<?= (int) $row['year'] ?>)</span></th>
                            <?php if ($row['state'] === 'ok'): ?>
                                <td><?= $deg($row['max']) ?></td>
                                <td><?= $deg($row['min']) ?></td>
                                <td><?= $todayRow !== null ? $this->text->e(H::signed($todayRow['max'] - $row['max'])) : '' ?></td>
                            <?php elseif ($row['state'] === 'before_records'): ?>
                                <td colspan="3" class="windowsill-almanac-note"><?= t('Records start in 1940') ?></td>
                            <?php else: ?>
                                <td><?= $dash ?></td><td><?= $dash ?></td><td></td>
                            <?php endif ?>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="windowsill-message"><?= t('The almanac loads with the next forecast refresh.') ?></p>
        <?php endif ?>
    </div>

    <footer class="windowsill-footer">
        <a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Weather data by Open-Meteo.com</a>
        <?= $settingsLink ?>
    </footer>
<?php elseif ($state === 'pending'): ?>
    <?php // The card's own shape while the first forecast loads, so the dashboard does not jump when it arrives. ?>
    <div class="windowsill-hero">
        <header class="windowsill-header">
            <span class="windowsill-label"><?= $this->text->e($vm['location']['label'] ?? '') ?></span>
        </header>
        <span class="windowsill-sr" role="status"><?= t('Loading weather…') ?></span>
        <div class="windowsill-skeleton" aria-hidden="true">
            <span class="windowsill-skeleton-now"></span>
            <span class="windowsill-skeleton-gauges">
                <?php for ($i = 0; $i < 5; $i++): ?><span class="windowsill-skeleton-gauge"></span><?php endfor ?>
            </span>
        </div>
    </div>
    <div class="windowsill-skeleton windowsill-skeleton-panel" aria-hidden="true"></div>
    <noscript><?= t('Weather needs JavaScript to load.') ?></noscript>
<?php else: ?>
    <p class="windowsill-message"><?= t('Weather is unavailable right now.') ?></p>
    <footer class="windowsill-footer"><?= $settingsLink ?></footer>
<?php endif ?>
</section>
