<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Windowsill\Helper\WindowsillHelper as H;
use PHPUnit\Framework\Attributes\DataProvider;

class WindowsillHelperTest extends Base
{
    public function testPercentClampsAndRounds(): void
    {
        $this->assertSame(50, H::percent(5.0, 0.0, 10.0));
        $this->assertSame(0, H::percent(-3.0, 0.0, 10.0));
        $this->assertSame(100, H::percent(12.0, 0.0, 10.0));
        $this->assertSame(33, H::percent(1.0, 0.0, 3.0));
        $this->assertSame(100, H::percent(5.0, 5.0, 5.0), 'zero span is full');
        $this->assertSame(0, H::percent(NAN, 0.0, 10.0));
    }

    public function testWeekScaleSharesOneSpan(): void
    {
        $days = [
            ['min' => 30.0, 'max' => 40.0],
            ['min' => 20.0, 'max' => 50.0],
            ['min' => 35.0, 'max' => 45.0],
        ];
        $this->assertSame([[33, 67], [0, 100], [50, 83]], H::weekScale($days));
        $this->assertSame([[0, 100], [0, 100]], H::weekScale([['min' => 5.0, 'max' => 5.0], ['min' => 5.0, 'max' => 5.0]]));
        $this->assertSame([], H::weekScale([]));
    }

    public function testDaylight(): void
    {
        $this->assertSame(0, H::daylight('08:00', '16:00', 7 * 60));
        $this->assertSame(50, H::daylight('08:00', '16:00', 12 * 60));
        $this->assertSame(100, H::daylight('08:00', '16:00', 17 * 60));
        $this->assertNull(H::daylight(null, '16:00', 600));
        $this->assertNull(H::daylight('08:00', null, 600));
        $this->assertNull(H::daylight('16:00', '08:00', 600), 'a sunset before sunrise is not drawn');
    }

    public static function hours(): array
    {
        return [
            ['2026-12-19T00:00', 'us', '12 AM'], ['2026-12-19T05:00', 'us', '5 AM'], ['2026-12-19T12:00', 'us', '12 PM'],
            ['2026-12-19T15:00', 'us', '3 PM'], ['2026-12-19T00:00', 'metric', '00:00'], ['2026-12-19T15:00', 'metric', '15:00'],
        ];
    }

    public static function clocks(): array
    {
        return [
            ['08:12', 'us', '8:12 AM'], ['15:54', 'us', '3:54 PM'], ['00:05', 'us', '12:05 AM'], ['12:00', 'us', '12:00 PM'],
            ['08:12', 'metric', '08:12'], ['15:54', 'metric', '15:54'],
        ];
    }

    // Review L10: sunrise and sunset follow the units' clock too (F8).
    /** @dataProvider clocks */
    #[DataProvider('clocks')]
    public function testClockLabel(string $clock, string $units, string $label): void
    {
        $this->assertSame($label, H::clockLabel($clock, $units));
    }

    /** @dataProvider hours */
    #[DataProvider('hours')]
    public function testHourLabel(string $time, string $units, string $label): void
    {
        $this->assertSame($label, H::hourLabel($time, $units));
    }

    public function testUvLevels(): void
    {
        $this->assertSame('Low', H::uvLevel(0.0));
        $this->assertSame('Low', H::uvLevel(2.4));
        $this->assertSame('Moderate', H::uvLevel(2.5));
        $this->assertSame('Moderate', H::uvLevel(5.4));
        $this->assertSame('High', H::uvLevel(6.0));
        $this->assertSame('Very high', H::uvLevel(8.0));
        $this->assertSame('Extreme', H::uvLevel(11.0));
        $this->assertSame(100, H::uvFill(14.0));
        $this->assertSame(45, H::uvFill(5.0));
    }

    public function testSignedDifference(): void
    {
        $this->assertSame('+6°', H::signed(45.0 - 38.6));
        $this->assertSame('−3°', H::signed(-3.4));
        $this->assertSame('±0°', H::signed(0.4));
        $this->assertSame('±0°', H::signed(-0.4));
    }

    public function testVisibleHoursStartAtTheLocationsCurrentHour(): void
    {
        $hours = [];
        for ($h = 5; $h < 29; $h++) {
            $hours[] = ['time' => sprintf('2026-12-%02dT%02d:00', 19 + intdiv($h, 24), $h % 24)];
        }
        // 07:40 at the location: 05:00 and 06:00 are past.
        $visible = H::visibleHours($hours, '2026-12-19T07:40');
        $this->assertSame('2026-12-19T07:00', $visible[0]['time']);
        $this->assertCount(22, $visible);
        $this->assertSame($hours, H::visibleHours($hours, '2026-12-19T04:59'));
        $this->assertSame([], H::visibleHours($hours, '2026-12-21T00:00'));
    }

    public function testAssetPathsComeOnlyFromTheTables(): void
    {
        $this->assertSame('plugins/Windowsill/Assets/art/toon/rain-night.webp', H::artPath('toon', 'rain-night'));
        $this->assertNull(H::artPath('none', 'rain-night'));
        $this->assertNull(H::artPath('toon', '../x'));
        $this->assertNull(H::artPath('../x', 'rain-night'));
        $this->assertSame('plugins/Windowsill/Assets/icons/humidity.svg', H::iconPath('humidity'));
        $this->assertSame('plugins/Windowsill/Assets/icons/unknown.svg', H::iconPath('../../x'));
    }

    public static function dayLengths(): array
    {
        return [
            'short winter day' => ['08:12', '15:54', '7 h 42 min'],
            'whole hours' => ['06:00', '18:00', '12 h'],
            'under an hour' => ['11:40', '12:25', '45 min'],
            'no sunrise' => [null, '15:54', null],
            'no sunset' => ['08:12', null, null],
            'sunset not after sunrise' => ['15:54', '08:12', null],
            'same minute' => ['12:00', '12:00', null],
        ];
    }

    /**
     * @dataProvider dayLengths
     */
    #[DataProvider('dayLengths')]
    public function testDayLength(?string $sunrise, ?string $sunset, ?string $expected): void
    {
        $this->assertSame($expected, H::dayLength($sunrise, $sunset));
    }
}
