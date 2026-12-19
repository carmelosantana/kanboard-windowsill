<?php

namespace Kanboard\Plugin\Windowsill\Model;

/**
 * The almanac: a location's high and low on today's calendar date 1, 10, 50 and 100 years ago (ERA5, from 1940).
 *
 * Shape: ['date' => local YYYY-MM-DD it was built for, 'years' => list of 4
 *         ['ago' => int, 'year' => int, 'state' => 'ok'|'missing'|'before_records', 'max' => ?float, 'min' => ?float]].
 */
class Almanac
{
    public const AGES = [1, 10, 50, 100];
    public const FIRST_YEAR = 1940;

    /**
     * The dates to ask for: null for a year before the records start. 29 February becomes the 28th in other years.
     *
     * @return list<array{ago: int, year: int, date: ?string}>
     * @throws \InvalidArgumentException for a date that is not YYYY-MM-DD
     */
    public static function dates(string $today): array
    {
        if (!ForecastShape::date($today)) {
            throw new \InvalidArgumentException('Almanac date must be YYYY-MM-DD');
        }
        [$y, $m, $d] = array_map('intval', explode('-', $today));
        $out = [];
        foreach (self::AGES as $ago) {
            $year = $y - $ago;
            $day = $m === 2 && $d === 29 && !checkdate(2, 29, $year) ? 28 : $d;
            $out[] = [
                'ago' => $ago,
                'year' => $year,
                'date' => $year < self::FIRST_YEAR ? null : sprintf('%04d-%02d-%02d', $year, $m, $day),
            ];
        }
        return $out;
    }

    /**
     * @param array<int, mixed> $results by age; an absent, null or malformed result is 'missing'
     */
    public static function fromResults(string $today, array $results): array
    {
        $years = [];
        foreach (self::dates($today) as $row) {
            $result = $results[$row['ago']] ?? null;
            if (!is_array($result) || !ForecastShape::temp($result['max'] ?? null) || !ForecastShape::temp($result['min'] ?? null)
                || $result['max'] < $result['min']) {
                $result = null;
            }
            $state = $row['date'] === null ? 'before_records' : ($result === null ? 'missing' : 'ok');
            $years[] = [
                'ago' => $row['ago'],
                'year' => $row['year'],
                'state' => $state,
                'max' => $state === 'ok' ? $result['max'] : null,
                'min' => $state === 'ok' ? $result['min'] : null,
            ];
        }
        return ['date' => $today, 'years' => $years];
    }

    public static function hasMissing(array $almanac): bool
    {
        foreach ($almanac['years'] as $row) {
            if ($row['state'] === 'missing') {
                return true;
            }
        }
        return false;
    }

    public static function check(array $a): bool
    {
        if (array_keys($a) !== ['date', 'years'] || !ForecastShape::date($a['date'])
            || !is_array($a['years']) || !array_is_list($a['years']) || count($a['years']) !== count(self::AGES)) {
            return false;
        }
        $expected = self::dates($a['date']);
        foreach ($a['years'] as $i => $row) {
            if (!is_array($row) || array_keys($row) !== ['ago', 'year', 'state', 'max', 'min']
                || $row['ago'] !== $expected[$i]['ago'] || $row['year'] !== $expected[$i]['year']) {
                return false;
            }
            $before = $expected[$i]['date'] === null;
            $ok = match ($row['state']) {
                'ok' => !$before && ForecastShape::temp($row['max']) && ForecastShape::temp($row['min']) && $row['max'] >= $row['min'],
                'missing' => !$before && $row['max'] === null && $row['min'] === null,
                'before_records' => $before && $row['max'] === null && $row['min'] === null,
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }
        return true;
    }
}
