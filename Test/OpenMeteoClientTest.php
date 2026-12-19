<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Windowsill\Model\HttpsFetcher;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Model\ProviderException;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

class OpenMeteoClientTest extends Base
{
    /** @var string[] */
    private array $urls = [];

    private static function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/fixtures/'.$name);
    }

    private static function forecastWith(callable $mutate): string
    {
        $data = json_decode(self::fixture('forecast.json'), true);
        $mutate($data);
        return json_encode($data);
    }

    /**
     * Replace the transport with a mock that records URLs and returns $body (or throws it).
     */
    private function transport(string|\Throwable $result, bool $expectCall = true): void
    {
        $http = $this->createMock(HttpsFetcher::class);
        $http->expects($expectCall ? $this->once() : $this->never())
            ->method('get')
            ->with($this->callback('is_string'))
            ->willReturnCallback(function (string $url) use ($result) {
                $this->urls[] = $url;
                if ($result instanceof \Throwable) {
                    throw $result;
                }
                return $result;
            });
        $this->container['windowsillHttp'] = $http;
    }

    private function query(string $prefix): array
    {
        $this->assertCount(1, $this->urls);
        $this->assertStringStartsWith($prefix.'?', $this->urls[0]);
        parse_str(substr($this->urls[0], strlen($prefix) + 1), $query);
        return $query;
    }

    public function testForecastUrlIsFixedHostWithExactParams(): void
    {
        $expected = [
            'latitude' => '52.52',
            'longitude' => '13.41',
            'current' => 'temperature_2m,apparent_temperature,weather_code,wind_speed_10m,is_day,relative_humidity_2m,uv_index',
            'hourly' => 'temperature_2m,weather_code,precipitation_probability,is_day',
            'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max,uv_index_max,sunrise,sunset',
            'temperature_unit' => 'fahrenheit',
            'wind_speed_unit' => 'mph',
            'timezone' => 'auto',
            'forecast_days' => '7',
            'forecast_hours' => '24',
        ];

        $this->transport(self::fixture('forecast.json'));
        (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');
        $this->assertSame($expected, $this->query(OpenMeteoClient::FORECAST_URL));

        $this->urls = [];
        $this->transport(self::fixture('forecast.json'));
        (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'metric');
        $this->assertSame(
            array_merge($expected, ['temperature_unit' => 'celsius', 'wind_speed_unit' => 'kmh']),
            $this->query(OpenMeteoClient::FORECAST_URL)
        );
    }

    public function testForecastUrlIsLocaleIndependent(): void
    {
        $previous = setlocale(LC_NUMERIC, '0');
        try {
            if (setlocale(LC_NUMERIC, 'en_DK.utf8') === false) {
                $this->markTestSkipped('en_DK.utf8 locale not installed');
            }
            if (sprintf('%.2f', 52.52) !== '52,52') {
                $this->markTestSkipped('locale does not format with a decimal comma');
            }
            $this->transport(self::fixture('forecast.json'));
            (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');
            $query = $this->query(OpenMeteoClient::FORECAST_URL);
            $this->assertSame('52.52', $query['latitude']);
            $this->assertSame('13.41', $query['longitude']);
        } finally {
            setlocale(LC_NUMERIC, $previous);
        }
    }

    public function testForecastNormalisesFixture(): void
    {
        $this->transport(self::fixture('forecast.json'));
        $f = (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');

        $this->assertSame(3600, $f['utc_offset']);
        $this->assertSame(['temp' => 38.7, 'feels' => 33.3, 'code' => 3, 'wind' => 4.7, 'is_day' => false, 'humidity' => 86, 'uv' => 0.0], $f['current']);
        $this->assertCount(7, $f['days']);
        $this->assertSame(['date' => '2026-12-19', 'code' => 61, 'max' => 45.0, 'min' => 37.6, 'pop' => 48, 'uv' => 0.9, 'sunrise' => '08:13', 'sunset' => '15:53'], $f['days'][0]);
        $this->assertSame('2026-12-25', $f['days'][6]['date']);
        $this->assertCount(24, $f['hours']);
        $this->assertSame(['time' => '2026-12-19T05:00', 'temp' => 38.7, 'code' => 3, 'pop' => 5, 'is_day' => false], $f['hours'][0]);
        $this->assertSame('2026-12-20T04:00', $f['hours'][23]['time']);
        $this->assertNull($f['aqi']);
    }

    public function testNullPrecipitationAndUvBecomeNull(): void
    {
        $this->transport(self::forecastWith(function (&$d) {
            $d['daily']['precipitation_probability_max'][1] = null;
            $d['daily']['uv_index_max'][2] = null;
            $d['hourly']['precipitation_probability'][4] = null;
            $d['current']['relative_humidity_2m'] = null;
            $d['current']['uv_index'] = null;
        }));
        $f = (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');
        $this->assertNull($f['days'][1]['pop']);
        $this->assertNull($f['days'][2]['uv']);
        $this->assertNull($f['hours'][4]['pop']);
        $this->assertNull($f['current']['humidity']);
        $this->assertNull($f['current']['uv']);
        $this->assertSame(48, $f['days'][0]['pop']);
    }

    public function testSunTimesKeepOnlyTheirOwnDay(): void
    {
        $this->transport(self::forecastWith(function (&$d) {
            $d['daily']['sunrise'][0] = null;
            $d['daily']['sunset'][1] = '2026-12-21T15:54';
            $d['daily']['sunset'][2] = 'garbage';
        }));
        $f = (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');
        $this->assertNull($f['days'][0]['sunrise']);
        $this->assertNull($f['days'][1]['sunset'], 'a sun time on another date is not this day\'s');
        $this->assertNull($f['days'][2]['sunset']);
        $this->assertNotNull($f['days'][3]['sunset']);
    }

    public function testExtraRowsAreCutToTheShape(): void
    {
        $this->transport(self::forecastWith(function (&$d) {
            foreach ($d['hourly'] as $column => $values) {
                $d['hourly'][$column][] = $values[23];
            }
        }));
        $f = (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');
        $this->assertCount(24, $f['hours']);
    }

    public function testAirQualityUsesTheUnitsScale(): void
    {
        $this->transport(self::fixture('air-quality.json'));
        $aqi = (new OpenMeteoClient($this->container))->airQuality(52.52, 13.41, 'us');
        $this->assertSame(['scale' => 'us', 'value' => 73, 'pm25' => 16.7], $aqi);
        $this->assertSame([
            'latitude' => '52.52', 'longitude' => '13.41', 'current' => 'us_aqi,european_aqi,pm2_5', 'timezone' => 'auto',
        ], $this->query(OpenMeteoClient::AIR_QUALITY_URL));
    }

    public function testAirQualityEuropeanForMetric(): void
    {
        $this->transport(self::fixture('air-quality.json'));
        $this->assertSame(['scale' => 'eu', 'value' => 41, 'pm25' => 16.7],
            (new OpenMeteoClient($this->container))->airQuality(52.52, 13.41, 'metric'));
    }

    public static function airQualityFailures(): array
    {
        $with = function (callable $m) {
            $d = json_decode(self::fixture('air-quality.json'), true);
            $m($d);
            return json_encode($d);
        };
        return [
            'transport' => [new ProviderException('Provider request failed')],
            'not json' => ['x'],
            'current missing' => [$with(function (&$d) { unset($d['current']); })],
            'value null' => [$with(function (&$d) { $d['current']['us_aqi'] = null; })],
            'value string' => [$with(function (&$d) { $d['current']['us_aqi'] = '73'; })],
            'value huge' => [$with(function (&$d) { $d['current']['us_aqi'] = 5000; })],
            'pm25 negative' => [$with(function (&$d) { $d['current']['pm2_5'] = -1; })],
        ];
    }

    /** @dataProvider airQualityFailures */
    #[DataProvider('airQualityFailures')]
    public function testAirQualityFailuresThrowAndLogOnce(string|\Throwable $result): void
    {
        $this->transport($result);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Windowsill: air quality request failed');
        $this->container['logger'] = $logger;
        $this->expectException(ProviderException::class);
        (new OpenMeteoClient($this->container))->airQuality(52.52, 13.41, 'us');
    }

    public function testAlmanacDayAsksTheArchiveForOneDateInTheUserUnit(): void
    {
        $this->transport(self::fixture('archive.json'));
        $day = (new OpenMeteoClient($this->container))->almanacDay(52.52, 13.41, '2016-12-18', 'us');
        $this->assertSame(['max' => 40.4, 'min' => 33.2], $day);
        // models=era5 (review M3): the archive's default blends IFS, ERA5 and ERA5-Land; the almanac promises ERA5.
        $this->assertSame([
            'latitude' => '52.52', 'longitude' => '13.41', 'start_date' => '2016-12-18', 'end_date' => '2016-12-18',
            'daily' => 'temperature_2m_max,temperature_2m_min', 'temperature_unit' => 'fahrenheit', 'timezone' => 'auto',
            'models' => 'era5',
        ], $this->query(OpenMeteoClient::ARCHIVE_URL));
    }

    public function testAlmanacDayMetric(): void
    {
        $this->transport(self::fixture('archive.json'));
        (new OpenMeteoClient($this->container))->almanacDay(52.52, 13.41, '2016-12-18', 'metric');
        $this->assertSame('celsius', $this->query(OpenMeteoClient::ARCHIVE_URL)['temperature_unit']);
    }

    public static function almanacFailures(): array
    {
        $with = function (callable $m) {
            $d = json_decode(self::fixture('archive.json'), true);
            $m($d);
            return json_encode($d);
        };
        return [
            'transport' => [new ProviderException('Provider request failed')],
            'not json' => ['x'],
            'another date' => [$with(function (&$d) { $d['daily']['time'][0] = '2016-12-19'; })],
            'two dates' => [$with(function (&$d) { $d['daily']['time'][] = '2016-12-19'; })],
            'max null' => [$with(function (&$d) { $d['daily']['temperature_2m_max'][0] = null; })],
            'min string' => [$with(function (&$d) { $d['daily']['temperature_2m_min'][0] = '3'; })],
            'max huge' => [$with(function (&$d) { $d['daily']['temperature_2m_max'][0] = 900; })],
            'daily missing' => [$with(function (&$d) { unset($d['daily']); })],
            // Review M2: a column that is not a list must be a provider failure, never a TypeError.
            'max a number' => [$with(function (&$d) { $d['daily']['temperature_2m_max'] = 12.0; })],
            'min a string' => [$with(function (&$d) { $d['daily']['temperature_2m_min'] = 'cold'; })],
            'time a string' => [$with(function (&$d) { $d['daily']['time'] = '2016-12-18'; })],
            // Review L9: a high below its low.
            'high below low' => [$with(function (&$d) { $d['daily']['temperature_2m_max'][0] = 20.0; })],
        ];
    }

    /** @dataProvider almanacFailures */
    #[DataProvider('almanacFailures')]
    public function testAlmanacFailuresThrowAndLogOnce(string|\Throwable $result): void
    {
        $this->transport($result);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Windowsill: almanac request failed');
        $this->container['logger'] = $logger;
        $this->expectException(ProviderException::class);
        (new OpenMeteoClient($this->container))->almanacDay(52.52, 13.41, '2016-12-18', 'us');
    }

    public function testAlmanacDayRefusesABadDateWithoutACall(): void
    {
        $this->transport('{}', false);
        $this->expectException(\InvalidArgumentException::class);
        (new OpenMeteoClient($this->container))->almanacDay(52.52, 13.41, '2016-02-30', 'us');
    }

    public static function forecastFailures(): array
    {
        $with = fn (callable $m) => self::forecastWith($m);
        return [
            'transport failure' => [new ProviderException('Provider request failed')],
            'unexpected status' => [new ProviderException('Provider returned an unexpected status')],
            'empty body' => [''],
            'not json' => ['not json'],
            'empty array' => ['[]'],
            'current missing' => [$with(function (&$d) { unset($d['current']); })],
            'daily is a string' => [$with(function (&$d) { $d['daily'] = 'x'; })],
            'temperature is a string' => [$with(function (&$d) { $d['current']['temperature_2m'] = '36'; })],
            'temperature huge' => [$with(function (&$d) { $d['current']['temperature_2m'] = 1e200; })],
            'six days' => [$with(function (&$d) {
                foreach ($d['daily'] as $column => $values) {
                    $d['daily'][$column] = array_slice($values, 0, 6);
                }
            })],
            '23 hours' => [$with(function (&$d) {
                foreach ($d['hourly'] as $column => $values) {
                    $d['hourly'][$column] = array_slice($values, 0, 23);
                }
            })],
            'ragged hourly arrays' => [$with(function (&$d) { array_pop($d['hourly']['is_day']); })],
            'hourly missing' => [$with(function (&$d) { unset($d['hourly']); })],
            'hourly time with minutes' => [$with(function (&$d) { $d['hourly']['time'][0] = '2026-12-19T05:30'; })],
            'hourly is_day 2' => [$with(function (&$d) { $d['hourly']['is_day'][0] = 2; })],
            'humidity 101' => [$with(function (&$d) { $d['current']['relative_humidity_2m'] = 101; })],
            'every daily column two long' => [$with(function (&$d) {
                foreach ($d['daily'] as $column => $values) {
                    $d['daily'][$column] = array_slice($values, 0, 2);
                }
            })],
            'ragged daily arrays' => [$with(function (&$d) { array_pop($d['daily']['temperature_2m_min']); })],
            'date format' => [$with(function (&$d) { $d['daily']['time'][0] = '19/12/2026'; })],
            'impossible date' => [$with(function (&$d) { $d['daily']['time'][0] = '2026-02-30'; })],
            'weather code string' => [$with(function (&$d) { $d['daily']['weather_code'][0] = 'x'; })],
            'is_day 2' => [$with(function (&$d) { $d['current']['is_day'] = 2; })],
            'pop 101' => [$with(function (&$d) { $d['daily']['precipitation_probability_max'][0] = 101; })],
            'utc offset missing' => [$with(function (&$d) { unset($d['utc_offset_seconds']); })],
        ];
    }

    /**
     * @dataProvider forecastFailures
     */
    #[DataProvider('forecastFailures')]
    public function testForecastFailuresThrowAndLogOnce(string|\Throwable $result): void
    {
        $this->transport($result);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Windowsill: forecast request failed');
        $this->container['logger'] = $logger;

        $this->expectException(ProviderException::class);
        (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');
    }

    public function testSearchPlacesUrlAndShape(): void
    {
        $this->transport(self::fixture('geocode.json'));
        $places = (new OpenMeteoClient($this->container))->searchPlaces('  Springfield ');

        $this->assertSame(
            ['name' => 'Springfield', 'count' => '5', 'language' => 'en', 'format' => 'json'],
            $this->query(OpenMeteoClient::GEOCODE_URL)
        );
        $this->assertNotEmpty($places);
        $this->assertLessThanOrEqual(5, count($places));
        $this->assertTrue(array_is_list($places));
        $this->assertSame(
            ['name' => 'Springfield', 'admin1' => 'Missouri', 'country_code' => 'US', 'lat' => 37.21533, 'lon' => -93.29824],
            $places[0]
        );
    }

    public function testSearchSkipsInvalidResults(): void
    {
        $ok = ['name' => 'Keep', 'latitude' => 10.5, 'longitude' => 20, 'country_code' => 'DE', 'admin1' => 'Bayern'];
        $long = str_repeat('ü', 120);
        $body = json_encode(['results' => [
            array_diff_key($ok, ['latitude' => 1]),
            array_merge($ok, ['latitude' => 91]),
            array_merge($ok, ['name' => '']),
            array_merge($ok, ['name' => ['x']]),
            array_diff_key($ok, ['admin1' => 1]),
            array_merge($ok, ['name' => $long, 'admin1' => $long]),
            array_merge($ok, ['country_code' => 'de']),
            array_merge($ok, ['country_code' => 'DEU']),
        ]]);
        $this->transport($body);
        $places = (new OpenMeteoClient($this->container))->searchPlaces('Keep');

        $this->assertSame([
            ['name' => 'Keep', 'admin1' => '', 'country_code' => 'DE', 'lat' => 10.5, 'lon' => 20.0],
            ['name' => str_repeat('ü', 100), 'admin1' => str_repeat('ü', 100), 'country_code' => 'DE', 'lat' => 10.5, 'lon' => 20.0],
            ['name' => 'Keep', 'admin1' => 'Bayern', 'country_code' => '', 'lat' => 10.5, 'lon' => 20.0],
            ['name' => 'Keep', 'admin1' => 'Bayern', 'country_code' => '', 'lat' => 10.5, 'lon' => 20.0],
        ], $places);
    }

    public function testSearchNoResults(): void
    {
        $this->transport(self::fixture('geocode-empty.json'));
        $this->assertSame([], (new OpenMeteoClient($this->container))->searchPlaces('Nowhereville'));
    }

    public static function badQueries(): array
    {
        return [
            'empty' => [''],
            'one char' => ['a'],
            'one char padded' => ['   a  '],
            'too long' => [str_repeat('a', 101)],
        ];
    }

    /**
     * @dataProvider badQueries
     */
    #[DataProvider('badQueries')]
    public function testSearchRejectsBadQuery(string $query): void
    {
        $this->transport('', false);
        $this->expectException(\InvalidArgumentException::class);
        (new OpenMeteoClient($this->container))->searchPlaces($query);
    }

    public static function acceptedQueries(): array
    {
        return [
            'two chars' => ['ab'],
            'hundred chars' => [str_repeat('a', 100)],
            'hundred multibyte chars' => [str_repeat('ü', 100)],
        ];
    }

    /**
     * @dataProvider acceptedQueries
     */
    #[DataProvider('acceptedQueries')]
    public function testSearchAcceptsBoundaryQueries(string $query): void
    {
        $this->transport(self::fixture('geocode-empty.json'));
        $this->assertSame([], (new OpenMeteoClient($this->container))->searchPlaces($query));
        $this->assertSame($query, $this->query(OpenMeteoClient::GEOCODE_URL)['name']);
    }

    public function testTransportErrorIsNotChained(): void
    {
        $this->transport(new ProviderException('Provider request failed'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $this->container['logger'] = $logger;
        try {
            (new OpenMeteoClient($this->container))->forecast(52.52, 13.41, 'us');
            $this->fail('expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('52', $e->getMessage());
        }
    }

    public static function searchFailures(): array
    {
        return [
            'transport failure' => [new ProviderException('Provider request failed')],
            'not json' => ['not json'],
            'results not a list' => ['{"results":"x"}'],
        ];
    }

    /**
     * @dataProvider searchFailures
     */
    #[DataProvider('searchFailures')]
    public function testSearchFailuresThrowAndLogOnce(string|\Throwable $result): void
    {
        $this->transport($result);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Windowsill: place search failed');
        $this->container['logger'] = $logger;

        $this->expectException(ProviderException::class);
        (new OpenMeteoClient($this->container))->searchPlaces('Springfield');
    }
}
