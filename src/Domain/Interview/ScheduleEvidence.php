<?php
declare(strict_types=1);

namespace LeadOps\Domain\Interview;

/** Only an explicitly agreed, complete appointment may enter the calendar. */
final class ScheduleEvidence
{
    /** @return array{date:string,time:string}|null */
    public static function fromProvider(array $fields): ?array
    {
        $agreed = $fields['interviewScheduled'] ?? $fields['interviewConfirmed'] ?? $fields['slotAgreed'] ?? false;
        if (!self::isYes($agreed)) {
            return null;
        }
        return self::validate(
            (string) ($fields['interviewDate'] ?? $fields['interview_date'] ?? ''),
            (string) ($fields['interviewTime'] ?? $fields['interview_time'] ?? '')
        );
    }

    /** @return array{date:string,time:string}|null */
    public static function fromAnalysis(array $fields): ?array
    {
        if (!self::isYes($fields['slot_agreed'] ?? false)) {
            return null;
        }
        return self::validate((string) ($fields['interview_date'] ?? ''), (string) ($fields['interview_time'] ?? ''));
    }

    /** @return array{date:string,time:string}|null */
    public static function validate(string $date, string $time): ?array
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time)) {
            return null;
        }
        return ['date' => $date, 'time' => strlen($time) === 5 ? $time . ':00' : $time];
    }

    private static function isYes(mixed $value): bool
    {
        return $value === true || in_array(strtolower(trim((string) $value)), ['yes', 'true', '1', 'scheduled', 'confirmed'], true);
    }
}
