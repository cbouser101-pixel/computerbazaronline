<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Clock;
use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

final class LeadController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function directory(Request $req): Response
    {
        $user = $this->c->auth->user();
        $depts = $this->c->deptRepo->allEnabledWithCounts();
        $deptParam = $req->query('department', 'HR Calling');

        $selectedDept = null;
        if ($deptParam !== 'all') {
            $selectedDept = $this->c->deptRepo->findByName($deptParam) ?? $this->c->deptRepo->findByName('HR Calling');
            if ($selectedDept !== null && $user !== null && !RbacPolicy::canAccessDepartment($user, (int) $selectedDept['id'])) {
                return Response::html($this->c->view->render('errors/403', [
                    'pageTitle' => 'Access Denied',
                    'user' => $user,
                    'departments' => $depts,
                    'cspNonce' => $this->c->cspNonce,
                ]), 403);
            }
        } elseif ($user !== null && !RbacPolicy::isAdmin($user) && !empty($user['department_id'])) {
            $selectedDept = $this->c->deptRepo->findById((int) $user['department_id']);
        }

        $deptId = $selectedDept ? (int) $selectedDept['id'] : 0;
        $deptLabel = $selectedDept ? (string) $selectedDept['name'] : 'All Departments';

        $filters = [
            'department_id' => $deptId,
            'source' => $req->query('source'),
            'status' => $req->query('status'),
            'interest' => $req->query('interest'),
            'followup' => $req->query('followup'),
            'city' => $req->query('city'),
            'duration' => $req->query('duration'),
            'date_from' => $req->query('date_from'),
            'date_to' => $req->query('date_to'),
            'q' => $req->query('q'),
            'sort' => $req->query('sort', 'id_desc'),
        ];

        $export = $req->query('export');
        if ($export === 'filtered' || $export === 'full' || $export === 'csv' || $export === 'all') {
            $exportFilters = ($export === 'full' || $export === 'all') ? ['department_id' => $deptId] : $filters;
            $rows = $this->c->leadRepo->exportDirectory($exportFilters);
            $csvRows = [];
            foreach ($rows as $r) {
                $csvRows[] = [
                    (int) $r['id'],
                    (string) $r['department_name'],
                    (string) $r['source'],
                    (string) $r['name'],
                    (string) $r['phone_e164'],
                    (string) $r['email'],
                    (string) $r['city'],
                    (string) $r['call_status'],
                    (string) $r['department_stage'],
                    (int) $r['call_duration'],
                    (string) ($r['interest_summary'] ?: $r['ai_notes']),
                    (string) ($r['follow_up_date'] ?: 'None'),
                    Clock::formatUtcToIst((string) $r['created_at'], 'Y-m-d H:i:s'),
                    (string) $r['transcript'],
                ];
            }
            return Response::csv(
                'contacts-' . ($export === 'full' ? 'full-' : 'filtered-') . Clock::istTodayDate() . '.csv',
                ['Contact ID', 'Department', 'Source', 'Full Name', 'Phone (E.164)', 'Email', 'City', 'Call Status', 'Department Stage', 'Duration (s)', 'AI Notes', 'Follow-Up Date', 'Created (IST)', 'Transcript'],
                $csvRows
            );
        }

        $perPageParam = $req->query('per_page', '25');
        $perPage = in_array((int) $perPageParam, [25, 50, 100], true) ? (int) $perPageParam : 25;
        $page = max(1, (int) $req->query('page', '1'));
        $result = $this->c->leadRepo->searchDirectory($filters, $page, $perPage);
        $totalPages = max(1, (int) ceil($result['total'] / $perPage));
        $phoneCallCounts = $this->c->callRepo->countByPhones(array_map(
            static fn (array $r): string => (string) ($r['phone_e164'] ?? ''),
            $result['rows']
        ));

        return Response::html($this->c->view->render('contacts/index', [
            'pageTitle' => $deptLabel . ' Directory',
            'activeNav' => $selectedDept ? 'dept:' . $selectedDept['slug'] : 'contacts',
            'selectedDept' => $selectedDept,
            'deptParam' => $selectedDept ? (string) $selectedDept['name'] : 'all',
            'filters' => $filters,
            'perPage' => $perPage,
            'page' => min($page, $totalPages),
            'totalPages' => $totalPages,
            'result' => $result,
            'phoneCallCounts' => $phoneCallCounts,
            'sources' => SourceCatalog::CANONICAL_SOURCES,
            'user' => $user,
            'departments' => $depts,
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function quickAdd(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept !== null && $user !== null && !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Access denied for target department.';
            return Response::redirect('/contacts');
        }

        $orderFields = [];
        foreach (['order_id', 'tracking_number', 'courier_name', 'current_location', 'tracking_updated_at', 'hold_reason', 'expected_delivery_date', 'order_status', 'order_completed_at', 'order_amount', 'payment_status', 'customer_type', 'interested_product', 'budget', 'customer_requirement'] as $field) {
            $value = trim($req->postString($field));
            if ($value !== '') {
                $orderFields[$field] = Sanitizer::cleanString($value, 250);
            }
        }
        $res = $this->c->ingestionService->ingest([
            'name' => $req->postString('name'),
            'phone' => $req->postString('phone'),
            'email' => $req->postString('email'),
            'city' => $req->postString('city'),
            'source' => $req->postString('source', SourceCatalog::SOURCE_OTHER),
            'department' => $deptName,
            'followup_consent' => $req->postString('followup_consent') === '1',
            'ai_notes' => 'Manual Entry',
            'department_stage' => $req->postString('department_stage'),
            'external_id' => $req->postString('external_id', (string) ($orderFields['order_id'] ?? '')),
            'custom_fields' => $orderFields,
        ], $req->postString('auto_call', '1') === '1', (int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), $req->ip(), null, 'manual');

        if (!$res['ok']) {
            $_SESSION['flash_err'] = $res['error'] ?? 'Unable to save contact.';
        } elseif (!empty($res['deduplicated'])) {
            $_SESSION['flash_msg'] = 'Existing contact updated cleanly (deduplicated by phone number).';
        } else {
            $_SESSION['flash_msg'] = 'Contact saved.' . (!empty($res['auto_call_queued']) ? ' Automatic call queued for background worker.' : '');
        }
        return Response::redirect($this->safeRedirectTarget($req, '/contacts?department=' . rawurlencode($deptName)));
    }

    public function updateName(Request $req): Response
    {
        $user = $this->c->auth->user();
        $leadId = (int) $req->postString('lead_id', '0');
        $deptName = $req->postString('department', 'HR Calling');
        $name = Sanitizer::cleanString($req->postString('name'), 120);
        if ($leadId > 0 && $name !== '' && $name !== 'Name unavailable') {
            $lead = $this->c->leadRepo->findById($leadId);
            if ($lead !== null && $user !== null && RbacPolicy::canAccessDepartment($user, (int) $lead['department_id'])) {
                $this->c->leadRepo->updateName($leadId, $name, (int) $lead['department_id']);
                $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_name_updated', 'lead', (string) $leadId, ['name' => $name], $req->ip());
                $_SESSION['flash_msg'] = 'Contact name updated.';
            }
        }
        return Response::redirect($this->safeRedirectTarget($req, '/contacts?department=' . rawurlencode($deptName)));
    }

    public function delete(Request $req): Response
    {
        $user = $this->c->auth->user();
        $leadId = (int) $req->postString('lead_id', '0');
        $deptName = $req->postString('department', 'HR Calling');
        $lead = $leadId > 0 ? $this->c->leadRepo->findById($leadId) : null;
        if ($lead !== null && $user !== null && RbacPolicy::canAccessDepartment($user, (int) $lead['department_id'])) {
            $this->c->leadRepo->softDelete($leadId, (int) $lead['department_id']);
            $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_deleted', 'lead', (string) $leadId, [], $req->ip());
            $_SESSION['flash_msg'] = "Contact #{$leadId} archived.";
        }
        return Response::redirect($this->safeRedirectTarget($req, '/contacts?department=' . rawurlencode($deptName)));
    }

    public function queueFollowups(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/contacts');
        }
        $count = $this->c->leadRepo->queueTwoDayFollowUps((int) $dept['id'], false);
        $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'followups_queued', 'department', (string) $dept['id'], ['count' => $count], $req->ip());
        $_SESSION['flash_msg'] = "Scheduled 2-day follow-up review for {$count} Not Interested contact(s).";
        return Response::redirect($this->safeRedirectTarget($req, '/contacts?department=' . rawurlencode($deptName)));
    }

    public function toggleDnc(Request $req): Response
    {
        $user = $this->c->auth->user();
        $leadId = (int) $req->postString('lead_id', '0');
        $deptName = $req->postString('department', 'HR Calling');
        $lead = $leadId > 0 ? $this->c->leadRepo->findById($leadId) : null;
        if ($lead !== null && $user !== null && RbacPolicy::canAccessDepartment($user, (int) $lead['department_id'])) {
            $nextDnc = (int) $lead['do_not_call'] !== 1;
            $this->c->leadRepo->setComplianceFlags($leadId, $nextDnc, (int) $lead['followup_consent'] === 1);
            $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_dnc_toggled', 'lead', (string) $leadId, ['do_not_call' => $nextDnc], $req->ip());
            $_SESSION['flash_msg'] = $nextDnc ? 'Contact marked Do Not Call.' : 'Do Not Call flag removed.';
        }
        return Response::redirect($this->safeRedirectTarget($req, '/contacts?department=' . rawurlencode($deptName)));
    }

    private function safeRedirectTarget(Request $req, string $fallback): string
    {
        $target = trim($req->postString('redirect_to'));
        if ($target !== '' && str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return $target;
        }
        return $fallback;
    }

    public function campaignPrefill(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Invalid department.';
            return Response::redirect('/contacts');
        }
        $rawIds = json_decode($req->postString('selected_ids', '[]'), true);
        $ids = is_array($rawIds) ? array_map('intval', $rawIds) : [];
        $validLeads = $this->c->leadRepo->findByIdsInDepartment($ids, (int) $dept['id']);
        if ($validLeads === []) {
            $_SESSION['flash_err'] = 'Select at least one valid contact from ' . $dept['name'] . '.';
            return Response::redirect('/contacts?department=' . rawurlencode($deptName));
        }
        $_SESSION['campaign_prefill_ids'] = array_map(static fn (array $r): int => (int) $r['id'], $validLeads);
        return Response::redirect('/campaigns?new_from_contacts=1&department=' . rawurlencode((string) $dept['name']));
    }
}
