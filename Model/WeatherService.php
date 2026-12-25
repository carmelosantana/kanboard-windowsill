<?php
namespace Kanboard\Plugin\Windowsill\Model;

use Kanboard\Core\Base;

/**
 * Turns the stored location, the forecast cache and the provider into the widget's view model.
 *
 * View model: ['state' => 'unset'|'fresh'|'stale'|'pending'|'unavailable', 'location' => ?Location,
 *              'forecast' => ?Forecast, 'fetched_at' => ?int, 'aged' => bool, 'now' => int, 'retry_after' => int,
 *              'almanac' => ?Almanac (only for the location's today), 'art' => 'realistic'|'toon'|'none']
 *
 * cached() never calls the provider (page render); refresh() may. refresh() answers 'pending' only when the
 * user's Throttle holds it back (another refresh in flight, or the last fetch under MIN_FETCH_INTERVAL ago),
 * and then with retry_after > 0 seconds; retry_after is 0 otherwise.
 * After a failure (or a result that could not be stored) the provider is not asked again for BACKOFF seconds.
 *
 * A refresh (spec R1) asks for the forecast, then air quality, then any almanac year not yet known for the location's
 * today. Each call takes its own budget unit at the time it starts; the optional calls stop at the first refused unit
 * and once OPTIONAL_CUTOFF seconds have passed. The refresh lease is held until the cache writes finish.
 */
class WeatherService extends Base
{
    public const FRESH = 1800;
    public const STALE_MAX = 86400;
    public const BACKOFF = 600;

    /** Clock skew tolerated, in seconds: a cache or failure stamped further ahead than this is ignored. */
    private const SKEW = 60;

    /** No optional call (air quality, almanac) starts this many seconds after the refresh began. */
    public const OPTIONAL_CUTOFF = 15;

    /** Bounds of retry_after, in seconds, when a refresh is held back. */
    private const RETRY_MIN = 2;
    private const RETRY_MAX = 15;

    public function cached(int $userId, ?int $now = null): array
    {
        return $this->resolve($userId, $now ?? time(), false);
    }

    public function refresh(int $userId, ?int $now = null): array
    {
        return $this->resolve($userId, $now ?? time(), true);
    }

    /**
     * The widget's own refresh URL (GET, reusable CSRF token): rendered on the dashboard and on a held-back refresh.
     */
    public function refreshUrl(): string
    {
        return $this->helper->url->href('WindowsillController', 'widget', [
            'plugin' => 'Windowsill',
            'csrf_token' => $this->token->getReusableCSRFToken(),
        ]);
    }

    /** @param ?float $leasedSince when the refresh that now holds the lease started, or null without a lease */
    private function resolve(int $userId, int $now, bool $fetch, ?float $leasedSince = null): array
    {
        // The refresh's own start, for the optional-call deadline and the budget clock (spec R1).
        $started = $leasedSince ?? $this->clock();
        $art = $this->windowsillLocation->art($userId);
        $location = $this->windowsillLocation->get($userId);
        if ($location === null) {
            return self::view('unset', null, null, null, $now, art: $art);
        }
        $key = ForecastCache::keyFor($location);

        $entry = $this->windowsillCache->read($userId);
        if ($entry !== null && ($entry['key'] !== $key || $entry['fetched_at'] > $now + self::SKEW)) {
            $entry = null;
        }
        $age = $entry === null ? null : $now - $entry['fetched_at'];
        $extra = ['art' => $art, 'almanac' => $entry === null ? null : $this->almanacFor($userId, $key, $entry['forecast'], $now)];

        if ($entry !== null && $age < self::FRESH) {
            return self::view('fresh', $location, $entry['forecast'], $entry['fetched_at'], $now, 0, ...$extra);
        }

        $failedAt = $this->windowsillCache->failedAt($userId);
        $inBackoff = $failedAt > 0 && $failedAt <= $now + self::SKEW && $now - $failedAt < self::BACKOFF;

        if ($inBackoff) {
            return self::fallback($location, $entry, $age, $now, $extra);
        }

        if (!$fetch) {
            return self::pending($location, $entry, $age, $now, 0, $extra);
        }
        if ($leasedSince !== null) {
            return $this->fetchAll($userId, $location, $key, $entry, $age, $now, $extra, $started);
        }

        $wait = $this->windowsillThrottle->fetchWaitSeconds($userId, $now);
        $lease = $wait > 0 ? null : $this->windowsillThrottle->claimRefresh($userId, $now);
        if ($lease === null) {
            // Held back by fetch spacing or by another refresh: a refresh in flight wins, come back when it is done.
            $wait = max($wait, $this->windowsillThrottle->leaseWaitSeconds($userId, $now));
            return self::pending($location, $entry, $age, $now, self::retryAfter($wait), $extra);
        }

        try {
            // Another request may have fetched and released between the check and the claim.
            $wait = $this->windowsillThrottle->fetchWaitSeconds($userId, $now);
            if ($wait > 0) {
                return self::pending($location, $entry, $age, $now, self::retryAfter($wait), $extra);
            }
            // Everything read above may be older than what that request stored, so decide again under the lease.
            return $this->resolve($userId, $now, true, $started);
        } finally {
            $this->windowsillThrottle->releaseRefresh($userId, $lease);
        }
    }

    private static function retryAfter(int $wait): int
    {
        return max(self::RETRY_MIN, min(self::RETRY_MAX, $wait));
    }

    /**
     * Under the caller's lease: forecast, then the optional calls, then the cache writes. The forecast and its almanac
     * are published together, so no reader sees a new forecast while its almanac is still being fetched.
     */
    private function fetchAll(int $userId, array $location, string $key, ?array $entry, ?int $age, int $now, array $extra, float $started): array
    {
        // The second a call starts in, for its budget window: $now is the second $started fell in, so add the
        // fraction of it that had passed, then the time since.
        $fraction = $started - floor($started);
        $at = fn (): int => $now + (int) floor($fraction + $this->clock() - $started);
        $inTime = fn (): bool => $this->clock() - $started < self::OPTIONAL_CUTOFF;

        if (!$this->windowsillBudget->takeProviderCall($userId, $at())) {
            // The user's daily or the server-wide provider budget is spent: not a provider failure, so no back-off stamp.
            return self::fallback($location, $entry, $age, $now, $extra);
        }

        try {
            $this->windowsillThrottle->markFetch($userId, $now);
            $forecast = $this->windowsillClient->forecast($location['lat'], $location['lon'], $location['units']);
        } catch (ProviderException) {
            $this->windowsillCache->markFailed($userId, $now);
            return self::fallback($location, $entry, $age, $now, $extra);
        }

        $budgetLeft = $inTime() && $this->windowsillBudget->takeProviderCall($userId, $at());
        if ($budgetLeft) {
            try {
                $aqi = $this->windowsillClient->airQuality($location['lat'], $location['lon'], $location['units']);
                $forecast['aqi'] = ForecastShape::check(['aqi' => $aqi] + $forecast) ? $aqi : null;
            } catch (ProviderException) {
                // Air quality is optional: the forecast stands without it and nothing backs off.
            }
        }

        $today = self::localDate($forecast, $now);
        $almanac = $this->almanacFor($userId, $key, $forecast, $now);
        $almanacChanged = $almanac === null || Almanac::hasMissing($almanac);
        if ($almanacChanged) {
            $known = [];
            foreach ($almanac['years'] ?? [] as $row) {
                if ($row['state'] === 'ok') {
                    $known[$row['ago']] = ['max' => $row['max'], 'min' => $row['min']];
                }
            }
            foreach (Almanac::dates($today) as $row) {
                if ($row['date'] === null || isset($known[$row['ago']])) {
                    continue;
                }
                $budgetLeft = $budgetLeft && $inTime() && $this->windowsillBudget->takeProviderCall($userId, $at());
                if (!$budgetLeft) {
                    break;
                }
                try {
                    $known[$row['ago']] = $this->windowsillClient->almanacDay($location['lat'], $location['lon'], $row['date'], $location['units']);
                } catch (ProviderException) {
                    // That year stays missing and is asked again at the next forecast fetch.
                }
            }
            $almanac = Almanac::fromResults($today, $known);
        }

        if (!$this->windowsillCache->write($userId, $forecast, $now, $key)) {
            // Back off anyway, so a result we cannot store does not mean a fetch on every page load.
            $this->windowsillCache->markFailed($userId, $now);
            $this->logger->warning('Windowsill: could not store forecast');
            return self::view('fresh', $location, $forecast, $now, $now, 0, $almanac, $extra['art']);
        }
        $this->windowsillCache->clearFailed($userId);
        if ($almanacChanged) {
            $this->windowsillCache->writeAlmanac($userId, $almanac, $now, $key);
        }

        // The location may have been removed or changed while we fetched. LocationStore removes the location before
        // the cache, so either it sees our rows and deletes them, or we see its change here and delete them.
        $still = $this->windowsillLocation->get($userId);
        if ($still === null || ForecastCache::keyFor($still) !== $key) {
            $this->windowsillCache->clear($userId);
            return $this->resolve($userId, $now, false);
        }

        return self::view('fresh', $location, $forecast, $now, $now, 0, $almanac, $extra['art']);
    }

    /**
     * The stored almanac when it was built for this location and the location's today, else null.
     */
    private function almanacFor(int $userId, string $key, array $forecast, int $now): ?array
    {
        $stored = $this->windowsillCache->readAlmanac($userId);
        return $stored !== null && $stored['key'] === $key && $stored['almanac']['date'] === self::localDate($forecast, $now)
            ? $stored['almanac']
            : null;
    }

    /** The location's own date: a cached forecast must never call yesterday "today". */
    public static function localDate(array $forecast, int $now): string
    {
        return gmdate('Y-m-d', $now + $forecast['utc_offset']);
    }

    private function clock(): float
    {
        return isset($this->container['windowsillClock']) ? (float) ($this->container['windowsillClock'])() : microtime(true);
    }

    /**
     * The provider is backing off or just failed: the cached forecast while it is under STALE_MAX old, else nothing.
     */
    private static function fallback(array $location, ?array $entry, ?int $age, int $now, array $extra): array
    {
        return $entry !== null && $age < self::STALE_MAX
            ? self::view('stale', $location, $entry['forecast'], $entry['fetched_at'], $now, 0, ...$extra)
            : self::view('unavailable', $location, null, null, $now, art: $extra['art']);
    }

    /**
     * Waiting for a fetch: the cached forecast while it is under STALE_MAX old, else a placeholder.
     */
    private static function pending(array $location, ?array $entry, ?int $age, int $now, int $retryAfter, array $extra): array
    {
        return $entry !== null && $age < self::STALE_MAX
            ? self::view('pending', $location, $entry['forecast'], $entry['fetched_at'], $now, $retryAfter, ...$extra)
            : self::view('pending', $location, null, null, $now, $retryAfter, art: $extra['art']);
    }

    private static function view(string $state, ?array $location, ?array $forecast, ?int $fetchedAt, int $now,
        int $retryAfter = 0, ?array $almanac = null, string $art = 'realistic'): array
    {
        return [
            'state' => $state,
            'location' => $location,
            'forecast' => $forecast,
            'fetched_at' => $fetchedAt,
            'aged' => $forecast !== null && $now - $fetchedAt >= self::FRESH,
            'now' => $now,
            'retry_after' => $retryAfter,
            'almanac' => $forecast === null ? null : $almanac,
            'art' => $art,
        ];
    }
}
