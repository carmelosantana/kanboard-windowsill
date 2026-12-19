<?php

namespace Kanboard\Plugin\Windowsill\Model;

/**
 * The one validator for a normalised Forecast (v2): used after provider parsing and after cache decoding.
 * Shape: see the spec's Data section (docs/specs/2026-12-18-windowsill-forecast-design.md in the suite repo).
 */
class ForecastShape
{
    const DAYS = 7;
    const HOURS = 24;

    public static function check(array $f): bool
    {
        if (!self::hasExactKeys($f, ['utc_offset', 'current', 'hours', 'days', 'aqi'])) {
            return false;
        }
        if (!self::intIn($f['utc_offset'], -50400, 50400)) {
            return false;
        }

        $c = $f['current'];
        if (!is_array($c) || !self::hasExactKeys($c, ['temp', 'feels', 'code', 'wind', 'is_day', 'humidity', 'uv'])) {
            return false;
        }
        if (!self::temp($c['temp']) || !self::temp($c['feels']) || !self::code($c['code'])
            || !self::floatIn($c['wind'], 0, 500) || !is_bool($c['is_day'])
            || !($c['humidity'] === null || self::intIn($c['humidity'], 0, 100)) || !self::uv($c['uv'])) {
            return false;
        }

        $hours = $f['hours'];
        if (!is_array($hours) || !array_is_list($hours) || count($hours) !== self::HOURS) {
            return false;
        }
        foreach ($hours as $h) {
            if (!is_array($h) || !self::hasExactKeys($h, ['time', 'temp', 'code', 'pop', 'is_day'])
                || !self::hour($h['time']) || !self::temp($h['temp']) || !self::code($h['code'])
                || !self::pop($h['pop']) || !is_bool($h['is_day'])) {
                return false;
            }
        }
        if (!self::hourRun(array_column($hours, 'time'))) {
            return false;
        }

        $days = $f['days'];
        if (!is_array($days) || !array_is_list($days) || count($days) !== self::DAYS) {
            return false;
        }
        foreach ($days as $d) {
            if (!is_array($d) || !self::hasExactKeys($d, ['date', 'code', 'max', 'min', 'pop', 'uv', 'sunrise', 'sunset'])) {
                return false;
            }
            if (!self::date($d['date']) || !self::code($d['code']) || !self::temp($d['max']) || !self::temp($d['min'])
                || !self::pop($d['pop']) || !self::uv($d['uv'])
                || !($d['sunrise'] === null || self::clock($d['sunrise']))
                || !($d['sunset'] === null || self::clock($d['sunset'])) || $d['max'] < $d['min']) {
                return false;
            }
        }
        $dates = array_column($days, 'date');
        for ($i = 1; $i < count($dates); $i++) {
            if (strtotime($dates[$i].' 00:00 UTC') - strtotime($dates[$i - 1].' 00:00 UTC') !== 86400) {
                return false;
            }
        }

        return $f['aqi'] === null || self::aqi($f['aqi']);
    }

    /**
     * Local hours one after another. A clock change shows as one repeated hour (autumn) or one skipped hour (spring);
     * more than one irregular step is not a real run.
     */
    private static function hourRun(array $times): bool
    {
        $irregular = 0;
        for ($i = 1; $i < count($times); $i++) {
            $step = strtotime($times[$i].':00 UTC') - strtotime($times[$i - 1].':00 UTC');
            if ($step === 3600) {
                continue;
            }
            if (($step !== 0 && $step !== 7200) || ++$irregular > 1) {
                return false;
            }
        }
        return true;
    }

    private static function aqi(mixed $a): bool
    {
        return is_array($a) && self::hasExactKeys($a, ['scale', 'value', 'pm25'])
            && in_array($a['scale'], ['us', 'eu'], true)
            && self::intIn($a['value'], 0, 1000)
            && ($a['pm25'] === null || self::floatIn($a['pm25'], 0, 2000));
    }

    private static function hasExactKeys(array $a, array $keys): bool
    {
        $actual = array_keys($a);
        sort($actual);
        sort($keys);
        return $actual === $keys;
    }

    public static function intIn(mixed $v, int $min, int $max): bool
    {
        return is_int($v) && $v >= $min && $v <= $max;
    }

    public static function floatIn(mixed $v, float $min, float $max): bool
    {
        return is_float($v) && is_finite($v) && $v >= $min && $v <= $max;
    }

    public static function temp(mixed $v): bool
    {
        return self::floatIn($v, -150, 150);
    }

    private static function code(mixed $v): bool
    {
        return self::intIn($v, 0, 99);
    }

    private static function pop(mixed $v): bool
    {
        return $v === null || self::intIn($v, 0, 100);
    }

    private static function uv(mixed $v): bool
    {
        return $v === null || self::floatIn($v, 0, 30);
    }

    public static function date(mixed $v): bool
    {
        if (!is_string($v) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) !== 1) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** `HH:MM`, 00:00–23:59. */
    public static function clock(mixed $v): bool
    {
        return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $v) === 1;
    }

    /** A local hour `YYYY-MM-DDTHH:00`. */
    private static function hour(mixed $v): bool
    {
        return is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):00$/D', $v, $m) === 1 && self::date($m[1]);
    }
}
