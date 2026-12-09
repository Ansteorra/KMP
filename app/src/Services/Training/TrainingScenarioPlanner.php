<?php
declare(strict_types=1);

namespace App\Services\Training;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Deterministic planning for generated training-tenant scenarios.
 *
 * Planning is pure so the mix of events and recommendations can be unit tested
 * without a tenant database. The builder binds plans to production records.
 */
class TrainingScenarioPlanner
{
    public const MAX_EVENTS = 25;
    public const MIN_HORIZON_MONTHS = 1;
    public const MAX_HORIZON_MONTHS = 6;

    /**
     * Recommendation categories used by the builder.
     */
    public const REC_MEMBER = 'member';
    public const REC_DUPLICATE = 'duplicate';
    public const REC_OUTSIDER = 'outsider';
    public const REC_MISSPELLED = 'misspelled';

    private int $state;

    /**
     * @param int $seed Seed for repeatable selections
     */
    public function __construct(int $seed = 1)
    {
        $this->state = $seed & 0x7fffffff ?: 1;
    }

    /**
     * Plan weekend kingdom events spread evenly across the horizon.
     *
     * @param \DateTimeImmutable $asOf First day of the training calendar
     * @param int $horizonMonths Months of events to create
     * @param int $count Number of events
     * @return list<array{start: \DateTimeImmutable, end: \DateTimeImmutable}> Local event dates (Friday-Sunday)
     */
    public function eventWeekends(DateTimeImmutable $asOf, int $horizonMonths, int $count): array
    {
        if ($horizonMonths < self::MIN_HORIZON_MONTHS || $horizonMonths > self::MAX_HORIZON_MONTHS) {
            throw new InvalidArgumentException(sprintf(
                'Event horizon must be between %d and %d months.',
                self::MIN_HORIZON_MONTHS,
                self::MAX_HORIZON_MONTHS,
            ));
        }
        if ($count < 0 || $count > self::MAX_EVENTS) {
            throw new InvalidArgumentException(sprintf('Event count must be between 0 and %d.', self::MAX_EVENTS));
        }

        $start = $asOf->setTime(0, 0);
        $horizonEnd = $start->add(new DateInterval(sprintf('P%dM', $horizonMonths)));
        $fridays = [];
        $friday = $start->modify('friday this week');
        if ($friday < $start) {
            $friday = $friday->modify('+7 days');
        }
        while ($friday->modify('+2 days') < $horizonEnd) {
            $fridays[] = $friday;
            $friday = $friday->modify('+7 days');
        }
        if ($count === 0 || $fridays === []) {
            return [];
        }

        $events = [];
        $slots = count($fridays);
        for ($i = 0; $i < $count; $i++) {
            $friday = $fridays[(int)floor($i * $slots / $count) % $slots];
            $events[] = [
                'start' => $friday->setTime(17, 0),
                'end' => $friday->modify('+2 days')->setTime(15, 0),
            ];
        }

        return $events;
    }

    /**
     * Plan the recommendation mix.
     *
     * At least half target training members (including duplicate groups for
     * bestowal-combining practice); the rest are outsiders and misspellings.
     *
     * @param int $total Total recommendations
     * @param int $memberCount Training members available as subjects
     * @param int $awardCount Awards available
     * @param int $outsiderCount Outsider names available
     * @return list<array<string, mixed>> Entries with type, member, award, outsider, variant, and group
     */
    public function recommendationPlan(int $total, int $memberCount, int $awardCount, int $outsiderCount): array
    {
        if ($total <= 0) {
            return [];
        }
        if ($memberCount <= 0 || $awardCount <= 0) {
            throw new InvalidArgumentException('Recommendations need at least one member and one award.');
        }

        $memberTotal = (int)ceil($total * 0.55);
        $duplicateTotal = min($memberTotal, max(2, (int)round($total * 0.18)));
        $misspelledTotal = (int)round($total * 0.2);
        $outsiderTotal = $outsiderCount > 0 ? $total - $memberTotal - $misspelledTotal : 0;
        $misspelledTotal = $total - $memberTotal - $outsiderTotal;

        $plan = [];
        $group = 0;
        $remainingDuplicates = $duplicateTotal;
        while ($remainingDuplicates >= 2) {
            $size = $remainingDuplicates >= 5 && $this->next(3) === 0 ? 3 : 2;
            $member = $this->next($memberCount);
            $award = $this->next($awardCount);
            for ($i = 0; $i < $size; $i++) {
                $plan[] = $this->entry(self::REC_DUPLICATE, $member, $award, null, $i, $group);
            }
            $remainingDuplicates -= $size;
            $group++;
        }
        for ($i = count($plan); $i < $memberTotal; $i++) {
            $member = $this->next($memberCount);
            $plan[] = $this->entry(self::REC_MEMBER, $member, $this->next($awardCount), null, 0, null);
        }
        for ($i = 0; $i < $outsiderTotal; $i++) {
            $plan[] = $this->entry(
                self::REC_OUTSIDER,
                null,
                $this->next($awardCount),
                $i % $outsiderCount,
                0,
                null,
            );
        }
        for ($i = 0; $i < $misspelledTotal; $i++) {
            $plan[] = $this->entry(
                self::REC_MISSPELLED,
                $this->next($memberCount),
                $this->next($awardCount),
                null,
                $i,
                null,
            );
        }

        return $plan;
    }

    /**
     * Produce a plausible misspelling that no longer matches the member exactly.
     *
     * @param string $name Correct SCA name
     * @param int $variant Variant selector
     * @return string
     */
    public static function misspell(string $name, int $variant): string
    {
        $folded = self::foldAccents($name);
        $chars = mb_str_split($folded);
        $letters = array_keys(array_filter($chars, static fn(string $c): bool => ctype_alpha($c)));
        if (count($letters) < 4) {
            return $folded . 'e';
        }
        $pick = $letters[1 + ($variant % (count($letters) - 2))];
        $result = match ($variant % 4) {
            0 => self::swap($chars, $pick),
            1 => self::drop($chars, $pick),
            2 => self::double($chars, $pick),
            default => self::vowelSwap($chars, $pick),
        };
        if (strcasecmp($result, $name) === 0 || strcasecmp($result, $folded) === 0) {
            $result = self::drop($chars, $pick);
        }

        return $result;
    }

    /**
     * Pick a deterministic index below the bound.
     *
     * @param int $bound Exclusive upper bound
     * @return int
     */
    public function next(int $bound): int
    {
        if ($bound <= 1) {
            return 0;
        }
        $this->state = (int)(($this->state * 1103515245 + 12345) & 0x7fffffff);

        return ($this->state >> 8) % $bound;
    }

    /**
     * Choose the start date for a seeded officer hire.
     *
     * A warrant request needs a warrant period that starts on or before the hire and ends after it.
     * When the wanted day is past the last period, the hire starts on the last covered day instead,
     * provided that day is still after the as-of day. Null means no later day is covered.
     *
     * @param \DateTimeImmutable $asOf Day the rebuild runs as of
     * @param \DateTimeImmutable $wanted Day the seed asks the hire to start
     * @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $periods Warrant period start and end dates
     * @return \DateTimeImmutable|null
     */
    public static function hireStart(
        DateTimeImmutable $asOf,
        DateTimeImmutable $wanted,
        array $periods,
    ): ?DateTimeImmutable {
        $today = $asOf->setTime(0, 0);
        $wanted = $wanted->setTime(0, 0);
        $best = null;
        foreach ($periods as [$start, $end]) {
            $start = $start->setTime(0, 0);
            if ($start > $wanted) {
                continue;
            }
            $latest = min($wanted, $end->setTime(0, 0)->modify('-1 day'));
            if ($latest < $start || $latest <= $today) {
                continue;
            }
            if ($best === null || $latest > $best) {
                $best = $latest;
            }
        }

        return $best;
    }

    /**
     * Convert a local date plan to UTC.
     *
     * @param \DateTimeImmutable $local Local wall-clock time
     * @param string $timezone IANA timezone
     * @return \DateTimeImmutable
     */
    public static function toUtc(DateTimeImmutable $local, string $timezone): DateTimeImmutable
    {
        $zone = new DateTimeZone($timezone);
        $inZone = new DateTimeImmutable($local->format('Y-m-d H:i:s'), $zone);

        return $inZone->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @return array{type: string, member: int|null, award: int, outsider: int|null, variant: int, group: int|null}
     */
    private function entry(string $type, ?int $member, int $award, ?int $outsider, int $variant, ?int $group): array
    {
        return compact('type', 'member', 'award', 'outsider', 'variant', 'group');
    }

    /**
     * @param string $value Input
     * @return string
     */
    private static function foldAccents(string $value): string
    {
        $folded = strtr($value, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'Á' => 'A', 'Ā' => 'A',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'E',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'Í' => 'I',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'Ó' => 'O', 'ø' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'Ú' => 'U',
            'ð' => 'd', 'Ð' => 'D', 'þ' => 'th', 'Þ' => 'Th', 'æ' => 'ae', 'ç' => 'c', 'ñ' => 'n',
            '’' => "'",
        ]);

        return $folded;
    }

    /**
     * @param list<string> $chars Characters
     * @param int $i Index
     * @return string
     */
    private static function swap(array $chars, int $i): string
    {
        $j = isset($chars[$i + 1]) && ctype_alpha($chars[$i + 1]) ? $i + 1 : $i - 1;
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];

        return implode('', $chars);
    }

    /**
     * @param list<string> $chars Characters
     * @param int $i Index
     * @return string
     */
    private static function drop(array $chars, int $i): string
    {
        unset($chars[$i]);

        return implode('', $chars);
    }

    /**
     * @param list<string> $chars Characters
     * @param int $i Index
     * @return string
     */
    private static function double(array $chars, int $i): string
    {
        array_splice($chars, $i, 0, [$chars[$i]]);

        return implode('', $chars);
    }

    /**
     * @param list<string> $chars Characters
     * @param int $i Index
     * @return string
     */
    private static function vowelSwap(array $chars, int $i): string
    {
        $map = ['a' => 'e', 'e' => 'a', 'i' => 'y', 'y' => 'i', 'o' => 'u', 'u' => 'o'];
        foreach (array_merge(range($i, count($chars) - 1), range(0, $i)) as $k) {
            $lower = strtolower($chars[$k]);
            if (isset($map[$lower])) {
                $chars[$k] = ctype_upper($chars[$k]) ? strtoupper($map[$lower]) : $map[$lower];

                return implode('', $chars);
            }
        }

        return self::drop($chars, $i);
    }
}
