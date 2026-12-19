<?php
namespace Kanboard\Plugin\Windowsill\Model;

use Kanboard\Core\Base;

/**
 * Per-user forecast and almanac cache in the `windowsill_cache` table (one row per user and kind, JSON payload),
 * plus the last provider failure time in user metadata.
 *
 * The cache key is an opaque SHA-256 of the rounded location and units, so no coordinates are stored in the row.
 * Anything that does not decode, or decodes to a shape that fails its validator, is a miss (null).
 * 0.3 kept a 255-character forecast in user metadata (LEGACY_KEY): it is never read, and is removed by the next
 * successful forecast write and by clear().
 */
class ForecastCache extends Base
{
    public const TABLE = 'windowsill_cache';
    public const MAX_PAYLOAD = 16384;
    public const KINDS = ['forecast', 'almanac'];

    public const LEGACY_KEY = 'windowsill_cache';
    public const FAILED_KEY = 'windowsill_failed_at';

    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public static function keyFor(array $location): string
    {
        return hash('sha256', sprintf('%.2F,%.2F,%s', $location['lat'], $location['lon'], $location['units']));
    }

    /**
     * @return array{fetched_at: int, key: string, forecast: array}|null
     */
    public function read(int $userId): ?array
    {
        $row = $this->load($userId, 'forecast');
        return $row !== null && ForecastShape::check($row['data'])
            ? ['fetched_at' => $row['fetched_at'], 'key' => $row['key'], 'forecast' => $row['data']]
            : null;
    }

    public function write(int $userId, array $forecast, int $fetchedAt, string $key): bool
    {
        if (!ForecastShape::check($forecast) || !$this->put($userId, 'forecast', $fetchedAt, $key, $forecast)) {
            return false;
        }
        $this->userMetadataModel->remove($userId, self::LEGACY_KEY);
        return true;
    }

    /**
     * @return array{fetched_at: int, key: string, almanac: array}|null
     */
    public function readAlmanac(int $userId): ?array
    {
        $row = $this->load($userId, 'almanac');
        return $row !== null && Almanac::check($row['data'])
            ? ['fetched_at' => $row['fetched_at'], 'key' => $row['key'], 'almanac' => $row['data']]
            : null;
    }

    public function writeAlmanac(int $userId, array $almanac, int $fetchedAt, string $key): bool
    {
        return Almanac::check($almanac) && $this->put($userId, 'almanac', $fetchedAt, $key, $almanac);
    }

    public function clear(int $userId): void
    {
        $this->db->table(self::TABLE)->eq('user_id', $userId)->remove();
        $this->userMetadataModel->remove($userId, self::LEGACY_KEY);
    }

    /**
     * Upsert one raw row (validated input only; public for the size-boundary test). One statement per driver, so a
     * racing writer replaces rather than duplicates.
     */
    public function store(int $userId, string $kind, int $fetchedAt, string $key, string $payload): bool
    {
        if (!in_array($kind, self::KINDS, true) || $fetchedAt < 0 || !self::validKey($key)
            || strlen($payload) > self::MAX_PAYLOAD) {
            return false;
        }
        $sql = match (DB_DRIVER) {
            'mysql' => 'INSERT INTO '.self::TABLE.' (user_id, kind, cache_key, fetched_at, payload) VALUES (?, ?, ?, ?, ?)'
                .' ON DUPLICATE KEY UPDATE cache_key = VALUES(cache_key), fetched_at = VALUES(fetched_at), payload = VALUES(payload)',
            default => 'INSERT INTO '.self::TABLE.' (user_id, kind, cache_key, fetched_at, payload) VALUES (?, ?, ?, ?, ?)'
                .' ON CONFLICT (user_id, kind) DO UPDATE SET cache_key = excluded.cache_key,'
                .' fetched_at = excluded.fetched_at, payload = excluded.payload',
        };
        try {
            return $this->db->execute($sql, [$userId, $kind, $key, $fetchedAt, $payload]) !== false;
        } catch (\PicoDb\SQLException) {
            return false;
        }
    }

    public function failedAt(int $userId): int
    {
        $raw = $this->userMetadataModel->get($userId, self::FAILED_KEY, '');
        return is_string($raw) && preg_match('/^\d{1,10}$/D', $raw) ? (int) $raw : 0;
    }

    public function markFailed(int $userId, int $at): void
    {
        $this->userMetadataModel->save($userId, [self::FAILED_KEY => (string) $at]);
    }

    public function clearFailed(int $userId): void
    {
        $this->userMetadataModel->remove($userId, self::FAILED_KEY);
    }

    private function put(int $userId, string $kind, int $fetchedAt, string $key, array $data): bool
    {
        $payload = json_encode($data, self::JSON_FLAGS);
        return is_string($payload) && $this->store($userId, $kind, $fetchedAt, $key, $payload);
    }

    /**
     * @return array{fetched_at: int, key: string, data: array}|null
     */
    private function load(int $userId, string $kind): ?array
    {
        $row = $this->db->table(self::TABLE)->eq('user_id', $userId)->eq('kind', $kind)
            ->columns('cache_key', 'fetched_at', 'payload')->findOne();
        if (!is_array($row) || !is_string($row['payload']) || strlen($row['payload']) > self::MAX_PAYLOAD
            || !is_string($row['cache_key']) || !self::validKey($row['cache_key'])
            || !is_numeric($row['fetched_at']) || (int) $row['fetched_at'] < 0) {
            return null;
        }
        try {
            $data = json_decode($row['payload'], true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data) || array_is_list($data)) {
            return null;
        }
        return ['fetched_at' => (int) $row['fetched_at'], 'key' => $row['cache_key'], 'data' => $data];
    }

    private static function validKey(string $key): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $key) === 1;
    }
}
