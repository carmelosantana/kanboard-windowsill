<?php

/**
 * Shared test builders for Windowsill: valid v2 forecasts and almanacs, and the plugin's schema per DB_DRIVER
 * (the plugin loader runs it in production; tests that initialise the plugin directly call loadSchema()).
 */
final class WindowsillHarness
{
    /**
     * A valid v2 forecast: 24 hours from $date $hour:00 local, 7 days from $date.
     */
    public static function forecast(string $date = '2026-12-19', int $hour = 5, int $utcOffset = 3600, float $temp = 38.7): array
    {
        $base = strtotime($date.' 00:00:00 UTC');
        $hours = [];
        for ($i = 0; $i < 24; $i++) {
            $t = $base + ($hour + $i) * 3600;
            $h = (int) gmdate('G', $t);
            $hours[] = [
                'time' => gmdate('Y-m-d\TH:00', $t),
                'temp' => 30.0 + $i % 10,
                'code' => $i % 3 === 0 ? 3 : 61,
                'pop' => $i % 4 === 0 ? null : $i * 4,
                'is_day' => $h >= 8 && $h < 16,
            ];
        }
        $codes = [3, 61, 71, 0, 2, 95, 45];
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[] = [
                'date' => gmdate('Y-m-d', $base + $i * 86400),
                'code' => $codes[$i],
                'max' => 40.0 + $i,
                'min' => 30.0 - $i,
                'pop' => $i === 3 ? null : $i * 10,
                'uv' => $i === 6 ? null : 1.5,
                'sunrise' => '08:12',
                'sunset' => '15:54',
            ];
        }
        return [
            'utc_offset' => $utcOffset,
            'current' => ['temp' => $temp, 'feels' => 33.3, 'code' => 3, 'wind' => 4.7, 'is_day' => false, 'humidity' => 86, 'uv' => 0.0],
            'hours' => $hours,
            'days' => $days,
            'aqi' => ['scale' => 'us', 'value' => 73, 'pm25' => 16.7],
        ];
    }

    /** A valid almanac for $date: 1, 10 and 50 years ok, 100 years before records. */
    public static function almanac(string $date = '2026-12-19'): array
    {
        $year = (int) substr($date, 0, 4);
        $row = fn (int $ago, string $state, ?float $max, ?float $min) => [
            'ago' => $ago, 'year' => $year - $ago, 'state' => $state, 'max' => $max, 'min' => $min,
        ];
        return [
            'date' => $date,
            'years' => [
                $row(1, 'ok', 39.0, 31.5),
                $row(10, 'ok', 38.6, 34.1),
                $row(50, 'ok', 28.4, 20.0),
                $row(100, 'before_records', null, null),
            ],
        ];
    }

    /** Create the plugin's tables, as Kanboard's plugin loader would. */
    public static function loadSchema(\Pimple\Container $container): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Windowsill\Schema\version_1($container['db']->getConnection());
    }
}
