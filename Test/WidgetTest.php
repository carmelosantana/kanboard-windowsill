<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Windowsill\Controller\WindowsillController;
use Kanboard\Plugin\Windowsill\Model\ForecastCache;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Plugin;

class WidgetTest extends Base
{
    private const ATTRIBUTION = '<a href="https://open-meteo.com/" target="_blank" rel="noopener noreferrer">Weather data by Open-Meteo.com</a>';
    private const SPRINGFIELD = ['name' => 'Springfield', 'admin1' => 'Missouri', 'country_code' => 'US', 'lat' => 37.2, 'lon' => -93.3];

    private int $alice;
    private string $html = '';

    protected function setUp(): void
    {
        parent::setUp();
        WindowsillHarness::loadSchema($this->container);
        $this->container['logger'] = $this->createMock(\Psr\Log\LoggerInterface::class);
        (new Plugin($this->container))->initialize();
        $this->alice = (new UserModel($this->container))->create(['username' => 'alice', 'name' => 'Alice Example']);
        $this->loginAs($this->alice);
    }

    private function loginAs(int $userId): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
        $this->container['memoryCache']->flush();
    }

    /** 2026-11-23 01:00 at the location (UTC+1). */
    private static function now(int $plusDays = 0): int
    {
        return gmmktime(0, 0, 0, 11, 23, 2026) + $plusDays * 86400;
    }

    /** Current code 2 at night, 36°F, feels 28°, wind 9; days from 2026-11-23 (Today), lows 30…24, highs 40…46. */
    private static function forecast(): array
    {
        $f = WindowsillHarness::forecast('2026-11-23', 1, 3600, 36.0);
        $f['current'] = ['temp' => 36.0, 'feels' => 28.1, 'code' => 2, 'wind' => 9.3, 'is_day' => false, 'humidity' => 86, 'uv' => 0.0];
        return $f;
    }

    private static function vm(string $state, bool $withForecast = true, array $overrides = []): array
    {
        $now = $overrides['now'] ?? self::now();
        $aged = $overrides['aged'] ?? false;
        return [
            'state' => $state,
            'location' => $state === 'unset' ? null : ['lat' => 52.51, 'lon' => 13.42, 'label' => $overrides['label'] ?? 'Berlin, Land Berlin, DE', 'units' => $overrides['units'] ?? 'us'],
            'forecast' => $withForecast ? self::forecast() : null,
            'fetched_at' => $withForecast ? ($aged ? $now - 3600 : $now - 60) : null,
            'aged' => $aged,
            'now' => $now,
            'retry_after' => $overrides['retry_after'] ?? 0,
            'almanac' => $withForecast ? ($overrides['almanac'] ?? WindowsillHarness::almanac('2026-11-23')) : null,
            'art' => $overrides['art'] ?? 'realistic',
        ];
    }

    private function render(?array $vm, string $refreshUrl = '/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=abc'): string
    {
        return $this->container['template']->render('Windowsill:dashboard/widget', [
            'windowsill' => $vm,
            'windowsill_refresh_url' => $refreshUrl,
        ]);
    }

    private function settingsHref(): string
    {
        return $this->container['helper']->url->href('WindowsillController', 'settings', ['plugin' => 'Windowsill']);
    }

    private function call(array $query): string
    {
        $this->html = '';
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], $query + ['_' => '1'], [], [], []);
        $resp = $this->createMock(Response::class);
        $resp->method('html')->willReturnCallback(function ($out) { $this->html = (string) $out; });
        $this->container['response'] = $resp;
        (new WindowsillController($this->container))->widget();
        return $this->html;
    }

    private function metadataKeys(int $userId): array
    {
        return array_values(array_filter(
            array_keys($this->container['userMetadataModel']->getAll($userId)),
            fn ($k) => str_starts_with($k, 'windowsill_') && !in_array($k, ['windowsill_lat', 'windowsill_lon', 'windowsill_label', 'windowsill_units'], true)
        ));
    }

    public function testFresh(): void
    {
        $html = $this->render(self::vm('fresh'));

        $this->assertStringContainsString('<section class="windowsill" data-windowsill-state="fresh" data-windowsill-art="realistic"', $html);
        foreach (['Berlin, Land Berlin, DE', '36°F', 'Partly cloudy', 'Feels like 28°', '9 mph', 'Today', 'Tue', 'Wed', self::ATTRIBUTION, 'href="'.$this->settingsHref().'"', '86%', 'Humidity', 'Daylight', '8:12 AM', '3:54 PM'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('data-windowsill-refresh', $html);
        $this->assertStringNotContainsString('as of', $html);
        $this->assertStringNotContainsString('>Mon<', $html, 'the matching day is Today, not its weekday');
        $this->assertSame(7, substr_count($html, 'class="windowsill-day"'));
        $this->assertStringContainsString('plugins/Windowsill/Assets/art/realistic/partly-cloudy-night.webp', $html, 'header art for the current code at night');
        $this->assertStringContainsString('plugins/Windowsill/Assets/icons/partly-cloudy-night.svg', $html);
    }

    public function testHourlyStartsAtTheLocationsCurrentHour(): void
    {
        // now is 01:00 local; the forecast's hours start at 01:00, so all 24 show and the first is "Now".
        $html = $this->render(self::vm('fresh'));
        $this->assertSame(24, substr_count($html, 'class="windowsill-hour"'));
        $this->assertMatchesRegularExpression('/data-windowsill-time="2026-11-23T01:00">\s*<span class="windowsill-hour-time">Now</', $html);
        $this->assertStringContainsString('>2 AM<', $html);

        // Two and a half hours later, from a cached forecast: past hours are dropped.
        $html = $this->render(self::vm('fresh', true, ['now' => self::now() + 9000]));
        $this->assertSame(22, substr_count($html, 'class="windowsill-hour"'));
        $this->assertStringNotContainsString('2026-11-23T02:00', $html);
        $this->assertMatchesRegularExpression('/data-windowsill-time="2026-11-23T03:00">\s*<span class="windowsill-hour-time">Now</', $html);
    }

    public function testMetricHoursAre24Hour(): void
    {
        $html = $this->render(self::vm('fresh', true, ['units' => 'metric']));
        $this->assertStringContainsString('>02:00<', $html);
        $this->assertStringNotContainsString(' AM<', $html);
        $this->assertStringContainsString('08:12', $html, 'sunrise on the 24-hour clock');
        $this->assertStringNotContainsString(' AM', $html);
    }

    public function testWeekBarsShareOneScale(): void
    {
        $html = $this->render(self::vm('fresh'));
        // Lows 30, 29 … 24 and highs 40 … 46: the scale runs 24–46.
        preg_match_all('/--from: (\d+)%; --to: (\d+)%/', $html, $m, PREG_SET_ORDER);
        $this->assertCount(7, $m);
        $this->assertSame(['27', '73'], [$m[0][1], $m[0][2]]);
        $this->assertSame(['0', '100'], [$m[6][1], $m[6][2]]);
    }

    public function testEveryStyleAttributeIsAnIntegerPercentage(): void
    {
        foreach (['fresh', 'stale', 'pending'] as $state) {
            $vm = self::vm($state, true, ['aged' => $state !== 'fresh']);
            $vm['forecast']['current']['temp'] = 99.0; // above today's high: the marker clamps
            $html = $this->render($vm);
            preg_match_all('/\sstyle="([^"]*)"/', $html, $m);
            $this->assertNotEmpty($m[1]);
            foreach ($m[1] as $style) {
                $this->assertMatchesRegularExpression('/^(--pct: (\d{1,3})%|--from: (\d{1,3})%; --to: (\d{1,3})%)$/D', $style);
                preg_match_all('/\d+/', $style, $n);
                foreach ($n[0] as $v) {
                    $this->assertLessThanOrEqual(100, (int) $v);
                }
            }
            $this->assertStringContainsString('class="windowsill-range-marker" style="--pct: 100%"', $html);
        }
    }

    public function testEverySourceIsAnExistingPluginAsset(): void
    {
        foreach (['realistic', 'toon', 'none', '../../x'] as $art) {
            $html = $this->render(self::vm('fresh', true, ['art' => $art]));
            preg_match_all('/\ssrc="([^"]*)"/', $html, $m);
            $this->assertNotEmpty($m[1]);
            foreach ($m[1] as $src) {
                $path = preg_replace('~^.*?(plugins/Windowsill/Assets/)~', '$1', html_entity_decode($src));
                $this->assertMatchesRegularExpression('~^plugins/Windowsill/Assets/(art/(realistic|toon)/[a-z-]+\.webp|icons/[a-z-]+\.svg)$~D', $path, $src);
                $this->assertFileExists(__DIR__.'/../'.substr($path, strlen('plugins/Windowsill/')));
            }
        }
    }

    public function testArtStyles(): void
    {
        $toon = $this->render(self::vm('fresh', true, ['art' => 'toon']));
        $this->assertStringContainsString('data-windowsill-art="toon"', $toon);
        $this->assertStringContainsString('art/toon/partly-cloudy-night.webp', $toon);
        $this->assertStringContainsString('art/toon/', $toon);
        $this->assertStringNotContainsString('art/realistic/', $toon);
        $this->assertSame(8, substr_count($toon, '.webp'), 'header plus one per day');
        $this->assertStringContainsString('windowsill-has-art', $toon);

        $none = $this->render(self::vm('fresh', true, ['art' => 'none']));
        $this->assertStringContainsString('data-windowsill-art="none"', $none);
        $this->assertStringNotContainsString('.webp', $none);
        $this->assertStringNotContainsString('windowsill-has-art', $none);
        $this->assertStringContainsString('icons/partly-cloudy-night.svg', $none, 'icons stay without art');

        $corrupt = $this->render(self::vm('fresh', true, ['art' => '"><script>']));
        $this->assertStringContainsString('data-windowsill-art="realistic"', $corrupt);
        $this->assertStringNotContainsString('<script>', $corrupt);
    }

    public function testDayArtFollowsEachDaysWeather(): void
    {
        $html = $this->render(self::vm('fresh'));
        // Harness day codes: 3, 61, 71, 0, 2, 95, 45.
        foreach (['overcast-day', 'rain-day', 'snow-day', 'clear-day', 'partly-cloudy-day', 'thunder-day', 'fog-day'] as $scene) {
            $this->assertStringContainsString('class="windowsill-day-art" src="'.$this->container['helper']->url->dir().'plugins/Windowsill/Assets/art/realistic/'.$scene.'.webp"', $html);
        }
    }

    public function testMissingGaugesShowADash(): void
    {
        $vm = self::vm('fresh');
        $vm['forecast']['current']['humidity'] = null;
        $vm['forecast']['current']['uv'] = null;
        $vm['forecast']['aqi'] = null;
        $vm['forecast']['days'][0]['sunrise'] = null;
        $html = $this->render($vm);
        foreach (['humidity', 'uv', 'aqi', 'daylight'] as $gauge) {
            $this->assertMatchesRegularExpression('/data-windowsill-gauge="'.$gauge.'"[^>]*>.*?<span class="windowsill-gauge-value">—<\/span>/s', $html, $gauge);
        }
        $this->assertStringContainsString('Air quality', $html);
        $this->assertStringNotContainsString('data-windowsill-level', $html);
    }

    public function testGaugeValues(): void
    {
        $vm = self::vm('fresh', true, ['units' => 'metric']);
        $vm['forecast']['current']['uv'] = 6.2;
        $vm['forecast']['aqi'] = ['scale' => 'eu', 'value' => 85, 'pm25' => null];
        $html = $this->render($vm);
        $this->assertMatchesRegularExpression('/data-windowsill-gauge="humidity">\s*<span class="windowsill-ring" style="--pct: 86%">/', $html);
        $this->assertStringContainsString('style="--pct: 56%"', $html, 'UV 6.2 of 11');
        $this->assertStringContainsString('UV index · High', $html);
        $this->assertStringContainsString('data-windowsill-gauge="aqi" data-windowsill-level="5"', $html);
        $this->assertStringContainsString('style="--pct: 85%"', $html);
    }

    public static function aqiLabels(): array
    {
        return [
            'metric' => ['metric', ['scale' => 'eu', 'value' => 85, 'pm25' => null], 'European AQI · Very poor', 'European AQI'],
            'US' => ['us', ['scale' => 'us', 'value' => 75, 'pm25' => null], 'US AQI · Moderate', 'US AQI'],
        ];
    }

    /**
     * The tile shows "AQI · Fair" so it stays on one line beside the others; the scale's name is still there for
     * a screen reader and on hover.
     *
     * @dataProvider aqiLabels
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('aqiLabels')]
    public function testTheAirQualityTileNamesItsScaleWithoutWrapping(string $units, array $aqi, string $read, string $scale): void
    {
        $vm = self::vm('fresh', true, ['units' => $units]);
        $vm['forecast']['aqi'] = $aqi;
        $tile = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$this->render($vm), LIBXML_NOERROR)
            ->querySelector('[data-windowsill-gauge="aqi"]');
        $label = $tile->querySelector('.windowsill-gauge-label');

        $this->assertSame($read, trim(preg_replace('/\s+/', ' ', $label->textContent)));
        $this->assertSame($scale, $tile->getAttribute('title'));
        $hidden = $label->querySelector('.windowsill-sr');
        $this->assertSame(explode(' ', $scale)[0], trim($hidden->textContent), 'only the scale\'s first word is kept from view');
    }

    public function testDaylightPosition(): void
    {
        // 01:00 local: before sunrise.
        $this->assertStringContainsString('data-slot="progress-track"><span style="--pct: 0%">', $this->render(self::vm('fresh')));
        // 12:03 local (11:03 UTC): (723 - 492) / (954 - 492) = 50%.
        $this->assertStringContainsString('data-slot="progress-track"><span style="--pct: 50%">', $this->render(self::vm('fresh', true, ['now' => self::now() + 11 * 3600 + 180])));
    }

    public function testAlmanacRows(): void
    {
        $html = $this->render(self::vm('fresh'));
        // Today's high 40°; a year ago 39°, ten years 38.6°, fifty 28.4°.
        $this->assertMatchesRegularExpression('/data-windowsill-ago="1">.*?1 year ago.*?\(2025\).*?<td>39°<\/td>\s*<td>32°<\/td>\s*<td>\+1°<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/data-windowsill-ago="50">.*?\(1976\).*?<td>28°<\/td>.*?<td>\+12°<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/data-windowsill-ago="100">.*?\(1926\).*?Records start in 1940/s', $html);

        $almanac = WindowsillHarness::almanac('2026-11-23');
        $almanac['years'][1] = ['ago' => 10, 'year' => 2016, 'state' => 'missing', 'max' => null, 'min' => null];
        $almanac['years'][0]['max'] = 45.0;
        $html = $this->render(self::vm('fresh', true, ['almanac' => $almanac]));
        $this->assertMatchesRegularExpression('/data-windowsill-ago="10">.*?<td>—<\/td><td>—<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/data-windowsill-ago="1">.*?<td>−5°<\/td>/s', $html);
    }

    public function testWithoutAlmanacSaysItIsComing(): void
    {
        $vm = self::vm('fresh');
        $vm['almanac'] = null;
        $html = $this->render($vm);
        $this->assertStringContainsString('The almanac loads with the next forecast refresh.', $html);
        $this->assertStringNotContainsString('windowsill-almanac"', $html);
    }

    public function testTabsAreHiddenWithoutScriptAndPanelsAllShow(): void
    {
        $html = $this->render(self::vm('fresh'));
        $this->assertStringContainsString('<div class="windowsill-tabs" role="tablist" aria-label="Forecast views" hidden>', $html);
        foreach (['hourly', 'days', 'almanac'] as $tab) {
            $this->assertStringContainsString('aria-controls="windowsill-panel-'.$tab.'"', $html);
            $this->assertMatchesRegularExpression('/<div class="windowsill-panel" id="windowsill-panel-'.$tab.'" role="tabpanel" aria-labelledby="windowsill-tab-'.$tab.'">/', $html);
        }
        $this->assertStringNotContainsString('class="windowsill-panel" id="windowsill-panel-days" role="tabpanel" aria-labelledby="windowsill-tab-days" hidden', $html);
    }

    public function testMetricUnits(): void
    {
        $html = $this->render(self::vm('fresh', true, ['units' => 'metric']));

        $this->assertStringContainsString('36°C', $html);
        $this->assertStringContainsString('9 km/h', $html);
        $this->assertStringNotContainsString('°F', $html);
        $this->assertStringNotContainsString('mph', $html);
    }

    public function testNullPopIsOmitted(): void
    {
        $vm = self::vm('fresh');
        $vm['forecast']['days'][1]['pop'] = null;
        $html = $this->render($vm);

        $this->assertMatchesRegularExpression('/data-windowsill-date="2026-11-24".*?<span class="windowsill-pop"><\/span>/s', $html);
        $this->assertMatchesRegularExpression('/data-windowsill-date="2026-11-25".*?<span class="windowsill-pop">20%<\/span>/s', $html);
    }

    public function testStaleShowsAsOf(): void
    {
        $vm = self::vm('stale', true, ['aged' => true]);
        $html = $this->render($vm);

        $this->assertStringContainsString('data-windowsill-state="stale"', $html);
        $this->assertStringContainsString('as of '.$this->container['helper']->dt->time($vm['fetched_at']), $html);
        $this->assertStringContainsString('36°F', $html);
        $this->assertStringNotContainsString('data-windowsill-refresh', $html);
    }

    public function testPendingWithForecastShowsAsOfAndRefreshUrl(): void
    {
        $url = '/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=abc';
        $html = $this->render(self::vm('pending', true, ['aged' => true]), $url);

        $this->assertStringContainsString('data-windowsill-state="pending"', $html);
        $this->assertStringContainsString('data-windowsill-refresh="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'"', $html);
        $this->assertStringContainsString('as of', $html);
        $this->assertStringContainsString('36°F', $html);
        $this->assertStringNotContainsString('Loading weather', $html);
    }

    public function testPendingWithoutForecastShowsASkeletonOfTheCard(): void
    {
        $url = '/?a=1&b="2"';
        $html = $this->render(self::vm('pending', false, ['label' => 'Zürich <b>']), $url);
        $section = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)->querySelector('section.windowsill');

        $this->assertStringContainsString('data-windowsill-refresh="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'"', $html);
        $this->assertSame('true', $section->getAttribute('aria-busy'));
        $this->assertSame('Zürich <b>', trim($section->querySelector('.windowsill-header .windowsill-label')->textContent), 'the place is known before its weather is');
        $this->assertSame('Loading weather…', trim($section->querySelector('.windowsill-sr[role="status"]')->textContent));
        $skeleton = $section->querySelector('.windowsill-skeleton[aria-hidden="true"]');
        $this->assertNotNull($skeleton);
        $this->assertNotNull($skeleton->querySelector('.windowsill-skeleton-now'));
        $this->assertCount(5, $skeleton->querySelectorAll('.windowsill-skeleton-gauge'), 'one block per gauge, so the card keeps its shape');
        $this->assertNotNull($section->querySelector('.windowsill-skeleton-panel[aria-hidden="true"]'), 'and one for the forecast below, so the dashboard does not jump');
        $this->assertSame('', trim($skeleton->textContent));
        $this->assertSame('', trim($section->querySelector('.windowsill-skeleton-panel')->textContent));
        $this->assertStringContainsString('<noscript>Weather needs JavaScript to load.</noscript>', $html);
        $this->assertStringNotContainsString('as of', $html);
        $this->assertStringNotContainsString('style=', $html);
    }

    public function testOnlyAPendingCardWithoutAForecastIsBusy(): void
    {
        $this->assertStringNotContainsString('aria-busy', $this->render(self::vm('pending')));
        $this->assertStringNotContainsString('aria-busy', $this->render(self::vm('fresh')));
        $this->assertStringNotContainsString('windowsill-skeleton', $this->render(self::vm('unavailable', false)));
    }

    public function testTheHourlyStripCanBeScrolledFromTheKeyboard(): void
    {
        $html = $this->render(self::vm('fresh'));
        $strip = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)->querySelector('ol.windowsill-hours');

        $this->assertSame('0', $strip->getAttribute('tabindex'));
        $this->assertSame('Next 24 hours', $strip->getAttribute('aria-label'));
    }

    public function testDaylightSaysHowLongTheDayIs(): void
    {
        // Sunrise 08:12, sunset 15:54.
        $html = $this->render(self::vm('fresh'));
        $label = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)
            ->querySelector('[data-windowsill-gauge="daylight"] .windowsill-gauge-label');

        $this->assertSame('Daylight · 7 h 42 min', trim($label->textContent));
    }

    public function testPendingCarriesRetryAfterWhenThrottled(): void
    {
        $url = '/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=abc';
        $html = $this->render(self::vm('pending', false, ['retry_after' => 5]), $url);

        $this->assertStringContainsString('data-windowsill-refresh="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'" data-windowsill-retry-after="5"', $html);
    }

    public function testPendingWithoutRetryAfterHasNoAttribute(): void
    {
        $this->assertStringNotContainsString('data-windowsill-retry-after', $this->render(self::vm('pending', false)));
        $this->assertStringNotContainsString('data-windowsill-retry-after', $this->render(self::vm('fresh', true, ['retry_after' => 5])));
    }

    public function testUnsetInvitesYouToChooseAPlace(): void
    {
        $html = $this->render(self::vm('unset', false));
        $section = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)->querySelector('section.windowsill');

        $this->assertSame('unset', $section->getAttribute('data-windowsill-state'));
        $empty = $section->querySelector('.windowsill-empty');
        $this->assertNotNull($empty);
        $icon = $empty->querySelector('img.windowsill-icon');
        $this->assertSame('', $icon->getAttribute('alt'));
        $this->assertFileExists(dirname(__DIR__).'/'.explode('plugins/Windowsill/', $icon->getAttribute('src'), 2)[1]);
        $this->assertSame('Set your location to see the weather.', trim($empty->querySelector('.windowsill-empty-text')->textContent));
        $link = $empty->querySelector('a.btn');
        $this->assertSame('Choose a place', trim($link->textContent));
        $this->assertStringContainsString('href="'.$this->settingsHref().'"', $html);
        $this->assertCount(1, $section->querySelectorAll('a'), 'one thing to do');
    }

    public function testUnavailable(): void
    {
        $html = $this->render(self::vm('unavailable', false));

        $this->assertStringContainsString('data-windowsill-state="unavailable"', $html);
        $this->assertStringContainsString('Weather is unavailable right now.', $html);
        $this->assertStringContainsString('href="'.$this->settingsHref().'"', $html);
    }

    public function testNullRendersNothing(): void
    {
        $this->assertSame('', trim($this->render(null)));
    }

    public function testLabelIsEscaped(): void
    {
        $html = $this->render(self::vm('fresh', true, ['label' => '<b>x</b>']));

        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function testMidnightDropsPastDays(): void
    {
        $html = $this->render(self::vm('stale', true, ['now' => self::now(1), 'aged' => true]));

        $this->assertStringContainsString('data-windowsill-date="2026-11-24"', $html);
        $this->assertStringNotContainsString('data-windowsill-date="2026-11-23"', $html);
        $this->assertMatchesRegularExpression('/data-windowsill-date="2026-11-24"[^>]*>.*?<span class="windowsill-day-name">Today</s', $html);
        $this->assertSame(6, substr_count($html, 'class="windowsill-day"'));
        $this->assertStringNotContainsString('>Mon<', $html);
        $this->assertSame(0, substr_count($html, 'class="windowsill-hour"'), 'a day-old forecast has no hours left');

        $html = $this->render(self::vm('stale', true, ['now' => self::now(8), 'aged' => true]));
        $this->assertStringNotContainsString('windowsill-days', $html);
        $this->assertStringNotContainsString('windowsill-day-name', $html);
        $this->assertStringContainsString('36°F', $html);
    }

    public function testWidgetActionRequiresReusableToken(): void
    {
        $this->container['windowsillLocation']->save($this->alice, self::SPRINGFIELD);
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->never())->method('forecast');
        $this->container['windowsillClient'] = $client;

        foreach ([[], ['csrf_token' => 'bogus']] as $query) {
            try {
                $this->call($query);
                $this->fail('Expected AccessForbiddenException');
            } catch (AccessForbiddenException $e) {
                $this->assertSame('', $this->html);
            }
        }
        $this->assertSame([], $this->metadataKeys($this->alice));
    }

    public function testWidgetActionRefreshes(): void
    {
        $this->container['windowsillLocation']->save($this->alice, self::SPRINGFIELD);
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->once())->method('forecast')->willReturn(self::forecast());
        $this->container['windowsillClient'] = $client;

        $html = $this->call(['csrf_token' => $this->container['token']->getReusableCSRFToken()]);

        $this->assertStringStartsWith('<section class="windowsill" data-windowsill-state="fresh"', trim($html));
        $this->assertStringContainsString('Almanac', $html);
        $this->assertStringContainsString('36°F', $html);
        $this->assertStringNotContainsString('data-windowsill-refresh', $html);
    }

    public function testThrottledWidgetActionCarriesRefreshUrlAndRetryAfter(): void
    {
        $this->container['windowsillLocation']->save($this->alice, self::SPRINGFIELD);
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->never())->method('forecast');
        $this->container['windowsillClient'] = $client;
        $this->container['windowsillThrottle']->markFetch($this->alice, time());

        $html = $this->call(['csrf_token' => $this->container['token']->getReusableCSRFToken()]);

        $prefix = htmlspecialchars($this->container['helper']->url->href('WindowsillController', 'widget', ['plugin' => 'Windowsill']), ENT_QUOTES, 'UTF-8', false);
        $this->assertSame(1, preg_match('/data-windowsill-state="pending" data-windowsill-refresh="'.preg_quote($prefix, '/').'&amp;csrf_token=([0-9a-f]+)" data-windowsill-retry-after="(\d+)"/', $html, $m), $html);
        $this->assertTrue($this->container['token']->validateReusableCSRFToken($m[1]));
        $this->assertGreaterThanOrEqual(2, (int) $m[2]);
    }

    public function testHookShowsOnlyOwnDashboard(): void
    {
        $location = $this->container['windowsillLocation']->save($this->alice, self::SPRINGFIELD);
        $this->assertTrue($this->container['windowsillCache']->write($this->alice, self::forecast(), time(), ForecastCache::keyFor($location)));
        $alice = $this->container['userModel']->getById($this->alice);

        $html = $this->container['helper']->hook->render('template:dashboard:show:before-filter-box', ['user' => $alice]);
        $this->assertStringContainsString('class="windowsill" data-windowsill-state="fresh"', $html);
        $this->assertStringContainsString('Springfield', $html);

        $this->loginAs(1); // admin
        $html = $this->container['helper']->hook->render('template:dashboard:show:before-filter-box', ['user' => $alice]);
        $this->assertStringNotContainsString('windowsill', $html);
        $this->assertStringNotContainsString('Springfield', $html);
    }

    public function testHookCarriesReusableRefreshUrlWhenPending(): void
    {
        $this->container['windowsillLocation']->save($this->alice, self::SPRINGFIELD);
        $alice = $this->container['userModel']->getById($this->alice);

        $html = $this->container['helper']->hook->render('template:dashboard:show:before-filter-box', ['user' => $alice]);
        $prefix = htmlspecialchars($this->container['helper']->url->href('WindowsillController', 'widget', ['plugin' => 'Windowsill']), ENT_QUOTES, 'UTF-8', false);
        $this->assertSame(1, preg_match('/data-windowsill-state="pending" data-windowsill-refresh="'.preg_quote($prefix, '/').'&amp;csrf_token=([0-9a-f]+)"/', $html, $m));
        $this->assertTrue($this->container['token']->validateReusableCSRFToken($m[1]));
    }
}
