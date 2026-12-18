<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;

final class CsvImportService
{
    private LeadIngestionService $ingestion;
    private DepartmentRepository $departments;

    public function __construct(LeadIngestionService $ingestion, DepartmentRepository $departments)
    {
        $this->ingestion = $ingestion;
        $this->departments = $departments;
    }

    /**
     * @param array<string, mixed> $uploadedFile
     * @return array{success: bool, imported: int, deduplicated: int, skipped: int, queued_calls: int, errors: list<string>, error?: string, lead_ids?: list<int>, excluded_do_not_call?: int}
     */
    public function importUploadedFile(
        array $uploadedFile,
        string $defaultSource,
        string $defaultDepartment,
        bool $enqueueAutoCalls,
        int $maxBytes,
        int $actorUserId,
        string $actorName,
        string $ip,
        bool $forceDefaultDepartment = false,
        bool $collectLeadIds = false,
        int $maxRows = 0
    ): array {
        $errCode = (int) ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0, 'errors' => [], 'error' => 'Upload failed (code ' . $errCode . ').'];
        }

        $size = (int) ($uploadedFile['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0, 'errors' => [], 'error' => 'File must be between 1 byte and 5 MB.'];
        }

        $origName = (string) ($uploadedFile['name'] ?? '');
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'txt'], true)) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0, 'errors' => [], 'error' => 'Only .csv or .txt files are allowed.'];
        }

        $tmpPath = (string) ($uploadedFile['tmp_name'] ?? '');
        // Avoid is_readable(): on Windows PHP it can return false on valid ACL temp files; fopen() below verifies read access.
        if ($tmpPath === '' || !is_file($tmpPath)) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0, 'errors' => [], 'error' => 'Uploaded file could not be read.'];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        $allowedMimes = ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'text/x-comma-separated-values'];
        if (!in_array($mime, $allowedMimes, true) && !str_starts_with($mime, 'text/')) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0, 'errors' => [], 'error' => 'Invalid file MIME type: ' . $mime];
        }

        $handle = fopen($tmpPath, 'rb');
        if ($handle === false) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0, 'errors' => [], 'error' => 'Unable to open uploaded CSV file.'];
        }

        $validDepts = [];
        foreach ($this->departments->allEnabledWithCounts() as $d) {
            $validDepts[(string) $d['name']] = true;
        }
        $fallbackDept = isset($validDepts[$defaultDepartment]) ? $defaultDepartment : 'HR Calling';
        $fallbackSource = SourceCatalog::normalize($defaultSource);

        $headerMap = [];
        $allHeaders = [];
        $rowIndex = 0;
        $dataRowCount = 0;
        $imported = 0;
        $deduplicated = 0;
        $skipped = 0;
        $queuedCalls = 0;
        $excludedDoNotCall = 0;
        $leadIds = [];
        $errors = [];

        while (($row = fgetcsv($handle, 4096, ',')) !== false) {
            $rowIndex++;
            if ($rowIndex === 1) {
                foreach ($row as $idx => $col) {
                    $clean = strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $col)));
                    $allHeaders[$idx] = str_replace(' ', '_', $clean);
                    if (in_array($clean, ['name', 'full_name', 'full name', 'candidate_name', 'customer_name'], true)) {
                        $headerMap['name'] = $idx;
                    } elseif (str_contains($clean, 'phone') || str_contains($clean, 'mobile')) {
                        $headerMap['phone'] = $idx;
                    } elseif (str_contains($clean, 'email')) {
                        $headerMap['email'] = $idx;
                    } elseif (in_array($clean, ['city', 'location'], true)) {
                        $headerMap['city'] = $idx;
                    } elseif (str_contains($clean, 'source')) {
                        $headerMap['source'] = $idx;
                    } elseif (in_array($clean, ['department', 'team'], true)) {
                        $headerMap['department'] = $idx;
                    } elseif (str_contains($clean, 'do_not_call') || str_contains($clean, 'do not call') || $clean === 'dnc') {
                        $headerMap['do_not_call'] = $idx;
                    }
                }
                if (!isset($headerMap['name'])) {
                    $headerMap['name'] = 0;
                }
                if (!isset($headerMap['phone'])) {
                    $headerMap['phone'] = 1;
                }
                continue;
            }
            $name = isset($row[$headerMap['name']]) ? trim((string) $row[$headerMap['name']]) : '';
            $phone = isset($row[$headerMap['phone']]) ? trim((string) $row[$headerMap['phone']]) : '';
            if ($name === '' && $phone === '') {
                continue;
            }
            $dataRowCount++;
            if ($maxRows > 0 && $dataRowCount > $maxRows) {
                fclose($handle);
                return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0, 'errors' => [], 'error' => 'CSV exceeds the campaign limit of ' . $maxRows . ' data rows.'];
            }

            $email = isset($headerMap['email'], $row[$headerMap['email']]) ? trim((string) $row[$headerMap['email']]) : '';
            $city = isset($headerMap['city'], $row[$headerMap['city']]) ? trim((string) $row[$headerMap['city']]) : '';
            $rawDept = isset($headerMap['department'], $row[$headerMap['department']]) ? trim((string) $row[$headerMap['department']]) : '';
            $dept = !$forceDefaultDepartment && $rawDept !== '' && isset($validDepts[$rawDept])
                ? $rawDept
                : $fallbackDept;
            $rawSrc = isset($headerMap['source'], $row[$headerMap['source']]) ? trim((string) $row[$headerMap['source']]) : '';
            $source = $rawSrc !== '' ? SourceCatalog::normalize($rawSrc) : $fallbackSource;
            $doNotCall = isset($headerMap['do_not_call'], $row[$headerMap['do_not_call']])
                && in_array(strtolower(trim((string) $row[$headerMap['do_not_call']])), ['1', 'true', 'yes', 'y'], true);

            $extraRow = [];
            foreach ($allHeaders as $headerIndex => $headerName) {
                if ($headerName !== '') {
                    $extraRow[$headerName] = trim((string) ($row[$headerIndex] ?? ''));
                }
            }
            $mapped = CrmPullService::normalizeLeadRow($extraRow, [], $dept, $source);
            $res = $this->ingestion->ingest(array_merge($mapped, [
                'name' => $name,
                'phone' => $phone,
                'email' => $email,
                'city' => $city,
                'department' => $dept,
                'source' => $source,
                'ai_notes' => 'Ingested via CSV Upload',
                'do_not_call' => $doNotCall,
            ]), $enqueueAutoCalls, $actorUserId, $actorName, $ip, null, 'csv');

            if (!$res['ok']) {
                $skipped++;
                if (count($errors) < 10) {
                    $errors[] = "Row {$rowIndex}: " . ($res['error'] ?? 'Invalid row');
                }
            } elseif (!empty($res['deduplicated'])) {
                $deduplicated++;
            } else {
                $imported++;
                if (!empty($res['auto_call_queued'])) {
                    $queuedCalls++;
                }
            }
            if ($collectLeadIds && !empty($res['do_not_call'])) {
                $excludedDoNotCall++;
            } elseif ($collectLeadIds && isset($res['lead_id'])) {
                $leadIds[] = (int) $res['lead_id'];
            }
        }

        fclose($handle);
        if ($dataRowCount === 0) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => 0, 'queued_calls' => 0,
                'errors' => [], 'error' => 'CSV has no non-empty contacts. Add rows below the Name and Phone header.'];
        }
        if ($imported === 0 && $deduplicated === 0) {
            return ['success' => false, 'imported' => 0, 'deduplicated' => 0, 'skipped' => $skipped, 'queued_calls' => 0,
                'errors' => $errors, 'error' => 'No valid contacts were imported. ' . ($errors[0] ?? 'Check the Name and Phone columns.')];
        }
        $result = [
            'success' => true,
            'imported' => $imported,
            'deduplicated' => $deduplicated,
            'skipped' => $skipped,
            'queued_calls' => $queuedCalls,
            'errors' => $errors,
        ];
        if ($collectLeadIds) {
            $result['lead_ids'] = array_values(array_unique($leadIds));
            $result['excluded_do_not_call'] = $excludedDoNotCall;
        }
        return $result;
    }
}
