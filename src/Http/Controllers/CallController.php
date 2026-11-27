<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Clock;
use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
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

        return Response::html($this->c->view->render('calls/index', [
            'pageTitle' => $title,
            'activeNav' => $selectedDept ? 'dept:' . $selectedDept['slug'] : 'calls',
            'selectedDept' => $selectedDept,
            'groupKey' => $groupKey,
            'filters' => $filters,
            'data' => $data,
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
        return Response::redirect('/calls' . ($qs !== [] ? '?' . http_build_query($qs) : ''));
    }

    public function triggerManual(Request $req): Response
    {
        $user = $this->c->auth->user();
        $leadId = (int) $req->postString('lead_id', '0');
        $lead = $leadId > 0 ? $this->c->leadRepo->findById($leadId) : null;
        if ($lead === null) {
            return Response::json(['success' => false, 'error' => 'Lead not found.'], 404);
        }
        if ($user === null || !RbacPolicy::canAccessDepartment($user, (int) $lead['department_id'])) {
            return Response::json(['success' => false, 'error' => 'Forbidden for this department.'], 403);
        }

        $res = $this->c->dispatchService->triggerManualCall($leadId, (int) $user['id'], (string) $user['username'], $req->ip());
        $code = (int) ($res['http_code'] ?? 200);
        if (!empty($res['local_call_id'])) {
            $res['audio_proxy_url'] = '/calls/' . (int) $res['local_call_id'] . '/audio';
        }
        return Response::json($res, $code >= 400 ? $code : 200);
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
        $safeUrl = Sanitizer::validateExternalMediaUrl((string) ($call['recording_url'] ?? ''), $allowedHosts);
        if ($safeUrl === null) {
            return Response::json(['success' => false, 'error' => 'Recording URL unavailable or rejected by media host allowlist.'], 404);
        }

        $media = $this->c->vozon->fetchMedia($safeUrl);
        if (!$media['success']) {
            return Response::json(['success' => false, 'error' => $media['error']], $media['status']);
        }

        $body = $media['body'];
        $contentType = $media['content_type'];
        return Response::stream(200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($body),
            'Content-Disposition' => 'inline; filename="call-' . $callId . '.audio"',
            'Cache-Control' => 'private, max-age=300',
        ], static function () use ($body): void {
            echo $body;
        });
    }

    public static function formatMmss(int $sec): string
    {
        if ($sec <= 0) {
            return '00:00';
        }
        return sprintf('%02d:%02d', intdiv($sec, 60), $sec % 60);
    }
}
