<?php
declare(strict_types=1);

namespace LeadOps\Domain\Call;

final class VozonAgentStatus
{
    private const UNAVAILABLE = ['draft', 'inactive', 'paused', 'disabled', 'archived', 'deleted'];

    public static function isUsable(string $status): bool
    {
        return !in_array(strtolower(trim($status)), self::UNAVAILABLE, true);
    }
}
