<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/WindowsillHarness.php';

use KanboardTests\units\Base;
use Kanboard\Model\SettingModel;
use Kanboard\Plugin\Windowsill\Model\Budget;
use Kanboard\Plugin\Windowsill\Model\ForecastCache;
use Kanboard\Plugin\Windowsill\Model\OpenMeteoClient;
use Kanboard\Plugin\Windowsill\Model\ProviderException;
use Kanboard\Plugin\Windowsill\Model\Throttle;
use Kanboard\Plugin\Windowsill\Model\WeatherService;
use Kanboard\Plugin\Windowsill\Plugin;
use Psr\Log\LoggerInterface;

class WeatherServiceTest extends Base
{
    public const NOW = 1800000000;
    private const BERLIN = ['name' => 'Berlin', 'admin1' => 'Land Berlin', 'country_code' => 'DE', 'lat' => 52.52, 'lon' => 13.41];
    private const PARIS = ['name' => 'Paris', 'admin1' => 'Île-de-France', 'country_code' => 'FR', 'lat' => 48.85, 'lon' => 2.35];

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        WindowsillHarness::loadSchema($this->container);
        (new Plugin($this->container))->initialize();
        $this->userId = (int) $this->container['userModel']->create(['username' => 'weather']);
    }

    /** NOW is 2027-01-15 08:00 UTC, 09:00 in Berlin (UTC+1). */
    private static function forecast(float $temp = 10.5): array
    {
        $f = WindowsillHarness::forecast('2027-01-15', 9, 3600, $temp);
        $f['aqi'] = null;
        return $f;
    }

    /**
     * Replace the client with a mock; $calls is how many forecast() calls are expected. Air quality and the
     * archive fail unless a test sets them up (see extras()).
     */
    private function client(int $calls, ?array $result = null, bool $throws = false)
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $method = $client->expects($this->exactly($calls))->method('forecast');
        if ($throws) {
            $method->willThrowException(new ProviderException('Forecast request failed'));
        } else {
            $method->willReturn($result ?? self::forecast());
        }
        $client->method('airQuality')->willThrowException(new ProviderException('Air quality is malformed'));
        $client->method('almanacDay')->willThrowException(new ProviderException('Almanac day is malformed'));
        $this->container['windowsillClient'] = $client;
        return $client;
    }

    /**
     * A client whose forecast, air quality and archive answer, recording the order of calls in $this->calls.
     *
     * @param array<string, ?array> $years date => result (null = failure)
     */
    private function extras(?array $aqi = ['scale' => 'eu', 'value' => 41, 'pm25' => 16.7], array $years = [], ?callable $tick = null): void
    {
        $this->calls = [];
        $client = $this->createMock(OpenMeteoClient::class);
        $client->method('forecast')->willReturnCallback(function () use ($tick) {
            $this->calls[] = 'forecast';
            $tick && $tick('forecast');
            return self::forecast();
        });
        $client->method('airQuality')->willReturnCallback(function (float $lat, float $lon, string $units) use ($aqi, $tick) {
            $this->calls[] = 'aqi';
            $tick && $tick('aqi');
            if ($aqi === null) {
                throw new ProviderException('Air quality is malformed');
            }
            return $aqi;
        });
        $client->method('almanacDay')->willReturnCallback(function (float $lat, float $lon, string $date, string $units) use ($years, $tick) {
            $this->calls[] = $date;
            $tick && $tick($date);
            $r = array_key_exists($date, $years) ? $years[$date] : ['max' => 3.5, 'min' => -2.0];
            if ($r === null) {
                throw new ProviderException('Almanac day is malformed');
            }
            return $r;
        });
        $this->container['windowsillClient'] = $client;
    }

    private array $calls = [];

    private function saveBerlin(): array
    {
        return $this->container['windowsillLocation']->save($this->userId, self::BERLIN);
    }

    private function writeCache(array $location, int $fetchedAt, ?array $forecast = null): void
    {
        $ok = $this->container['windowsillCache']->write(
            $this->userId, $forecast ?? self::forecast(), $fetchedAt, ForecastCache::keyFor($location)
        );
        $this->assertTrue($ok);
    }

    private function service(): WeatherService
    {
        return $this->container['windowsillService'];
    }

    public function testContainerRegistersService(): void
    {
        $this->assertInstanceOf(WeatherService::class, $this->container['windowsillService']);
    }

    public function testUnsetWithoutLocation(): void
    {
        $this->client(0);
        foreach ([$this->service()->cached($this->userId, self::NOW), $this->service()->refresh($this->userId, self::NOW)] as $vm) {
            $this->assertSame([
                'state' => 'unset', 'location' => null, 'forecast' => null,
                'fetched_at' => null, 'aged' => false, 'now' => self::NOW, 'retry_after' => 0,
                'almanac' => null, 'art' => 'realistic',
            ], $vm);
        }
    }

    public function testFreshFromCacheWithoutNetwork(): void
    {
        $this->client(0);
        $location = $this->saveBerlin();
        $this->writeCache($location, self::NOW - 60);

        foreach ([$this->service()->cached($this->userId, self::NOW), $this->service()->refresh($this->userId, self::NOW)] as $vm) {
            $this->assertSame('fresh', $vm['state']);
            $this->assertSame($location, $vm['location']);
            $this->assertEquals(self::forecast(), $vm['forecast']);
            $this->assertSame(self::NOW - 60, $vm['fetched_at']);
            $this->assertFalse($vm['aged']);
            $this->assertSame(self::NOW, $vm['now']);
        }
    }

    public function testCachedReportsPendingWhenStale(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 1801);

        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('pending', $vm['state']);
        $this->assertEquals(self::forecast(), $vm['forecast']);
        $this->assertSame(self::NOW - 1801, $vm['fetched_at']);
        $this->assertTrue($vm['aged']);
    }

    public function testRefreshFetchesAndCaches(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->once())->method('forecast')->with(52.52, 13.41, 'metric')->willReturn(self::forecast());
        $this->container['windowsillClient'] = $client;
        $this->saveBerlin();

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state']);
        $this->assertEquals(self::forecast(), $vm['forecast']);
        $this->assertSame(self::NOW, $vm['fetched_at']);
        $this->assertFalse($vm['aged']);

        $after = $this->service()->cached($this->userId, self::NOW + 10);
        $this->assertSame('fresh', $after['state']);
        $this->assertSame(self::NOW, $after['fetched_at']);
    }

    public function testLocationChangeInvalidatesCache(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 60);
        $this->container['windowsillLocation']->save($this->userId, self::PARIS);

        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('pending', $vm['state']);
        $this->assertNull($vm['forecast']);
        $this->assertNull($vm['fetched_at']);
        $this->assertFalse($vm['aged']);
    }

    public function testFailureServesStaleThenBacksOff(): void
    {
        $this->client(2, null, true);
        $this->writeCache($this->saveBerlin(), self::NOW - 7200);

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('stale', $vm['state']);
        $this->assertEquals(self::forecast(), $vm['forecast']);
        $this->assertSame(self::NOW - 7200, $vm['fetched_at']);
        $this->assertTrue($vm['aged']);
        $this->assertSame(self::NOW, $this->container['windowsillCache']->failedAt($this->userId));

        $backedOff = $this->service()->refresh($this->userId, self::NOW + 300);
        $this->assertSame('stale', $backedOff['state']);
        $this->assertSame(self::NOW - 7200, $backedOff['fetched_at']);

        $retried = $this->service()->refresh($this->userId, self::NOW + 601);
        $this->assertSame('stale', $retried['state']);
        $this->assertSame(self::NOW + 601, $this->container['windowsillCache']->failedAt($this->userId));
    }

    public function testFailureWithOldCacheIsUnavailable(): void
    {
        $this->client(1, null, true);
        $this->writeCache($this->saveBerlin(), self::NOW - 86401);

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('unavailable', $vm['state']);
        $this->assertNull($vm['forecast']);
        $this->assertNull($vm['fetched_at']);
        $this->assertFalse($vm['aged']);
    }

    public function testCachedDuringBackoffNeverPending(): void
    {
        $this->client(0);
        $this->saveBerlin();
        $this->container['windowsillCache']->markFailed($this->userId, self::NOW - 10);

        $this->assertSame('unavailable', $this->service()->cached($this->userId, self::NOW)['state']);
    }

    public function testFutureFailureStampBeyondSkewIsIgnored(): void
    {
        $this->client(1);
        $this->saveBerlin();
        $this->container['windowsillCache']->markFailed($this->userId, self::NOW + 3600);

        $this->assertSame('fresh', $this->service()->refresh($this->userId, self::NOW)['state']);
    }

    public function testFutureFailureStampWithinSkewStillBacksOff(): void
    {
        $this->client(0);
        $this->saveBerlin();
        $this->container['windowsillCache']->markFailed($this->userId, self::NOW + 30);

        $this->assertSame('unavailable', $this->service()->refresh($this->userId, self::NOW)['state']);
    }

    public function testBoundaries(): void
    {
        $this->client(1);
        $location = $this->saveBerlin();

        $this->writeCache($location, self::NOW - (WeatherService::FRESH - 1));
        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state']);
        $this->assertFalse($vm['aged']);

        $this->writeCache($location, self::NOW - WeatherService::FRESH);
        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('pending', $vm['state']);
        $this->assertTrue($vm['aged']);

        $this->container['windowsillCache']->markFailed($this->userId, self::NOW - WeatherService::BACKOFF);
        $this->assertSame('fresh', $this->service()->refresh($this->userId, self::NOW)['state']);
        $this->assertSame(0, $this->container['windowsillCache']->failedAt($this->userId));
    }

    public function testStaleMaxBoundaryDuringBackoff(): void
    {
        $this->client(0);
        $location = $this->saveBerlin();
        $this->container['windowsillCache']->markFailed($this->userId, self::NOW - 10);

        $this->writeCache($location, self::NOW - (WeatherService::STALE_MAX - 1));
        $this->assertSame('stale', $this->service()->cached($this->userId, self::NOW)['state']);

        $this->writeCache($location, self::NOW - WeatherService::STALE_MAX);
        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('unavailable', $vm['state']);
        $this->assertNull($vm['forecast']);
    }

    public function testFutureCacheIsAMiss(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW + 3600);

        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('pending', $vm['state']);
        $this->assertNull($vm['forecast']);
    }

    public function testSmallClockSkewStillCounts(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW + 60);

        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state']);
        $this->assertFalse($vm['aged']);
    }

    public function testFailureThenLocationChangeFetchesAtOnce(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->exactly(3))->method('forecast')->willReturnOnConsecutiveCalls(
            $this->throwException(new ProviderException('Forecast request failed')),
            $this->throwException(new ProviderException('Forecast request failed')),
            self::forecast()
        );
        $this->container['windowsillClient'] = $client;
        $this->saveBerlin();

        $this->assertSame('unavailable', $this->service()->refresh($this->userId, self::NOW)['state']);

        $this->container['windowsillLocation']->save($this->userId, self::PARIS);
        $this->assertSame('unavailable', $this->service()->refresh($this->userId, self::NOW + 15)['state']);

        $this->container['windowsillLocation']->setUnits($this->userId, 'us');
        $this->assertSame('fresh', $this->service()->refresh($this->userId, self::NOW + 30)['state']);
    }

    public function testUnstorableResultBacksOff(): void
    {
        $this->client(1);
        $cache = $this->getMockBuilder(ForecastCache::class)
            ->setConstructorArgs([$this->container])
            ->onlyMethods(['write'])
            ->getMock();
        $cache->method('write')->willReturn(false);
        $this->container['windowsillCache'] = $cache;
        $this->saveBerlin();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Windowsill: could not store forecast');
        $this->container['logger'] = $logger;

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state']);
        $this->assertEquals(self::forecast(), $vm['forecast']);
        $this->assertSame(self::NOW, $vm['fetched_at']);
        $this->assertSame(self::NOW, $this->container['windowsillCache']->failedAt($this->userId));

        $after = $this->service()->cached($this->userId, self::NOW + 1);
        $this->assertContains($after['state'], ['unavailable', 'stale']);
    }

    public function testRefreshIsPendingWhileAnotherRefreshHoldsTheLease(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 7200);
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW));

        $vm = $this->service()->refresh($this->userId, self::NOW + 10);
        $this->assertSame('pending', $vm['state']);
        $this->assertSame(15, $vm['retry_after'], 'the lease has 20 s left: wait the most');
        $this->assertSame(5, $this->service()->refresh($this->userId, self::NOW + 25)['retry_after'], '5 s left');
        $this->assertSame(2, $this->service()->refresh($this->userId, self::NOW + 29)['retry_after'], 'floor of 2 s');
        $this->assertEquals(self::forecast(), $vm['forecast'], 'the usable cached forecast stays on screen');
        $this->assertSame(self::NOW - 7200, $vm['fetched_at']);
    }

    /** A throttle on which another refresh finishes just before this one gets the lease. */
    private function finishAnotherRefreshFirst(\Closure $finish): void
    {
        $this->container['windowsillThrottle'] = new class($this->container, $finish) extends Throttle {
            public function __construct(\Pimple\Container $c, private \Closure $finish) { parent::__construct($c); }
            public function claimRefresh(int $userId, int $now): ?string
            {
                ($this->finish)();
                return parent::claimRefresh($userId, $now);
            }
        };
    }

    public function testAForecastStoredWhileWaitingForTheLeaseIsNotFetchedAgain(): void
    {
        $this->client(0);
        $berlin = $this->saveBerlin();
        $this->finishAnotherRefreshFirst(fn () => $this->writeCache($berlin, self::NOW - 16));

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state']);
        $this->assertSame(self::NOW - 16, $vm['fetched_at']);
    }

    public function testAFailureRecordedWhileWaitingForTheLeaseBacksOff(): void
    {
        $this->client(0);
        $this->saveBerlin();
        $this->finishAnotherRefreshFirst(fn () => $this->container['windowsillCache']->markFailed($this->userId, self::NOW - 16));

        $this->assertSame('unavailable', $this->service()->refresh($this->userId, self::NOW)['state']);
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW), 'lease released');
    }

    public function testAPlaceChangedWhileWaitingForTheLeaseIsTheOneFetched(): void
    {
        $client = $this->client(1);
        $this->saveBerlin();
        $this->finishAnotherRefreshFirst(fn () => $this->container['windowsillLocation']->save($this->userId, self::PARIS));

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state']);
        $this->assertStringStartsWith('Paris', $vm['location']['label']);
    }

    public function testUnitToggleWithinFetchSpacingIsPending(): void
    {
        $this->client(1);
        $this->saveBerlin();
        $this->assertSame('fresh', $this->service()->refresh($this->userId, self::NOW)['state']);

        $this->container['windowsillLocation']->setUnits($this->userId, 'us');
        $vm = $this->service()->refresh($this->userId, self::NOW + 10);
        $this->assertSame('pending', $vm['state']);
        $this->assertSame(5, $vm['retry_after']);
        $this->assertNull($vm['forecast'], 'the cache is for the other units');
    }

    public function testFetchAllowedAgainAfterSpacing(): void
    {
        $this->client(2);
        $this->saveBerlin();
        $this->assertSame('fresh', $this->service()->refresh($this->userId, self::NOW)['state']);

        $this->container['windowsillLocation']->setUnits($this->userId, 'us');
        $vm = $this->service()->refresh($this->userId, self::NOW + 15);
        $this->assertSame('fresh', $vm['state']);
        $this->assertSame(0, $vm['retry_after']);
    }

    public function testRetryAfterHasAFloorOfTwoSeconds(): void
    {
        $this->client(0);
        $this->saveBerlin();
        $this->container['windowsillThrottle']->markFetch($this->userId, self::NOW - 14);

        $this->assertSame(2, $this->service()->refresh($this->userId, self::NOW)['retry_after']);
    }

    public function testLeaseIsReleasedAfterProviderFailure(): void
    {
        $this->client(1, null, true);
        $this->saveBerlin();

        $this->assertSame('unavailable', $this->service()->refresh($this->userId, self::NOW)['state']);
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW + 1));
    }

    public function testCachedNeverThrottlesOrClaims(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 1801);
        $this->container['windowsillThrottle']->markFetch($this->userId, self::NOW);

        $vm = $this->service()->cached($this->userId, self::NOW);
        $this->assertSame('pending', $vm['state']);
        $this->assertSame(0, $vm['retry_after']);
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW));
    }

    private function exhaustGlobalMinute(int $now): void
    {
        $this->assertTrue($this->container['db']->table(SettingModel::TABLE)->insert([
            'option' => 'windowsill_budget_global_m_'.intdiv($now, 60), 'value' => '300', 'changed_by' => 0, 'changed_on' => 0,
        ]));
    }

    public function testGlobalBudgetExhaustedServesStaleWithoutFetching(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 7200);
        $this->exhaustGlobalMinute(self::NOW);

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('stale', $vm['state']);
        $this->assertSame(0, $vm['retry_after']);
        $this->assertSame(0, $this->container['windowsillCache']->failedAt($this->userId), 'not marked failed');
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW), 'lease released');
    }

    public function testGlobalBudgetExhaustedWithoutCacheIsUnavailable(): void
    {
        $this->client(0);
        $this->saveBerlin();
        $this->exhaustGlobalMinute(self::NOW);

        $this->assertSame('unavailable', $this->service()->refresh($this->userId, self::NOW)['state']);
        $this->assertSame(0, $this->container['windowsillCache']->failedAt($this->userId));
    }

    /**
     * Another request fetches between our spacing check and our claim (it released its lease already):
     * the check is repeated once the lease is ours.
     */
    public function testFetchStampedBetweenCheckAndClaimIsPending(): void
    {
        $this->client(0);
        $this->saveBerlin();
        $this->container['windowsillThrottle'] = new class($this->container) extends Throttle {
            public function claimRefresh(int $userId, int $now): ?string
            {
                $this->markFetch($userId, $now);
                return parent::claimRefresh($userId, $now);
            }
        };

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('pending', $vm['state']);
        $this->assertSame(15, $vm['retry_after']);
        $this->assertSame('', (string) $this->container['db']->table(SettingModel::TABLE)
            ->eq('option', Throttle::option($this->userId, Throttle::LEASE))->findOneColumn('value'), 'lease released');
    }

    public function testUserDailyBudgetExhaustedServesStaleWithoutFetching(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 7200);
        $this->assertTrue($this->container['db']->table(SettingModel::TABLE)->insert([
            'option' => 'windowsill_budget_user_'.$this->userId.'_'.intdiv(self::NOW, 86400),
            'value' => (string) Budget::USER_DAY, 'changed_by' => 0, 'changed_on' => 0,
        ]));

        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('stale', $vm['state']);
        $this->assertSame(0, $this->container['windowsillCache']->failedAt($this->userId), 'not marked failed');
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW), 'lease released');
    }

    // --- 0.4.0: air quality, almanac, refresh coordination ---

    public function testRefreshAddsAirQualityAndAlmanacInOrder(): void
    {
        $this->extras();
        $location = $this->saveBerlin();
        $vm = $this->service()->refresh($this->userId, self::NOW);

        $this->assertSame(['forecast', 'aqi', '2026-01-15', '2017-01-15', '1977-01-15'], $this->calls, '100 years ago: no call');
        $this->assertSame('fresh', $vm['state']);
        $this->assertSame(['scale' => 'eu', 'value' => 41, 'pm25' => 16.7], $vm['forecast']['aqi']);
        $this->assertSame('2027-01-15', $vm['almanac']['date']);
        $this->assertSame(['ok', 'ok', 'ok', 'before_records'], array_column($vm['almanac']['years'], 'state'));
        $this->assertSame('realistic', $vm['art']);

        $cached = $this->service()->cached($this->userId, self::NOW + 60);
        $this->assertSame($vm['forecast'], $cached['forecast']);
        $this->assertSame($vm['almanac'], $cached['almanac']);
        $this->assertSame(ForecastCache::keyFor($location), $this->container['windowsillCache']->readAlmanac($this->userId)['key']);
    }

    public function testAirQualityFailureKeepsTheForecastWithoutBackoff(): void
    {
        $this->extras(aqi: null);
        $this->saveBerlin();
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state']);
        $this->assertNull($vm['forecast']['aqi']);
        $this->assertSame(0, $this->container['windowsillCache']->failedAt($this->userId));
        $this->assertNotNull($this->container['windowsillCache']->read($this->userId));
    }

    public function testForecastFailureFetchesNothingElse(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        $client->expects($this->once())->method('forecast')->willThrowException(new ProviderException('Forecast request failed'));
        $client->expects($this->never())->method('airQuality');
        $client->expects($this->never())->method('almanacDay');
        $this->container['windowsillClient'] = $client;
        $this->saveBerlin();
        $this->assertSame('unavailable', $this->service()->refresh($this->userId, self::NOW)['state']);
        $this->assertNull($this->container['windowsillCache']->readAlmanac($this->userId));
    }

    public function testAlmanacIsFetchedOncePerLocalDay(): void
    {
        $this->extras();
        $this->saveBerlin();
        $this->service()->refresh($this->userId, self::NOW);
        $this->assertCount(5, $this->calls);

        // 31 minutes later: the forecast is fetched again, the almanac is today's already.
        $this->service()->refresh($this->userId, self::NOW + 1860);
        $this->assertSame(['forecast', 'aqi', '2026-01-15', '2017-01-15', '1977-01-15', 'forecast', 'aqi'], $this->calls);
    }

    public function testAlmanacFromYesterdayIsHiddenAndRefetched(): void
    {
        $this->extras();
        $location = $this->saveBerlin();
        $old = WindowsillHarness::almanac('2027-01-14');
        $this->assertTrue($this->container['windowsillCache']->writeAlmanac($this->userId, $old, self::NOW - 86400, ForecastCache::keyFor($location)));
        // Fresh forecast, but the location's day has moved on: the old almanac is not shown.
        $this->writeCache($location, self::NOW - 60);
        $this->assertNull($this->service()->cached($this->userId, self::NOW)['almanac']);

        $this->writeCache($location, self::NOW - 7200);
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('2027-01-15', $vm['almanac']['date']);
    }

    public function testAlmanacFollowsTheLocationsDateNotTheServers(): void
    {
        $this->extras();
        $this->saveBerlin();
        // 23:30 UTC on the 15th is 00:30 on the 16th in Berlin.
        $now = gmmktime(23, 30, 0, 1, 15, 2027);
        $vm = $this->service()->refresh($this->userId, $now);
        $this->assertSame('2027-01-16', $vm['almanac']['date']);
        $this->assertContains('2026-01-16', $this->calls);
    }

    public function testAlmanacFromAnotherLocationIsAMiss(): void
    {
        $this->extras();
        $berlin = $this->saveBerlin();
        $this->assertTrue($this->container['windowsillCache']->writeAlmanac($this->userId, WindowsillHarness::almanac('2027-01-15'), self::NOW, ForecastCache::keyFor($berlin)));
        $paris = $this->container['windowsillLocation']->save($this->userId, self::PARIS);
        $this->writeCache($paris, self::NOW - 60);
        $this->assertNull($this->service()->cached($this->userId, self::NOW)['almanac']);
    }

    public function testMissingYearsAreRetriedAtTheNextForecastFetchKeepingGoodOnes(): void
    {
        $this->extras(years: ['2017-01-15' => null]);
        $this->saveBerlin();
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame(['ok', 'missing', 'ok', 'before_records'], array_column($vm['almanac']['years'], 'state'));
        $this->assertSame(0, $this->container['windowsillCache']->failedAt($this->userId), 'no back-off for the almanac');

        $this->extras();
        $this->service()->refresh($this->userId, self::NOW + 1860);
        $this->assertSame(['forecast', 'aqi', '2017-01-15'], $this->calls, 'only the missing year is asked again');
        $this->assertSame(['ok', 'ok', 'ok', 'before_records'],
            array_column($this->container['windowsillCache']->readAlmanac($this->userId)['almanac']['years'], 'state'));
    }

    public function testOptionalCallsStopAtTheFirstRefusedBudget(): void
    {
        $this->extras();
        $this->saveBerlin();
        // Room for exactly two calls today: the forecast and the air quality.
        $this->assertTrue($this->container['db']->table(SettingModel::TABLE)->insert([
            'option' => 'windowsill_budget_user_'.$this->userId.'_'.intdiv(self::NOW, 86400),
            'value' => (string) (Budget::USER_DAY - 2), 'changed_by' => 0, 'changed_on' => 0,
        ]));
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame(['forecast', 'aqi'], $this->calls);
        $this->assertSame(['missing', 'missing', 'missing', 'before_records'], array_column($vm['almanac']['years'], 'state'));
        $this->assertSame((string) Budget::USER_DAY, $this->container['db']->table(SettingModel::TABLE)
            ->eq('option', 'windowsill_budget_user_'.$this->userId.'_'.intdiv(self::NOW, 86400))->findOneColumn('value'));
    }

    public function testNoBudgetForAirQualityStopsTheAlmanacToo(): void
    {
        $this->extras();
        $this->saveBerlin();
        $this->assertTrue($this->container['db']->table(SettingModel::TABLE)->insert([
            'option' => 'windowsill_budget_user_'.$this->userId.'_'.intdiv(self::NOW, 86400),
            'value' => (string) (Budget::USER_DAY - 1), 'changed_by' => 0, 'changed_on' => 0,
        ]));
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame(['forecast'], $this->calls);
        $this->assertNull($vm['forecast']['aqi']);
        $this->assertSame('fresh', $vm['state']);
    }

    public function testEachCallIsChargedToItsOwnMinute(): void
    {
        // The refresh starts 2 s before a minute boundary and every call takes 1 s.
        $now = (intdiv(self::NOW, 60) + 1) * 60 - 2;
        $clock = 1000.0;
        $this->container['windowsillClock'] = $this->container->protect(function () use (&$clock) { return $clock; });
        $this->extras(tick: function () use (&$clock) { $clock += 1.0; });
        $this->saveBerlin();
        $this->service()->refresh($this->userId, $now);
        $minute = fn (int $t) => (int) $this->container['db']->table(SettingModel::TABLE)
            ->eq('option', 'windowsill_budget_global_m_'.intdiv($t, 60))->findOneColumn('value');
        $this->assertSame(2, $minute($now), 'forecast and air quality in the first minute');
        $this->assertSame(3, $minute($now + 60), 'three archive calls in the next');
    }

    public function testOptionalCallsStopAfterTheDeadline(): void
    {
        $clock = 1000.0;
        $this->container['windowsillClock'] = $this->container->protect(function () use (&$clock) { return $clock; });
        // The forecast takes 6 s, air quality 9 s: 15 s gone, no archive call may start.
        $this->extras(tick: function (string $what) use (&$clock) { $clock += ['forecast' => 6.0, 'aqi' => 9.0][$what] ?? 1.0; });
        $this->saveBerlin();
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame(['forecast', 'aqi'], $this->calls);
        $this->assertSame(['missing', 'missing', 'missing', 'before_records'], array_column($vm['almanac']['years'], 'state'));
        $this->assertNotNull($vm['forecast']['aqi']);
    }

    public function testSlowForecastSkipsAirQuality(): void
    {
        $clock = 1000.0;
        $this->container['windowsillClock'] = $this->container->protect(function () use (&$clock) { return $clock; });
        $this->extras(tick: function () use (&$clock) { $clock += 15.0; });
        $this->saveBerlin();
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame(['forecast'], $this->calls);
        $this->assertSame('fresh', $vm['state']);
    }

    public function testLeaseIsHeldUntilTheCacheIsWritten(): void
    {
        $this->extras();
        $test = $this;
        $userId = $this->userId;
        $cache = $this->getMockBuilder(ForecastCache::class)->setConstructorArgs([$this->container])->onlyMethods(['writeAlmanac'])->getMock();
        $cache->method('writeAlmanac')->willReturnCallback(function () use ($test, $userId) {
            $test->assertNull($test->container()['windowsillThrottle']->claimRefresh($userId, WeatherServiceTest::NOW + 1), 'lease still held');
            return true;
        });
        $this->container['windowsillCache'] = $cache;
        $this->saveBerlin();
        $this->service()->refresh($this->userId, self::NOW);
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW + 1), 'released after');
    }

    public function container(): \Pimple\Container
    {
        return $this->container;
    }

    public function testLeaseIsReleasedWhenSomethingThrows(): void
    {
        $this->extras();
        $cache = $this->getMockBuilder(ForecastCache::class)->setConstructorArgs([$this->container])->onlyMethods(['writeAlmanac'])->getMock();
        $cache->method('writeAlmanac')->willThrowException(new \RuntimeException('boom'));
        $this->container['windowsillCache'] = $cache;
        $this->saveBerlin();
        try {
            $this->service()->refresh($this->userId, self::NOW);
            $this->fail('no exception');
        } catch (\RuntimeException) {
        }
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW + 1));
    }

    // The forecast and almanac are published together (review M6), so an unstorable forecast stores no almanac either.
    public function testUnstorableForecastStoresNoAlmanacAndBacksOff(): void
    {
        $this->extras();
        $cache = $this->getMockBuilder(ForecastCache::class)->setConstructorArgs([$this->container])->onlyMethods(['write', 'writeAlmanac'])->getMock();
        $cache->method('write')->willReturn(false);
        $cache->expects($this->never())->method('writeAlmanac');
        $this->container['windowsillCache'] = $cache;
        $this->saveBerlin();
        $vm = $this->service()->refresh($this->userId, self::NOW);
        $this->assertSame('fresh', $vm['state'], 'what was fetched still shows once');
        $this->assertSame(self::NOW, $this->container['windowsillCache']->failedAt($this->userId));
    }

    public function testArtComesFromTheUsersSetting(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 60);
        $this->container['windowsillLocation']->setArt($this->userId, 'toon');
        $this->assertSame('toon', $this->service()->cached($this->userId, self::NOW)['art']);
        $this->container['windowsillLocation']->setArt($this->userId, 'none');
        $this->assertSame('none', $this->service()->refresh($this->userId, self::NOW)['art']);
    }

    public function testCachedNeverCallsAnyProviderMethod(): void
    {
        $client = $this->createMock(OpenMeteoClient::class);
        foreach (['forecast', 'airQuality', 'almanacDay', 'searchPlaces'] as $m) {
            $client->expects($this->never())->method($m);
        }
        $this->container['windowsillClient'] = $client;
        $this->writeCache($this->saveBerlin(), self::NOW - 7200);
        $this->assertSame('pending', $this->service()->cached($this->userId, self::NOW)['state']);
    }

    // Review M1: a location removed (or changed) while its refresh is still fetching leaves nothing behind.
    public function testRemovalDuringARefreshLeavesNoWeatherBehind(): void
    {
        $this->extras(tick: function (string $what) {
            if ($what === 'aqi') {
                $this->container['windowsillLocation']->clear($this->userId);
            }
        });
        $this->saveBerlin();

        $this->service()->refresh($this->userId, self::NOW);

        $this->assertNull($this->container['windowsillCache']->read($this->userId));
        $this->assertNull($this->container['windowsillCache']->readAlmanac($this->userId));
    }

    public function testALocationChangedDuringARefreshKeepsNoStaleRows(): void
    {
        $this->extras(tick: function (string $what) {
            if ($what === 'aqi') {
                $this->container['windowsillLocation']->save($this->userId, self::PARIS);
            }
        });
        $this->saveBerlin();

        $this->service()->refresh($this->userId, self::NOW);

        $this->assertNull($this->container['windowsillCache']->read($this->userId), 'Berlin weather is not kept for Paris');
        $this->assertNull($this->container['windowsillCache']->readAlmanac($this->userId));
    }

    // Review M4: the lease is released even when the spacing re-check after the claim throws.
    public function testLeaseIsReleasedWhenTheRecheckAfterTheClaimThrows(): void
    {
        $this->client(0);
        $this->saveBerlin();
        $this->container['windowsillThrottle'] = new class($this->container) extends Throttle {
            private int $calls = 0;
            public function fetchWaitSeconds(int $userId, int $now): int
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('database went away');
                }
                return parent::fetchWaitSeconds($userId, $now);
            }
        };

        try {
            $this->service()->refresh($this->userId, self::NOW);
            $this->fail('no exception');
        } catch (\RuntimeException) {
        }
        $this->assertSame('', (string) $this->container['db']->table(SettingModel::TABLE)
            ->eq('option', Throttle::option($this->userId, Throttle::LEASE))->findOneColumn('value'), 'lease released');
    }

    // Review M5: the 15 s deadline counts from the start of the refresh, including the time to claim the lease.
    public function testTheDeadlineCountsFromTheStartOfTheRefresh(): void
    {
        $clock = 1000.0;
        $this->container['windowsillClock'] = $this->container->protect(function () use (&$clock) { return $clock; });
        $slow = function () use (&$clock) { $clock += 10.0; }; // a slow database
        $this->container['windowsillThrottle'] = new class($this->container, $slow) extends Throttle {
            public function __construct(\Pimple\Container $c, private \Closure $slow) { parent::__construct($c); }
            public function claimRefresh(int $userId, int $now): ?string
            {
                ($this->slow)();
                return parent::claimRefresh($userId, $now);
            }
        };
        $this->extras(tick: function () use (&$clock) { $clock += 6.0; });
        $this->saveBerlin();

        $this->service()->refresh($this->userId, self::NOW);

        $this->assertSame(['forecast'], $this->calls, '16 s since the refresh began: no optional call');
    }

    // Review M5: a call is charged to the second it really starts in, not the request's second plus whole seconds.
    public function testACallJustOverAMinuteBoundaryIsChargedToTheNextMinute(): void
    {
        $now = (intdiv(self::NOW, 60) + 1) * 60 - 1; // hh:mm:59
        $clock = 2000.9;                              // 0.9 s into that second
        $this->container['windowsillClock'] = $this->container->protect(function () use (&$clock) { return $clock; });
        $this->extras(tick: function () use (&$clock) { $clock += 0.2; });
        $this->saveBerlin();

        $this->service()->refresh($this->userId, $now);

        $minute = fn (int $t) => (int) $this->container['db']->table(SettingModel::TABLE)
            ->eq('option', 'windowsill_budget_global_m_'.intdiv($t, 60))->findOneColumn('value');
        $this->assertSame(1, $minute($now), 'only the forecast starts at :59.9');
        $this->assertSame(4, $minute($now + 1), 'air quality and three archive calls start after :00');
    }

    // Review M6: nobody reads a new forecast before its almanac is ready.
    public function testTheForecastIsPublishedOnlyWithItsAlmanac(): void
    {
        $seen = [];
        $this->extras(tick: function (string $what) use (&$seen) {
            if (preg_match('/^\d{4}-/', $what)) {
                $seen[] = $this->container['windowsillCache']->read($this->userId);
            }
        });
        $this->saveBerlin();

        $vm = $this->service()->refresh($this->userId, self::NOW);

        $this->assertSame([null, null, null], $seen, 'no forecast row while the archive calls run');
        $this->assertNotNull($this->container['windowsillCache']->read($this->userId));
        $this->assertSame('fresh', $vm['state']);
    }

    // Review L7: a refresh in flight wins over fetch spacing for retry_after.
    public function testAnActiveLeaseSetsRetryAfterEvenWithinFetchSpacing(): void
    {
        $this->client(0);
        $this->writeCache($this->saveBerlin(), self::NOW - 7200);
        $this->assertNotNull($this->container['windowsillThrottle']->claimRefresh($this->userId, self::NOW));
        $this->container['windowsillThrottle']->markFetch($this->userId, self::NOW);

        $this->assertSame(15, $this->service()->refresh($this->userId, self::NOW + 10)['retry_after'], 'lease has 20 s left, spacing 5 s');
    }
}
