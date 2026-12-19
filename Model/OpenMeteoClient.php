<?php

namespace Kanboard\Plugin\Windowsill\Model;

use Pimple\Container;

/**
 * Open-Meteo forecast and geocoding, fetched server-side through `windowsillHttp`.
 * Fixed hosts; every failure is one ProviderException and one fixed warning (no coordinates, no query).
 */
class OpenMeteoClient
{
    const FORECAST_URL = 'https://api.open-meteo.com/v1/forecast';
    const GEOCODE_URL = 'https://geocoding-api.open-meteo.com/v1/search';
    const AIR_QUALITY_URL = 'https://air-quality-api.open-meteo.com/v1/air-quality';
    const ARCHIVE_URL = 'https://archive-api.open-meteo.com/v1/archive';
    const MAX_PLACES = 5;
    const MAX_NAME = 100;

    public function __construct(private Container $container)
    {
    }

    /**
     * @return array Forecast (see ForecastShape)
     * @throws ProviderException
     */
    public function forecast(float $lat, float $lon, string $units): array
    {
        $metric = $units === 'metric';
        $url = self::FORECAST_URL.'?'.self::query([
            'latitude' => number_format($lat, 2, '.', ''),
            'longitude' => number_format($lon, 2, '.', ''),
            'current' => 'temperature_2m,apparent_temperature,weather_code,wind_speed_10m,is_day,relative_humidity_2m,uv_index',
            'hourly' => 'temperature_2m,weather_code,precipitation_probability,is_day',
            'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max,uv_index_max,sunrise,sunset',
            'temperature_unit' => $metric ? 'celsius' : 'fahrenheit',
            'wind_speed_unit' => $metric ? 'kmh' : 'mph',
            'timezone' => 'auto',
            'forecast_days' => ForecastShape::DAYS,
            'forecast_hours' => ForecastShape::HOURS,
        ]);

        try {
            $forecast = self::normaliseForecast($this->fetch($url));
            if (!ForecastShape::check($forecast)) {
                throw new ProviderException('Forecast is out of bounds');
            }
            return $forecast;
        } catch (ProviderException $e) {
            $this->container['logger']->warning('Windowsill: forecast request failed');
            throw $e;
        }
    }

    /**
     * Current air quality on the units' scale: US AQI for 'us', European AQI for 'metric'.
     *
     * @return array{scale: string, value: int, pm25: ?float}
     * @throws ProviderException
     */
    public function airQuality(float $lat, float $lon, string $units): array
    {
        $url = self::AIR_QUALITY_URL.'?'.self::query([
            'latitude' => number_format($lat, 2, '.', ''),
            'longitude' => number_format($lon, 2, '.', ''),
            'current' => 'us_aqi,european_aqi,pm2_5',
            'timezone' => 'auto',
        ]);

        try {
            $current = $this->fetch($url)['current'] ?? null;
            $scale = $units === 'metric' ? 'eu' : 'us';
            $value = is_array($current) ? self::whole($current[$scale === 'eu' ? 'european_aqi' : 'us_aqi'] ?? null) : null;
            $pm25 = is_array($current) ? self::number($current['pm2_5'] ?? null) : null;
            $aqi = ['scale' => $scale, 'value' => $value, 'pm25' => $pm25];
            if (!ForecastShape::intIn($value, 0, 1000) || !($pm25 === null || ForecastShape::floatIn($pm25, 0, 2000))) {
                throw new ProviderException('Air quality is malformed');
            }
            return $aqi;
        } catch (ProviderException $e) {
            $this->container['logger']->warning('Windowsill: air quality request failed');
            throw $e;
        }
    }

    /**
     * One day's high and low from the ERA5 archive, in the units' temperature scale.
     *
     * @return array{max: float, min: float}
     * @throws \InvalidArgumentException for a date that is not YYYY-MM-DD
     * @throws ProviderException
     */
    public function almanacDay(float $lat, float $lon, string $date, string $units): array
    {
        if (!ForecastShape::date($date)) {
            throw new \InvalidArgumentException('Almanac date must be YYYY-MM-DD');
        }
        $url = self::ARCHIVE_URL.'?'.self::query([
            'latitude' => number_format($lat, 2, '.', ''),
            'longitude' => number_format($lon, 2, '.', ''),
            'start_date' => $date,
            'end_date' => $date,
            'daily' => 'temperature_2m_max,temperature_2m_min',
            'temperature_unit' => $units === 'metric' ? 'celsius' : 'fahrenheit',
            'timezone' => 'auto',
            // The archive's default blends several models; the almanac is ERA5 from 1940 on.
            'models' => 'era5',
        ]);

        try {
            $daily = $this->fetch($url)['daily'] ?? null;
            $maxes = is_array($daily) ? ($daily['temperature_2m_max'] ?? null) : null;
            $mins = is_array($daily) ? ($daily['temperature_2m_min'] ?? null) : null;
            if (($daily['time'] ?? null) !== [$date] || !is_array($maxes) || !is_array($mins)
                || !array_is_list($maxes) || !array_is_list($mins) || count($maxes) !== 1 || count($mins) !== 1) {
                throw new ProviderException('Almanac day is malformed');
            }
            $max = self::number($maxes[0]);
            $min = self::number($mins[0]);
            if (!ForecastShape::temp($max) || !ForecastShape::temp($min) || $max < $min) {
                throw new ProviderException('Almanac day is malformed');
            }
            return ['max' => $max, 'min' => $min];
        } catch (ProviderException $e) {
            $this->container['logger']->warning('Windowsill: almanac request failed');
            throw $e;
        }
    }

    /**
     * True for a place query searchPlaces() accepts: a UTF-8 string of 2 to 100 characters after trimming.
     */
    public static function isValidQuery(mixed $query): bool
    {
        // Bytes that are not UTF-8 would still count as characters below, and then go to the provider.
        if (!is_string($query) || !mb_check_encoding($query, 'UTF-8')) {
            return false;
        }
        $length = mb_strlen(trim($query), 'UTF-8');
        return $length >= 2 && $length <= self::MAX_NAME;
    }

    /**
     * @return array list of Place
     * @throws \InvalidArgumentException when the trimmed query is not 2–100 characters
     * @throws ProviderException
     */
    public function searchPlaces(string $query): array
    {
        if (!self::isValidQuery($query)) {
            throw new \InvalidArgumentException('Place query must be 2 to 100 characters');
        }
        $query = trim($query);

        $url = self::GEOCODE_URL.'?'.self::query([
            'name' => $query,
            'count' => self::MAX_PLACES,
            'language' => 'en',
            'format' => 'json',
        ]);

        try {
            return self::normalisePlaces($this->fetch($url));
        } catch (ProviderException $e) {
            $this->container['logger']->warning('Windowsill: place search failed');
            throw $e;
        }
    }

    private static function query(array $params): string
    {
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * GET and decode a JSON object; transport and decoding errors become ProviderException.
     */
    private function fetch(string $url): array
    {
        $body = $this->container['windowsillHttp']->get($url);
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ProviderException('Provider response is not JSON');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new ProviderException('Provider response is not an object');
        }
        return $data;
    }

    private static function normaliseForecast(array $data): array
    {
        $current = $data['current'] ?? null;
        if (!is_array($current) || !is_int($data['utc_offset_seconds'] ?? null)) {
            throw new ProviderException('Forecast is missing sections');
        }
        $daily = self::columns($data['daily'] ?? null, ['time', 'weather_code', 'temperature_2m_max', 'temperature_2m_min',
            'precipitation_probability_max', 'uv_index_max', 'sunrise', 'sunset'], ForecastShape::DAYS);
        $hourly = self::columns($data['hourly'] ?? null, ['time', 'temperature_2m', 'weather_code',
            'precipitation_probability', 'is_day'], ForecastShape::HOURS);

        $days = [];
        for ($i = 0; $i < ForecastShape::DAYS; $i++) {
            $date = $daily['time'][$i];
            $days[] = [
                'date' => $date,
                'code' => $daily['weather_code'][$i],
                'max' => self::number($daily['temperature_2m_max'][$i]),
                'min' => self::number($daily['temperature_2m_min'][$i]),
                'pop' => $daily['precipitation_probability_max'][$i],
                'uv' => self::number($daily['uv_index_max'][$i]),
                'sunrise' => self::sunTime($daily['sunrise'][$i], $date),
                'sunset' => self::sunTime($daily['sunset'][$i], $date),
            ];
        }

        $hours = [];
        for ($i = 0; $i < ForecastShape::HOURS; $i++) {
            $isDay = $hourly['is_day'][$i];
            if ($isDay !== 0 && $isDay !== 1) {
                throw new ProviderException('Hourly is_day is malformed');
            }
            $hours[] = [
                'time' => $hourly['time'][$i],
                'temp' => self::number($hourly['temperature_2m'][$i]),
                'code' => $hourly['weather_code'][$i],
                'pop' => $hourly['precipitation_probability'][$i],
                'is_day' => $isDay === 1,
            ];
        }

        $isDay = $current['is_day'] ?? null;
        if ($isDay !== 0 && $isDay !== 1) {
            throw new ProviderException('Forecast is_day is malformed');
        }

        return [
            'utc_offset' => $data['utc_offset_seconds'],
            'current' => [
                'temp' => self::number($current['temperature_2m'] ?? null),
                'feels' => self::number($current['apparent_temperature'] ?? null),
                'code' => $current['weather_code'] ?? null,
                'wind' => self::number($current['wind_speed_10m'] ?? null),
                'is_day' => $isDay === 1,
                'humidity' => self::whole($current['relative_humidity_2m'] ?? null),
                'uv' => self::number($current['uv_index'] ?? null),
            ],
            'hours' => $hours,
            'days' => $days,
            'aqi' => null,
        ];
    }

    /**
     * Equal-length list columns, at least $rows long; extra rows are ignored.
     */
    private static function columns(mixed $section, array $names, int $rows): array
    {
        if (!is_array($section)) {
            throw new ProviderException('Forecast is missing sections');
        }
        $length = null;
        foreach ($names as $name) {
            $values = $section[$name] ?? null;
            if (!is_array($values) || !array_is_list($values) || ($length !== null && count($values) !== $length)) {
                throw new ProviderException('Forecast columns are malformed');
            }
            $length = count($values);
        }
        if ($length < $rows) {
            throw new ProviderException('Forecast is too short');
        }
        return $section;
    }

    /**
     * `YYYY-MM-DDTHH:MM` on $date → `HH:MM`; anything else (another day, polar null) → null.
     */
    private static function sunTime(mixed $v, mixed $date): ?string
    {
        if (!is_string($v) || !is_string($date) || preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/D', $v, $m) !== 1
            || $m[1] !== $date || !ForecastShape::clock($m[2])) {
            return null;
        }
        return $m[2];
    }

    /**
     * A whole number that may arrive as `86` or `86.0`; anything else is left for ForecastShape to reject.
     */
    private static function whole(mixed $v): mixed
    {
        return is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 1e6 ? (int) $v : $v;
    }

    /**
     * JSON numbers may decode as int (e.g. `32`); strings and null are left for ForecastShape to reject.
     */
    private static function number(mixed $v): mixed
    {
        return is_int($v) ? (float) $v : $v;
    }

    private static function normalisePlaces(array $data): array
    {
        $results = $data['results'] ?? [];
        if (!is_array($results) || !array_is_list($results)) {
            throw new ProviderException('Place results are malformed');
        }

        $places = [];
        foreach ($results as $r) {
            if (count($places) === self::MAX_PLACES) {
                break;
            }
            if (!is_array($r) || !is_string($r['name'] ?? null) || trim($r['name']) === ''
                || !self::coordinate($r['latitude'] ?? null, 90) || !self::coordinate($r['longitude'] ?? null, 180)) {
                continue;
            }
            $admin1 = is_string($r['admin1'] ?? null) ? $r['admin1'] : '';
            $country = $r['country_code'] ?? null;
            $places[] = [
                'name' => mb_substr(trim($r['name']), 0, self::MAX_NAME),
                'admin1' => mb_substr($admin1, 0, self::MAX_NAME),
                'country_code' => is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : '',
                'lat' => (float) $r['latitude'],
                'lon' => (float) $r['longitude'],
            ];
        }
        return $places;
    }

    private static function coordinate(mixed $v, int $limit): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v) && abs($v) <= $limit;
    }
}
