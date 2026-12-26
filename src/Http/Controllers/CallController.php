<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Clock;
use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

final class CallController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function index(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->query('department');
        $groupKey = $req->query('group');

        $selectedDept = null;
        if ($deptName !== '') {
            $selectedDept = $this->c->deptRepo->findByName($deptName);
            if ($selectedDept === null) {
                return Response::redirect('/departments');
            }
            if ($user !== null && !RbacPolicy::canAccessDepartment($user, (int) $selectedDept['id'])) {
                return Response::html($this->c->view->render('errors/403', [
                    'pageTitle' => 'Access Denied',
                    'user' => $user,
                    'departments' => $this->c->deptRepo->allEnabledWithCounts(),
                    'cspNonce' => $this->c->cspNonce,
                ]), 403);
            }
        } elseif ($groupKey !== '' && !isset(StageCatalog::GROUPS[$groupKey])) {
            return Response::redirect('/departments');
        } elseif ($user !== null && !RbacPolicy::isAdmin($user) && !empty($user['department_id'])) {
            $selectedDept = $this->c->deptRepo->findById((int) $user['department_id']);
        }

        $filters = [
            'department_id' => $selectedDept ? (int) $selectedDept['id'] : 0,
            'group_key' => $selectedDept === null ? $groupKey : '',
            'search' => $req->query('search'),
            'agent_id' => $req->query('agent_id'),
            'status' => $req->query('status'),
            'outcome_stage' => $req->query('outcome_stage'),
            'source' => $req->query('source'),
            'origin' => $req->query('origin'),
            'date_preset' => $req->query('date_preset'),
            'direction' => $req->query('direction'),
            'phone' => $req->query('phone'),
            'start_date' => $req->query('start_date'),
            'end_date' => $req->query('end_date'),
        ];

        if ($req->query('export') === 'csv') {
            $rows = $this->c->callRepo->exportFiltered($filters);
            $csvRows = [];
            foreach ($rows as $r) {
                $csvRows[] = [
                    (string) ($r['department_name'] ?: 'Unassigned'),
                    (string) $r['from_number'],
                    (string) $r['to_number'],
                    ucfirst((string) $r['direction']),
                    self::formatMmss((int) $r['duration_sec']),
                    ucfirst((string) $r['status']),
                    (string) $r['agent_name'],
                    Clock::formatUtcToIst((string) $r['started_at'], 'Y-m-d H:i:s'),
                    (string) $r['provider_call_id'],
                ];
            }
            return Response::csv(
                'calls-' . Clock::istTodayDate() . '.csv',
                ['Department', 'Caller Number', 'Called Number', 'Direction', 'Duration', 'Status', 'Agent', 'Started (IST)', 'Call ID'],
                $csvRows
            );
        }

        $page = max(1, (int) $req->query('page', '1'));
        $perPage = 15;
        $data = $this->c->callRepo->listFiltered($filters, $page, $perPage);
        $totalPages = max(1, (int) ceil($data['total'] / $perPage));
        $callPhones = array_map(
            static fn (array $r): string => (string) (strtolower((string) ($r['direction'] ?? 'outbound')) === 'inbound'
                ? ($r['from_number'] ?: $r['to_number'])
                : ($r['to_number'] ?: $r['from_number'])),
            $data['rows']
        );
        $phoneCallCounts = $this->c->callRepo->countByPhones($callPhones);

        if ($req->query('ajax') === '1') {
            $safeCalls = array_map(static function (array $row): array {
                return [
                    'id' => (int) $row['id'],
                    'provider_call_id' => (string) $row['provider_call_id'],
                    'department' => (string) ($row['department_name'] ?: 'Unassigned'),
                    'agent_name' => (string) ($row['agent_name'] ?: $row['agent_id']),
                    'from_number' => (string) $row['from_number'],
                    'to_number' => (string) $row['to_number'],
                    'direction' => (string) $row['direction'],
                    'status' => (string) $row['status'],
                    'duration_formatted' => self::formatMmss((int) $row['duration_sec']),
                    'started_ist' => Clock::formatUtcToIst((string) $row['started_at'], 'M d, H:i'),
                    'has_recording' => !empty($row['recording_url']),
                ];
            }, $data['rows']);

            return Response::json([
                'success' => true,
                'summary' => [
                    'total' => $data['summary']['total'],
                    'done' => $data['summary']['done'],
                    'avg_duration' => self::formatMmss($data['summary']['avg_sec']),
                    'inbound' => $data['summary']['inbound'],
                ],
                'total' => $data['total'],
                'page' => min($page, $totalPages),
                'total_pages' => $totalPages,
                'calls' => $safeCalls,
            ]);
        }

        $title = $selectedDept
            ? ($selectedDept['name'] . ' Call Ledger')
            : ($groupKey !== '' ? (StageCatalog::GROUPS[$groupKey]['label'] . ' Call Ledger') : 'Executive Call Ledger');

        $liveSig = $this->c->callRepo->liveActivitySignature(
            $selectedDept ? (int) $selectedDept['id'] : null,
            (string) $filters['agent_id']
        );
        $stampPath = $this->c->rootPath !== '' ? ($this->c->rootPath . '/storage/vozon_sync.stamp') : '';
        $syncStatus = $this->c->syncService->syncStampStatus(5, $stampPath);

        return Response::html($this->c->view->render('calls/index', [
            'pageTitle' => $title,
            'activeNav' => $selectedDept ? 'dept:' . $selectedDept['slug'] : 'calls',
            'selectedDept' => $selectedDept,
            'groupKey' => $groupKey,
            'filters' => $filters,
            'data' => $data,
            'phoneCallCounts' => $phoneCallCounts,
            'liveSig' => $liveSig,
            'syncStatus' => $syncStatus,
            'page' => min($page, $totalPages),
            'totalPages' => $totalPages,
            'perPage' => $perPage,
            'user' => $user,
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function delete(Request $req): Response
    {
        $user = $this->c->auth->user();
        $callId = (int) $req->postString('call_id', '0');
        $deptName = $req->postString('department');
        $groupKey = $req->postString('group');

        $call = $callId > 0 ? $this->c->callRepo->findById($callId) : null;
        if ($call !== null && $user !== null) {
            $deptId = $call['department_id'] !== null ? (int) $call['department_id'] : 0;
            if ($deptId > 0 && !RbacPolicy::canAccessDepartment($user, $deptId)) {
                $_SESSION['flash_err'] = 'Department access denied.';
                return Response::redirect('/calls');
            }
            $this->c->callRepo->softDelete($callId);
            $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'call_deleted', 'call', (string) $callId, [], $req->ip());
            $_SESSION['flash_msg'] = "Call record #{$callId} archived.";
        }
        $qs = [];
        if ($deptName !== '') {
            $qs['department'] = $deptName;
        } elseif ($groupKey !== '') {
            $qs['group'] = $groupKey;
        }
        $returnTo = trim($req->postString('return_to'));
        if ($returnTo !== '' && str_starts_with($returnTo, '/') && !str_starts_with($returnTo, '//')) {
            return Response::redirect($returnTo);
        }
        return Response::redirect('/calls' . ($qs !== [] ? '?' . http_build_query($qs) : ''));
    }

    public function saveOutcome(Request $req): Response
    {
        $callId = (int) $req->postString('call_id', '0');
        $outcome = $req->postString('outcome');
        $call = $callId > 0 ? $this->c->callRepo->findById($callId) : null;
        $user = $this->c->auth->user();
        if ($call === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) ($call['department_id'] ?? 0))) {
            $_SESSION['flash_err'] = 'Call status could not be saved.';
            return Response::redirect('/department?name=HR+Calling');
        }
        $saved = $this->c->callRepo->saveManualOutcome($callId, $outcome);
        if ($saved === null) {
            $_SESSION['flash_err'] = 'Choose a valid call outcome.';
            return Response::redirect('/department?name=HR+Calling');
        }
        $leadId = (int) ($saved['lead_id'] ?? 0);
        $lead = $leadId > 0 ? $this->c->leadRepo->findById($leadId) : null;
        $isLatestCall = $lead !== null
            && ((string) ($lead['vozon_call_id'] ?? '') === '' || (string) ($lead['vozon_call_id'] ?? '') === (string) $saved['provider_call_id']);
        if ($isLatestCall) {
            $department = $this->c->deptRepo->findById((int) ($saved['department_id'] ?? 0));
            if ($department !== null && StageCatalog::isValidStageFor((string) $department['name'], $outcome)) {
                $this->c->leadRepo->updateStage($leadId, (int) $department['id'], (string) $department['name'], $outcome);
                if ($outcome === 'Interview Interested' && (string) $department['name'] === 'HR Calling') {
                    $this->c->interviewRepo->ensureForLead($leadId, 'Pending Scheduling', 'Marked Interview Interested from HR Calling call outcome.');
                    $hr = $this->c->deptRepo->findByName('HR Interview');
                    if ($hr !== null) {
                        $this->c->leadRepo->moveDepartment($leadId, (int) $department['id'], (int) $hr['id'], 'Interview Pending');
                    }
                }
            }
        }
        $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'call_outcome_manually_marked', 'call', (string) $callId, ['outcome' => $outcome], $req->ip());
        $_SESSION['flash_msg'] = 'Call outcome saved as ' . $outcome . '.';
        $redirect = trim($req->postString('redirect_to'));
        return Response::redirect($redirect !== '' && str_starts_with($redirect, '/') && !str_starts_with($redirect, '//') ? $redirect : '/department?name=HR+Calling');
    }

    public function triggerManual(Request $req): Response
    {
        $user = $this->c->auth->user();
        $leadId = (int) $req->postString('lead_id', '0');
        $lead = $leadId > 0 ? $this->c->leadRepo->findById($leadId) : null;
        if ($lead === null) {
            return Response::json(['success' => false, 'error' => 'Lead not found.'], 404);
        }
        $callingDept = null;
        $callingDeptName = trim($req->postString('department'));
        if ($callingDeptName !== '') {
            $callingDept = $this->c->deptRepo->findByName($callingDeptName);
            if ($callingDept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $callingDept['id'])
                || $this->c->leadRepo->findByIdsForDepartmentCall([$leadId], (int) $callingDept['id'], (string) $callingDept['name']) === []) {
                return Response::json(['success' => false, 'error' => 'Forbidden for this department.'], 403);
            }
        } elseif ($user === null || !RbacPolicy::canAccessDepartment($user, (int) $lead['department_id'])) {
            return Response::json(['success' => false, 'error' => 'Forbidden for this department.'], 403);
        }

        $res = $this->c->dispatchService->triggerManualCall($leadId, (int) $user['id'], (string) $user['username'], $req->ip(), $callingDept);
        $code = (int) ($res['http_code'] ?? 200);
        if (!empty($res['local_call_id'])) {
            $res['audio_proxy_url'] = '/calls/' . (int) $res['local_call_id'] . '/audio';
        }
        return Response::json($res, $code >= 400 ? $code : 200);
    }

    public function syncNow(Request $req): Response
    {
        $user = $this->c->auth->user();
        if ($req->wantsJson() && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $returnTo = trim($req->postString('return_to', '/calls'));
        if ($returnTo === '' || !str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//')) {
            $returnTo = '/calls';
        }
        $full = $req->postString('full', '0') === '1';
        $quick = $req->postString('quick', '0') === '1';
        $hasCalls = (int) $this->c->db->pdo()->query('SELECT COUNT(*) FROM `calls` WHERE `deleted_at` IS NULL')->fetchColumn() > 0;
        $stampPath = $this->c->rootPath !== '' ? ($this->c->rootPath . '/storage/vozon_sync.stamp') : '';
        if ($quick && $hasCalls && !$full) {
            $res = $this->c->syncService->syncIfDue(5, $stampPath);
        } else {
            $res = ($full || !$hasCalls)
                ? $this->c->syncService->syncIncremental($full, 25, 20)
                : $this->c->syncService->syncQuickRecent(100, 15, 10);
            if ($stampPath !== '') {
                $errMsg = !empty($res['success']) ? '' : (string) ($res['error'] ?? 'Vozon sync failed.');
                @file_put_contents(
                    $stampPath,
                    (string) json_encode(['ts' => time(), 'error' => $errMsg])
                );
            }
        }
        if (!empty($res['success'])) {
            $res['calls_analyzed'] = $this->c->callAnalysisService->processPending($quick ? 15 : 80, !$quick);
        }
        if ($full) {
            if ($this->c->vozon->isConfigured()) {
                $this->c->vozon->listAgents(true);
                if (method_exists($this->c->vozon, 'listPhoneNumbers')) {
                    $this->c->vozon->listPhoneNumbers(true);
                }
            }
        }
        $workerRes = $this->dispatchQueuedCallsIfWorkerIdle(!$quick);
        if ($workerRes !== null) {
            $res['dispatched'] = $workerRes;
        }
        if ($req->wantsJson()) {
            $sig = $this->c->callRepo->liveActivitySignature();
            $res['version'] = $sig['version'];
            $res['active_calls'] = $sig['active_calls'];
            return Response::json($res, !empty($res['success']) ? 200 : 503);
        }
        if (!$res['success']) {
            $_SESSION['flash_err'] = 'Vozon sync failed: ' . ($res['error'] ?? 'Check backend VOZON_API_KEY configuration.');
        } else {
            if ($user !== null) {
                $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'vozon_manual_sync', 'calls', 'sync', $res, $req->ip());
            }
            $dispatchNote = '';
            if (is_array($workerRes)) {
                $sent = (int) ($workerRes['sent'] ?? 0);
                $released = (int) ($workerRes['released'] ?? 0);
                $dispErr = trim((string) ($workerRes['last_error'] ?? ''));
                if ($sent > 0) {
                    $dispatchNote = " Dispatched {$sent} queued call(s).";
                } elseif ($dispErr !== '') {
                    $dispatchNote = " Queue dispatch notice: {$dispErr}";
                } elseif ($released > 0) {
                    $dispatchNote = " Released {$released} delayed queued job(s).";
                }
            }
            $_SESSION['flash_msg'] = sprintf(
                'Synced %d Vozon call(s): %d new lead(s), %d updated lead(s).%s',
                (int) $res['calls_synced'],
                (int) $res['created_leads'],
                (int) $res['updated_leads'],
                $dispatchNote
            );
        }
        return Response::redirect($returnTo);
    }

    public function analyzePending(Request $req): Response
    {
        $user = $this->c->auth->user();
        if ($req->wantsJson() && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $returnTo = trim($req->postString('return_to', '/settings'));
        if ($returnTo === '' || !str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//')) {
            $returnTo = '/settings';
        }
        if (!$this->c->callAnalysisService->isConfigured()) {
            $_SESSION['flash_err'] = 'OpenAI API key is not configured in .env or Settings.';
            return $req->wantsJson()
                ? Response::json(['success' => false, 'error' => 'OpenAI API key not configured.'], 400)
                : Response::redirect($returnTo);
        }
        $analyzed = $this->c->callAnalysisService->processPending(80, true);
        $remaining = $this->c->callAnalysisService->pendingCount(true);
        if ($user !== null) {
            $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'openai_batch_analysis', 'calls', 'analyze', [
                'analyzed' => $analyzed,
                'remaining' => $remaining,
                'model' => $this->c->callAnalysisService->model(),
            ], $req->ip());
        }
        if ($req->wantsJson()) {
            return Response::json([
                'success' => true,
                'analyzed' => $analyzed,
                'remaining' => $remaining,
                'model' => $this->c->callAnalysisService->model(),
            ]);
        }
        $_SESSION['flash_msg'] = "OpenAI ({$this->c->callAnalysisService->model()}) analyzed {$analyzed} call(s); {$remaining} pending remaining.";
        return Response::redirect($returnTo);
    }

    public function liveStatus(Request $req): Response
    {
        $user = $this->c->auth->user();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $deptName = trim($req->query('department'));
        $agentId = trim($req->query('agent_id'));
        $deptId = null;

        if ($deptName !== '') {
            $dept = $this->c->deptRepo->findByName($deptName);
            if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
                return Response::json(['success' => false, 'error' => 'Forbidden.'], 403);
            }
            $deptId = (int) $dept['id'];
            if ($agentId === '' && trim((string) ($dept['vozon_agent_id'] ?? '')) !== '') {
                $agentId = trim((string) $dept['vozon_agent_id']);
            }
        } elseif ($user !== null && !RbacPolicy::isAdmin($user) && !empty($user['department_id'])) {
            $deptId = (int) $user['department_id'];
        }

        $sig = $this->c->callRepo->liveActivitySignature($deptId, $agentId);
        $stampPath = $this->c->rootPath !== '' ? ($this->c->rootPath . '/storage/vozon_sync.stamp') : '';
        $syncStatus = $this->c->syncService->syncStampStatus(5, $stampPath);
        $ts = (int) ($syncStatus['ts'] ?? 0);

        $pendingAi = $this->c->callAnalysisService->pendingCount();
        if ($pendingAi > 0 && PHP_SAPI !== 'cli') {
            $analyzed = $this->c->callAnalysisService->processPending(8);
            if ($analyzed > 0) {
                $pendingAi = $this->c->callAnalysisService->pendingCount();
                $sig = $this->c->callRepo->liveActivitySignature($deptId, $agentId);
            }
        }

        $dueQueued = $this->c->jobRepo->countDueQueued();
        return Response::json([
            'success' => true,
            'version' => $sig['version'],
            'total_calls' => $sig['total_calls'],
            'active_calls' => $sig['active_calls'],
            'latest_started_at' => $sig['latest_started_at'],
            'latest_started_ist' => $sig['latest_started_at'] !== '' ? Clock::formatUtcToIst($sig['latest_started_at'], 'j M Y, g:i A') : '-',
            'sync_due' => !empty($syncStatus['due']) || $pendingAi > 0 || $dueQueued > 0,
            'due_queued' => $dueQueued,
            'pending_ai' => $pendingAi,
            'sync_ok' => !empty($syncStatus['success']),
            'sync_error' => (string) ($syncStatus['error'] ?? ''),
            'last_sync_age_sec' => $ts > 0 ? max(0, time() - $ts) : null,
            'can_sync' => $user !== null && RbacPolicy::can($user, 'leads.call'),
        ]);
    }

    public function pollCall(Request $req): Response
    {
        $user = $this->c->auth->user();
        $providerCallId = trim($req->param('id', ''));
        if ($providerCallId === '') {
            return Response::json(['success' => false, 'error' => 'Call ID is required.'], 400);
        }
        $call = $this->c->syncService->refreshSingleCallById($providerCallId);
        if ($call === null) {
            return Response::json(['success' => false, 'error' => 'Call not found yet.'], 404);
        }
        $deptId = $call['department_id'] !== null ? (int) $call['department_id'] : 0;
        if ($deptId > 0 && $user !== null && !RbacPolicy::canAccessDepartment($user, $deptId)) {
            return Response::json(['success' => false, 'error' => 'Forbidden.'], 403);
        }
        $status = strtolower((string) ($call['status'] ?? ''));
        $isTerminal = CallClassifier::isTerminalStatus($status);
        $rawTranscript = (string) ($call['transcription'] ?? '');
        if ($isTerminal && trim($rawTranscript) !== '' && ($call['ai_analysis_status'] ?? '') !== 'done' && $this->c->callAnalysisService->isConfigured()) {
            $this->c->callAnalysisService->processPending(4);
            $call = $this->c->callRepo->findByProviderCallId($providerCallId) ?? $call;
            $rawTranscript = (string) ($call['transcription'] ?? '');
        }
        $turns = CallClassifier::parseTurnsFromRaw($rawTranscript);
        $hasRecording = !empty($call['recording_url']);

        return Response::json([
            'success' => true,
            'local_call_id' => (int) $call['id'],
            'provider_call_id' => (string) $call['provider_call_id'],
            'status' => (string) $call['status'],
            'duration_sec' => (int) ($call['duration_sec'] ?? 0),
            'has_recording' => $hasRecording,
            'audio_proxy_url' => $hasRecording ? ('/calls/' . (int) $call['id'] . '/audio') : '',
            'transcript_turns' => $turns,
            'transcript' => $rawTranscript,
            'is_terminal' => $isTerminal,
        ]);
    }

    public function streamAudio(Request $req): Response
    {
        $user = $this->c->auth->user();
        $callId = (int) $req->param('id', '0');
        $call = $callId > 0 ? $this->c->callRepo->findById($callId) : null;
        if ($call === null) {
            return Response::json(['success' => false, 'error' => 'Call not found.'], 404);
        }
        $deptId = $call['department_id'] !== null ? (int) $call['department_id'] : 0;
        if ($deptId > 0 && $user !== null && !RbacPolicy::canAccessDepartment($user, $deptId)) {
            return Response::json(['success' => false, 'error' => 'Forbidden.'], 403);
        }

        $allowedHosts = (array) $this->c->appConfig->get('vozon.allowed_media_hosts', []);
        $rawUrl = (string) ($call['recording_url'] ?? '');
        $safeUrl = Sanitizer::validateExternalMediaUrl($rawUrl, $allowedHosts);
        $rangeHeader = $req->header('Range');

        // Refresh expired or missing recording URL directly from Vozon API when possible
        $isExpiredSignedUrl = $safeUrl !== null && preg_match('/[?&]expires=(\d+)/i', $safeUrl, $expMatch) && ((int) $expMatch[1] < (time() + 15));
        $media = ($safeUrl !== null && !$isExpiredSignedUrl)
            ? $this->c->vozon->fetchMedia($safeUrl, $rangeHeader !== '' ? $rangeHeader : null, $allowedHosts)
            : ['success' => false, 'status' => 404, 'content_type' => '', 'body' => '', 'error' => 'Recording URL unavailable or expired.'];

        if (
            !$media['success']
            && in_array((int) $media['status'], [401, 403, 404, 410], true)
            && !empty($call['provider_call_id'])
            && $this->c->vozon->isConfigured()
        ) {
            $detail = $this->c->vozon->getCall((string) $call['provider_call_id']);
            if ($detail['success'] && !empty($detail['data'])) {
                $freshUrl = CallClassifier::extractRecordingUrl($detail['data']);
                $freshSafe = Sanitizer::validateExternalMediaUrl($freshUrl, $allowedHosts);
                $freshTranscript = CallClassifier::transcriptText($detail['data']);
                if ($freshSafe !== null || $freshTranscript !== '') {
                    $this->c->db->pdo()->prepare(
                        'UPDATE `calls` SET `recording_url` = COALESCE(NULLIF(?, \'\'), `recording_url`), `transcription` = COALESCE(NULLIF(?, \'\'), `transcription`), `updated_at` = ? WHERE `id` = ?'
                    )->execute([$freshSafe ?? '', $freshTranscript, Clock::utcNow(), $callId]);
                    if ($freshTranscript !== '' && trim($freshTranscript) !== trim((string) ($call['transcription'] ?? ''))) {
                        $this->c->db->pdo()->prepare(
                            "UPDATE `calls` SET `ai_analysis_status` = 'pending', `ai_analysis_hash` = NULL,
                             `ai_analysis_attempts` = 0, `ai_analysis_locked_until` = NULL, `ai_analysis_error` = NULL
                             WHERE `id` = ?"
                        )->execute([$callId]);
                    }
                    if (!empty($call['lead_id'])) {
                        $this->c->db->pdo()->prepare(
                            'UPDATE `leads` SET `recording_url` = COALESCE(NULLIF(?, \'\'), `recording_url`), `transcript` = COALESCE(NULLIF(?, \'\'), `transcript`), `updated_at` = ? WHERE `id` = ?'
                        )->execute([$freshSafe ?? '', $freshTranscript, Clock::utcNow(), (int) $call['lead_id']]);
                    }
                }
                if ($freshSafe !== null) {
                    $media = $this->c->vozon->fetchMedia($freshSafe, $rangeHeader !== '' ? $rangeHeader : null, $allowedHosts);
                }
            }
        }

        if (!$media['success']) {
            return Response::json(['success' => false, 'error' => $media['error']], (int) $media['status']);
        }

        $body = $media['body'];
        $totalLen = strlen($body);
        $contentType = $media['content_type'];
        $statusCode = (int) $media['status'];
        $isDownload = $req->query('download') === '1';
        $ext = match (strtolower(trim(explode(';', $contentType)[0]))) {
            'audio/ogg', 'audio/opus' => 'ogg',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/mp4', 'audio/m4a' => 'm4a',
            'audio/webm' => 'webm',
            default => 'mp3',
        };
        $disposition = ($isDownload ? 'attachment' : 'inline') . '; filename="call-' . $callId . '.' . $ext . '"';

        $headers = [
            'Content-Type' => $contentType,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, max-age=300',
        ];

        if ($statusCode === 206 && !empty($media['content_range'])) {
            $headers['Content-Range'] = (string) $media['content_range'];
            $headers['Content-Length'] = (string) $totalLen;
        } elseif ($rangeHeader !== '' && $totalLen > 0 && preg_match('/^bytes=(\d+)-(\d*)$/i', trim($rangeHeader), $rm)) {
            $start = (int) $rm[1];
            $end = $rm[2] !== '' ? min((int) $rm[2], $totalLen - 1) : ($totalLen - 1);
            if ($start <= $end && $start < $totalLen) {
                $body = substr($body, $start, $end - $start + 1);
                $statusCode = 206;
                $headers['Content-Range'] = "bytes {$start}-{$end}/{$totalLen}";
                $headers['Content-Length'] = (string) strlen($body);
            } else {
                return Response::stream(416, ['Content-Range' => "bytes */{$totalLen}"], static function (): void {});
            }
        } else {
            $headers['Content-Length'] = (string) $totalLen;
        }

        return Response::stream($statusCode, $headers, static function () use ($body): void {
            echo $body;
        });
    }

    /** @return array<string, mixed>|null */
    private function dispatchQueuedCallsIfWorkerIdle(bool $force = false): ?array
    {
        if ($this->c->rootPath === '') {
            return null;
        }
        $hbPath = $this->c->rootPath . '/storage/worker-heartbeat.json';
        if (!$force && is_file($hbPath)) {
            $hb = json_decode((string) @file_get_contents($hbPath), true);
            $minGap = $this->c->jobRepo->countDueQueued() > 0 ? 3 : 10;
            if (is_array($hb) && (time() - (int) ($hb['ts'] ?? 0)) < $minGap) {
                return null;
            }
        }
        $lockPath = $this->c->rootPath . '/storage/leadops_worker.lock';
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false || !@flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock !== false) {
                @fclose($lock);
            }
            return null;
        }
        try {
            $released = $force ? $this->c->jobRepo->releaseDelayedJobs() : 0;
            if ($this->c->vozon->isConfigured()) {
                $this->c->syncService->refreshActiveCalls(10, 5);
            }
            $this->c->crmPullService->syncDueConnectors(3);
            $this->c->campaignService->processDueScheduledCampaigns();
            $this->c->orderAutomationService->reconcile(50);
            $batchSize = min(10, max(1, (int) $this->c->appConfig->get('worker.batch_size', 10)));
            $dispatched = $this->c->dispatchService->dispatchDueJobs($batchSize, 'web-sync', null, 20);
            if ($this->c->callAnalysisService->isConfigured()) {
                $this->c->callAnalysisService->processPending(15);
            }
            $dispatched['released'] = $released;
            @file_put_contents($hbPath, json_encode(['ts' => time(), 'last_error' => $dispatched['last_error'] ?? '', 'source' => 'web_sync']), LOCK_EX);
            return $dispatched;
        } catch (\Throwable $e) {
            $this->c->logger->warning('Web sync queue dispatch failed', ['error' => $e->getMessage()]);
            return null;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    public static function formatMmss(int $sec): string
    {
        if ($sec <= 0) {
            return '00:00';
        }
        return sprintf('%02d:%02d', intdiv($sec, 60), $sec % 60);
    }
}
