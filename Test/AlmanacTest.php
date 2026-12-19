<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Windowsill\Model\Almanac;
use PHPUnit\Framework\Attributes\DataProvider;

class AlmanacTest extends Base
{
    public function testDatesForTheFourAges(): void
    {
        $this->assertSame([
            ['ago' => 1, 'year' => 2025, 'date' => '2025-12-19'],
            ['ago' => 10, 'year' => 2016, 'date' => '2016-12-19'],
            ['ago' => 50, 'year' => 1976, 'date' => '1976-12-19'],
            ['ago' => 100, 'year' => 1926, 'date' => null],
        ], Almanac::dates('2026-12-19'));
    }

    public function testRecordsStartIn1940(): void
    {
        $this->assertSame(1940, Almanac::FIRST_YEAR);
        $dates = Almanac::dates('2040-01-01');
        $this->assertSame('1940-01-01', $dates[3]['date'], '100 years before 2040 is 1940: inside the records');
        $this->assertNull(Almanac::dates('2039-12-31')[3]['date']);
    }

    public function testLeapDayUsesTheTwentyEighthInOtherYears(): void
    {
        $this->assertSame([
            ['ago' => 1, 'year' => 2027, 'date' => '2027-02-28'],
            ['ago' => 10, 'year' => 2018, 'date' => '2018-02-28'],
            ['ago' => 50, 'year' => 1978, 'date' => '1978-02-28'],
            ['ago' => 100, 'year' => 1928, 'date' => null],
        ], Almanac::dates('2028-02-29'));
        $this->assertSame('1948-02-29', Almanac::dates('2048-02-29')[3]['date'], 'a leap year keeps the 29th');
        $this->assertSame('2029-02-28', Almanac::dates('2030-02-28')[0]['date']);
        $this->assertSame('2014-02-28', Almanac::dates('2024-02-29')[1]['date']);
    }

    public function testBadDateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Almanac::dates('2026-02-30');
    }

    public function testFromResultsBuildsStates(): void
    {
        $almanac = Almanac::fromResults('2026-12-19', [
            1 => ['max' => 39.0, 'min' => 31.5],
            10 => null,
            50 => ['max' => 28.4, 'min' => 20.0],
        ]);
        $this->assertSame(['missing', 'missing', 'missing', 'before_records'], array_column(Almanac::fromResults('2026-12-19', [
            1 => [], 10 => ['max' => 'hot', 'min' => 1.0], 50 => ['max' => 999.0, 'min' => 1.0],
        ])['years'], 'state'), 'malformed results are missing');
        $this->assertSame([
            'date' => '2026-12-19',
            'years' => [
                ['ago' => 1, 'year' => 2025, 'state' => 'ok', 'max' => 39.0, 'min' => 31.5],
                ['ago' => 10, 'year' => 2016, 'state' => 'missing', 'max' => null, 'min' => null],
                ['ago' => 50, 'year' => 1976, 'state' => 'ok', 'max' => 28.4, 'min' => 20.0],
                ['ago' => 100, 'year' => 1926, 'state' => 'before_records', 'max' => null, 'min' => null],
            ],
        ], $almanac);
        $this->assertTrue(Almanac::check($almanac));
        $this->assertTrue(Almanac::hasMissing($almanac));
        $this->assertFalse(Almanac::hasMissing(WindowsillHarness::almanac()));
    }

    public function testHarnessAlmanacIsValid(): void
    {
        $this->assertTrue(Almanac::check(WindowsillHarness::almanac()));
    }

    public static function invalid(): array
    {
        $rows = [];
        $set = function (string $name, callable $m) use (&$rows) {
            $a = WindowsillHarness::almanac();
            $m($a);
            $rows[$name] = [$a];
        };
        $set('extra key', function (&$a) { $a['x'] = 1; });
        $set('bad date', function (&$a) { $a['date'] = '2026-13-01'; });
        $set('three years', function (&$a) { array_pop($a['years']); });
        $set('ages out of order', function (&$a) { [$a['years'][0], $a['years'][1]] = [$a['years'][1], $a['years'][0]]; });
        $set('year not matching age', function (&$a) { $a['years'][0]['year'] = 2000; });
        $set('ok without values', function (&$a) { $a['years'][0]['max'] = null; });
        $set('missing with values', function (&$a) { $a['years'][3]['state'] = 'missing'; $a['years'][3]['max'] = 1.0; $a['years'][3]['min'] = 1.0; });
        $set('unknown state', function (&$a) { $a['years'][1]['state'] = 'maybe'; });
        $set('before_records after 1940', function (&$a) { $a['years'][0]['state'] = 'before_records'; $a['years'][0]['max'] = null; $a['years'][0]['min'] = null; });
        $set('temp out of range', function (&$a) { $a['years'][0]['max'] = 151.0; });
        $set('temp int', function (&$a) { $a['years'][0]['max'] = 39; });
        $set('years not list', function (&$a) { $a['years'] = array_combine(['a', 'b', 'c', 'd'], $a['years']); });
        $set('row extra key', function (&$a) { $a['years'][0]['note'] = 'x'; });
        $set('high below low', function (&$a) { $a['years'][0]['max'] = 30.0; $a['years'][0]['min'] = 31.0; });
        return $rows;
    }

    /** @dataProvider invalid */
    #[DataProvider('invalid')]
    public function testInvalidAlmanacFails(array $a): void
    {
        $this->assertFalse(Almanac::check($a));
    }

    // Review L9: a result whose high is below its low is not a reading; that year stays missing.
    public function testFromResultsTreatsAHighBelowItsLowAsMissing(): void
    {
        $a = Almanac::fromResults('2026-12-19', [1 => ['max' => 30.0, 'min' => 31.0], 10 => ['max' => 31.0, 'min' => 31.0]]);
        $this->assertSame('missing', $a['years'][0]['state']);
        $this->assertSame('ok', $a['years'][1]['state']);
        $this->assertTrue(Almanac::check($a));
    }
}
