<?php
declare(strict_types=1);

namespace LeadOps\Domain\Department;

final class OrderAgentRouting
{
    /** @param list<array<string, mixed>> $agents */
    public static function agentId(string $department, array $fields, string $stage, string $defaultAgentId, array $agents): string
    {
        if ($department !== 'Parcel') {
            return $defaultAgentId;
        }
        $type = trim((string) ($fields['workflow_stage'] ?? $fields['lead_type'] ?? $stage));
        if ($type !== 'Hold') {
            return $defaultAgentId;
        }
        foreach ($agents as $agent) {
            if (strcasecmp(trim((string) ($agent['name'] ?? '')), 'HOLD') === 0) {
                return trim((string) ($agent['id'] ?? ''));
            }
        }
        return '';
    }
}
