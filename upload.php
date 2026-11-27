<?php
// Contact data is synced through connected sources and department APIs.
// Keep the legacy URL from exposing the retired manual CSV import workflow.
header('Location: departments.php');
exit;

/**
 * Excel & CSV Direct File Ingestion Suite
 * Enterprise Light Theme - Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
$page_title = 'Excel & CSV File Ingestion';

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/automatic_calls.php';

$upload_result = null;
$upload_departments = array();
$selected_upload_department = isset($_GET['department']) ? trim($_GET['department']) : 'HR Calling';
if ($db_connected && $conn) {
    $department_list = $conn->query('SELECT name FROM `departments` WHERE enabled = 1 ORDER BY id');
    if ($department_list) { while ($department_row = $department_list->fetch_assoc()) $upload_departments[] = $department_row['name']; $department_list->free(); }
}
if (!in_array($selected_upload_department, $upload_departments, true)) $selected_upload_department = 'HR Calling';

// Download Sample Template
if (isset($_GET['download_template'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="sample_leads_template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, array('Name', 'Phone', 'Email', 'City', 'Source', 'Department'));
    fclose($out);
    exit;
}

// Handle File Upload & Processing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['leads_file'])) {
    if (!$db_connected || !$conn) {
        $upload_result = array('success' => false, 'error' => 'Database storage not available. Please check DB connection.');
    } else {
        $file = $_FILES['leads_file'];
        $default_source = isset($_POST['default_source']) ? trim($_POST['default_source']) : 'Job FB Data';
        $default_department = isset($_POST['default_department']) ? trim($_POST['default_department']) : 'HR Calling';
        $valid_departments = array();
        $department_rows = $conn->query('SELECT name FROM `departments` WHERE enabled = 1');
        if ($department_rows) { while ($department_row = $department_rows->fetch_assoc()) $valid_departments[] = $department_row['name']; $department_rows->free(); }
        if (!in_array($default_department, $valid_departments)) $default_department = 'HR Calling';
        $initial_stages = array('HR Calling' => 'Pending Call', 'HR Interview' => 'Interview Pending', 'Parcel' => 'On the Way', 'Accounts' => 'Payment Pending', 'Sales' => 'Lead Pending', 'Field Payment' => 'Pending Payment', 'Feedback' => 'Pending Feedback', 'Complaints' => 'Open');

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $upload_result = array('success' => false, 'error' => 'File upload error code: ' . $file['error']);
        } else {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if ($ext !== 'csv' && $ext !== 'txt') {
                $upload_result = array('success' => false, 'error' => 'Please upload a CSV file (.csv). If exported from Excel, save as CSV format.');
            } else {
                $handle = fopen($file['tmp_name'], 'r');
                if ($handle === false) {
                    $upload_result = array('success' => false, 'error' => 'Unable to read the uploaded file.');
                } else {
                    $imported = 0;
                    $new_lead_ids = array();
                    $skipped = 0;
                    $row_idx = 0;
                    $header_map = array();

                    $stmt = $conn->prepare("INSERT INTO `leads` (`source`, `department`, `department_stage`, `name`, `phone`, `email`, `city`, `call_status`, `ai_notes`) VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending Call', 'Ingested via CSV Upload')");

                    while (($row = fgetcsv($handle, 1000, ",")) !== FALSE) {
                        $row_idx++;
                        // Parse header
                        if ($row_idx === 1) {
                            foreach ($row as $col_idx => $col_val) {
                                $clean = strtolower(trim($col_val));
                                if (strpos($clean, 'name') !== false) $header_map['name'] = $col_idx;
                                elseif (strpos($clean, 'phone') !== false || strpos($clean, 'mobile') !== false) $header_map['phone'] = $col_idx;
                                elseif (strpos($clean, 'email') !== false) $header_map['email'] = $col_idx;
                                elseif (strpos($clean, 'city') !== false || strpos($clean, 'location') !== false) $header_map['city'] = $col_idx;
                                elseif (strpos($clean, 'source') !== false) $header_map['source'] = $col_idx;
                                elseif (strpos($clean, 'department') !== false || strpos($clean, 'team') !== false) $header_map['department'] = $col_idx;
                            }
                            if (!isset($header_map['name'])) $header_map['name'] = 0;
                            if (!isset($header_map['phone'])) $header_map['phone'] = 1;
                            continue;
                        }

                        $name = isset($header_map['name'], $row[$header_map['name']]) ? trim($row[$header_map['name']]) : '';
                        $phone = isset($header_map['phone'], $row[$header_map['phone']]) ? trim($row[$header_map['phone']]) : '';
                        $email = isset($header_map['email'], $row[$header_map['email']]) ? trim($row[$header_map['email']]) : '';
                        $city = isset($header_map['city'], $row[$header_map['city']]) ? trim($row[$header_map['city']]) : '';
                        $department = isset($header_map['department'], $row[$header_map['department']]) ? trim($row[$header_map['department']]) : $default_department;
                        if (!in_array($department, $valid_departments)) $department = $default_department;
                        $department_stage = isset($initial_stages[$department]) ? $initial_stages[$department] : 'Pending Call';
                        
                        $source = $default_source;
                        if (isset($header_map['source'], $row[$header_map['source']]) && !empty(trim($row[$header_map['source']]))) {
                            $raw_source = trim($row[$header_map['source']]);
                            if (stripos($raw_source, 'fb') !== false) $source = 'Job FB Data';
                            elseif (stripos($raw_source, 'work') !== false) $source = 'Work India Data';
                            else $source = 'Other Data';
                        }

                        if (!empty($name) && !empty($phone)) {
                            if ($stmt) {
                                $stmt->bind_param("sssssss", $source, $department, $department_stage, $name, $phone, $email, $city);
                                if ($stmt->execute()) {
                                    $imported++;
                                    $new_lead_ids[] = (int)$conn->insert_id;
                                    automatic_call_enqueue($conn, (int)$conn->insert_id);
                                }
                            }
                        } else {
                            $skipped++;
                        }
                    }
                    fclose($handle);
                    if ($stmt) $stmt->close();
                    automatic_call_dispatch($conn, 3);
                    $batch_calls_accepted = 0;
                    $batch_calls_waiting = 0;
                    $batch_calls_failed = 0;
                    foreach ($new_lead_ids as $new_lead_id) {
                        $call_state = automatic_call_status($conn, $new_lead_id);
                        if ($call_state && $call_state['status'] === 'accepted') $batch_calls_accepted++;
                        elseif ($call_state && ($call_state['status'] === 'queued' || $call_state['status'] === 'sending')) $batch_calls_waiting++;
                        elseif ($call_state && ($call_state['status'] === 'failed' || $call_state['status'] === 'uncertain')) $batch_calls_failed++;
                    }

                    $upload_result = array(
                        'success' => true,
                        'imported' => $imported,
                        'skipped'  => $skipped,
                        'source'   => $default_source,
                        'automatic_calls_accepted' => $batch_calls_accepted,
                        'automatic_calls_waiting' => $batch_calls_waiting,
                        'automatic_calls_failed' => $batch_calls_failed
                    );
                }
            }
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Header -->
<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 22px; padding-bottom: 16px; border-bottom: 1px solid var(--border);">
    <div>
        <h1 style="font-size: 20px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.4px;">Excel & CSV Ingestion Module</h1>
        <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">Upload bulk contact databases directly into Job FB Data, Work India Data, or Other Data channels.</p>
    </div>
    <div>
        <a href="upload.php?download_template=1" class="btn btn-secondary">
            📥 Download Sample Template (.csv)
        </a>
    </div>
</div>

<?php if ($upload_result): ?>
    <?php if ($upload_result['success']): ?>
        <div style="background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 16px 20px; border-radius: var(--radius-md); margin-bottom: 22px; display:flex; justify-content:space-between; align-items:center;">
            <div>
                <h3 style="font-size: 15px; font-weight: 700; color: #065f46;">✓ Ingestion Successful</h3>
                <p style="font-size: 13px; margin-top: 2px;">Imported <strong><?php echo $upload_result['imported']; ?></strong> candidates into <strong><?php echo htmlspecialchars($upload_result['source']); ?></strong>. Vozon accepted <strong><?php echo (int)$upload_result['automatic_calls_accepted']; ?></strong> automatic calls; <strong><?php echo (int)$upload_result['automatic_calls_waiting']; ?></strong> are waiting for a live agent or calling hours; <strong><?php echo (int)$upload_result['automatic_calls_failed']; ?></strong> failed. (<?php echo $upload_result['skipped']; ?> empty rows skipped).</p>
            </div>
            <div style="display:flex; gap:8px;">
                <a href="performance.php" class="btn btn-primary btn-sm">View Matrices &rarr;</a>
                <a href="contacts.php" class="btn btn-secondary btn-sm">Contacts Hub</a>
            </div>
        </div>
    <?php else: ?>
        <div style="background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 14px 18px; border-radius: var(--radius-md); margin-bottom: 22px;">
            <strong>Upload Failed:</strong> <?php echo htmlspecialchars($upload_result['error']); ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<!-- Ingestion Card -->
<div class="software-card" style="max-width: 780px; margin: 0 auto 30px;">
    <div class="card-header-clean">
        <div class="card-title-clean">
            <span>📁</span> Batch File Ingestion
        </div>
        <span style="font-size: 12px; color: var(--text-secondary);">Direct File Ingestion</span>
    </div>

    <form method="POST" action="upload.php" enctype="multipart/form-data">
        <div style="margin-bottom: 22px;">
            <label style="display: block; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-secondary); margin-bottom: 10px;">
                1. Select Target Category Section:
            </label>
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px;">
                <label style="background: #ffffff; border: 1px solid var(--border); padding: 14px; border-radius: var(--radius-md); cursor: pointer; display: flex; align-items: flex-start; gap: 10px; transition: border 0.15s;">
                    <input type="radio" name="default_source" value="Job FB Data" checked style="margin-top: 2px;">
                    <div>
                        <div style="font-size: 13px; font-weight: 700; color: #2563eb;">Job FB Data</div>
                        <div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">Facebook Inbound Lead Ads</div>
                    </div>
                </label>
                <label style="background: #ffffff; border: 1px solid var(--border); padding: 14px; border-radius: var(--radius-md); cursor: pointer; display: flex; align-items: flex-start; gap: 10px; transition: border 0.15s;">
                    <input type="radio" name="default_source" value="Work India Data" style="margin-top: 2px;">
                    <div>
                        <div style="font-size: 13px; font-weight: 700; color: #d97706;">Work India Data</div>
                        <div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">WorkIndia Candidate Sheet</div>
                    </div>
                </label>
                <label style="background: #ffffff; border: 1px solid var(--border); padding: 14px; border-radius: var(--radius-md); cursor: pointer; display: flex; align-items: flex-start; gap: 10px; transition: border 0.15s;">
                    <input type="radio" name="default_source" value="Other Data" style="margin-top: 2px;">
                    <div>
                        <div style="font-size: 13px; font-weight: 700; color: #7c3aed;">Other Data</div>
                        <div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">Direct / Offline Ingestion</div>
                    </div>
                </label>
            </div>
        </div>

        <div style="margin-bottom:18px;">
            <label style="display:block;font-size:12px;font-weight:700;text-transform:uppercase;color:var(--text-secondary);margin-bottom:6px;">Assign imported contacts to department</label>
            <select name="default_department" class="form-control-clean" style="max-width:360px;">
                <?php foreach ($upload_departments as $department_name): ?><option value="<?php echo htmlspecialchars($department_name); ?>" <?php echo $department_name === $selected_upload_department ? 'selected' : ''; ?>><?php echo htmlspecialchars($department_name); ?></option><?php endforeach; ?>
            </select>
            <div style="font-size:11px;color:var(--text-secondary);margin-top:4px;">A Department column in the CSV overrides this default when its value matches a department.</div>
        </div>

        <!-- Light Theme Dropzone Area -->
        <div style="border: 2px dashed #cbd5e1; border-radius: var(--radius-md); padding: 40px 24px; text-align: center; background: #f8fafc; margin-bottom: 22px; transition: all 0.2s;">
            <div style="font-size: 34px; margin-bottom: 10px; color: #64748b;">📄</div>
            <div style="font-size: 14px; font-weight: 700; color: var(--text-heading); margin-bottom: 4px;">
                Choose CSV File to Upload
            </div>
            <div style="font-size: 12px; color: var(--text-secondary); margin-bottom: 16px;">
                Supports standard comma-separated files (.csv) exported from Excel or Google Sheets.
            </div>
            <input type="file" name="leads_file" id="leads_file" accept=".csv, .txt" required style="display: none;" onchange="document.getElementById('fileNameDisplay').innerText = this.files[0] ? ('Selected: ' + this.files[0].name) : '';">
            <button type="button" class="btn btn-secondary" onclick="document.getElementById('leads_file').click();">
                Browse Files
            </button>
            <div id="fileNameDisplay" style="margin-top: 10px; font-size: 13px; font-weight: 600; color: #2563eb;"></div>
        </div>

        <button type="submit" class="btn btn-primary" style="width: 100%; padding: 11px; font-size: 14px; justify-content: center;">
            Ingest Candidate Records
        </button>
    </form>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
