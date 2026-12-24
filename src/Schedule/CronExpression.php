<?php

declare(strict_types=1);

namespace Lyn\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Zero-dependency 5-field cron expression parser and evaluator (`min hour dom month dow`).
 *
 * Supports `*`, `* / n`, ranges (`1-5`), stepped ranges (`0-30/5`), comma lists (`1,15`),
 * Sunday as `0` or `7`, and standard aliases (`@hourly`, `@daily`, `@weekly`, `@monthly`, `@yearly`).
 *
 * Follows Vixie cron where cron implementations differ:
 *  - When both day-of-month and day-of-week are restricted (neither starts with `*`), a day matches if
 *    EITHER matches: `0 0 1 * 1` runs on the 1st and on every Monday.
 *  - Daylight-saving changes only affect fixed-time entries (minute and hour both not starting with `*`).
 *    When clocks go back, the repeated hour doesn't run them a second time. When clocks go forward, entries
 *    whose time fell in the skipped hour run in the first minute after the change. Entries whose minute or
 *    hour starts with `*` (every few minutes, hourly) keep following the real clock, so they run in both
 *    copies of a repeated hour and not at all in a skipped one.
 */
final class CronExpression
{
    private const ALIASES = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
        '@every_minute' => '* * * * *',
    ];

    public readonly string $expression;

    /** @var array<int, true> */
    private readonly array $minutes;
    /** @var array<int, true> */
    private readonly array $hours;
    /** @var array<int, true> */
    private readonly array $days;
    /** @var array<int, true> */
    private readonly array $months;
    /** @var array<int, true> */
    private readonly array $weekdays;

    /** Day-of-month or day-of-week starts with `*`: the two day fields are then ANDed, as in Vixie cron. */
    private readonly bool $dayStar;

    /** Minute and hour are both pinned (don't start with `*`), so the entry gets the DST rules above. */
    private readonly bool $fixedTime;

    public function __construct(string $expression)
    {
        $clean = trim($expression);
        $lower = strtolower($clean);
        if (isset(self::ALIASES[$lower])) {
            $clean = self::ALIASES[$lower];
        }
        $parts = preg_split('/\s+/', $clean);
        if (!is_array($parts) || count($parts) !== 5) {
            throw new InvalidArgumentException("Invalid cron expression '{$expression}': expected 5 fields (min hour dom month dow)");
        }
        $this->expression = implode(' ', $parts);
        $this->minutes = self::parseField($parts[0], 0, 59, 'minute');
        $this->hours = self::parseField($parts[1], 0, 23, 'hour');
        $this->days = self::parseField($parts[2], 1, 31, 'day-of-month');
        $this->months = self::parseField($parts[3], 1, 12, 'month');
        $dow = self::parseField($parts[4], 0, 7, 'day-of-week');
        if (isset($dow[7])) {
            $dow[0] = true;
            unset($dow[7]);
        }
        $this->weekdays = $dow;
        $this->dayStar = str_starts_with($parts[2], '*') || str_starts_with($parts[4], '*');
        $this->fixedTime = !str_starts_with($parts[0], '*') && !str_starts_with($parts[1], '*');
    }

    /**
     * True if the entry should run in the minute containing `$at`, read as wall-clock time in `$at`'s own
     * timezone (see the class comment for the daylight-saving rules).
     */
    public function isDue(?DateTimeInterface $at = null): bool
    {
        $dt = $at ?? new DateTimeImmutable('now');
        if ($this->matchesWallClock(
            (int) $dt->format('i'),
            (int) $dt->format('G'),
            (int) $dt->format('j'),
            (int) $dt->format('n'),
            (int) $dt->format('w'),
        )) {
            // The second pass through a repeated hour: a fixed-time entry already ran in the first one
            return !($this->fixedTime && self::inRepeatedHour($dt));
        }
        return $this->fixedTime && $this->matchesSkippedTime($dt);
    }

    private function matchesWallClock(int $minute, int $hour, int $day, int $month, int $weekday): bool
    {
        return isset($this->minutes[$minute])
            && isset($this->hours[$hour])
            && isset($this->months[$month])
            && $this->matchesDay($day, $weekday);
    }

    private function matchesDay(int $day, int $weekday): bool
    {
        if ($this->dayStar) {
            return isset($this->days[$day]) && isset($this->weekdays[$weekday]);
        }
        return isset($this->days[$day]) || isset($this->weekdays[$weekday]);
    }

    /**
     * The clocks went back within the last 3 hours and `$dt` is in the stretch they repeat, i.e. the same
     * wall-clock time already happened once with the earlier offset.
     */
    private static function inRepeatedHour(DateTimeInterface $dt): bool
    {
        $ts = $dt->getTimestamp();
        foreach (self::transitionsBefore($dt) as [$at, $delta]) {
            if ($delta < 0 && $ts >= $at && $ts < $at - $delta) {
                return true;
            }
        }
        return false;
    }

    /**
     * In the first minute after the clocks went forward, true if the entry's time fell in the wall-clock
     * minutes that were skipped, so it runs late rather than not at all that day.
     */
    private function matchesSkippedTime(DateTimeInterface $dt): bool
    {
        $ts = $dt->getTimestamp();
        foreach (self::transitionsBefore($dt) as [$at, $delta, $offsetBefore]) {
            if ($delta <= 0 || $ts < $at || $ts >= $at + 60) {
                continue;
            }
            // The skipped wall-clock minutes, read as the UTC fields of (instant + old offset)
            for ($wall = $at + $offsetBefore, $end = $wall + $delta; $wall < $end; $wall += 60) {
                if ($this->matchesWallClock(
                    (int) gmdate('i', $wall),
                    (int) gmdate('G', $wall),
                    (int) gmdate('j', $wall),
                    (int) gmdate('n', $wall),
                    (int) gmdate('w', $wall),
                )) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Offset changes of `$dt`'s timezone in the 3 hours up to `$dt` (the window Vixie cron uses).
     *
     * @return list<array{0: int, 1: int, 2: int}> [instant, offset change in seconds, offset before]
     */
    private static function transitionsBefore(DateTimeInterface $dt): array
    {
        $ts = $dt->getTimestamp();
        $tz = $dt->getTimezone();
        if ($tz === false) {
            return [];
        }
        // Offsets are compared rather than read from getTransitions(): with "slim" system tzdata (PHP builds that
        // use the OS zone files) getTransitions() lists no future changes, while the offset at an instant is
        // always right. Two changes within 3 hours don't happen in practice.
        $offsetAt = static fn (int $t): int => (new DateTimeImmutable('@' . $t))->setTimezone($tz)->getOffset();
        $lo = $ts - 10800;
        $before = $offsetAt($lo);
        $after = $offsetAt($ts);
        if ($before === $after) {
            return []; // fixed-offset zones (`+02:00`) and zones with no change in the window
        }
        // The first second with the new offset: $lo has the old one, $hi the new one
        $hi = $ts;
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            if ($offsetAt($mid) === $before) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        return [[$hi, $after - $before, $before]];
    }

    /** The next minute after `$from` in which isDue() says yes, the nights when the clocks change included. */
    public function nextRunDate(?DateTimeInterface $from = null): DateTimeImmutable
    {
        $base = $from !== null ? DateTimeImmutable::createFromInterface($from) : new DateTimeImmutable('now');
        $zone = $base->getTimezone();
        // Instants are counted, not the clock's hours: it may show an hour twice, or leave one out
        $ts = $base->getTimestamp() - (int) $base->format('s') + 60;
        $limit = $ts + 1461 * 86400;
        $at = static fn (int $t): DateTimeImmutable => (new DateTimeImmutable('@' . $t))->setTimezone($zone);

        for ($cur = $at($ts); $ts <= $limit; $cur = $at($ts)) {
            if ($this->isDue($cur)) {
                return $cur;
            }
            // To the next day, hour or minute; but not past a change of the clocks, where the next of them is another
            [$minute, $hour, $day, $month, $weekday] = array_map(intval(...), explode(' ', $cur->format('i G j n w')));
            $next = $ts + 60 * match (true) {
                !isset($this->months[$month]) || !$this->matchesDay($day, $weekday) => 1440 - 60 * $hour - $minute,
                !isset($this->hours[$hour]) => 60 - $minute,
                default => 1,
            };
            if ($at($next)->getOffset() !== $cur->getOffset()) {
                for ($lo = $ts; $next - $lo > 1;) {
                    $mid = intdiv($lo + $next, 2);
                    if ($at($mid)->getOffset() === $cur->getOffset()) {
                        $lo = $mid;
                    } else {
                        $next = $mid;
                    }
                }
            }
            $ts = $next;
        }

        throw new InvalidArgumentException("Cron expression '{$this->expression}' has no run date within 4 years");
    }

    /** @return array<int, true> */
    private static function parseField(string $field, int $min, int $max, string $label): array
    {
        $out = [];
        foreach (explode(',', trim($field)) as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                throw new InvalidArgumentException("Empty {$label} segment in cron field '{$field}'");
            }
            $step = 1;
            if (str_contains($segment, '/')) {
                $stepParts = explode('/', $segment, 2);
                $segment = $stepParts[0];
                if (!ctype_digit($stepParts[1]) || (int) $stepParts[1] < 1) {
                    throw new InvalidArgumentException("Invalid step '{$stepParts[1]}' in {$label} field");
                }
                $step = (int) $stepParts[1];
            }

            if ($segment === '*') {
                $start = $min;
                $end = $max;
            } elseif (str_contains($segment, '-')) {
                $rangeParts = explode('-', $segment, 2);
                if (!ctype_digit($rangeParts[0]) || !ctype_digit($rangeParts[1])) {
                    throw new InvalidArgumentException("Invalid range '{$segment}' in {$label} field");
                }
                $start = (int) $rangeParts[0];
                $end = (int) $rangeParts[1];
                if ($start < $min || $end > $max || $start > $end) {
                    throw new InvalidArgumentException("Out-of-bounds range '{$segment}' for {$label} ({$min}-{$max})");
                }
            } else {
                if (!ctype_digit($segment)) {
                    throw new InvalidArgumentException("Invalid token '{$segment}' in {$label} field");
                }
                $val = (int) $segment;
                if ($val < $min || $val > $max) {
                    throw new InvalidArgumentException("Value {$val} out of range for {$label} ({$min}-{$max})");
                }
                $start = $val;
                $end = str_contains($field, '/') && $step > 1 ? $max : $val;
            }

            for ($v = $start; $v <= $end; $v += $step) {
                $out[$v] = true;
            }
        }
        return $out;
    }
}
