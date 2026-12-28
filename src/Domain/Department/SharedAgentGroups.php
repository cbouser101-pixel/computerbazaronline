<?php
declare(strict_types=1);

namespace LeadOps\Domain\Department;

final class SharedAgentGroups
{
    /** @var list<string> */
    public const SALES_GROUP = ['Sales', 'Field Payment', 'Final Customer Sales'];

    /** @var list<string> */
    public const FEEDBACK_RTO_GROUP = ['Feedback', 'RTO', 'Complaints'];

    /** @var list<string> */
    public const HR_GROUP = ['HR Calling', 'HR Interview'];

    /** @return list<list<string>> */
    public static function allGroups(): array
    {
        return [
            self::HR_GROUP,
            self::SALES_GROUP,
            self::FEEDBACK_RTO_GROUP,
        ];
    }

    public static function arePeers(string $deptA, string $deptB): bool
    {
        $a = trim($deptA);
        $b = trim($deptB);
        if ($a === '' || $b === '') {
            return false;
        }
        if (strcasecmp($a, $b) === 0) {
            return true;
        }
        foreach (self::allGroups() as $group) {
            $inA = false;
            $inB = false;
            foreach ($group as $member) {
                if (strcasecmp($a, $member) === 0) {
                    $inA = true;
                }
                if (strcasecmp($b, $member) === 0) {
                    $inB = true;
                }
            }
            if ($inA && $inB) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    public static function peerNames(string $deptName, bool $includeSelf = false): array
    {
        $target = trim($deptName);
        foreach (self::allGroups() as $group) {
            foreach ($group as $member) {
                if (strcasecmp($target, $member) === 0) {
                    if ($includeSelf) {
                        return $group;
                    }
                    return array_values(array_filter(
                        $group,
                        static fn (string $m): bool => strcasecmp($m, $target) !== 0
                    ));
                }
            }
        }
        return $includeSelf && $target !== '' ? [$target] : [];
    }

    public static function isCombinedFeedbackRtoAgentName(string $agentName): bool
    {
        return stripos($agentName, 'rto') !== false
            && (stripos($agentName, 'feedback') !== false || stripos($agentName, 'complaint') !== false);
    }

    public static function isFeedbackOrRto(string $deptName): bool
    {
        foreach (self::FEEDBACK_RTO_GROUP as $member) {
            if (strcasecmp(trim($deptName), $member) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function isFinalCustomerSales(string $deptName): bool
    {
        return strcasecmp(trim($deptName), 'Final Customer Sales') === 0;
    }

    public static function isSalesSharedMember(string $deptName): bool
    {
        foreach (self::SALES_GROUP as $member) {
            if (strcasecmp(trim($deptName), $member) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function agentMatchesFeedbackRto(string $agentName): bool
    {
        return stripos($agentName, 'feedback') !== false
            || stripos($agentName, 'complaint') !== false
            || stripos($agentName, 'rto') !== false;
    }

    /**
     * Resolve effective Vozon agent ID for shared outbound groups:
     * - Final Customer Sales ALWAYS attaches to the Sales / Field Payment shared agent & phone when available.
     * - Sales and Field Payment share one live phone-connected agent when either side lacks one.
     * - Feedback (Feedback & Complaints), Complaints, and RTO share ONE combined agent & phone.
     *
     * @param array<string, string> $deptAgentByName map of department name => configured vozon_agent_id
     * @param array<string, string> $liveAgents map of live vozon agent_id => agent name
     * @param callable(string):bool $hasRoute returns true when agent_id is Live and has a connected outbound number
     * @param callable(string, string):bool $agentMatchesDept
     */
    public static function resolveAgentId(
        string $departmentName,
        string $currentAgentId,
        array $deptAgentByName,
        array $liveAgents,
        callable $hasRoute,
        callable $agentMatchesDept
    ): string {
        $currentAgentId = trim($currentAgentId);
        $deptName = trim($departmentName);

        if (self::isFinalCustomerSales($deptName)) {
            foreach (['Sales', 'Field Payment'] as $salesPeer) {
                $candidate = trim((string) ($deptAgentByName[$salesPeer] ?? ''));
                if ($candidate !== '' && $hasRoute($candidate)) {
                    return $candidate;
                }
            }
            foreach ($liveAgents as $aid => $aname) {
                $aid = (string) $aid;
                if ($agentMatchesDept((string) $aname, 'Sales') && $hasRoute($aid)) {
                    return $aid;
                }
            }
            if ($currentAgentId !== '' && $hasRoute($currentAgentId)) {
                return $currentAgentId;
            }
            foreach (['Sales', 'Field Payment'] as $salesPeer) {
                $candidate = trim((string) ($deptAgentByName[$salesPeer] ?? ''));
                if ($candidate !== '' && isset($liveAgents[$candidate])) {
                    return $candidate;
                }
            }
            return $currentAgentId;
        }

        if (strcasecmp($deptName, 'Sales') === 0 || strcasecmp($deptName, 'Field Payment') === 0) {
            if ($currentAgentId !== '' && $hasRoute($currentAgentId)) {
                return $currentAgentId;
            }
            $otherPeer = strcasecmp($deptName, 'Sales') === 0 ? 'Field Payment' : 'Sales';
            $peerId = trim((string) ($deptAgentByName[$otherPeer] ?? ''));
            if ($peerId !== '' && $hasRoute($peerId)) {
                return $peerId;
            }
            foreach ($liveAgents as $aid => $aname) {
                $aid = (string) $aid;
                if ($agentMatchesDept((string) $aname, $deptName) && $hasRoute($aid)) {
                    return $aid;
                }
            }
            return $currentAgentId !== '' ? $currentAgentId : $peerId;
        }

        if (self::isFeedbackOrRto($deptName)) {
            foreach ($liveAgents as $aid => $aname) {
                $aid = (string) $aid;
                if (self::isCombinedFeedbackRtoAgentName((string) $aname) && $hasRoute($aid)) {
                    return $aid;
                }
            }
            foreach (self::FEEDBACK_RTO_GROUP as $member) {
                $candidate = trim((string) ($deptAgentByName[$member] ?? ''));
                if ($candidate !== '' && $hasRoute($candidate)) {
                    return $candidate;
                }
            }
            if ($currentAgentId !== '' && $hasRoute($currentAgentId)) {
                return $currentAgentId;
            }
            foreach (self::FEEDBACK_RTO_GROUP as $member) {
                foreach ($liveAgents as $aid => $aname) {
                    $aid = (string) $aid;
                    if ($agentMatchesDept((string) $aname, $member) && $hasRoute($aid)) {
                        return $aid;
                    }
                }
            }
            if ($currentAgentId !== '' && isset($liveAgents[$currentAgentId])) {
                return $currentAgentId;
            }
            foreach (self::FEEDBACK_RTO_GROUP as $member) {
                $candidate = trim((string) ($deptAgentByName[$member] ?? ''));
                if ($candidate !== '' && isset($liveAgents[$candidate])) {
                    return $candidate;
                }
            }
            if ($currentAgentId !== '') {
                return $currentAgentId;
            }
            foreach (self::FEEDBACK_RTO_GROUP as $member) {
                $candidate = trim((string) ($deptAgentByName[$member] ?? ''));
                if ($candidate !== '') {
                    return $candidate;
                }
            }
            return '';
        }

        return $currentAgentId;
    }

    /**
     * Resolve configured agent ID without live Vozon agent list (e.g., Settings UI, campaign defaults, retry checks).
     *
     * @param array<string, string> $deptAgentByName
     */
    public static function configuredAgentFallback(string $departmentName, array $deptAgentByName): string
    {
        $deptName = trim($departmentName);
        if (self::isFinalCustomerSales($deptName)) {
            foreach (['Sales', 'Field Payment', 'Final Customer Sales'] as $m) {
                $aid = trim((string) ($deptAgentByName[$m] ?? ''));
                if ($aid !== '') {
                    return $aid;
                }
            }
            return '';
        }
        if (self::isFeedbackOrRto($deptName)) {
            foreach (self::FEEDBACK_RTO_GROUP as $m) {
                $aid = trim((string) ($deptAgentByName[$m] ?? ''));
                if ($aid !== '') {
                    return $aid;
                }
            }
            return '';
        }
        return trim((string) ($deptAgentByName[$deptName] ?? ''));
    }

    public static function settingsHint(string $departmentName): string
    {
        $d = trim($departmentName);
        if (self::isFinalCustomerSales($d)) {
            return 'Shared number: uses Sales + Failed Payment Vozon agent/number';
        }
        if (strcasecmp($d, 'Sales') === 0 || strcasecmp($d, 'Field Payment') === 0) {
            return 'Shared with Final Customer Sales';
        }
        if (self::isFeedbackOrRto($d)) {
            return 'Shared: Feedback & Complaints + RTO use 1 agent/number';
        }
        return '';
    }
}
