<?php

namespace Kanboard\Plugin\Windowsill\Model;

/**
 * WMO weather interpretation codes (as returned by Open-Meteo) → label, plain-Unicode glyph, scene art and icon
 * slugs (spec R4), and the air-quality categories (spec R5). Slugs come only from these fixed tables.
 */
class WeatherCodes
{
    public const STYLES = ['realistic', 'toon'];

    public const SCENES = [
        'clear-day', 'clear-night', 'mainly-clear-day', 'mainly-clear-night', 'partly-cloudy-day', 'partly-cloudy-night',
        'overcast-day', 'overcast-night', 'fog-day', 'fog-night', 'rime-fog', 'drizzle-day', 'drizzle-night',
        'freezing-drizzle', 'rain-day', 'rain-night', 'rain-heavy', 'freezing-rain', 'snow-day', 'snow-night',
        'snow-heavy', 'snow-grains', 'showers-day', 'showers-night', 'showers-violent', 'snow-showers',
        'thunder-day', 'thunder-night', 'thunder-hail',
    ];

    public const UI_ICONS = ['humidity', 'wind', 'uv', 'aqi', 'sunrise', 'sunset', 'thermometer', 'umbrella'];

    /**
     * @return array{label: string, glyph: string}
     */
    public static function describe(int $code, bool $isDay = true): array
    {
        return match ($code) {
            0 => ['label' => t('Clear'), 'glyph' => $isDay ? '☀' : '☾'],
            1 => ['label' => t('Mainly clear'), 'glyph' => $isDay ? '☀' : '☾'],
            2 => ['label' => t('Partly cloudy'), 'glyph' => '⛅'],
            3 => ['label' => t('Overcast'), 'glyph' => '☁'],
            45 => ['label' => t('Fog'), 'glyph' => '🌫'],
            48 => ['label' => t('Freezing fog'), 'glyph' => '🌫'],
            51, 53, 55 => ['label' => t('Drizzle'), 'glyph' => '🌦'],
            56, 57 => ['label' => t('Freezing drizzle'), 'glyph' => '🌦'],
            61 => ['label' => t('Light rain'), 'glyph' => '🌧'],
            63 => ['label' => t('Rain'), 'glyph' => '🌧'],
            65 => ['label' => t('Heavy rain'), 'glyph' => '🌧'],
            66, 67 => ['label' => t('Freezing rain'), 'glyph' => '🌧'],
            71 => ['label' => t('Light snow'), 'glyph' => '🌨'],
            73 => ['label' => t('Snow'), 'glyph' => '🌨'],
            75 => ['label' => t('Heavy snow'), 'glyph' => '🌨'],
            77 => ['label' => t('Snow grains'), 'glyph' => '🌨'],
            85, 86 => ['label' => t('Snow showers'), 'glyph' => '🌨'],
            80, 81 => ['label' => t('Showers'), 'glyph' => '🌦'],
            82 => ['label' => t('Heavy showers'), 'glyph' => '🌦'],
            95 => ['label' => t('Thunderstorm'), 'glyph' => '⛈'],
            96, 99 => ['label' => t('Thunderstorm with hail'), 'glyph' => '⛈'],
            default => ['label' => t('Unknown'), 'glyph' => '·'],
        };
    }

    /** The scene art slug (one of SCENES) for a code; unknown codes get overcast. */
    public static function scene(int $code, bool $isDay): string
    {
        $dn = $isDay ? 'day' : 'night';
        return match ($code) {
            0 => "clear-$dn",
            1 => "mainly-clear-$dn",
            2 => "partly-cloudy-$dn",
            45 => "fog-$dn",
            48 => 'rime-fog',
            51, 53, 55 => "drizzle-$dn",
            56, 57 => 'freezing-drizzle',
            61, 63 => "rain-$dn",
            65 => 'rain-heavy',
            66, 67 => 'freezing-rain',
            71, 73 => "snow-$dn",
            75 => 'snow-heavy',
            77 => 'snow-grains',
            80, 81 => "showers-$dn",
            82 => 'showers-violent',
            85, 86 => 'snow-showers',
            95 => "thunder-$dn",
            96, 99 => 'thunder-hail',
            default => "overcast-$dn",
        };
    }

    /** The icon slug (a file in Assets/icons) for a code. */
    public static function icon(int $code, bool $isDay): string
    {
        $dn = $isDay ? 'day' : 'night';
        return match ($code) {
            0 => "clear-$dn",
            1 => "mainly-clear-$dn",
            2 => "partly-cloudy-$dn",
            3 => 'overcast',
            45 => 'fog',
            48 => 'rime-fog',
            51, 53, 55 => 'drizzle',
            56, 57 => 'freezing-drizzle',
            61, 63 => 'rain',
            65, 82 => 'rain-heavy',
            66, 67 => 'freezing-rain',
            71, 73 => 'snow',
            75 => 'snow-heavy',
            77 => 'snow-grains',
            80, 81 => "showers-$dn",
            85, 86 => 'snow-showers',
            95 => 'thunder',
            96, 99 => 'thunder-hail',
            default => 'unknown',
        };
    }

    /**
     * Air-quality category (spec R5): level 1 (best) to 6 (worst) and its label.
     *
     * @return array{level: int, label: string}
     */
    public static function aqiCategory(string $scale, int $value): array
    {
        if ($scale === 'eu') {
            $bounds = [20 => t('Good'), 40 => t('Fair'), 60 => t('Moderate'), 80 => t('Poor'), 100 => t('Very poor')];
            $worst = t('Extremely poor');
        } else {
            $bounds = [50 => t('Good'), 100 => t('Moderate'), 150 => t('Unhealthy for sensitive groups'),
                200 => t('Unhealthy'), 300 => t('Very unhealthy')];
            $worst = t('Hazardous');
        }
        $level = 1;
        foreach ($bounds as $max => $label) {
            if ($value <= $max) {
                return ['level' => $level, 'label' => $label];
            }
            $level++;
        }
        return ['level' => $level, 'label' => $worst];
    }

    /** How full the AQI ring is, as an integer percentage 0–100 (US: value/300, European: value/100). */
    public static function aqiFill(string $scale, int $value): int
    {
        $max = $scale === 'eu' ? 100 : 300;
        return (int) max(0, min(100, round($value * 100 / $max)));
    }
}
