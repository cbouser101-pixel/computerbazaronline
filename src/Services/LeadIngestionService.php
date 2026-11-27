<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Core\Database;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\AuditRepository;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;
use LeadOps\Infrastructure\Persistence\JobRepository;
use LeadOps\Infrastructure\Persistence\LeadRepository;
use LeadOps\Security\Sanitizer;

final class LeadIngestionService
{
    private Database $db;
    private LeadRepository $leads;
    private DepartmentRepository $departments;
    private JobRepository $jobs;
    private AuditRepository $audit;

    public function __construct(
        Database $db,
        LeadRepository $leads,
        DepartmentRepository $departments,
        JobRepository $jobs,
        AuditRepository $audit
    ) {
        $this->db = $db;
        $this->leads = $leads;
        $this->departments = $departments;
        $this->jobs = $jobs;
        $this->audit = $audit;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, lead_id?: int, deduplicated?: bool, auto_call_queued?: bool, department?: string, source?: string}
     */
    public function ingest(array $input, bool $enqueueAutoCall = true, ?int $actorUserId = null, string $actorName = 'api', string $ip = ''): array
    {
        $name = Sanitizer::cleanString((string) ($input['name'] ?? ''), 120);
        $phoneRaw = Sanitizer::cleanString((string) ($input['phone'] ?? ''), 40);
        $email = Sanitizer::cleanString((string) ($input['email'] ?? ''), 150);
        $city = Sanitizer::cleanString((string) ($input['city'] ?? ''), 80);

        if ($name === '' || $phoneRaw === '') {
            return ['ok' => false, 'error' => 'Name and phone number are required.'];
        }
        $phoneE164 = PhoneNormalizer::toE164($phoneRaw);
        if ($phoneE164 === null) {
            return ['ok' => false, 'error' => 'Phone number must be a valid local (10-digit) or international E.164 number.'];
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => 'Invalid email format.'];
        }

        $deptName = Sanitizer::cleanString((string) ($input['department'] ?? 'HR Calling'), 100);
        $dept = $this->departments->findByName($deptName) ?? $this->departments->findByName('HR Calling');
        if ($dept === null) {
            return ['ok' => false, 'error' => 'Target department is unavailable.'];
        }
        $deptId = (int) $dept['id'];
        $resolvedDeptName = (string) $dept['name'];
        $source = SourceCatalog::normalize((string) ($input['source'] ?? SourceCatalog::SOURCE_OTHER));
        $initialStage = StageCatalog::initialStageFor($resolvedDeptName);
        $notes = Sanitizer::cleanString((string) ($input['ai_notes'] ?? 'Ingested into LeadOps'), 500);
        $consent = !empty($input['followup_consent']) ? 1 : 0;

        $result = $this->db->transaction(function () use (
            $dept,
            $deptId,
            $resolvedDeptName,
            $source,
            $name,
            $phoneRaw,
            $phoneE164,
            $email,
            $city,
            $initialStage,
            $notes,
            $consent,
            $enqueueAutoCall
        ): array {
            $existing = $this->leads->findByPhoneAndOptionalDepartment($phoneE164, $deptId);
            if ($existing !== null) {
                $existingId = (int) $existing['id'];
                // Fill missing fields if empty, without overwriting real attribution or completed call outcomes
                $pdo = $this->db->pdo();
                $upd = $pdo->prepare(
                    "UPDATE `leads`
                     SET `name` = CASE WHEN `name` = 'Name unavailable' OR `name` = '' THEN ? ELSE `name` END,
                         `email` = CASE WHEN `email` = '' THEN ? ELSE `email` END,
                         `city` = CASE WHEN `city` = '' THEN ? ELSE `city` END,
                         `updated_at` = ?
                     WHERE `id` = ?"
                );
                $upd->execute([$name, $email, $city, Clock::utcNow(), $existingId]);
                return ['lead_id' => $existingId, 'deduplicated' => true, 'queued' => false];
            }

            $leadId = $this->leads->create([
                'department_id' => $deptId,
                'source' => $source,
                'name' => $name,
                'phone_raw' => $phoneRaw,
                'phone_e164' => $phoneE164,
                'email' => $email,
                'city' => $city,
                'call_status' => 'Pending Call',
                'department_stage' => $initialStage,
                'ai_notes' => $notes,
                'followup_consent' => $consent,
            ]);

            $queued = false;
            if ($enqueueAutoCall && (int) $dept['auto_call_enabled'] === 1) {
                $queued = $this->jobs->enqueue(
                    $leadId,
                    $deptId,
                    null,
                    'auto:lead:' . $leadId,
                    'auto_new_lead',
                    1
                );
            }
            return ['lead_id' => $leadId, 'deduplicated' => false, 'queued' => $queued];
        });

        $this->audit->log(
            $actorUserId,
            $actorName,
            $result['deduplicated'] ? 'lead_deduplicated' : 'lead_created',
            'lead',
            (string) $result['lead_id'],
            ['department' => $resolvedDeptName, 'source' => $source, 'auto_call_queued' => $result['queued']],
            $ip
        );

        return [
            'ok' => true,
            'lead_id' => $result['lead_id'],
            'deduplicated' => $result['deduplicated'],
            'auto_call_queued' => $result['queued'],
            'department' => $resolvedDeptName,
            'source' => $source,
        ];
    }
}
