<?php
define('APP_INIT', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

$department_name = isset($_GET['name']) ? trim($_GET['name']) : '';
$department = null;
if ($db_connected && $conn && $department_name !== '') {
    $stmt = $conn->prepare('SELECT * FROM `departments` WHERE `name` = ? AND `enabled` = 1');
    if ($stmt) {
        $stmt->bind_param('s', $department_name);
        $stmt->execute();
        $department = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}
if (!$department) {
    http_response_code(404);
    $page_title = 'Department Not Found';
} else {
    $page_title = $department['name'] . ' Department';
}

$department_stage_options = array(
    'HR Calling' => array('Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interview Interested', 'Not Interested', 'Wrong Number'),
    'HR Interview' => array('Interview Pending', 'Today Final Confirmed', 'Cancelled', 'Old Pending Interview', 'Next Follow-up Interview'),
    'Parcel' => array('On the Way', 'Hold', 'RTO', 'Delivered', 'Order Cancelled', 'Other Problem', 'All Done'),
    'Accounts' => array('Payment Pending', 'Payment Received', 'Payment Failed', 'Refund Pending', 'Reconciled'),
    'Sales' => array('Lead Pending', 'Contacted', 'Follow-up', 'Order Done', 'Final Customer', 'Not Interested', 'Wrong Number'),
    'Field Payment' => array('Pending Payment', 'Payment Received', 'Payment Failed', 'Disputed'),
    'Feedback' => array('Pending Feedback', 'Satisfied', 'Not Satisfied', 'Complaint Registered', 'Resolved'),
    'Complaints' => array('Open', 'In Progress', 'Waiting for Customer', 'Resolved', 'Escalated')
);
$allowed_stages = $department ? (isset($department_stage_options[$department['name']]) ? $department_stage_options[$department['name']] : array('Pending')) : array();
$all_departments = array();
if ($db_connected && $conn) {
    $all_dept_result = $conn->query('SELECT name FROM `departments` WHERE enabled = 1 ORDER BY id');
    if ($all_dept_result) { while ($dept_row = $all_dept_result->fetch_assoc()) $all_departments[] = $dept_row['name']; $all_dept_result->free(); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_department_stage' && $db_connected && $conn) {
    $lead_id = isset($_POST['lead_id']) ? (int)$_POST['lead_id'] : 0;
    $new_stage = isset($_POST['department_stage']) ? trim($_POST['department_stage']) : '';
    if ($department && $lead_id > 0 && in_array($new_stage, $allowed_stages, true)) {
        if ($department['name'] === 'HR Calling') {
            $save_stage = $conn->prepare('UPDATE `leads` SET `department_stage` = ?, `call_status` = ? WHERE `id` = ? AND `department` = ?');
            if ($save_stage) { $save_stage->bind_param('ssis', $new_stage, $new_stage, $lead_id, $department['name']); $save_stage->execute(); $save_stage->close(); }
        } else {
            $save_stage = $conn->prepare('UPDATE `leads` SET `department_stage` = ? WHERE `id` = ? AND `department` = ?');
            if ($save_stage) { $save_stage->bind_param('sis', $new_stage, $lead_id, $department['name']); $save_stage->execute(); $save_stage->close(); }
        }
        if ($department['name'] === 'HR Interview') {
            $interview_stage = $new_stage === 'Interview Pending' ? 'Today Total' : ($new_stage === 'Old Pending Interview' ? 'Old Pending' : ($new_stage === 'Next Follow-up Interview' ? 'Next Followup' : $new_stage));
            $check_interview = $conn->prepare('SELECT id FROM `interviews` WHERE `lead_id` = ? ORDER BY id DESC LIMIT 1');
            if ($check_interview) {
                $check_interview->bind_param('i', $lead_id); $check_interview->execute();
                $existing_interview = $check_interview->get_result()->fetch_assoc(); $check_interview->close();
                if ($existing_interview) {
                    $update_interview = $conn->prepare('UPDATE `interviews` SET `stage` = ? WHERE `id` = ?');
                    if ($update_interview) { $interview_id = (int)$existing_interview['id']; $update_interview->bind_param('si', $interview_stage, $interview_id); $update_interview->execute(); $update_interview->close(); }
                } else {
                    $insert_interview = $conn->prepare('INSERT INTO `interviews` (`lead_id`, `stage`, `interview_notes`) VALUES (?, ?, ?)');
                    if ($insert_interview) { $notes = 'Created from HR Interview department workflow.'; $insert_interview->bind_param('iss', $lead_id, $interview_stage, $notes); $insert_interview->execute(); $insert_interview->close(); }
                }
            }
        }
        $_SESSION['flash_msg'] = 'Contact stage updated to ' . $new_stage . '.';
    }
    header('Location: department.php?name=' . rawurlencode($department ? $department['name'] : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'move_department' && $db_connected && $conn) {
    $lead_id = isset($_POST['lead_id']) ? (int)$_POST['lead_id'] : 0;
    $target_department = isset($_POST['target_department']) ? trim($_POST['target_department']) : '';
    if ($department && $lead_id > 0 && in_array($target_department, $all_departments, true)) {
        $target_stages = isset($department_stage_options[$target_department]) ? $department_stage_options[$target_department] : array('Pending');
        $initial_stage = $target_stages[0];
        $move = $conn->prepare('UPDATE `leads` SET `department` = ?, `department_stage` = ? WHERE `id` = ? AND `department` = ?');
        if ($move) { $move->bind_param('ssis', $target_department, $initial_stage, $lead_id, $department['name']); $move->execute(); $move->close(); }
        $_SESSION['flash_msg'] = 'Contact routed to ' . $target_department . '.';
    }
    header('Location: department.php?name=' . rawurlencode($department ? $department['name'] : ''));
    exit;
}

$status_filter = isset($_GET['stage']) ? trim($_GET['stage']) : (isset($_GET['status']) ? trim($_GET['status']) : '');
$search = isset($_GET['q']) ? trim($_GET['q']) : '';
$where = array();
if ($department) {
    $where[] = "department = '" . $conn->real_escape_string($department['name']) . "'";
    if (in_array($status_filter, $allowed_stages, true)) {
        $where[] = "department_stage = '" . $conn->real_escape_string($status_filter) . "'";
    }
    if ($search !== '') {
        $term = $conn->real_escape_string($search);
        $where[] = "(name LIKE '%$term%' OR phone LIKE '%$term%' OR email LIKE '%$term%')";
    }
}
$where_sql = $where ? 'WHERE ' . implode(' AND ', $where) : 'WHERE 1 = 0';
$stats = array('total' => 0, 'today' => 0, 'today_calls' => 0, 'called' => 0, 'pending' => 0, 'received' => 0, 'not_received' => 0, 'interested' => 0, 'not_interested' => 0, 'wrong' => 0);
$leads = array();
$stage_counts = array();
$auto_call_counts = array('queued' => 0, 'accepted' => 0, 'failed' => 0, 'uncertain' => 0);
if ($department && $db_connected && $conn) {
    $name_sql = "'" . $conn->real_escape_string($department['name']) . "'";
    $result = $conn->query("SELECT COUNT(*) AS total, SUM(CASE WHEN DATE(created_at) = CURRENT_DATE THEN 1 ELSE 0 END) AS today, SUM(CASE WHEN call_status != 'Pending Call' THEN 1 ELSE 0 END) AS called, SUM(CASE WHEN call_status = 'Pending Call' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN call_status = 'Call Received' THEN 1 ELSE 0 END) AS received, SUM(CASE WHEN call_status = 'Not Received' THEN 1 ELSE 0 END) AS not_received, SUM(CASE WHEN call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS interested, SUM(CASE WHEN call_status = 'Not Interested' THEN 1 ELSE 0 END) AS not_interested, SUM(CASE WHEN call_status = 'Wrong Number' THEN 1 ELSE 0 END) AS wrong FROM `leads` WHERE department = $name_sql");
    if ($result && $row = $result->fetch_assoc()) foreach ($stats as $key => $value) $stats[$key] = isset($row[$key]) ? (int)$row[$key] : 0;
    $stage_result = $conn->query("SELECT department_stage, COUNT(*) AS cnt FROM `leads` WHERE department = $name_sql GROUP BY department_stage");
    if ($stage_result) { while ($stage_row = $stage_result->fetch_assoc()) $stage_counts[$stage_row['department_stage']] = (int)$stage_row['cnt']; $stage_result->free(); }
    $queue_result = $conn->query("SELECT q.status, COUNT(*) AS cnt FROM `auto_call_queue` q JOIN `leads` l ON l.id = q.lead_id WHERE l.department = $name_sql GROUP BY q.status");
    if ($queue_result) { while ($queue_row = $queue_result->fetch_assoc()) if (isset($auto_call_counts[$queue_row['status']])) $auto_call_counts[$queue_row['status']] = (int)$queue_row['cnt']; $queue_result->free(); }
    $department_phones = array();
    $phone_result = $conn->query("SELECT phone FROM `leads` WHERE department = $name_sql");
    if ($phone_result) { while ($phone_row = $phone_result->fetch_assoc()) { $digits = preg_replace('/[^0-9]/', '', $phone_row['phone']); if ($digits !== '') $department_phones[substr($digits, -10)] = true; } $phone_result->free(); }
    $today_call_result = $conn->query("SELECT to_number FROM `calls` WHERE `direction` = 'outbound' AND DATE(`start_time`) = CURRENT_DATE");
    if ($today_call_result) { while ($call_row = $today_call_result->fetch_assoc()) { $digits = preg_replace('/[^0-9]/', '', $call_row['to_number']); if ($digits !== '' && isset($department_phones[substr($digits, -10)])) $stats['today_calls']++; } $today_call_result->free(); }
    $list = $conn->query("SELECT id, name, phone, source, call_status, department_stage, follow_up_date, created_at FROM `leads` $where_sql ORDER BY id DESC LIMIT 10000");
    if ($list) { while ($row = $list->fetch_assoc()) $leads[] = $row; $list->free(); }
}

require_once __DIR__ . '/includes/header.php';
?>
<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-bottom:18px;flex-wrap:wrap;">
    <div><a href="departments.php" class="btn btn-secondary" style="font-size:12px;margin-bottom:7px;">&larr; Back to Home</a><h1 style="font-size:24px;font-weight:800;color:var(--text-heading);margin-top:5px;"><?php echo htmlspecialchars($page_title); ?></h1>
    <p style="margin-top:5px;color:var(--text-secondary);">Contacts, department workflow, automatic calls, and campaign tools in one workspace.</p></div>
    <?php if ($department): ?><div style="display:flex;gap:8px;flex-wrap:wrap;"><a class="btn btn-secondary" href="contacts.php?department=<?php echo rawurlencode($department['name']); ?>&amp;add=1">+ Add contact</a><a class="btn btn-secondary" href="contacts.php?department=<?php echo rawurlencode($department['name']); ?>">Full directory</a><a class="btn btn-secondary" href="campaigns.php?department=<?php echo rawurlencode($department['name']); ?>">Voice campaigns</a><a class="btn btn-primary" href="department_settings.php">Agent &amp; call settings</a></div><?php endif; ?>
</div>
<?php if (!$department): ?>
    <div class="software-card">Department was not found. Choose a department from the sidebar.</div>
<?php else: ?>
    <div class="software-card" style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding:12px 16px;margin-bottom:14px;background:#f8fafc;">
        <div style="font-size:12px;color:var(--text-secondary);"><strong style="color:var(--text-heading);">Automatic calling:</strong> <?php echo (int)$department['auto_call_enabled'] === 1 ? 'Enabled for new contacts' : 'Disabled'; ?> &nbsp;·&nbsp; <?php echo !empty($department['agent_id']) ? 'Department agent assigned' : 'No agent assigned'; ?> &nbsp;·&nbsp; <?php echo htmlspecialchars($department['calling_start']); ?>–<?php echo htmlspecialchars($department['calling_end']); ?> India time</div>
        <?php if ($auto_call_counts['queued'] > 0 || $auto_call_counts['failed'] > 0 || $auto_call_counts['uncertain'] > 0): ?><div style="font-size:12px;font-weight:700;color:#b45309;">Calls waiting: <?php echo $auto_call_counts['queued']; ?> · Failed/uncertain: <?php echo $auto_call_counts['failed'] + $auto_call_counts['uncertain']; ?></div><?php endif; ?>
    </div>
    <div class="kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(165px,1fr));margin-bottom:16px;">
        <?php $initial_stage_for_dept = isset($department_stage_options[$department['name']][0]) ? $department_stage_options[$department['name']][0] : ''; $pending_stage_count = $initial_stage_for_dept !== '' && isset($stage_counts[$initial_stage_for_dept]) ? $stage_counts[$initial_stage_for_dept] : 0; ?>
        <a class="kpi-card" href="department.php?name=<?php echo rawurlencode($department['name']); ?>" style="text-decoration:none;"><span class="kpi-label">All contacts</span><div class="kpi-value"><?php echo $stats['total']; ?></div></a>
        <a class="kpi-card" href="department.php?name=<?php echo rawurlencode($department['name']); ?>&amp;stage=<?php echo rawurlencode($initial_stage_for_dept); ?>" style="text-decoration:none;"><span class="kpi-label">Pending in workflow</span><div class="kpi-value"><?php echo $pending_stage_count; ?></div></a>
        <div class="kpi-card"><span class="kpi-label">Added today</span><div class="kpi-value"><?php echo $stats['today']; ?></div></div>
        <div class="kpi-card"><span class="kpi-label">Calls today</span><div class="kpi-value"><?php echo $stats['today_calls']; ?></div></div>
        <div class="kpi-card"><span class="kpi-label">Automatic call queue</span><div class="kpi-value" style="color:#7c3aed;"><?php echo $auto_call_counts['queued']; ?></div></div>
        <?php if ($department['name'] === 'HR Calling'): ?><a class="kpi-card" href="department.php?name=<?php echo rawurlencode($department['name']); ?>&amp;stage=Interview+Interested" style="text-decoration:none;"><span class="kpi-label">Interview interested</span><div class="kpi-value" style="color:#059669;"><?php echo $stats['interested']; ?></div></a><?php endif; ?>
    </div>
    <div class="software-card" style="padding:14px 16px;margin-bottom:16px;">
        <strong style="display:block;margin-bottom:10px;">Department workflow stages</strong>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <?php foreach ($allowed_stages as $stage_name): ?><a href="department.php?name=<?php echo rawurlencode($department['name']); ?>&amp;stage=<?php echo rawurlencode($stage_name); ?>" class="btn btn-secondary btn-sm" style="text-decoration:none;"><?php echo htmlspecialchars($stage_name); ?> <strong><?php echo isset($stage_counts[$stage_name]) ? $stage_counts[$stage_name] : 0; ?></strong></a><?php endforeach; ?>
        </div>
    </div>
    <div class="software-card" style="padding:14px 18px;margin-bottom:16px;">
        <form method="GET" action="department.php" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <input type="hidden" name="name" value="<?php echo htmlspecialchars($department['name']); ?>">
            <input class="form-control-clean" name="q" value="<?php echo htmlspecialchars($search); ?>" placeholder="Find name or phone" style="max-width:260px;">
            <select class="form-control-clean" name="status" style="max-width:220px;">
                <option value="">All department stages</option>
                <?php foreach ($allowed_stages as $status): ?><option value="<?php echo htmlspecialchars($status); ?>" <?php echo $status_filter === $status ? 'selected' : ''; ?>><?php echo htmlspecialchars($status); ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-primary btn-sm" type="submit">Filter contacts</button>
            <span style="margin-left:auto;color:var(--text-secondary);font-size:12px;">Call window: <?php echo htmlspecialchars($department['calling_start']); ?> to <?php echo htmlspecialchars($department['calling_end']); ?></span>
        </form>
    </div>
    <div class="software-card" style="padding:0;overflow:hidden;">
        <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 16px;border-bottom:1px solid var(--border);">
            <strong><?php echo count($leads); ?> contacts shown</strong>
            <button type="button" class="btn btn-primary btn-sm" onclick="departmentCreateCampaign()">Create campaign from selected</button>
        </div>
        <div style="overflow:auto;"><table class="software-table"><thead><tr><th><input type="checkbox" onchange="document.querySelectorAll('.department-contact-check').forEach(function(x){x.checked=this.checked;}.bind(this))"></th><th>Name</th><th>Phone</th><th>Source</th><th>Department stage</th><th>Call result</th><th>Follow-up</th><th>Added</th><th>Route / WhatsApp</th></tr></thead><tbody>
        <?php if (!$leads): ?><tr><td colspan="9" style="padding:28px;text-align:center;color:var(--text-secondary);">No contacts match this department and filter.</td></tr><?php endif; ?>
        <?php foreach ($leads as $lead): ?><tr><td><input class="department-contact-check" type="checkbox" value="<?php echo (int)$lead['id']; ?>"></td><td><strong><?php echo htmlspecialchars($lead['name']); ?></strong></td><td><?php echo htmlspecialchars($lead['phone']); ?></td><td><?php echo htmlspecialchars($lead['source']); ?></td>
            <td><form method="POST" action="department.php?name=<?php echo rawurlencode($department['name']); ?>" style="display:flex;gap:5px;"><input type="hidden" name="action" value="update_department_stage"><input type="hidden" name="lead_id" value="<?php echo (int)$lead['id']; ?>"><select class="form-control-clean" name="department_stage" style="min-width:145px;padding:5px 7px;"><?php foreach ($allowed_stages as $stage): ?><option value="<?php echo htmlspecialchars($stage); ?>" <?php echo $lead['department_stage'] === $stage ? 'selected' : ''; ?>><?php echo htmlspecialchars($stage); ?></option><?php endforeach; ?></select><button class="btn btn-secondary btn-sm" type="submit">Save</button></form></td>
            <td><?php echo htmlspecialchars($lead['call_status']); ?></td><td><?php echo htmlspecialchars($lead['follow_up_date'] ? $lead['follow_up_date'] : '-'); ?></td><td><?php echo htmlspecialchars($lead['created_at']); ?></td><td style="min-width:210px;"><form method="POST" action="department.php?name=<?php echo rawurlencode($department['name']); ?>" style="display:flex;gap:4px;margin-bottom:5px;"><input type="hidden" name="action" value="move_department"><input type="hidden" name="lead_id" value="<?php echo (int)$lead['id']; ?>"><select class="form-control-clean" name="target_department" style="min-width:125px;padding:4px;"><?php foreach ($all_departments as $target_department): ?><option value="<?php echo htmlspecialchars($target_department); ?>" <?php echo $target_department === $department['name'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($target_department); ?></option><?php endforeach; ?></select><button class="btn btn-secondary btn-sm" type="submit">Move</button></form><?php $whatsapp_phone = preg_replace('/[^0-9]/', '', $lead['phone']); ?><a class="btn btn-secondary btn-sm" target="_blank" rel="noopener" href="https://wa.me/<?php echo htmlspecialchars($whatsapp_phone); ?>">Open WhatsApp</a></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </div>
<?php endif; ?>
<script>
function departmentCreateCampaign() {
    var ids = Array.prototype.slice.call(document.querySelectorAll('.department-contact-check:checked')).map(function(x){ return x.value; });
    if (!ids.length) { alert('Select one or more contacts first.'); return; }
    var form = document.createElement('form'); form.method = 'POST'; form.action = 'contacts.php?department=<?php echo rawurlencode($department ? $department['name'] : ''); ?>';
    [['action','campaign_prefill'],['department','<?php echo htmlspecialchars(addslashes($department ? $department['name'] : '')); ?>'],['selected_ids',JSON.stringify(ids)]].forEach(function(pair){ var input=document.createElement('input');input.type='hidden';input.name=pair[0];input.value=pair[1];form.appendChild(input); });
    document.body.appendChild(form); form.submit();
}
function syncDepartmentVozon() {
    var btn = document.getElementById('btnDepartmentSyncVozon');
    if (!btn) return;
    var originalText = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Syncing Vozon data...';
    fetch('ai_caller.php?action=sync_vozon', { method: 'POST' })
        .then(function(response) { return response.json(); })
        .then(function(data) {
            if (!data.success) throw new Error(data.error || 'Vozon did not complete the sync.');
            alert((data.message || 'Vozon sync completed.') + '\nAgents: ' + (data.agents_synced || 0) + '\nCalls fetched: ' + (data.total_fetched || 0) + '\nNew contacts: ' + (data.created_count || 0) + '\nUpdated contacts: ' + (data.updated_count || 0));
            window.location.reload();
        })
        .catch(function(error) {
            alert('Vozon sync failed: ' + error.message);
            btn.disabled = false;
            btn.innerText = originalText;
        });
}
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
