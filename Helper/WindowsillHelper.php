<?php

namespace Kanboard\Plugin\Windowsill\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\Windowsill\Model\WeatherCodes;

/**
 * Pure maths and fixed asset paths for the weather card (spec R6, R7). Every percentage is an integer 0–100, and
 * every path comes from the fixed slug tables, so templates never print provider strings into attributes.
 */
class WindowsillHelper extends Base
{
    private const ASSETS = 'plugins/Windowsill/Assets/';

    public static function percent(float $value, float $min, float $max): int
    {
        if (!is_finite($value)) {
            return 0;
        }
        if ($max <= $min) {
            return 100;
        }
        return (int) max(0, min(100, round(($value - $min) * 100 / ($max - $min))));
    }

    /**
     * Each day's bar as [from, to] percentages on the shared scale of all the days' lows and highs.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function weekScale(array $days): array
    {
        if ($days === []) {
            return [];
        }
        $lo = min(array_column($days, 'min'));
        $hi = max(array_column($days, 'max'));
        if ($hi <= $lo) {
            return array_fill(0, count($days), [0, 100]);
        }
        return array_map(fn (array $d) => [self::percent($d['min'], $lo, $hi), self::percent($d['max'], $lo, $hi)], $days);
    }

    /** Where now sits between sunrise and sunset (local minutes since midnight), or null without both. */
    public static function daylight(?string $sunrise, ?string $sunset, int $minutes): ?int
    {
        if ($sunrise === null || $sunset === null) {
            return null;
        }
        $rise = self::minutes($sunrise);
        $set = self::minutes($sunset);
        return $set > $rise ? self::percent((float) $minutes, (float) $rise, (float) $set) : null;
    }

    /** Sunrise to sunset as "7 h 42 min" ("12 h", "45 min"), or null without both or when sunset is not later. */
    public static function dayLength(?string $sunrise, ?string $sunset): ?string
    {
        if ($sunrise === null || $sunset === null) {
            return null;
        }
        $length = self::minutes($sunset) - self::minutes($sunrise);
        if ($length <= 0) {
            return null;
        }
        $hours = intdiv($length, 60);
        $minutes = $length % 60;
        return implode(' ', array_filter([
            $hours > 0 ? t('%d h', $hours) : '',
            $minutes > 0 ? t('%d min', $minutes) : '',
        ]));
    }

    /** `YYYY-MM-DDTHH:00` → "3 PM" (US units) or "15:00" (metric). */
    public static function hourLabel(string $time, string $units): string
    {
        $h = (int) substr($time, 11, 2);
        if ($units === 'metric') {
            return sprintf('%02d:00', $h);
        }
        return ($h % 12 === 0 ? 12 : $h % 12).' '.($h < 12 ? 'AM' : 'PM');
    }

    /** `HH:MM` → "3:54 PM" (US units) or "15:54" (metric). */
    public static function clockLabel(string $clock, string $units): string
    {
        if ($units === 'metric') {
            return $clock;
        }
        $h = (int) substr($clock, 0, 2);
        return ($h % 12 === 0 ? 12 : $h % 12).':'.substr($clock, 3, 2).' '.($h < 12 ? 'AM' : 'PM');
    }

    /** The hours from the location's current hour on (a cached forecast's past hours dropped). */
    public static function visibleHours(array $hours, string $localNow): array
    {
        $current = substr($localNow, 0, 13).':00';
        return array_values(array_filter($hours, fn (array $h) => $h['time'] >= $current));
    }

    public static function uvLevel(float $uv): string
    {
        return match (true) {
            $uv < 2.5 => t('Low'),
            $uv < 5.5 => t('Moderate'),
            $uv < 7.5 => t('High'),
            $uv < 10.5 => t('Very high'),
            default => t('Extreme'),
        };
    }

    public static function uvFill(float $uv): int
    {
        return self::percent($uv, 0.0, 11.0);
    }

    /** A rounded, signed difference in degrees: "+6°", "−3°", "±0°". */
    public static function signed(float $diff): string
    {
        $n = (int) round($diff);
        return match (true) {
            $n > 0 => '+'.$n.'°',
            $n < 0 => '−'.abs($n).'°',
            default => '±0°',
        };
    }

    public static function artPath(string $style, string $scene): ?string
    {
        return in_array($style, WeatherCodes::STYLES, true) && in_array($scene, WeatherCodes::SCENES, true)
            ? self::ASSETS.'art/'.$style.'/'.$scene.'.webp'
            : null;
    }

    public static function iconPath(string $icon): string
    {
        $known = preg_match('/^[a-z-]{2,32}$/D', $icon) === 1 && is_file(__DIR__.'/../Assets/icons/'.$icon.'.svg');
        return self::ASSETS.'icons/'.($known ? $icon : 'unknown').'.svg';
    }

    /** A URL for an asset path, under Kanboard's base directory. */
    public function asset(string $path): string
    {
        return $this->helper->url->dir().$path;
    }

    private static function minutes(string $clock): int
    {
        return (int) substr($clock, 0, 2) * 60 + (int) substr($clock, 3, 2);
    }
}
