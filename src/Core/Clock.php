<?php
declare(strict_types=1);

namespace LeadOps\Core;

use DateTimeImmutable;
use DateTimeZone;

final class Clock
{
    private const UTC = 'UTC';
    private const IST = 'Asia/Kolkata';
    private static ?int $testNowUnix = null;

    public static function setTestNowUtc(?string $utcDateTime): void
    {
        if ($utcDateTime === null || trim($utcDateTime) === '') {
            self::$testNowUnix = null;
            return;
        }
        $ts = strtotime($utcDateTime . ' UTC');
        self::$testNowUnix = $ts !== false ? $ts : null;
    }

    private static function nowIn(string $tz): DateTimeImmutable
    {
        if (self::$testNowUnix !== null) {
            return (new DateTimeImmutable('@' . self::$testNowUnix))->setTimezone(new DateTimeZone($tz));
        }
        return new DateTimeImmutable('now', new DateTimeZone($tz));
    }

    public static function utcNow(): string
    {
        return self::nowIn(self::UTC)->format('Y-m-d H:i:s');
    }

    public static function utcAfterSeconds(int $seconds): string
    {
        return self::nowIn(self::UTC)
            ->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')
            ->format('Y-m-d H:i:s');
    }

    public static function istNow(): DateTimeImmutable
    {
        return self::nowIn(self::IST);
    }

    public static function istTimeHm(): string
    {
        return self::istNow()->format('H:i');
    }

    public static function istTodayDate(): string
    {
        return self::istNow()->format('Y-m-d');
    }

    public static function isWithinWindowHm(string $hm, string $startHm, string $endHm): bool
    {
        $hm = trim($hm);
        $startHm = trim($startHm);
        $endHm = trim($endHm);
        if ($startHm === '' || $endHm === '') {
            return true;
        }
        if ($startHm <= $endHm) {
            return $hm >= $startHm && $hm <= $endHm;
        }
        return $hm >= $startHm || $hm <= $endHm;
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

    /**
     * Format a 24-hour HH:MM (or HH:MM:SS) string as 12-hour "hh:mm AM/PM".
     */
    public static function formatHm12h(?string $hm): string
    {
        $parts = self::splitHm12h($hm);
        if ($parts === null) {
            return $hm !== null && trim($hm) !== '' ? trim($hm) : '-';
        }
        return $parts['hour'] . ':' . $parts['minute'] . ' ' . $parts['ampm'];
    }

    /**
     * Split a 24-hour HH:MM (or HH:MM:SS) string into 12-hour parts.
     *
     * @return array{hour: string, minute: string, ampm: string}|null
     */
    public static function splitHm12h(?string $hm): ?array
    {
        $raw = trim((string) $hm);
        if (!preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])(?::[0-5][0-9])?$/', $raw, $m)) {
            return null;
        }
        $h24 = (int) $m[1];
        $min = $m[2];
        $ampm = $h24 >= 12 ? 'PM' : 'AM';
        $h12 = $h24 % 12;
        if ($h12 === 0) {
            $h12 = 12;
        }
        return [
            'hour' => str_pad((string) $h12, 2, '0', STR_PAD_LEFT),
            'minute' => $min,
            'ampm' => $ampm,
        ];
    }

    /**
     * Convert 12-hour components (hour 1-12, minute 0-59, AM/PM) into 24-hour "HH:MM".
     */
    public static function to24hHm(string $hour12, string $minute, string $ampm): ?string
    {
        $hRaw = trim($hour12);
        $mRaw = trim($minute);
        $ap = strtoupper(trim($ampm));
        if (!ctype_digit($hRaw) || !ctype_digit($mRaw) || !in_array($ap, ['AM', 'PM'], true)) {
            return null;
        }
        $h = (int) $hRaw;
        $m = (int) $mRaw;
        if ($h < 1 || $h > 12 || $m < 0 || $m > 59) {
            return null;
        }
        if ($ap === 'AM') {
            $h24 = $h === 12 ? 0 : $h;
        } else {
            $h24 = $h === 12 ? 12 : ($h + 12);
        }
        return sprintf('%02d:%02d', $h24, $m);
    }

    /**
     * Parse either 24-hour "HH:MM" or 12-hour "hh:mm AM/PM" into 24-hour "HH:MM".
     */
    public static function parseTimeInputTo24h(string $raw): ?string
    {
        $trimmed = trim($raw);
        if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $trimmed)) {
            return $trimmed;
        }
        if (preg_match('/^(0?[1-9]|1[0-2]):([0-5][0-9])\s*(AM|PM)$/i', $trimmed, $m)) {
            return self::to24hHm($m[1], $m[2], $m[3]);
        }
        return null;
    }
}
