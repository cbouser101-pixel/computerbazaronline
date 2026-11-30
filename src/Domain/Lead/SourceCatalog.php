<?php
declare(strict_types=1);

namespace LeadOps\Domain\Lead;

use LeadOps\Security\Sanitizer;

final class SourceCatalog
{
    public const SOURCE_FB = 'Job FB Data';
    public const SOURCE_WORKINDIA = 'WorkIndia Data';
    public const SOURCE_OTHER = 'Other Data';

    /** @var list<string> */
    public const CANONICAL_SOURCES = [
        self::SOURCE_FB,
        self::SOURCE_WORKINDIA,
        self::SOURCE_OTHER,
    ];

    public static function normalize(?string $raw): string
    {
        $val = trim((string) $raw);
        if ($val === '') {
            return self::SOURCE_OTHER;
        }
        if ($val === self::SOURCE_FB || stripos($val, 'fb') !== false || stripos($val, 'facebook') !== false) {
            return self::SOURCE_FB;
        }
        if ($val === self::SOURCE_WORKINDIA || $val === 'Work India Data' || stripos($val, 'work') !== false || stripos($val, 'india') !== false) {
            return self::SOURCE_WORKINDIA;
        }
        return Sanitizer::cleanString($val, 50) !== '' ? Sanitizer::cleanString($val, 50) : self::SOURCE_OTHER;
    }
}
