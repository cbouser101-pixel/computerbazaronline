<?php
declare(strict_types=1);

namespace LeadOps\Domain\Lead;

final class SourceCatalog
{
    public const SOURCE_FB = 'Job FB Data';
    public const SOURCE_WORKINDIA = 'WorkIndia Data';
    public const SOURCE_OTHER = 'Other Data';
    public const SOURCE_JOB_HAI = 'Job Hai';
    public const SOURCE_APNA = 'Apna App';
    public const SOURCE_NAUKRI = 'Naukri';

    /** @var list<string> */
    public const CANONICAL_SOURCES = [
        self::SOURCE_FB,
        self::SOURCE_WORKINDIA,
        self::SOURCE_JOB_HAI,
        self::SOURCE_APNA,
        self::SOURCE_NAUKRI,
        self::SOURCE_OTHER,
    ];

    public static function normalize(?string $raw): string
    {
        $val = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) $raw));
        if ($val === '') {
            return self::SOURCE_OTHER;
        }
        $matchedChannels = (int) (stripos($val, 'fb') !== false || stripos($val, 'facebook') !== false)
            + (int) (preg_match('/work\s*india/i', $val) === 1)
            + (int) (stripos($val, 'job hai') !== false)
            + (int) (stripos($val, 'apna') !== false)
            + (int) (stripos($val, 'naukri') !== false);
        if ($matchedChannels > 1) {
            return function_exists('mb_substr') ? mb_substr($val, 0, 50) : substr($val, 0, 50);
        }
        if ($val === self::SOURCE_FB || stripos($val, 'fb') !== false || stripos($val, 'facebook') !== false) {
            return self::SOURCE_FB;
        }
        if (preg_match('/work\s*india/i', $val)) {
            return self::SOURCE_WORKINDIA;
        }
        if (stripos($val, 'job hai') !== false) {
            return self::SOURCE_JOB_HAI;
        }
        if (stripos($val, 'apna') !== false) {
            return self::SOURCE_APNA;
        }
        if (stripos($val, 'naukri') !== false) {
            return self::SOURCE_NAUKRI;
        }
        // Keep a supplied channel label instead of silently converting it to Other Data.
        return $val === '' ? self::SOURCE_OTHER : (function_exists('mb_substr') ? mb_substr($val, 0, 50) : substr($val, 0, 50));
    }
}
