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

    private function resolve(int $userId, int $now, bool $fetch): array
    {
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

        $wait = $this->windowsillThrottle->fetchWaitSeconds($userId, $now);
        $lease = $wait > 0 ? null : $this->windowsillThrottle->claimRefresh($userId, $now);
        if ($lease !== null) {
            // Another request may have fetched and released between the check and the claim.
            $wait = $this->windowsillThrottle->fetchWaitSeconds($userId, $now);
            if ($wait > 0) {
                $this->windowsillThrottle->releaseRefresh($userId, $lease);
                $lease = null;
            }
        } elseif ($wait === 0) {
            // Another refresh holds the lease: come back when it should be done.
            $wait = $this->windowsillThrottle->leaseWaitSeconds($userId, $now);
        }
        if ($lease === null) {
            return self::pending($location, $entry, $age, $now, max(self::RETRY_MIN, min(self::RETRY_MAX, $wait)), $extra);
        }

        try {
            return $this->fetchAll($userId, $location, $key, $entry, $age, $now, $extra);
        } finally {
            $this->windowsillThrottle->releaseRefresh($userId, $lease);
        }
    }

    /**
     * Under the caller's lease: forecast, then the optional calls, then the cache writes.
     */
    private function fetchAll(int $userId, array $location, string $key, ?array $entry, ?int $age, int $now, array $extra): array
    {
        $started = $this->clock();
        // The time a call starts at, for its budget window: the request's time plus what has passed since.
        $at = fn (): int => $now + (int) floor($this->clock() - $started);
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

        if (!$this->windowsillCache->write($userId, $forecast, $now, $key)) {
            // Back off anyway, so a result we cannot store does not mean a fetch on every page load.
            $this->windowsillCache->markFailed($userId, $now);
            $this->logger->warning('Windowsill: could not store forecast');
            return self::view('fresh', $location, $forecast, $now, $now, 0, ...$extra);
        }
        $this->windowsillCache->clearFailed($userId);

        $today = self::localDate($forecast, $now);
        $almanac = $this->almanacFor($userId, $key, $forecast, $now);
        if ($almanac === null || Almanac::hasMissing($almanac)) {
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
            $this->windowsillCache->writeAlmanac($userId, $almanac, $now, $key);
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
