<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Windowsill\Model\ForecastCache;
use Kanboard\Plugin\Windowsill\Plugin;

class ForecastCacheTest extends Base
{
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        WindowsillHarness::loadSchema($this->container);
        (new Plugin($this->container))->initialize();
        $this->key = ForecastCache::keyFor(['lat' => 52.52, 'lon' => 13.41, 'units' => 'us']);
    }

    private function user(string $name): int
    {
        return (int) $this->container['userModel']->create(['username' => $name]);
    }

    private function cache(): ForecastCache
    {
        return $this->container['windowsillCache'];
    }

    private function rows(): array
    {
        return $this->container['db']->table(ForecastCache::TABLE)->asc('user_id')->asc('kind')->findAll();
    }

    public function testKeyIsAnOpaqueDigestOfRoundedLocation(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $this->key);
        $this->assertSame($this->key, ForecastCache::keyFor(['lat' => 52.521, 'lon' => 13.414, 'units' => 'us']));
        $this->assertNotSame($this->key, ForecastCache::keyFor(['lat' => 52.52, 'lon' => 13.41, 'units' => 'metric']));
        $this->assertNotSame($this->key, ForecastCache::keyFor(['lat' => 52.53, 'lon' => 13.41, 'units' => 'us']));
        $this->assertStringNotContainsString('52.52', $this->key);
    }

    public function testForecastRoundTripKeepsFloats(): void
    {
        $id = $this->user('a');
        $forecast = WindowsillHarness::forecast();
        $forecast['current']['temp'] = 36.0;
        $forecast['current']['uv'] = 0.0;
        $this->assertTrue($this->cache()->write($id, $forecast, 1800000000, $this->key));
        $entry = $this->cache()->read($id);
        $this->assertSame(['fetched_at' => 1800000000, 'key' => $this->key, 'forecast' => $forecast], $entry);
        $this->assertSame(36.0, $entry['forecast']['current']['temp']);
        $row = $this->rows()[0];
        $this->assertStringNotContainsString('52.52', $row['payload'].$row['cache_key']);
    }

    public function testAlmanacRoundTrip(): void
    {
        $id = $this->user('a');
        $almanac = WindowsillHarness::almanac();
        $this->assertTrue($this->cache()->writeAlmanac($id, $almanac, 1800000000, $this->key));
        $this->assertSame(['fetched_at' => 1800000000, 'key' => $this->key, 'almanac' => $almanac], $this->cache()->readAlmanac($id));
        $this->assertNull($this->cache()->read($id), 'kinds are separate');
    }

    public function testUpsertReplacesAndKeepsOneRowPerUserAndKind(): void
    {
        $a = $this->user('a');
        $b = $this->user('b');
        $this->assertTrue($this->cache()->write($a, WindowsillHarness::forecast(), 100, $this->key));
        $this->assertTrue($this->cache()->write($a, WindowsillHarness::forecast(), 100, $this->key), 'identical rewrite');
        $this->assertTrue($this->cache()->write($a, WindowsillHarness::forecast(temp: 50.5), 200, $this->key));
        $this->assertTrue($this->cache()->writeAlmanac($a, WindowsillHarness::almanac(), 150, $this->key));
        $this->assertTrue($this->cache()->write($b, WindowsillHarness::forecast(temp: 1.5), 300, $this->key));

        $rows = $this->rows();
        $this->assertSame([[$a, 'almanac'], [$a, 'forecast'], [$b, 'forecast']],
            array_map(fn ($r) => [(int) $r['user_id'], $r['kind']], $rows));
        $this->assertSame(200, $this->cache()->read($a)['fetched_at']);
        $this->assertSame(50.5, $this->cache()->read($a)['forecast']['current']['temp']);
        $this->assertSame(1.5, $this->cache()->read($b)['forecast']['current']['temp']);
    }

    public function testInvalidInputIsNotWritten(): void
    {
        $id = $this->user('a');
        $bad = WindowsillHarness::forecast();
        unset($bad['aqi']);
        $this->assertFalse($this->cache()->write($id, $bad, 100, $this->key));
        $this->assertFalse($this->cache()->write($id, WindowsillHarness::forecast(), -1, $this->key));
        $this->assertFalse($this->cache()->write($id, WindowsillHarness::forecast(), 100, 'not-a-digest'));
        $almanac = WindowsillHarness::almanac();
        $almanac['years'][0]['state'] = 'guess';
        $this->assertFalse($this->cache()->writeAlmanac($id, $almanac, 100, $this->key));
        $this->assertSame([], $this->rows());
    }

    public function testPayloadSizeBoundary(): void
    {
        $id = $this->user('a');
        $this->assertTrue($this->cache()->store($id, 'forecast', 1, $this->key, str_repeat('x', ForecastCache::MAX_PAYLOAD)));
        $this->assertFalse($this->cache()->store($id, 'forecast', 1, $this->key, str_repeat('x', ForecastCache::MAX_PAYLOAD + 1)));
        $this->assertSame(16384, ForecastCache::MAX_PAYLOAD);
        $this->assertSame(ForecastCache::MAX_PAYLOAD, strlen($this->rows()[0]['payload']));
    }

    public static function tampered(): array
    {
        return [
            'not json' => ['{'],
            'json list' => ['[1,2]'],
            'shape failure' => ['{"utc_offset":1}'],
            'deep' => [str_repeat('[', 40).str_repeat(']', 40)],
        ];
    }

    /** @dataProvider tampered */
    #[\PHPUnit\Framework\Attributes\DataProvider('tampered')]
    public function testTamperedPayloadIsAMiss(string $payload): void
    {
        $id = $this->user('a');
        $this->assertTrue($this->cache()->store($id, 'forecast', 1, $this->key, $payload));
        $this->assertTrue($this->cache()->store($id, 'almanac', 1, $this->key, $payload));
        $this->assertNull($this->cache()->read($id));
        $this->assertNull($this->cache()->readAlmanac($id));
    }

    public function testBadStoredKeyOrTimeIsAMiss(): void
    {
        $id = $this->user('a');
        $this->assertTrue($this->cache()->write($id, WindowsillHarness::forecast(), 100, $this->key));
        $this->container['db']->table(ForecastCache::TABLE)->eq('user_id', $id)->update(['cache_key' => 'zz']);
        $this->assertNull($this->cache()->read($id));
        $this->container['db']->table(ForecastCache::TABLE)->eq('user_id', $id)->update(['cache_key' => $this->key, 'fetched_at' => -5]);
        $this->assertNull($this->cache()->read($id));
    }

    public function testLegacyMetadataCacheIsAMissAndRemovedOnWrite(): void
    {
        $id = $this->user('a');
        $legacy = '1|1800000000|52.52,13.41,us|3600|36.0,28.1,2,9.3,0|2026-11-23,71,38.6,32.7,30;2026-11-24,77,35.9,32.4,13;2026-11-25,3,35.6,30.6,0';
        $this->container['userMetadataModel']->save($id, [ForecastCache::LEGACY_KEY => $legacy]);
        $this->assertNull($this->cache()->read($id));

        $bad = WindowsillHarness::forecast();
        $bad['days'] = [];
        $this->assertFalse($this->cache()->write($id, $bad, 100, $this->key));
        $this->assertSame($legacy, $this->container['userMetadataModel']->get($id, ForecastCache::LEGACY_KEY), 'kept when the write fails');

        $this->assertTrue($this->cache()->write($id, WindowsillHarness::forecast(), 100, $this->key));
        $this->assertSame('', $this->container['userMetadataModel']->get($id, ForecastCache::LEGACY_KEY, ''));
    }

    public function testClearRemovesBothKindsForThatUserOnly(): void
    {
        $a = $this->user('a');
        $b = $this->user('b');
        $this->cache()->write($a, WindowsillHarness::forecast(), 100, $this->key);
        $this->cache()->writeAlmanac($a, WindowsillHarness::almanac(), 100, $this->key);
        $this->cache()->write($b, WindowsillHarness::forecast(), 100, $this->key);
        $this->container['userMetadataModel']->save($a, [ForecastCache::LEGACY_KEY => 'x']);
        $this->cache()->clear($a);
        $this->assertNull($this->cache()->read($a));
        $this->assertNull($this->cache()->readAlmanac($a));
        $this->assertSame('', $this->container['userMetadataModel']->get($a, ForecastCache::LEGACY_KEY, ''));
        $this->assertNotNull($this->cache()->read($b));
    }

    public function testDeletingTheUserCascades(): void
    {
        $a = $this->user('a');
        $b = $this->user('b');
        $this->cache()->write($a, WindowsillHarness::forecast(), 100, $this->key);
        $this->cache()->writeAlmanac($a, WindowsillHarness::almanac(), 100, $this->key);
        $this->cache()->write($b, WindowsillHarness::forecast(), 100, $this->key);
        $this->assertTrue($this->container['userModel']->remove($a));
        $this->assertSame([$b], array_map(fn ($r) => (int) $r['user_id'], $this->rows()));
    }

    public function testWriteForAMissingUserFails(): void
    {
        $this->assertFalse($this->cache()->write(9999, WindowsillHarness::forecast(), 100, $this->key));
    }

    public function testFailedAtRoundTrip(): void
    {
        $id = $this->user('a');
        $this->assertSame(0, $this->cache()->failedAt($id));
        $this->cache()->markFailed($id, 1800000000);
        $this->assertSame(1800000000, $this->cache()->failedAt($id));
        $this->cache()->clearFailed($id);
        $this->assertSame(0, $this->cache()->failedAt($id));
        $this->container['userMetadataModel']->save($id, [ForecastCache::FAILED_KEY => 'abc']);
        $this->assertSame(0, $this->cache()->failedAt($id));
    }
}
