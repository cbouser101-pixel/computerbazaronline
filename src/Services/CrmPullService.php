<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Logger;
use LeadOps\Infrastructure\Persistence\AuditRepository;
use LeadOps\Infrastructure\Persistence\CrmConnectorRepository;
use LeadOps\Security\Sanitizer;

final class CrmPullService
{
    private CrmConnectorRepository $connectors;
    private LeadIngestionService $ingestion;
    private AuditRepository $audit;
    private Logger $logger;
    private bool $isProduction;
    /** @var callable|null */
    private $httpFetcher;

    public function __construct(
        CrmConnectorRepository $connectors,
        LeadIngestionService $ingestion,
        AuditRepository $audit,
        Logger $logger,
        bool $isProduction = false,
        ?callable $httpFetcher = null
    ) {
        $this->connectors = $connectors;
        $this->ingestion = $ingestion;
        $this->audit = $audit;
        $this->logger = $logger;
        $this->isProduction = $isProduction;
        $this->httpFetcher = $httpFetcher;
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function validateUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return ['ok' => false, 'error' => 'Enter a valid http:// or https:// CRM endpoint URL.'];
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['ok' => false, 'error' => 'CRM endpoint URL must use http:// or https://.'];
        }
        if ($this->isProduction && $scheme !== 'https') {
            return ['ok' => false, 'error' => 'HTTPS is required for CRM endpoints in production.'];
        }
        if ($this->isProduction) {
            if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local')) {
                return ['ok' => false, 'error' => 'Private or local CRM hosts are blocked in production.'];
            }
            $ip = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : gethostbyname($host);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return ['ok' => false, 'error' => 'CRM endpoint resolves to a private or reserved IP address.'];
            }
        }
        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $connector
     * @return array{ok: bool, error?: string, http_code?: int, total_found?: int, preview?: list<array<string, mixed>>}
     */
    public function testConnector(array $connector): array
    {
        $url = (string) ($connector['endpoint_url'] ?? '');
        $valid = $this->validateUrl($url);
        if (!$valid['ok']) {
            return $valid;
        }

        $fetch = $this->fetchRemote($connector);
        if (!$fetch['ok']) {
            return [
                'ok' => false,
                'error' => $fetch['error'],
                'http_code' => $fetch['http_code'],
            ];
        }

        $rows = $this->parseResponseBody($fetch['body'], $fetch['content_type'], (string) ($connector['data_path'] ?? ''));
        $fieldMap = self::decodeFieldMap((string) ($connector['field_map_json'] ?? '{}'));
        $deptName = (string) ($connector['department_name'] ?? 'HR Calling');
        $defaultSource = (string) ($connector['default_source'] ?? 'Client CRM');

        $preview = [];
        foreach (array_slice($rows, 0, 5) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $preview[] = self::normalizeLeadRow($row, $fieldMap, $deptName, $defaultSource);
        }

        return [
            'ok' => true,
            'http_code' => $fetch['http_code'],
            'total_found' => count($rows),
            'preview' => $preview,
        ];
    }

    /**
     * @return array{ok: bool, error?: string, fetched: int, created: int, deduplicated: int, failed: int, queued_calls: int}
     */
    public function syncConnector(
        int $connectorId,
        string $triggerType = 'manual',
        ?int $actorUserId = null,
        string $actorName = 'worker',
        string $ip = ''
    ): array {
        $connector = $this->connectors->findById($connectorId);
        if ($connector === null) {
            return ['ok' => false, 'error' => 'CRM connector not found.', 'fetched' => 0, 'created' => 0, 'deduplicated' => 0, 'failed' => 0, 'queued_calls' => 0];
        }

        $interval = max(1, (int) ($connector['sync_interval_minutes'] ?? 15));
        $deptId = (int) $connector['department_id'];
        $deptName = (string) ($connector['department_name'] ?? 'HR Calling');
        $defaultSource = (string) ($connector['default_source'] ?? 'Client CRM');
        $autoCall = (int) ($connector['auto_call_enabled'] ?? 1) === 1;

        $valid = $this->validateUrl((string) ($connector['endpoint_url'] ?? ''));
        if (!$valid['ok']) {
            $err = (string) ($valid['error'] ?? 'Invalid CRM URL.');
            $this->connectors->recordSyncResult($connectorId, 'error', 0, 0, $err, $interval);
            $this->connectors->logSync($connectorId, $deptId, 'pull', $triggerType, 'error', 0, 0, 0, 0, $err);
            return ['ok' => false, 'error' => $err, 'fetched' => 0, 'created' => 0, 'deduplicated' => 0, 'failed' => 0, 'queued_calls' => 0];
        }

        $fetch = $this->fetchRemote($connector);
        if (!$fetch['ok']) {
            $err = $fetch['error'];
            $this->connectors->recordSyncResult($connectorId, 'error', 0, 0, $err, $interval);
            $this->connectors->logSync($connectorId, $deptId, 'pull', $triggerType, 'error', 0, 0, 0, 0, $err);
            $this->logger->warning('CRM pull connector failed', ['connector_id' => $connectorId, 'error' => $err]);
            return ['ok' => false, 'error' => $err, 'fetched' => 0, 'created' => 0, 'deduplicated' => 0, 'failed' => 0, 'queued_calls' => 0];
        }

        $rows = $this->parseResponseBody($fetch['body'], $fetch['content_type'], (string) ($connector['data_path'] ?? ''));
        $fieldMap = self::decodeFieldMap((string) ($connector['field_map_json'] ?? '{}'));

        $fetched = count($rows);
        $created = 0;
        $dedup = 0;
        $failed = 0;
        $queuedCalls = 0;
        $firstError = '';

        foreach ($rows as $row) {
            if (!is_array($row)) {
                $failed++;
                continue;
            }
            $mapped = self::normalizeLeadRow($row, $fieldMap, $deptName, $defaultSource);
            $res = $this->ingestion->ingest(
                $mapped,
                $autoCall,
                $actorUserId,
                'crm_pull:' . $connectorId . ':' . $actorName,
                $ip,
                null,
                'crm',
                $connectorId
            );
            if (!$res['ok']) {
                $failed++;
                if ($firstError === '') {
                    $firstError = (string) ($res['error'] ?? 'Lead validation failed.');
                }
                continue;
            }
            if (!empty($res['deduplicated'])) {
                $dedup++;
            } else {
                $created++;
            }
            if (!empty($res['auto_call_queued'])) {
                $queuedCalls++;
            }
        }

        $status = $failed > 0 && $created === 0 && $dedup === 0 ? 'error' : ($failed > 0 ? 'partial' : 'ok');
        $summary = sprintf(
            'Fetched %d, created %d, deduplicated %d, failed %d, calls queued %d%s',
            $fetched,
            $created,
            $dedup,
            $failed,
            $queuedCalls,
            $firstError !== '' ? (' (' . $firstError . ')') : ''
        );

        $this->connectors->recordSyncResult($connectorId, $status === 'error' ? 'error' : 'ok', $fetched, $created, $firstError, $interval);
        $this->connectors->logSync($connectorId, $deptId, 'pull', $triggerType, $status, $fetched, $created, $dedup, $failed, $summary);
        $this->audit->log($actorUserId, $actorName, 'crm_connector.synced', 'crm_connector', (string) $connectorId, [
            'department' => $deptName,
            'trigger' => $triggerType,
            'fetched' => $fetched,
            'created' => $created,
            'deduplicated' => $dedup,
            'failed' => $failed,
            'queued_calls' => $queuedCalls,
        ], $ip);

        return [
            'ok' => $status !== 'error',
            'error' => $status === 'error' ? $firstError : '',
            'fetched' => $fetched,
            'created' => $created,
            'deduplicated' => $dedup,
            'failed' => $failed,
            'queued_calls' => $queuedCalls,
        ];
    }

    /**
     * @return array{connectors_run: int, leads_created: int, leads_fetched: int}
     */
    public function syncDueConnectors(int $limit = 5): array
    {
        $due = $this->connectors->listDue($limit);
        $run = 0;
        $created = 0;
        $fetched = 0;
        foreach ($due as $conn) {
            $res = $this->syncConnector((int) $conn['id'], 'worker', null, 'worker', '');
            $run++;
            $created += $res['created'];
            $fetched += $res['fetched'];
        }
        return ['connectors_run' => $run, 'leads_created' => $created, 'leads_fetched' => $fetched];
    }

    /**
     * Normalize an incoming CRM row (for both Pull Connectors and Common Push API).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fieldMap
     * @return array<string, mixed>
     */
    public static function normalizeLeadRow(array $row, array $fieldMap, string $departmentName, string $defaultSource): array
    {
        $name = self::pickValue($row, (string) ($fieldMap['name'] ?? ''), [
            'name', 'full_name', 'fullname', 'candidate_name', 'customer_name', 'contact_name', 'lead_name', 'client_name',
            'customer.name', 'shipping.name', 'billing.name',
        ]);
        if ($name === '') {
            $fn = self::pickValue($row, '', ['first_name', 'customer.first_name', 'billing.first_name']);
            $ln = self::pickValue($row, '', ['last_name', 'customer.last_name', 'billing.last_name']);
            $name = trim($fn . ' ' . $ln);
        }
        $phone = self::pickValue($row, (string) ($fieldMap['phone'] ?? ''), [
            'phone', 'mobile', 'phone_number', 'mobile_number', 'contact_number', 'whatsapp', 'tel', 'phone_e164',
            'customer.phone', 'customer.mobile', 'shipping.phone', 'billing.phone',
        ]);
        $email = self::pickValue($row, (string) ($fieldMap['email'] ?? ''), [
            'email', 'email_address', 'mail', 'customer.email', 'billing.email',
        ]);
        $city = self::pickValue($row, (string) ($fieldMap['city'] ?? ''), [
            'city', 'location', 'work_location', 'area', 'state', 'customer.city', 'shipping.city', 'billing.city',
        ]);
        $externalId = self::pickValue($row, (string) ($fieldMap['external_id'] ?? ''), [
            'external_id', 'crm_lead_id', 'lead_id', 'id', 'record_id', 'order_id', 'invoice_id', 'ticket_id',
        ]);
        $source = self::pickValue($row, (string) ($fieldMap['source'] ?? ''), [
            'source', 'lead_source', 'channel', 'utm_source',
        ]);
        if ($source === '') {
            $source = $defaultSource;
        }
        $notes = self::pickValue($row, (string) ($fieldMap['ai_notes'] ?? ''), [
            'ai_notes', 'notes', 'remarks', 'description',
        ]);

        $customFields = [];
        if (isset($row['custom_fields']) && is_array($row['custom_fields'])) {
            foreach ($row['custom_fields'] as $k => $v) {
                if (is_string($k) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $k) && (is_scalar($v) || $v === null)) {
                    $customFields[$k] = $v;
                }
            }
        }

        $mappedCustom = $fieldMap['custom_fields'] ?? [];
        if (is_string($mappedCustom) && trim($mappedCustom) !== '') {
            $mappedCustom = array_values(array_filter(array_map('trim', explode(',', $mappedCustom)), static fn (string $v): bool => $v !== ''));
        }
        if (is_array($mappedCustom)) {
            foreach ($mappedCustom as $targetKey => $sourcePath) {
                if (!is_string($sourcePath) || trim($sourcePath) === '') {
                    continue;
                }
                $destKey = is_string($targetKey) ? $targetKey : preg_replace('/[^A-Za-z0-9_]/', '_', $sourcePath);
                if (!is_string($destKey) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $destKey)) {
                    continue;
                }
                $val = self::getByDotPath($row, $sourcePath);
                if (is_scalar($val) || $val === null) {
                    $customFields[$destKey] = $val;
                }
            }
        }

        // Also capture any extra top-level scalar fields automatically into custom_fields
        $reservedLower = [
            'name', 'full_name', 'fullname', 'candidate_name', 'customer_name', 'contact_name', 'lead_name', 'client_name',
            'phone', 'mobile', 'phone_number', 'mobile_number', 'contact_number', 'whatsapp', 'tel', 'phone_e164',
            'email', 'email_address', 'mail',
            'city', 'location', 'work_location', 'area', 'state',
            'external_id', 'crm_lead_id', 'lead_id', 'id', 'record_id',
            'source', 'lead_source', 'channel', 'utm_source',
            'department', 'department_code', 'ai_notes', 'notes', 'remarks', 'description',
            'followup_consent', 'do_not_call', 'custom_fields', 'leads',
        ];
        foreach ($row as $k => $v) {
            if (!is_string($k) || count($customFields) >= 50) {
                continue;
            }
            if (in_array(strtolower($k), $reservedLower, true)) {
                continue;
            }
            if (is_array($v) && in_array(strtolower($k), ['order', 'payment', 'parcel', 'shipment', 'variables', 'data', 'meta', 'customer'], true)) {
                $prefix = strtolower($k) === 'variables' ? '' : (strtolower($k) . '_');
                foreach ($v as $nk => $nv) {
                    if (!is_string($nk) || count($customFields) >= 50 || (!is_scalar($nv) && $nv !== null)) {
                        continue;
                    }
                    $nKey = preg_replace('/[^A-Za-z0-9_]/', '_', trim($prefix . $nk));
                    if (is_string($nKey) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $nKey) && !array_key_exists($nKey, $customFields)) {
                        $customFields[$nKey] = $nv;
                    }
                }
                continue;
            }
            if (!is_scalar($v) && $v !== null) {
                continue;
            }
            $cleanKey = preg_replace('/[^A-Za-z0-9_]/', '_', trim($k));
            if (is_string($cleanKey) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $cleanKey) && !array_key_exists($cleanKey, $customFields)) {
                $customFields[$cleanKey] = $v;
            }
        }

        $customFields = self::canonicalOrderFields($customFields);
        if (strcasecmp($departmentName, 'Parcel') === 0 && trim((string) ($customFields['current_location'] ?? '')) === '') {
            $fallbackLoc = self::pickValue($row, (string) ($fieldMap['current_location'] ?? ''), ['location', 'hub', 'parcel.location', 'shipment.location']);
            if ($fallbackLoc !== '') {
                $customFields['current_location'] = $fallbackLoc;
            }
        }
        if (!empty($fieldMap['department_stage'])) {
            $row['department_stage'] = self::pickValue($row, (string) $fieldMap['department_stage'], []);
        }
        $resolvedStage = self::resolveIncomingStage($departmentName, $row, $customFields);
        if ($resolvedStage !== '') {
            if (strcasecmp($departmentName, 'Sales') === 0 && !isset($customFields['lead_type'])) {
                $customFields['lead_type'] = $resolvedStage === 'Failed Payment' ? 'Failed Payment' : 'Sales Customer';
            } elseif (strcasecmp($departmentName, 'Parcel') === 0 && in_array($resolvedStage, ['On the Way', 'Hold'], true)) {
                $customFields['lead_type'] = $resolvedStage === 'Hold' ? 'Hold' : 'On the Way';
            }
        }

        $result = [
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'city' => $city,
            'department' => $departmentName,
            'source' => $source,
            'external_id' => $externalId,
            'followup_consent' => $row['followup_consent'] ?? false,
            'do_not_call' => $row['do_not_call'] ?? false,
            'custom_fields' => $customFields,
        ];
        if ($resolvedStage !== '') {
            $result['department_stage'] = $resolvedStage;
        }
        if ($notes !== '') {
            $result['ai_notes'] = $notes;
        }
        return $result;
    }

    /**
     * Maps CRM order/payment/parcel/stage fields to a valid department stage.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $customFields
     */
    private static function resolveIncomingStage(string $departmentName, array $row, array $customFields): string
    {
        $rawStage = trim((string) ($row['department_stage'] ?? ($row['stage'] ?? ($row['status'] ?? ''))));
        $hint = strtolower(trim(implode(' ', array_filter([
            $rawStage,
            (string) ($row['lead_type'] ?? ($customFields['lead_type'] ?? '')),
            (string) ($row['order_status'] ?? ($customFields['order_status'] ?? '')),
            (string) ($row['payment_status'] ?? ($customFields['payment_status'] ?? '')),
            (string) ($row['parcel_status'] ?? ($customFields['parcel_status'] ?? '')),
            (string) ($row['delivery_status'] ?? ($customFields['delivery_status'] ?? '')),
        ]))));
        if ($hint === '') {
            return '';
        }

        $validStages = \LeadOps\Domain\Department\StageCatalog::stagesFor($departmentName);
        foreach ($validStages as $vs) {
            if ($rawStage !== '' && strcasecmp($rawStage, $vs) === 0) {
                return $vs;
            }
        }

        if (strcasecmp($departmentName, 'Sales') === 0) {
            if (preg_match('/fail|failed.?pay|abandoned|unpaid|declined|incomplete/', $hint)) {
                return 'Failed Payment';
            }
            if (preg_match('/order.?done|confirmed|success|completed|paid/', $hint)) {
                return 'Order Done';
            }
            if (str_contains($hint, 'next day') || str_contains($hint, 'final')) {
                return 'Final Customer Next Day';
            }
            if (str_contains($hint, 'not interested')) {
                return 'Not Interested';
            }
            if (str_contains($hint, 'wrong')) {
                return 'Wrong Number';
            }
            return 'Sales Customer';
        }

        if (strcasecmp($departmentName, 'Parcel') === 0) {
            if (\LeadOps\Domain\Department\OrderWorkflow::completed($customFields, $rawStage)) {
                return 'Delivered';
            }
            if (str_contains($hint, 'hold')) {
                return 'Hold';
            }
            if (str_contains($hint, 'cancel')) {
                return 'Order Cancelled';
            }
            if (preg_match('/on.?hold|exception|attempt.?failed|undelivered|address.?issue/', $hint)) {
                return 'Hold';
            }
            if (str_contains($hint, 'all done') || str_contains($hint, 'no problem')) {
                return 'All Done';
            }
            if (str_contains($hint, 'problem') || str_contains($hint, 'issue')) {
                return 'Other Problem';
            }
            if (str_contains($hint, 'rto')) {
                return 'RTO';
            }
            if (str_contains($hint, 'location') && str_contains($hint, 'chang')) {
                return 'On the Way';
            }
            return 'On the Way';
        }

        if (strcasecmp($departmentName, 'RTO') === 0) {
            if (str_contains($hint, 'agree') || str_contains($hint, 'receive')) {
                return 'Agree to Order Receive';
            }
            if (str_contains($hint, 'cancel')) {
                return 'Final Order Cancelled';
            }
            if (str_contains($hint, 'old')) {
                return 'Old Customer Pending Call';
            }
            return 'Pending Call';
        }

        if (strcasecmp($departmentName, 'B2B Order') === 0) {
            if (str_contains($hint, 'old')) {
                return 'Old';
            }
            if (str_contains($hint, 'done') || str_contains($hint, 'confirm')) {
                return 'Order Done';
            }
            if (str_contains($hint, 'final')) {
                return 'Today Final';
            }
            if (str_contains($hint, 'location') && str_contains($hint, 'chang')) {
                return 'On the Way';
            }
            return 'On the Way';
        }

        if (strcasecmp($departmentName, 'Final Customer Sales') === 0) {
            if (str_contains($hint, 'done') || str_contains($hint, 'confirm')) {
                return 'Order Done';
            }
            if (str_contains($hint, 'follow')) {
                return 'Next Follow-up';
            }
            if (str_contains($hint, 'final')) {
                return 'Today Final Order';
            }
            return 'Pending Call';
        }

        return '';
    }

    /** Canonical variables used by the voice agents, regardless of the CRM's spelling. */
    public static function canonicalOrderFields(array $fields): array
    {
        foreach ([
            'order_status' => ['order_state', 'status'],
            'order_id' => ['order_number', 'order_reference', 'orderId'],
            'tracking_number' => ['awb', 'awb_number', 'tracking_id', 'shipment_tracking_number', 'parcel_tracking_number'],
            'current_location' => ['forward_location', 'new_location', 'delivery_location', 'shipment_current_location', 'parcel_current_location', 'last_location', 'tracking_location', 'current_hub', 'hub'],
            'previous_location' => ['old_location', 'from_location', 'pickup_location', 'origin_location'],
            'location_changed' => ['is_location_changed', 'location_change', 'location_updated'],
            'tracking_updated_at' => ['shipment_updated_at', 'parcel_updated_at', 'last_tracking_update'],
            'tracking_url' => ['shipment_tracking_url', 'parcel_tracking_url'],
            'courier_name' => ['courier', 'shipment_courier', 'parcel_courier'],
            'expected_delivery_date' => ['arriving_date', 'estimated_delivery_date', 'shipment_expected_delivery_date', 'parcel_expected_delivery_date'],
            'delivery_status' => ['shipment_status', 'parcel_status'],
            'delivered_at' => ['shipment_delivered_at', 'parcel_delivered_at', 'delivery_completed_at'],
            'order_completed_at' => ['order_completedAt', 'order_completion_time'],
            'hold_reason' => ['exception_reason', 'parcel_hold_reason', 'shipment_hold_reason'],
        ] as $canonical => $aliases) {
            if (isset($fields[$canonical]) && trim((string) $fields[$canonical]) !== '') {
                continue;
            }
            foreach ($aliases as $alias) {
                if (isset($fields[$alias]) && is_scalar($fields[$alias]) && trim((string) $fields[$alias]) !== '') {
                    $fields[$canonical] = $fields[$alias];
                    break;
                }
            }
        }
        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeFieldMap(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $connector
     * @return array{ok: bool, http_code: int, body: string, content_type: string, error: string}
     */
    private function fetchRemote(array $connector): array
    {
        $url = (string) ($connector['endpoint_url'] ?? '');
        $method = strtoupper((string) ($connector['http_method'] ?? 'GET')) === 'POST' ? 'POST' : 'GET';
        $authType = (string) ($connector['auth_type'] ?? 'none');
        $headerName = Sanitizer::cleanString((string) ($connector['auth_header_name'] ?? 'X-API-Key'), 80);
        if ($headerName === '' || !preg_match('/^[A-Za-z0-9\-_]+$/', $headerName)) {
            $headerName = 'X-API-Key';
        }
        $secret = $this->connectors->decryptSecret($connector);

        $headers = [
            'Accept: application/json, text/csv;q=0.9',
            'User-Agent: LeadOps-CRM-Sync/4.0',
        ];
        if ($authType === 'bearer' && $secret !== '') {
            $headers[] = 'Authorization: Bearer ' . $secret;
        } elseif ($authType === 'api_key_header' && $secret !== '') {
            $headers[] = $headerName . ': ' . $secret;
        } elseif ($authType === 'basic' && $secret !== '') {
            $encoded = str_contains($secret, ':') ? base64_encode($secret) : $secret;
            $headers[] = 'Authorization: Basic ' . $encoded;
        }

        if ($this->httpFetcher !== null) {
            return ($this->httpFetcher)($url, $method, $headers);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'content_type' => '', 'error' => 'Failed to initialize HTTP client.'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($body === false || $err !== '') {
            return ['ok' => false, 'http_code' => $code, 'body' => '', 'content_type' => $contentType, 'error' => 'Network error: ' . ($err !== '' ? $err : 'Request failed')];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'http_code' => $code, 'body' => (string) $body, 'content_type' => $contentType, 'error' => 'CRM endpoint returned HTTP ' . $code . '.'];
        }
        if (strlen((string) $body) > 5 * 1024 * 1024) {
            return ['ok' => false, 'http_code' => $code, 'body' => '', 'content_type' => $contentType, 'error' => 'CRM response exceeded 5 MB limit.'];
        }

        return ['ok' => true, 'http_code' => $code, 'body' => (string) $body, 'content_type' => $contentType, 'error' => ''];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseResponseBody(string $body, string $contentType, string $dataPath): array
    {
        $trimmed = ltrim($body, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return self::extractRows($decoded, $dataPath);
        }

        if (stripos($contentType, 'csv') !== false || str_contains($trimmed, ',')) {
            return self::parseCsvRows($trimmed);
        }

        return [];
    }

    /**
     * PHP 8.0-compatible check for 0-indexed list arrays.
     *
     * @param array<string|int, mixed> $arr
     */
    public static function isListArray(array $arr): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($arr);
        }
        return $arr === [] || array_keys($arr) === range(0, count($arr) - 1);
    }

    /**
     * @param array<string|int, mixed> $decoded
     * @return list<array<string, mixed>>
     */
    public static function extractRows(array $decoded, string $dataPath = ''): array
    {
        if (trim($dataPath) !== '') {
            $target = self::getByDotPath($decoded, trim($dataPath));
            if (is_array($target)) {
                return self::isListArray($target) ? array_values(array_filter($target, 'is_array')) : [$target];
            }
            return [];
        }

        if (self::isListArray($decoded)) {
            return array_values(array_filter($decoded, 'is_array'));
        }

        foreach (['leads', 'orders', 'parcels', 'shipments', 'customers', 'data.leads', 'data.orders', 'data.parcels', 'data.shipments', 'data.customers', 'data.items', 'data.records', 'data.results', 'data', 'items', 'records', 'results', 'rows', 'list', 'payload'] as $candidate) {
            $val = self::getByDotPath($decoded, $candidate);
            if (is_array($val) && self::isListArray($val)) {
                return array_values(array_filter($val, 'is_array'));
            }
        }

        // Single lead / order object
        if (isset($decoded['phone']) || isset($decoded['mobile']) || isset($decoded['phone_number']) || isset($decoded['mobile_number']) || isset($decoded['name']) || isset($decoded['full_name']) || isset($decoded['customer_name']) || isset($decoded['customer'])) {
            return [$decoded];
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function parseCsvRows(string $csv): array
    {
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            return [];
        }
        fwrite($fh, $csv);
        rewind($fh);
        $headers = fgetcsv($fh);
        if (!is_array($headers) || $headers === []) {
            fclose($fh);
            return [];
        }
        $normalizedHeaders = array_map(static fn ($h): string => strtolower(trim((string) $h)), $headers);
        $rows = [];
        while (($line = fgetcsv($fh)) !== false) {
            if ($line === [null] || $line === []) {
                continue;
            }
            $assoc = [];
            foreach ($normalizedHeaders as $idx => $key) {
                if ($key !== '') {
                    $assoc[$key] = trim((string) ($line[$idx] ?? ''));
                }
            }
            if ($assoc !== []) {
                $rows[] = $assoc;
            }
        }
        fclose($fh);
        return $rows;
    }

    /**
     * @param array<string|int, mixed> $row
     * @param list<string> $fallbacks
     */
    private static function pickValue(array $row, string $explicitPath, array $fallbacks): string
    {
        if (trim($explicitPath) !== '') {
            $val = self::getByDotPath($row, trim($explicitPath));
            if (is_scalar($val) && trim((string) $val) !== '') {
                return trim((string) $val);
            }
        }
        foreach ($fallbacks as $key) {
            if (array_key_exists($key, $row) && is_scalar($row[$key]) && trim((string) $row[$key]) !== '') {
                return trim((string) $row[$key]);
            }
        }
        $lower = array_change_key_case($row, CASE_LOWER);
        foreach ($fallbacks as $key) {
            $lk = strtolower($key);
            if (array_key_exists($lk, $lower) && is_scalar($lower[$lk]) && trim((string) $lower[$lk]) !== '') {
                return trim((string) $lower[$lk]);
            }
        }
        return '';
    }

    /**
     * @param array<string|int, mixed> $data
     * @return mixed
     */
    private static function getByDotPath(array $data, string $path)
    {
        $segments = explode('.', $path);
        $cur = $data;
        foreach ($segments as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return null;
            }
            $cur = $cur[$seg];
        }
        return $cur;
    }
}
