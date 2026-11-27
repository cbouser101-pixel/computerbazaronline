<?php
declare(strict_types=1);

namespace LeadOps\Core;

use DateTimeImmutable;
use DateTimeZone;

final class Clock
{
    private const UTC = 'UTC';
    private const IST = 'Asia/Kolkata';

    public static function utcNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::UTC)))->format('Y-m-d H:i:s');
    }

    public static function utcAfterSeconds(int $seconds): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::UTC)))
            ->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')
            ->format('Y-m-d H:i:s');
    }

    public static function istNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::IST));
    }

    public static function istTimeHm(): string
    {
        return self::istNow()->format('H:i');
    }

    public static function istTodayDate(): string
    {
        return self::istNow()->format('Y-m-d');
    }

    /**
     * @return array{0: string, 1: string} [startUtc, endUtc]
     */
    public static function istDayRangeUtc(?string $istDate = null): array
    {
        $date = $istDate ?? self::istTodayDate();
        $tzIst = new DateTimeZone(self::IST);
        $tzUtc = new DateTimeZone(self::UTC);
        $start = new DateTimeImmutable($date . ' 00:00:00', $tzIst);
        $end = new DateTimeImmutable($date . ' 23:59:59', $tzIst);
        return [$start->setTimezone($tzUtc)->format('Y-m-d H:i:s'), $end->setTimezone($tzUtc)->format('Y-m-d H:i:s')];
    }

    /**
     * @return array{0: string, 1: string} [startUtc, endUtc]
     */
    public static function istRangeUtc(string $fromIstDate, string $toIstDate): array
    {
        $tzIst = new DateTimeZone(self::IST);
        $tzUtc = new DateTimeZone(self::UTC);
        $start = new DateTimeImmutable($fromIstDate . ' 00:00:00', $tzIst);
        $end = new DateTimeImmutable($toIstDate . ' 23:59:59', $tzIst);
        return [$start->setTimezone($tzUtc)->format('Y-m-d H:i:s'), $end->setTimezone($tzUtc)->format('Y-m-d H:i:s')];
    }

    public static function istDateTimeToUtc(string $istDateTime): string
    {
        $tzIst = new DateTimeZone(self::IST);
        $tzUtc = new DateTimeZone(self::UTC);
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $istDateTime, $tzIst)
            ?: new DateTimeImmutable($istDateTime, $tzIst);
        return $dt->setTimezone($tzUtc)->format('Y-m-d H:i:s');
    }

    public static function parseProviderIsoToUtc(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return self::utcNow();
        }
        try {
            $dt = new DateTimeImmutable($iso);
            return $dt->setTimezone(new DateTimeZone(self::UTC))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return self::utcNow();
        }
    }

    public static function formatUtcToIst(?string $utcDateTime, string $format = 'M d, Y H:i'): string
    {
        if ($utcDateTime === null || trim($utcDateTime) === '') {
            return '-';
        }
        try {
            $dt = new DateTimeImmutable($utcDateTime, new DateTimeZone(self::UTC));
            return $dt->setTimezone(new DateTimeZone(self::IST))->format($format);
        } catch (\Throwable $e) {
            return $utcDateTime;
        }
    }
}
