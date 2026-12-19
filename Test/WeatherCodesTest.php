<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Windowsill\Model\WeatherCodes;
use PHPUnit\Framework\Attributes\DataProvider;

class WeatherCodesTest extends Base
{
    public function testClearDayAndNight(): void
    {
        $this->assertSame(['label' => 'Clear', 'glyph' => '☀'], WeatherCodes::describe(0));
        $this->assertSame(['label' => 'Clear', 'glyph' => '☀'], WeatherCodes::describe(0, true));
        $this->assertSame(['label' => 'Clear', 'glyph' => '☾'], WeatherCodes::describe(0, false));
    }

    public function testMainlyClearDayAndNight(): void
    {
        $this->assertSame(['label' => 'Mainly clear', 'glyph' => '☀'], WeatherCodes::describe(1));
        $this->assertSame(['label' => 'Mainly clear', 'glyph' => '☾'], WeatherCodes::describe(1, false));
    }

    public static function labelProvider(): array
    {
        return [
            [2, 'Partly cloudy'], [3, 'Overcast'],
            [45, 'Fog'], [48, 'Freezing fog'],
            [51, 'Drizzle'], [53, 'Drizzle'], [55, 'Drizzle'], [56, 'Freezing drizzle'], [57, 'Freezing drizzle'],
            [61, 'Light rain'], [63, 'Rain'], [65, 'Heavy rain'], [66, 'Freezing rain'], [67, 'Freezing rain'],
            [71, 'Light snow'], [73, 'Snow'], [75, 'Heavy snow'], [77, 'Snow grains'], [85, 'Snow showers'], [86, 'Snow showers'],
            [80, 'Showers'], [81, 'Showers'], [82, 'Heavy showers'],
            [95, 'Thunderstorm'], [96, 'Thunderstorm with hail'], [99, 'Thunderstorm with hail'],
        ];
    }

    /** @dataProvider labelProvider */
    #[DataProvider('labelProvider')]
    public function testLabels(int $code, string $label): void
    {
        $described = WeatherCodes::describe($code);
        $this->assertSame($label, $described['label']);
        $this->assertContains($described['glyph'], ['⛅', '☁', '🌫', '🌦', '🌧', '🌨', '⛈']);
        // Non-clear codes do not change with day/night.
        $this->assertSame($described, WeatherCodes::describe($code, false));
    }

    public function testUnknownCodes(): void
    {
        foreach ([42, -1, 4, 100, 1000] as $code) {
            $this->assertSame(['label' => 'Unknown', 'glyph' => '·'], WeatherCodes::describe($code), "code $code");
        }
    }

    public function testLabelsPassThroughTranslator(): void
    {
        $source = file_get_contents(__DIR__.'/../Model/WeatherCodes.php');
        foreach (['Clear', 'Mainly clear', 'Partly cloudy', 'Overcast', 'Fog', 'Freezing fog', 'Drizzle', 'Freezing drizzle',
            'Light rain', 'Rain', 'Heavy rain', 'Freezing rain', 'Light snow', 'Snow', 'Heavy snow', 'Snow grains',
            'Showers', 'Heavy showers', 'Snow showers', 'Thunderstorm', 'Thunderstorm with hail', 'Unknown',
            'Good', 'Moderate', 'Unhealthy for sensitive groups', 'Unhealthy', 'Very unhealthy', 'Hazardous',
            'Fair', 'Poor', 'Very poor', 'Extremely poor'] as $label) {
            $this->assertStringContainsString("t('$label')", $source);
        }
    }

    /** Spec R4: [codes, day scene, night scene, day icon, night icon]. */
    private const R4 = [
        [[0], 'clear-day', 'clear-night', 'clear-day', 'clear-night'],
        [[1], 'mainly-clear-day', 'mainly-clear-night', 'mainly-clear-day', 'mainly-clear-night'],
        [[2], 'partly-cloudy-day', 'partly-cloudy-night', 'partly-cloudy-day', 'partly-cloudy-night'],
        [[3], 'overcast-day', 'overcast-night', 'overcast', 'overcast'],
        [[45], 'fog-day', 'fog-night', 'fog', 'fog'],
        [[48], 'rime-fog', 'rime-fog', 'rime-fog', 'rime-fog'],
        [[51, 53, 55], 'drizzle-day', 'drizzle-night', 'drizzle', 'drizzle'],
        [[56, 57], 'freezing-drizzle', 'freezing-drizzle', 'freezing-drizzle', 'freezing-drizzle'],
        [[61, 63], 'rain-day', 'rain-night', 'rain', 'rain'],
        [[65], 'rain-heavy', 'rain-heavy', 'rain-heavy', 'rain-heavy'],
        [[66, 67], 'freezing-rain', 'freezing-rain', 'freezing-rain', 'freezing-rain'],
        [[71, 73], 'snow-day', 'snow-night', 'snow', 'snow'],
        [[75], 'snow-heavy', 'snow-heavy', 'snow-heavy', 'snow-heavy'],
        [[77], 'snow-grains', 'snow-grains', 'snow-grains', 'snow-grains'],
        [[80, 81], 'showers-day', 'showers-night', 'showers-day', 'showers-night'],
        [[82], 'showers-violent', 'showers-violent', 'rain-heavy', 'rain-heavy'],
        [[85, 86], 'snow-showers', 'snow-showers', 'snow-showers', 'snow-showers'],
        [[95], 'thunder-day', 'thunder-night', 'thunder', 'thunder'],
        [[96, 99], 'thunder-hail', 'thunder-hail', 'thunder-hail', 'thunder-hail'],
    ];

    public function testSceneAndIconForEveryCode(): void
    {
        $known = [];
        foreach (self::R4 as [$codes, $dayScene, $nightScene, $dayIcon, $nightIcon]) {
            foreach ($codes as $code) {
                $known[$code] = true;
                $this->assertSame($dayScene, WeatherCodes::scene($code, true), "scene $code day");
                $this->assertSame($nightScene, WeatherCodes::scene($code, false), "scene $code night");
                $this->assertSame($dayIcon, WeatherCodes::icon($code, true), "icon $code day");
                $this->assertSame($nightIcon, WeatherCodes::icon($code, false), "icon $code night");
            }
        }
        foreach (array_merge([-1, 4, 42, 100, 1000], array_diff(range(0, 99), array_keys($known))) as $code) {
            if (isset($known[$code])) {
                continue;
            }
            $this->assertSame('overcast-day', WeatherCodes::scene($code, true), "scene $code");
            $this->assertSame('overcast-night', WeatherCodes::scene($code, false), "scene $code");
            $this->assertSame('unknown', WeatherCodes::icon($code, true), "icon $code");
        }
    }

    public function testEverySlugHasItsFileAndNoArtIsOrphaned(): void
    {
        $root = __DIR__.'/../Assets';
        $this->assertCount(29, WeatherCodes::SCENES);
        foreach (WeatherCodes::STYLES as $style) {
            $files = array_map(fn ($f) => basename($f, '.webp'), glob("$root/art/$style/*.webp"));
            sort($files);
            $scenes = WeatherCodes::SCENES;
            sort($scenes);
            $this->assertSame($scenes, $files, "art/$style");
        }
        $reachable = [];
        foreach (range(-1, 100) as $code) {
            foreach ([true, false] as $isDay) {
                $this->assertContains(WeatherCodes::scene($code, $isDay), WeatherCodes::SCENES);
                $reachable[WeatherCodes::scene($code, $isDay)] = true;
                $icon = WeatherCodes::icon($code, $isDay);
                $this->assertFileExists("$root/icons/$icon.svg");
            }
        }
        $this->assertCount(29, $reachable, 'every scene is reachable from some code');
        foreach (WeatherCodes::UI_ICONS as $icon) {
            $this->assertFileExists("$root/icons/$icon.svg");
        }
    }

    public static function aqiProvider(): array
    {
        return [
            ['us', 0, 'Good'], ['us', 50, 'Good'], ['us', 51, 'Moderate'], ['us', 100, 'Moderate'],
            ['us', 101, 'Unhealthy for sensitive groups'], ['us', 150, 'Unhealthy for sensitive groups'],
            ['us', 151, 'Unhealthy'], ['us', 200, 'Unhealthy'], ['us', 201, 'Very unhealthy'], ['us', 300, 'Very unhealthy'],
            ['us', 301, 'Hazardous'], ['us', 999, 'Hazardous'],
            ['eu', 0, 'Good'], ['eu', 20, 'Good'], ['eu', 21, 'Fair'], ['eu', 40, 'Fair'], ['eu', 41, 'Moderate'],
            ['eu', 60, 'Moderate'], ['eu', 61, 'Poor'], ['eu', 80, 'Poor'], ['eu', 81, 'Very poor'], ['eu', 100, 'Very poor'],
            ['eu', 101, 'Extremely poor'],
        ];
    }

    /** @dataProvider aqiProvider */
    #[DataProvider('aqiProvider')]
    public function testAqiCategory(string $scale, int $value, string $label): void
    {
        $this->assertSame($label, WeatherCodes::aqiCategory($scale, $value)['label']);
    }

    public function testAqiLevelsAndFill(): void
    {
        $this->assertSame(1, WeatherCodes::aqiCategory('us', 10)['level']);
        $this->assertSame(6, WeatherCodes::aqiCategory('us', 400)['level']);
        $this->assertSame(6, WeatherCodes::aqiCategory('eu', 150)['level']);
        $this->assertSame(0, WeatherCodes::aqiFill('us', 0));
        $this->assertSame(50, WeatherCodes::aqiFill('us', 150));
        $this->assertSame(100, WeatherCodes::aqiFill('us', 450));
        $this->assertSame(40, WeatherCodes::aqiFill('eu', 40));
        $this->assertSame(100, WeatherCodes::aqiFill('eu', 130));
    }

    public function testArtFilesAreSizedAndListedWithProvenance(): void
    {
        $root = __DIR__.'/../Assets/art';
        $manifest = json_decode((string) file_get_contents("$root/manifest.json"), true);
        $this->assertIsArray($manifest['images'] ?? null);
        $this->assertCount(count(WeatherCodes::STYLES) * count(WeatherCodes::SCENES), $manifest['images']);
        foreach (WeatherCodes::STYLES as $style) {
            foreach (WeatherCodes::SCENES as $scene) {
                $file = "$root/$style/$scene.webp";
                $this->assertFileExists($file);
                $size = getimagesize($file);
                $this->assertSame([1200, 500], [$size[0], $size[1]], "$style/$scene");
                $entry = $manifest['images']["$style/$scene"] ?? null;
                $this->assertIsArray($entry, "$style/$scene in manifest");
                $this->assertSame(hash_file('sha256', $file), $entry['sha256'], "$style/$scene sha256");
                $this->assertIsString($entry['prompt']);
                $this->assertIsInt($entry['seed']);
            }
        }
    }
}
