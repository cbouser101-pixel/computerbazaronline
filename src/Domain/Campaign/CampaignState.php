<?php
declare(strict_types=1);

namespace LeadOps\Domain\Campaign;

final class CampaignState
{
    public const DRAFT = 'draft';
    public const SCHEDULED = 'scheduled';
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';

    /** @var list<string> */
    public const ALL = [
        self::DRAFT,
        self::SCHEDULED,
        self::ACTIVE,
        self::PAUSED,
        self::COMPLETED,
        self::CANCELLED,
    ];

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::DRAFT => [self::ACTIVE, self::SCHEDULED, self::CANCELLED],
        self::SCHEDULED => [self::ACTIVE, self::PAUSED, self::CANCELLED, self::DRAFT],
        self::ACTIVE => [self::PAUSED, self::COMPLETED, self::CANCELLED],
        self::PAUSED => [self::ACTIVE, self::COMPLETED, self::CANCELLED],
        self::COMPLETED => [],
        self::CANCELLED => [],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        $from = strtolower($from);
        $to = strtolower($to);
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }
}
