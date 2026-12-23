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
        $matchedHold = null;
        foreach ($agents as $agent) {
            if (strcasecmp(trim((string) ($agent['name'] ?? '')), 'HOLD') === 0) {
                $matchedHold = $agent;
                break;
            }
        }
        if ($matchedHold === null) {
            foreach ($agents as $agent) {
                if (strcasecmp(trim((string) ($agent['name'] ?? '')), 'Parcel hold') === 0) {
                    $matchedHold = $agent;
                    break;
                }
            }
        }
        if ($matchedHold === null) {
            foreach ($agents as $agent) {
                $name = trim((string) ($agent['name'] ?? ''));
                if (stripos($name, 'parcel') !== false && stripos($name, 'hold') !== false) {
                    $matchedHold = $agent;
                    break;
                }
            }
        }
        if ($matchedHold === null) {
            foreach ($agents as $agent) {
                if (stripos(trim((string) ($agent['name'] ?? '')), 'hold') !== false) {
                    $matchedHold = $agent;
                    break;
                }
            }
        }
        if ($matchedHold !== null) {
            $holdId = trim((string) ($matchedHold['id'] ?? ''));
            $holdPhone = trim((string) ($matchedHold['phone'] ?? ''));
            if ($holdId !== '' && ($holdPhone !== '' || $defaultAgentId === '')) {
                return $holdId;
            }
        }
        return $defaultAgentId;
    }
}
