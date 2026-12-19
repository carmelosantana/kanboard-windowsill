<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Windowsill\Model\ForecastShape;
use PHPUnit\Framework\Attributes\DataProvider;

class ForecastShapeTest extends Base
{
    public static function valid(): array
    {
        return WindowsillHarness::forecast();
    }

    public function testValidPasses(): void
    {
        $this->assertTrue(ForecastShape::check(self::valid()));
    }

    public function testCounts(): void
    {
        $this->assertSame(24, ForecastShape::HOURS);
        $this->assertSame(7, ForecastShape::DAYS);
    }

    public function testBoundsAreInclusive(): void
    {
        $f = WindowsillHarness::forecast('2024-02-29', 0);
        $f['utc_offset'] = -50400;
        $f['current'] = ['temp' => -150.0, 'feels' => 150.0, 'code' => 99, 'wind' => 500.0, 'is_day' => true, 'humidity' => 100, 'uv' => 30.0];
        $f['days'][0] = ['date' => '2024-02-29', 'code' => 0, 'max' => 150.0, 'min' => -150.0, 'pop' => null, 'uv' => 0.0, 'sunrise' => '00:00', 'sunset' => '23:59'];
        $f['days'][1]['pop'] = 100;
        $f['hours'][0] = ['time' => '2024-02-29T00:00', 'temp' => -150.0, 'code' => 0, 'pop' => 100, 'is_day' => true];
        $f['aqi'] = ['scale' => 'eu', 'value' => 1000, 'pm25' => 2000.0];
        $this->assertTrue(ForecastShape::check($f));
        $f['current']['humidity'] = 0;
        $f['current']['uv'] = null;
        $f['days'][0]['sunrise'] = null;
        $f['days'][0]['sunset'] = null;
        $f['aqi'] = null;
        $this->assertTrue(ForecastShape::check($f));
        $f['aqi'] = ['scale' => 'us', 'value' => 0, 'pm25' => null];
        $this->assertTrue(ForecastShape::check($f));
    }

    public static function invalidRows(): array
    {
        $rows = [];
        $set = function (string $name, callable $mutate) use (&$rows) {
            $f = self::valid();
            $mutate($f);
            $rows[$name] = [$f];
        };
        $set('temp low', function (&$f) { $f['current']['temp'] = -150.1; });
        $set('temp high', function (&$f) { $f['current']['temp'] = 150.1; });
        $set('feels high', function (&$f) { $f['current']['feels'] = 150.1; });
        $set('max high', function (&$f) { $f['days'][0]['max'] = 150.1; });
        $set('min low', function (&$f) { $f['days'][2]['min'] = -150.1; });
        $set('wind negative', function (&$f) { $f['current']['wind'] = -0.1; });
        $set('wind high', function (&$f) { $f['current']['wind'] = 500.1; });
        $set('current code high', function (&$f) { $f['current']['code'] = 100; });
        $set('current code float', function (&$f) { $f['current']['code'] = 2.0; });
        $set('day code low', function (&$f) { $f['days'][1]['code'] = -1; });
        $set('is_day int', function (&$f) { $f['current']['is_day'] = 1; });
        $set('humidity high', function (&$f) { $f['current']['humidity'] = 101; });
        $set('humidity float', function (&$f) { $f['current']['humidity'] = 50.0; });
        $set('uv negative', function (&$f) { $f['current']['uv'] = -0.1; });
        $set('uv high', function (&$f) { $f['current']['uv'] = 30.1; });
        $set('uv int', function (&$f) { $f['current']['uv'] = 3; });
        $set('pop high', function (&$f) { $f['days'][0]['pop'] = 101; });
        $set('pop float', function (&$f) { $f['days'][0]['pop'] = 30.0; });
        $set('day uv high', function (&$f) { $f['days'][0]['uv'] = 31.0; });
        $set('sunrise format', function (&$f) { $f['days'][0]['sunrise'] = '8:12'; });
        $set('sunset impossible', function (&$f) { $f['days'][0]['sunset'] = '24:00'; });
        $set('sunrise with date', function (&$f) { $f['days'][0]['sunrise'] = '2026-12-19T08:12'; });
        $set('utc_offset high', function (&$f) { $f['utc_offset'] = 50401; });
        $set('utc_offset string', function (&$f) { $f['utc_offset'] = '3600'; });
        $set('date format', function (&$f) { $f['days'][0]['date'] = '23/11/2026'; });
        $set('date impossible', function (&$f) { $f['days'][0]['date'] = '2026-02-30'; });
        $set('temp NaN', function (&$f) { $f['current']['temp'] = NAN; });
        $set('temp string', function (&$f) { $f['current']['temp'] = '36.0'; });
        $set('six days', function (&$f) { array_pop($f['days']); });
        $set('eight days', function (&$f) { $f['days'][] = $f['days'][0]; });
        $set('days not a list', function (&$f) { $f['days'] = array_combine(range(1, 7), $f['days']); });
        $set('23 hours', function (&$f) { array_pop($f['hours']); });
        $set('25 hours', function (&$f) { $f['hours'][] = $f['hours'][0]; });
        $set('hours not a list', function (&$f) { $f['hours'] = array_combine(range(1, 24), $f['hours']); });
        $set('hour time minutes', function (&$f) { $f['hours'][0]['time'] = '2026-12-19T05:30'; });
        $set('hour time impossible', function (&$f) { $f['hours'][0]['time'] = '2026-12-19T24:00'; });
        $set('hour time bad date', function (&$f) { $f['hours'][0]['time'] = '2026-02-30T05:00'; });
        $set('hour temp high', function (&$f) { $f['hours'][3]['temp'] = 150.1; });
        $set('hour code high', function (&$f) { $f['hours'][3]['code'] = 100; });
        $set('hour pop high', function (&$f) { $f['hours'][3]['pop'] = 101; });
        $set('hour is_day int', function (&$f) { $f['hours'][3]['is_day'] = 0; });
        $set('extra key in hour', function (&$f) { $f['hours'][3]['wind'] = 1.0; });
        $set('aqi scale', function (&$f) { $f['aqi']['scale'] = 'uk'; });
        $set('aqi value high', function (&$f) { $f['aqi']['value'] = 1001; });
        $set('aqi value negative', function (&$f) { $f['aqi']['value'] = -1; });
        $set('aqi value float', function (&$f) { $f['aqi']['value'] = 73.0; });
        $set('aqi pm25 high', function (&$f) { $f['aqi']['pm25'] = 2000.1; });
        $set('aqi extra key', function (&$f) { $f['aqi']['pm10'] = 1.0; });
        $set('aqi string', function (&$f) { $f['aqi'] = 'good'; });
        $set('aqi missing', function (&$f) { unset($f['aqi']); });
        $set('extra key in current', function (&$f) { $f['current']['pressure'] = 50; });
        $set('missing key in current', function (&$f) { unset($f['current']['humidity']); });
        $set('extra key in day', function (&$f) { $f['days'][0]['snow'] = 1.0; });
        $set('missing key in day', function (&$f) { unset($f['days'][0]['sunset']); });
        $set('extra top-level key', function (&$f) { $f['extra'] = 1; });
        $set('missing hours', function (&$f) { unset($f['hours']); });
        $set('current not array', function (&$f) { $f['current'] = 'x'; });
        $set('day not array', function (&$f) { $f['days'][0] = 'x'; });
        $set('hour not array', function (&$f) { $f['hours'][0] = 'x'; });
        // Review L9: the hours and days must be a real calendar run, and a day's high not below its low.
        $set('hours all the same', function (&$f) { foreach ($f['hours'] as $i => $h) { $f['hours'][$i]['time'] = $f['hours'][0]['time']; } });
        $set('hours backwards', function (&$f) { [$f['hours'][0], $f['hours'][1]] = [$f['hours'][1], $f['hours'][0]]; });
        $set('hour skipped by 3', function (&$f) { for ($i = 10; $i < 24; $i++) { $f['hours'][$i]['time'] = gmdate('Y-m-d\\TH:00', strtotime($f['hours'][$i]['time'].':00 UTC') + 2 * 3600); } });
        $set('two clock changes', function (&$f) { $f['hours'][5]['time'] = $f['hours'][4]['time']; $f['hours'][15]['time'] = $f['hours'][14]['time']; });
        $set('days all the same', function (&$f) { foreach ($f['days'] as $i => $d) { $f['days'][$i]['date'] = $f['days'][0]['date']; } });
        $set('day skipped', function (&$f) { $f['days'][6]['date'] = gmdate('Y-m-d', strtotime($f['days'][6]['date'].' UTC') + 86400); });
        $set('day high below low', function (&$f) { $f['days'][2]['max'] = 10.0; $f['days'][2]['min'] = 11.0; });
        return $rows;
    }

    /**
     * @dataProvider invalidRows
     */
    #[DataProvider('invalidRows')]
    public function testInvalidFails(array $f): void
    {
        $this->assertFalse(ForecastShape::check($f));
    }

    // Local hours across a clock change: one hour repeated (autumn) or one skipped (spring) is a real calendar run.
    public function testOneClockChangeInTheHoursIsValid(): void
    {
        $autumn = self::valid();
        for ($i = 23; $i > 6; $i--) {
            $autumn['hours'][$i]['time'] = $autumn['hours'][$i - 1]['time'];
        }
        $this->assertTrue(ForecastShape::check($autumn), 'one hour shown twice');

        $spring = self::valid();
        for ($i = 6; $i < 24; $i++) {
            $spring['hours'][$i]['time'] = gmdate('Y-m-d\\TH:00', strtotime($spring['hours'][$i]['time'].':00 UTC') + 3600);
        }
        $this->assertTrue(ForecastShape::check($spring), 'one hour skipped');
    }

    public function testADayWithTheSameHighAndLowIsValid(): void
    {
        $f = self::valid();
        $f['days'][2]['max'] = 12.0;
        $f['days'][2]['min'] = 12.0;
        $this->assertTrue(ForecastShape::check($f));
    }
}
