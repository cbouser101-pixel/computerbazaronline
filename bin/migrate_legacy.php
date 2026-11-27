<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';

use LeadOps\Bootstrap;
use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Security\RbacPolicy;

$legacyPath = $argv[1] ?? ($root . '/storage/backups/app_database-legacy-snapshot.sqlite');
if (!is_file($legacyPath)) {
    fwrite(STDERR, "Legacy SQLite database not found at: {$legacyPath}\n");
    exit(1);
}

$container = Bootstrap::boot($root);
$container->db->migrate($root . '/database/migrations');
$container->deptRepo->seedDefaults((string) $container->appConfig->get('vozon.default_agent_id', ''));

$target = $container->db->pdo();
$legacy = new PDO('sqlite:' . $legacyPath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$now = Clock::utcNow();

// 1. Migrate legacy auth users
$authUsers = $legacy->query('SELECT * FROM `dashboard_auth_users` ORDER BY id ASC')->fetchAll();
foreach ($authUsers as $au) {
    $chk = $target->prepare('SELECT id FROM `users` WHERE `username` = ? LIMIT 1');
    $chk->execute([(string) $au['username']]);
    if (!$chk->fetchColumn()) {
        $email = str_contains((string) $au['username'], '@') ? (string) $au['username'] : ((string) $au['username'] . '@leadops.local');
        $ins = $target->prepare(
            'INSERT INTO `users` (`username`, `email`, `full_name`, `password_hash`, `role`, `department_id`, `is_active`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, NULL, 1, ?, ?)'
        );
        $ins->execute([
            (string) $au['username'],
            $email,
            'System Administrator',
            (string) $au['password_hash'],
            RbacPolicy::ROLE_SUPER_ADMIN,
            (string) ($au['created_at'] ?: $now),
            $now,
        ]);
    }
}

// 2. Migrate department settings
$deptMap = [];
foreach ($legacy->query('SELECT * FROM `departments` ORDER BY id ASC')->fetchAll() as $ld) {
    $d = $container->deptRepo->findByName((string) $ld['name']);
    if ($d !== null) {
        $container->deptRepo->updateSettings(
            (int) $d['id'],
            (string) ($ld['calling_start'] ?: '09:00'),
            (string) ($ld['calling_end'] ?: '18:00'),
            (string) ($ld['agent_id'] ?? ''),
            (int) ($ld['auto_call_enabled'] ?? 1) === 1
        );
        $deptMap[(string) $d['name']] = (int) $d['id'];
    }
}
foreach ($container->deptRepo->allEnabledWithCounts() as $d) {
    $deptMap[(string) $d['name']] = (int) $d['id'];
}
$defaultDeptId = $deptMap['HR Calling'] ?? (int) reset($deptMap);

// 3. Migrate leads (preserving legacy IDs when empty, or mapping legacy_id -> new_id)
$existingLeadCount = (int) $target->query('SELECT COUNT(*) FROM `leads`')->fetchColumn();
if ($existingLeadCount > 0) {
    echo "Target leads table already contains {$existingLeadCount} rows; skipping duplicate legacy import.\n";
    exit(0);
}

$leadIdMap = [];
$legacyInterviewsByLead = [];
foreach ($legacy->query('SELECT * FROM `interviews`')->fetchAll() as $iv) {
    $legacyInterviewsByLead[(int) $iv['lead_id']] = $iv;
}

$container->db->transaction(static function () use ($legacy, $target, $deptMap, $defaultDeptId, $legacyInterviewsByLead, &$leadIdMap, $now): void {
    $leadIns = $target->prepare(
        'INSERT INTO `leads` (`department_id`, `source`, `name`, `phone_raw`, `phone_e164`, `email`, `city`, `call_status`, `department_stage`, `call_duration`, `ai_notes`, `interest_summary`, `vozon_call_id`, `recording_url`, `transcript`, `follow_up_date`, `followup_consent`, `do_not_call`, `created_at`, `updated_at`)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?)'
    );

    foreach ($legacy->query('SELECT * FROM `leads` ORDER BY id ASC')->fetchAll() as $l) {
        $deptName = (string) ($l['department'] ?: 'HR Calling');
        $deptId = $deptMap[$deptName] ?? $defaultDeptId;
        $source = SourceCatalog::normalize((string) $l['source']);
        $phoneRaw = (string) $l['phone'];
        $phoneE164 = PhoneNormalizer::toE164($phoneRaw) ?? $phoneRaw;
        $callStatus = (string) ($l['call_status'] ?: 'Pending Call');
        $rawStage = (string) ($l['department_stage'] ?: '');

        // Normalize legacy stage drift ('New Lead', 'Contacted', 'Qualified')
        if ($deptName === 'HR Calling') {
            $stage = StageCatalog::isValidStageFor('HR Calling', $rawStage) ? $rawStage : $callStatus;
        } elseif ($deptName === 'HR Interview') {
            if (StageCatalog::isValidStageFor('HR Interview', $rawStage)) {
                $stage = $rawStage;
            } elseif (isset($legacyInterviewsByLead[(int) $l['id']])) {
                $stage = StageCatalog::mapInterviewBoardToHrInterviewStage((string) $legacyInterviewsByLead[(int) $l['id']]['stage']);
            } else {
                $stage = 'Interview Pending';
            }
        } else {
            $stage = StageCatalog::isValidStageFor($deptName, $rawStage) ? $rawStage : StageCatalog::initialStageFor($deptName);
        }

        $leadIns->execute([
            $deptId,
            $source,
            (string) ($l['name'] ?: 'Name unavailable'),
            $phoneRaw,
            $phoneE164,
            (string) ($l['email'] ?? ''),
            (string) ($l['city'] ?? ''),
            $callStatus,
            $stage,
            (int) ($l['call_duration'] ?? 0),
            $l['ai_notes'] ?? null,
            $l['interest_summary'] ?? null,
            (string) ($l['vozon_call_id'] ?? ''),
            $l['recording_url'] ?? null,
            $l['transcript'] ?? null,
            !empty($l['follow_up_date']) ? (string) $l['follow_up_date'] : null,
            (string) ($l['created_at'] ?: $now),
            $now,
        ]);
        $leadIdMap[(int) $l['id']] = (int) $target->lastInsertId();
    }

    // 4. Migrate interviews
    $ivIns = $target->prepare(
        'INSERT INTO `interviews` (`lead_id`, `stage`, `scheduled_date`, `scheduled_time`, `interview_notes`, `created_at`, `updated_at`)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($legacy->query('SELECT * FROM `interviews` ORDER BY id ASC')->fetchAll() as $iv) {
        $newLeadId = $leadIdMap[(int) $iv['lead_id']] ?? null;
        if ($newLeadId === null) {
            continue;
        }
        $ivIns->execute([
            $newLeadId,
            (string) ($iv['stage'] ?: 'Today Total'),
            !empty($iv['scheduled_date']) ? (string) $iv['scheduled_date'] : null,
            !empty($iv['scheduled_time']) ? (string) $iv['scheduled_time'] : null,
            $iv['interview_notes'] ?? null,
            (string) ($iv['created_at'] ?: $now),
            $now,
        ]);
    }

    // 5. Migrate campaigns + contacts_data JSON -> campaign_contacts
    $campIns = $target->prepare(
        'INSERT INTO `campaigns` (`department_id`, `name`, `source_channel`, `status`, `target_audience`, `outbound_provider`, `vozon_agent_id`, `daily_limit`, `concurrency`, `window_start`, `window_end`, `retry_attempts`, `retry_delay_hours`, `first_message_mode`, `detect_voicemail`, `total_contacts`, `contacted_count`, `successful_count`, `failed_count`, `pending_count`, `scheduled_at`, `created_at`, `updated_at`)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ignoreKeyword = $target->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    $ccIns = $target->prepare(
        "{$ignoreKeyword} INTO `campaign_contacts` (`campaign_id`, `lead_id`, `status`, `attempts`, `created_at`, `updated_at`) VALUES (?, ?, ?, 0, ?, ?)"
    );

    foreach ($legacy->query('SELECT * FROM `campaigns` ORDER BY id ASC')->fetchAll() as $c) {
        $cDept = (string) ($c['department'] ?: 'HR Calling');
        $cDeptId = $deptMap[$cDept] ?? $defaultDeptId;
        $cStatus = strtolower((string) ($c['status'] ?: 'draft'));
        $campIns->execute([
            $cDeptId,
            (string) $c['name'],
            SourceCatalog::normalize((string) ($c['data_type'] ?: SourceCatalog::SOURCE_FB)),
            $cStatus,
            (string) $c['target_audience'],
            'vozon',
            (string) ($c['agent_id'] ?? ''),
            max(1, (int) ($c['daily_limit'] ?? 250)),
            max(1, (int) ($c['concurrency'] ?? 3)),
            (string) ($c['window_start'] ?: '09:00'),
            (string) ($c['window_end'] ?: '18:00'),
            max(1, (int) ($c['retry_attempts'] ?? 1)),
            max(1, (int) ($c['retry_delay_hours'] ?? 24)),
            (string) ($c['first_message_mode'] ?: 'model-generated'),
            (int) ($c['detect_voicemail'] ?? 0),
            (int) ($c['total_contacts'] ?? 0),
            (int) ($c['contacted'] ?? 0),
            (int) ($c['successful'] ?? 0),
            (int) ($c['failed'] ?? 0),
            (int) ($c['pending'] ?? 0),
            !empty($c['scheduled_at']) ? (string) $c['scheduled_at'] : null,
            (string) ($c['created_at'] ?: $now),
            $now,
        ]);
        $newCampId = (int) $target->lastInsertId();

        $contacts = json_decode((string) ($c['contacts_data'] ?? '[]'), true);
        if (is_array($contacts)) {
            $ccStatus = $cStatus === 'completed' ? 'completed' : 'pending';
            foreach ($contacts as $contact) {
                if (!is_array($contact)) {
                    continue;
                }
                $oldLid = (int) ($contact['id'] ?? 0);
                $newLid = $leadIdMap[$oldLid] ?? null;
                if ($newLid !== null) {
                    $ccIns->execute([$newCampId, $newLid, $ccStatus, $now, $now]);
                }
            }
        }
    }

    // 6. Migrate calls
    $leadByCallId = [];
    $leadByPhone = [];
    foreach ($target->query('SELECT id, department_id, vozon_call_id, phone_e164 FROM `leads`')->fetchAll() as $nl) {
        if (!empty($nl['vozon_call_id'])) {
            $leadByCallId[(string) $nl['vozon_call_id']] = $nl;
        }
        $leadByPhone[PhoneNormalizer::last10Digits((string) $nl['phone_e164'])] = $nl;
    }

    $callIns = $target->prepare(
        'INSERT INTO `calls` (`provider_call_id`, `lead_id`, `department_id`, `agent_id`, `agent_name`, `from_number`, `to_number`, `direction`, `status`, `duration_sec`, `recording_url`, `transcription`, `analysis_json`, `started_at`, `created_at`, `updated_at`)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $seenCalls = [];
    $callIdMap = [];
    foreach ($legacy->query('SELECT * FROM `calls` ORDER BY id ASC')->fetchAll() as $call) {
        $sid = trim((string) $call['session_id']);
        if ($sid === '' || isset($seenCalls[$sid])) {
            continue;
        }
        $seenCalls[$sid] = true;

        $matchLead = $leadByCallId[$sid] ?? null;
        if ($matchLead === null) {
            $dir = strtolower((string) $call['direction']);
            $phoneCandidate = $dir === 'inbound' ? (string) $call['from_number'] : (string) $call['to_number'];
            $k10 = PhoneNormalizer::last10Digits($phoneCandidate);
            if ($k10 !== '' && isset($leadByPhone[$k10])) {
                $matchLead = $leadByPhone[$k10];
            }
        }

        $callDept = (string) ($call['department'] ?: '');
        $callDeptId = $callDept !== '' && isset($deptMap[$callDept]) ? $deptMap[$callDept] : ($matchLead ? (int) $matchLead['department_id'] : $defaultDeptId);

        $callIns->execute([
            $sid,
            $matchLead ? (int) $matchLead['id'] : null,
            $callDeptId,
            (string) ($call['agent_id'] ?? ''),
            (string) ($call['agent_name'] ?? ''),
            (string) ($call['from_number'] ?? ''),
            (string) ($call['to_number'] ?? ''),
            strtolower((string) ($call['direction'] ?: 'outbound')),
            (string) ($call['status'] ?: 'completed'),
            (int) ($call['duration'] ?? 0),
            $call['recording_url'] ?? null,
            $call['transcription'] ?? null,
            $call['comfort_analysis'] ?? null,
            (string) ($call['start_time'] ?: $now),
            (string) ($call['created_at'] ?: $now),
            $now,
        ]);
        $callIdMap[$sid] = (int) $target->lastInsertId();
    }

    // 7. Migrate call_logs (preserve orphaned lead history with NULL lead_id)
    $logIns = $target->prepare(
        'INSERT INTO `call_logs` (`lead_id`, `call_id`, `provider_call_id`, `duration_sec`, `status_assigned`, `recording_url`, `transcript`, `called_at`)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($legacy->query('SELECT * FROM `call_logs` ORDER BY id ASC')->fetchAll() as $log) {
        $newLid = $leadIdMap[(int) $log['lead_id']] ?? null;
        $providerCallId = trim((string) ($log['vozon_call_id'] ?? ''));
        $newCallId = $providerCallId !== '' ? ($callIdMap[$providerCallId] ?? null) : null;
        $logIns->execute([
            $newLid,
            $newCallId,
            $providerCallId,
            (int) ($log['duration_sec'] ?? 0),
            (string) ($log['status_assigned'] ?: 'Call Received'),
            $log['recording_url'] ?? null,
            $log['transcript'] ?? null,
            (string) ($log['called_at'] ?: $now),
        ]);
    }
});

$counts = [];
foreach (['users', 'departments', 'leads', 'interviews', 'campaigns', 'campaign_contacts', 'calls', 'call_logs'] as $tbl) {
    $counts[$tbl] = (int) $target->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
}
echo "Legacy migration completed successfully:\n" . json_encode($counts, JSON_PRETTY_PRINT) . PHP_EOL;
