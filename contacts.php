<?php
/**
 * Central Contacts Hub - Enterprise Software Edition
 * Advanced Multi-Filter Search & Excel Data Exporter (Filtered & Full)
 * Verbatim AI/User Transcripts, Interest Qualification & Automated 2-Day Follow-Ups
 * Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/automatic_calls.php';
require_once __DIR__ . '/includes/department_groups.php';

// Helper: Format duration
function format_contact_duration($sec) {
    $sec = (int)$sec;
    if ($sec <= 0) return '0s';
    $m = floor($sec / 60);
    $s = $sec % 60;
    return $m > 0 ? "{$m}m {$s}s" : "{$s}s";
}

// -------------------------------------------------------------
// FILTER & SEARCH PARAMETERS
// -------------------------------------------------------------
$source_filter   = isset($_GET['source']) ? trim($_GET['source']) : '';
$department_filter = isset($_GET['department']) ? trim($_GET['department']) : (isset($_POST['department']) ? trim($_POST['department']) : '');
$status_filter   = isset($_GET['status']) ? trim($_GET['status']) : '';
$interest_filter = isset($_GET['interest']) ? trim($_GET['interest']) : '';
$followup_filter = isset($_GET['followup']) ? trim($_GET['followup']) : '';
$city_filter     = isset($_GET['city']) ? trim($_GET['city']) : '';
$duration_filter = isset($_GET['duration']) ? trim($_GET['duration']) : '';
$date_from       = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$date_to         = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';
$search          = isset($_GET['q']) ? trim($_GET['q']) : '';
$sort            = isset($_GET['sort']) ? trim($_GET['sort']) : 'id_desc';

// Pagination settings
$per_page_param  = isset($_GET['per_page']) ? trim($_GET['per_page']) : '25';
$is_view_all     = ($per_page_param === 'all');
$per_page        = $is_view_all ? 10000 : (in_array((int)$per_page_param, array(25, 50, 100)) ? (int)$per_page_param : 25);
$page            = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;

// -------------------------------------------------------------
// BUILD SQL CONDITIONS FOR FILTERING
// -------------------------------------------------------------
$where = array();
$department_options = array();
if ($db_connected && $conn) {
    $department_options = array();
    $dept_result = $conn->query('SELECT name FROM `departments` WHERE `enabled` = 1 ORDER BY `id` ASC');
    if ($dept_result) { while ($dept_row = $dept_result->fetch_assoc()) $department_options[] = $dept_row['name']; $dept_result->free(); }
}
if ($department_filter === 'all') {
    $directory_url = 'contacts.php?department=all';
    $department_group_key = '';
    $page_title = 'All Contacts Directory';
} else {
    if ($department_filter === '' || !in_array($department_filter, $department_options, true)) {
        if (!empty($department_options)) {
            $department_filter = in_array('HR Calling', $department_options, true) ? 'HR Calling' : $department_options[0];
        } else {
            header('Location: departments.php');
            exit;
        }
    }
    $directory_url = 'contacts.php?department=' . rawurlencode($department_filter);
    $department_group_key = leadops_group_for_department($department_filter);
    $page_title = $department_filter . ' Directory';
}
if ($db_connected && $conn) {
    if ($department_filter !== 'all') {
        $esc_department = $conn->real_escape_string($department_filter);
        $department_scope_sql = "`department` = '$esc_department'";
        $where[] = $department_scope_sql;
    }
    if ($source_filter !== '') {
        $esc = $conn->real_escape_string($source_filter);
        $where[] = "`source` = '$esc'";
    }
    if ($status_filter !== '') {
        $esc = $conn->real_escape_string($status_filter);
        $where[] = "`call_status` = '$esc'";
    }
    if ($interest_filter === 'interested') {
        $where[] = "`call_status` = 'Interview Interested'";
    } elseif ($interest_filter === 'not_interested') {
        $where[] = "`call_status` = 'Not Interested'";
    } elseif ($interest_filter === 'pending') {
        $where[] = "`call_status` = 'Pending Call'";
    }

    if ($followup_filter === 'has_followup') {
        $where[] = "(`follow_up_date` IS NOT NULL AND `follow_up_date` != '')";
    } elseif ($followup_filter === 'no_followup') {
        $where[] = "(`follow_up_date` IS NULL OR `follow_up_date` = '')";
    }

    if ($city_filter !== '') {
        $esc = $conn->real_escape_string($city_filter);
        $where[] = "`city` = '$esc'";
    }

    if ($duration_filter === '0') {
        $where[] = "(`call_duration` IS NULL OR `call_duration` = 0)";
    } elseif ($duration_filter === 'short') {
        $where[] = "`call_duration` > 0 AND `call_duration` < 60";
    } elseif ($duration_filter === 'medium') {
        $where[] = "`call_duration` >= 60 AND `call_duration` <= 120";
    } elseif ($duration_filter === 'long') {
        $where[] = "`call_duration` > 120";
    }

    if ($date_from !== '') {
        $esc = $conn->real_escape_string($date_from);
        $where[] = "`created_at` >= '$esc 00:00:00'";
    }
    if ($date_to !== '') {
        $esc = $conn->real_escape_string($date_to);
        $where[] = "`created_at` <= '$esc 23:59:59'";
    }

    if ($search !== '') {
        $esc = $conn->real_escape_string($search);
        $where[] = "(`name` LIKE '%$esc%' OR `phone` LIKE '%$esc%' OR `email` LIKE '%$esc%' OR `city` LIKE '%$esc%' OR `ai_notes` LIKE '%$esc%' OR `transcript` LIKE '%$esc%')";
    }
}
$where_sql = count($where) > 0 ? "WHERE " . implode(" AND ", $where) : "";

// Sorting SQL
$sort_sql = "ORDER BY `id` DESC";
if ($sort === 'id_asc') $sort_sql = "ORDER BY `id` ASC";
elseif ($sort === 'name_asc') $sort_sql = "ORDER BY `name` ASC";
elseif ($sort === 'duration_desc') $sort_sql = "ORDER BY `call_duration` DESC, `id` DESC";

// -------------------------------------------------------------
// EXCEL EXPORT HANDLER (FILTERED OR FULL DATA)
// -------------------------------------------------------------
if (isset($_GET['export']) && in_array($_GET['export'], array('filtered', 'full', 'all', 'csv'))) {
    $is_full_export = ($_GET['export'] === 'full' || $_GET['export'] === 'all');
    $export_filename = $is_full_export ? 'contacts-full-export-' . date('Y-m-d') . '.csv' : 'contacts-filtered-' . date('Y-m-d') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $export_filename . '"');
    
    $out = fopen('php://output', 'w');
    // Output BOM for Excel UTF-8 compatibility
    fputs($out, "\xEF\xBB\xBF");
    
    fputcsv($out, array(
        'Contact ID',
        'Department',
        'Source Channel',
        'Full Name',
        'Phone Number',
        'Email Address',
        'City / Location',
        'Call Status',
        'Interest Classification',
        'Duration (Seconds)',
        'Duration (Formatted)',
        'AI Interest Summary & Notes',
        'Automated 2-Day Follow-Up Date',
        'Date Created',
        'Full Conversation Transcript'
    ));

    $export_sql = "SELECT id, department, source, name, phone, email, city, call_status, call_duration, ai_notes, transcript, interest_summary, follow_up_date, created_at FROM `leads`";
    if (!empty($where_sql)) {
        $export_sql .= " " . $where_sql;
    }
    $export_sql .= " " . $sort_sql;

    if ($db_connected && $conn) {
        $export_res = $conn->query($export_sql);
        if ($export_res) {
            while ($r = $export_res->fetch_assoc()) {
                $int_class = 'Pending Evaluation';
                if ($r['call_status'] === 'Interview Interested') $int_class = 'Interested';
                elseif ($r['call_status'] === 'Not Interested') $int_class = 'Not Interested';
                elseif ($r['call_status'] === 'Call Received') $int_class = 'In Review';
                elseif ($r['call_status'] === 'Wrong Number' || $r['call_status'] === 'Not Received') $int_class = 'Unreachable';

                // Format transcript for cell
                $clean_transcript = '';
                if (!empty($r['transcript'])) {
                    $dec = @json_decode($r['transcript'], true);
                    if (is_array($dec)) {
                        $lines = array();
                        foreach ($dec as $t) {
                            $role = isset($t['role']) ? ucfirst($t['role']) : 'Speaker';
                            $msg  = isset($t['message']) ? $t['message'] : (isset($t['text']) ? $t['text'] : '');
                            $lines[] = "[$role]: $msg";
                        }
                        $clean_transcript = implode(" \n", $lines);
                    } else {
                        $clean_transcript = $r['transcript'];
                    }
                }

                fputcsv($out, array(
                    $r['id'],
                    $r['department'],
                    $r['source'],
                    $r['name'],
                    $r['phone'],
                    $r['email'],
                    $r['city'],
                    $r['call_status'],
                    $int_class,
                    $r['call_duration'],
                    format_contact_duration($r['call_duration']),
                    !empty($r['interest_summary']) ? $r['interest_summary'] : $r['ai_notes'],
                    !empty($r['follow_up_date']) ? $r['follow_up_date'] : 'None',
                    $r['created_at'],
                    $clean_transcript
                ));
            }
            $export_res->free();
        }
    }
    fclose($out);
    exit;
}

// -------------------------------------------------------------
// POST ACTIONS: BATCH AUTO-SCHEDULE & CRUD
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // 1. Batch Auto-Schedule 2-Day Follow-Ups
    if ($action === 'auto_schedule_followups' && $db_connected && $conn) {
        $two_days = date('Y-m-d', strtotime('+2 days'));
        $res = $conn->query("SELECT id, name FROM `leads` WHERE `department` = '" . $conn->real_escape_string($department_filter) . "' AND `call_status` = 'Not Interested' AND (`follow_up_date` IS NULL OR `follow_up_date` = '')");
        $scheduled_count = 0;
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $lid = (int)$row['id'];
                $sum = "NOT INTERESTED: Candidate declined immediate opportunity. Automatically scheduled a 2-day follow-up for talent network re-engagement.";
                $esc_sum = $conn->real_escape_string($sum);
                $conn->query("UPDATE `leads` SET `follow_up_date` = '$two_days', `interest_summary` = '$esc_sum' WHERE `id` = $lid AND `department` = '" . $conn->real_escape_string($department_filter) . "'");
                
                $chk = $conn->query("SELECT id FROM `interviews` WHERE `lead_id` = $lid");
                if ($chk && $chk->num_rows == 0) {
                    $notes = "Automated 2-Day Re-engagement Followup: Candidate was not interested initially. Scheduled for $two_days.";
                    $esc_notes = $conn->real_escape_string($notes);
                    $conn->query("INSERT INTO `interviews` (`lead_id`, `stage`, `scheduled_date`, `scheduled_time`, `interview_notes`) VALUES ($lid, 'Next Followup', '$two_days', '11:00:00', '$esc_notes')");
                }
                $scheduled_count++;
            }
            $res->free();
        }
        $_SESSION['flash_msg'] = "Automated 2-Day Follow-Up scheduled for $scheduled_count non-interested candidate(s) on " . date('M d, Y', strtotime($two_days)) . "!";
        header('Location: ' . $directory_url);
        exit;
    }

    // 2. Quick Manual Add Contact
    if ($action === 'campaign_prefill' && $db_connected && $conn) {
        $raw_ids = isset($_POST['selected_ids']) ? json_decode($_POST['selected_ids'], true) : array();
        $clean_ids = array();
        if (is_array($raw_ids)) foreach ($raw_ids as $raw_id) { $id = (int)$raw_id; if ($id > 0) $clean_ids[$id] = $id; }
        if (empty($clean_ids)) {
            $_SESSION['flash_err'] = 'Select at least one contact before creating a campaign.';
            header('Location: ' . $directory_url);
            exit;
        }
        $selected_sql = implode(',', array_values($clean_ids));
        $valid_ids = array();
        $dept_check = $conn->query("SELECT id FROM `leads` WHERE id IN ($selected_sql) AND department = '" . $conn->real_escape_string($department_filter) . "'");
        if ($dept_check) { while ($dept_row = $dept_check->fetch_assoc()) $valid_ids[] = (int)$dept_row['id']; $dept_check->free(); }
        if (count($valid_ids) !== count($clean_ids)) {
            $_SESSION['flash_err'] = 'Only contacts from this department can be used in its campaigns.';
            header('Location: ' . $directory_url);
            exit;
        }
        $_SESSION['campaign_prefill_contact_ids'] = $valid_ids;
        header('Location: campaigns.php?new_from_contacts=1&department=' . rawurlencode($department_filter));
        exit;
    }

    if ($action === 'update_name' && $db_connected && $conn) {
        $lead_id = isset($_POST['lead_id']) ? (int)$_POST['lead_id'] : 0;
        $real_name = isset($_POST['name']) && is_string($_POST['name']) ? trim(preg_replace('/\s+/', ' ', $_POST['name'])) : '';
        if ($lead_id > 0 && $real_name !== '' && strlen($real_name) <= 120 && $real_name !== 'Name unavailable') {
            $save_name = $conn->prepare('UPDATE `leads` SET `name` = ? WHERE `id` = ? AND `department` = ?');
            if ($save_name) {
                $save_name->bind_param('sis', $real_name, $lead_id, $department_filter);
                $save_name->execute(); $save_name->close();
                $_SESSION['flash_msg'] = 'Contact name saved.';
            }
        }
        header('Location: ' . $directory_url);
        exit;
    }

    if ($action === 'quick_add' && $db_connected && $conn) {
        $name   = isset($_POST['name']) ? trim($_POST['name']) : '';
        $phone  = isset($_POST['phone']) ? trim($_POST['phone']) : '';
        $email  = isset($_POST['email']) ? trim($_POST['email']) : '';
        $city   = isset($_POST['city']) ? trim($_POST['city']) : '';
        $source = isset($_POST['source']) ? trim($_POST['source']) : 'Other Data';
        $department = $department_filter;
        $initial_stages = array('HR Calling' => 'Pending Call', 'HR Interview' => 'Interview Pending', 'Parcel' => 'On the Way', 'Accounts' => 'Payment Pending', 'Sales' => 'Lead Pending', 'Field Payment' => 'Pending Payment', 'Feedback' => 'Pending Feedback', 'Complaints' => 'Open');
        $initial_stage = isset($initial_stages[$department]) ? $initial_stages[$department] : 'Pending Call';

        if (!empty($name) && !empty($phone)) {
            $stmt = $conn->prepare("INSERT INTO `leads` (`source`, `department`, `department_stage`, `name`, `phone`, `email`, `city`, `call_status`, `ai_notes`) VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending Call', 'Manual Entry')");
            if ($stmt) {
                $stmt->bind_param("sssssss", $source, $department, $initial_stage, $name, $phone, $email, $city);
                $saved = $stmt->execute();
                $new_lead_id = (int)$conn->insert_id;
                $stmt->close();
                if ($saved) {
                    automatic_call_enqueue($conn, $new_lead_id);
                    automatic_call_dispatch($conn, 1);
                    $auto_call_status = automatic_call_status($conn, $new_lead_id);
                    $call_notice = !$auto_call_status ? 'Automatic calling is disabled for this department.' : ($auto_call_status['status'] === 'accepted' ? 'Vozon accepted the automatic call.' : ($auto_call_status['status'] === 'queued' ? 'Automatic call is queued until a live department agent and calling hours are available.' : 'Automatic call status: ' . $auto_call_status['status'] . '. ' . $auto_call_status['last_error']));
                    $_SESSION['flash_msg'] = "Contact '$name' added to $source. " . $call_notice;
                }
            }
        }
        header('Location: ' . $directory_url);
        exit;
    }

    // 3. Delete Contact
    if ($action === 'delete_lead' && $db_connected && $conn) {
        $lead_id = isset($_POST['lead_id']) ? (int)$_POST['lead_id'] : 0;
        if ($lead_id > 0) {
            $stmt = $conn->prepare("DELETE FROM `leads` WHERE `id` = ? AND `department` = ?");
            if ($stmt) {
                $stmt->bind_param("is", $lead_id, $department_filter);
                $stmt->execute();
                $stmt->close();
                $_SESSION['flash_msg'] = "Contact #$lead_id removed.";
            }
        }
        header('Location: ' . $directory_url);
        exit;
    }
}

// -------------------------------------------------------------
// DYNAMIC DROPDOWN LISTS & KPI COUNTERS
// -------------------------------------------------------------
$cities_list = array();
$stat_total = 0;
$stat_interested = 0;
$stat_not_interested = 0;
$stat_followup_count = 0;
$stat_auto_call_queued = 0;

if ($db_connected && $conn) {
    $auto_queue_result = $conn->query("SELECT COUNT(*) AS cnt FROM `auto_call_queue` q INNER JOIN `leads` l ON l.id = q.lead_id WHERE q.`status` = 'queued' AND l.`department` = '" . $conn->real_escape_string($department_filter) . "'");
    if ($auto_queue_result && $auto_queue_row = $auto_queue_result->fetch_assoc()) { $stat_auto_call_queued = (int)$auto_queue_row['cnt']; $auto_queue_result->free(); }
    // Distinct cities for filter dropdown
    $c_res = $conn->query("SELECT DISTINCT city FROM `leads` WHERE `department` = '" . $conn->real_escape_string($department_filter) . "' AND city IS NOT NULL AND city != '' ORDER BY city ASC");
    if ($c_res) {
        while ($cr = $c_res->fetch_assoc()) {
            $cities_list[] = $cr['city'];
        }
        $c_res->free();
    }

    // Overall KPI metrics
    $s_res = $conn->query("SELECT 
        COUNT(*) as total,
        SUM(CASE WHEN call_status = 'Interview Interested' THEN 1 ELSE 0 END) as interested_cnt,
        SUM(CASE WHEN call_status = 'Not Interested' THEN 1 ELSE 0 END) as not_interested_cnt,
        SUM(CASE WHEN follow_up_date IS NOT NULL AND follow_up_date != '' THEN 1 ELSE 0 END) as followup_cnt
        FROM `leads` WHERE `department` = '" . $conn->real_escape_string($department_filter) . "'");
    if ($s_res && $st = $s_res->fetch_assoc()) {
        $stat_total          = (int)$st['total'];
        $stat_interested     = (int)$st['interested_cnt'];
        $stat_not_interested = (int)$st['not_interested_cnt'];
        $stat_followup_count = (int)$st['followup_cnt'];
        $s_res->free();
    }
}

// -------------------------------------------------------------
// FETCH FILTERED CONTACTS WITH PAGINATION
// -------------------------------------------------------------
$total_filtered = 0;
$leads = array();

if ($db_connected && $conn) {
    $count_res = $conn->query("SELECT COUNT(*) as cnt FROM `leads` $where_sql");
    if ($count_res && $crow = $count_res->fetch_assoc()) {
        $total_filtered = (int)$crow['cnt'];
        $count_res->free();
    }

    $total_pages = max(1, (int)ceil($total_filtered / $per_page));
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $per_page;

    $leads_res = $conn->query("SELECT id, department, source, name, phone, email, city, call_status, call_duration, ai_notes, vozon_call_id, recording_url, transcript, interest_summary, follow_up_date, created_at FROM `leads` $where_sql $sort_sql LIMIT $offset, $per_page");
    if ($leads_res) {
        while ($row = $leads_res->fetch_assoc()) {
            $leads[] = $row;
        }
        $leads_res->free();
    }
} else {
    $total_pages = 1;
}

// Check if any filters are active
$is_filtered = ($source_filter !== '' || $status_filter !== '' || $interest_filter !== '' || $followup_filter !== '' || $city_filter !== '' || $duration_filter !== '' || $date_from !== '' || $date_to !== '' || $search !== '');

require_once __DIR__ . '/includes/header.php';
?>

<style>
.transcript-bubble-ai {
    background: #f8faff;
    border-left: 3px solid #6366f1;
    border-radius: 6px;
    padding: 10px 14px;
    margin-bottom: 8px;
}
.transcript-bubble-user {
    background: #f0fdfa;
    border-left: 3px solid #0d9488;
    border-radius: 6px;
    padding: 10px 14px;
    margin-bottom: 8px;
}
.interest-pill-yes {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
    padding: 2px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
}
.interest-pill-no {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #fef2f2;
    color: #b91c1c;
    border: 1px solid #fecaca;
    padding: 2px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
}
.followup-badge-auto {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #fffbeb;
    color: #b45309;
    border: 1px solid #fde68a;
    padding: 3px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
}
.active-filter-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    color: #1d4ed8;
    padding: 2px 10px;
    border-radius: 9999px;
    font-size: 11px;
    font-weight: 600;
}
.active-filter-chip a {
    color: #1d4ed8;
    text-decoration: none;
    font-weight: bold;
}
.active-filter-chip a:hover {
    color: #b91c1c;
}

.contacts-page-header { margin-bottom: 20px; padding-bottom: 16px; border-bottom: 1px solid var(--border); display: flex; flex-direction: column; gap: 14px; min-width: 0; }
.contacts-heading h1 { margin: 0; font-size: 20px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.4px; }
.contacts-heading p { margin: 3px 0 0; color: var(--text-secondary); font-size: 13px; }
.contacts-header-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; min-width: 0; }
.contacts-export-actions, .contacts-primary-actions { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.contacts-header-toolbar .btn { white-space: nowrap; }
.contacts-followup-rule { margin: 0; padding: 8px 11px; border: 1px solid #e2e8f0; border-radius: 7px; background: #f8fafc; color: #64748b; font-size: 11px; line-height: 1.5; }
.contacts-followup-rule strong { color: #334155; }
@media (max-width: 760px) {
    .contacts-header-toolbar { align-items: stretch; }
    .contacts-export-actions, .contacts-primary-actions { width: 100%; }
    .contacts-export-actions .btn, .contacts-primary-actions .btn { flex: 1 1 145px; justify-content: center; }
}
</style>

<!-- Contacts title and actions -->
<div class="contacts-page-header">
    <div class="contacts-heading">
        <h1><?php echo htmlspecialchars($department_filter); ?> Directory</h1>
        <p>Search and manage contacts assigned to <?php echo htmlspecialchars($department_filter); ?>.</p>
    </div>
    <div class="contacts-header-toolbar">
        <div class="contacts-export-actions">
            <a href="contacts.php?<?php echo http_build_query(array_merge($_GET, array('department' => $department_filter, 'export' => 'filtered'))); ?>" class="btn btn-secondary" style="background:#f0fdf4; border-color:#86efac; color:#15803d;" title="Export filtered department contacts as CSV">Export filtered</a>
            <a href="<?php echo htmlspecialchars($directory_url . '&export=full'); ?>" class="btn btn-secondary" style="background:#f8fafc; border-color:#cbd5e1; color:#334155;" title="Export all <?php echo htmlspecialchars($department_filter); ?> contacts as CSV">Export department data</a>
        </div>
        <div class="contacts-primary-actions">
            <form method="POST" action="<?php echo htmlspecialchars($directory_url); ?>" style="display:inline;" onsubmit="return confirm('Queue 2-day follow-ups for this department?');">
                <input type="hidden" name="department" value="<?php echo htmlspecialchars($department_filter); ?>">
                <input type="hidden" name="action" value="auto_schedule_followups">
                <button type="submit" class="btn btn-secondary" style="background:#fffbeb; border-color:#fde68a; color:#b45309;" title="Queue unscheduled Not Interested contacts for two days later at 11 AM">Queue follow-ups</button>
            </form>
            <button type="button" class="btn btn-primary" onclick="document.getElementById('quickAddModal').style.display='flex'">+ Add contact</button>
        </div>
    </div>
    <p class="contacts-followup-rule"><strong>Follow-up rule:</strong> clicking Queue follow-ups schedules unscheduled contacts marked Not Interested for two days later at 11:00 AM. It does not place a call; candidate consent is not currently recorded.</p>
</div>

<!-- 4 KPI Intelligence Metric Cards -->
<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); margin-bottom: 20px;">
    <div class="kpi-card">
        <span class="kpi-label">Total Directory Contacts</span>
        <div class="kpi-value"><?php echo $stat_total; ?></div>
        <div class="kpi-meta"><?php echo htmlspecialchars($department_filter); ?> only</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Interested Candidates</span>
        <div class="kpi-value" style="color: #059669;"><?php echo $stat_interested; ?></div>
        <div class="kpi-meta">Qualified for Interview Screening</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Not Interested Candidates</span>
        <div class="kpi-value" style="color: #dc2626;"><?php echo $stat_not_interested; ?></div>
        <div class="kpi-meta">Declined Immediate Switch</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Scheduled Follow-Ups</span>
        <div class="kpi-value" style="color: #d97706;"><?php echo $stat_followup_count; ?></div>
        <div class="kpi-meta">Queued for an operator to review</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Automatic Calls Waiting</span>
        <div class="kpi-value" style="color: #7c3aed;"><?php echo $stat_auto_call_queued; ?></div>
        <div class="kpi-meta">New contacts waiting for a live department agent</div>
    </div>
</div>

<!-- ================================================================= -->
<!-- COMPREHENSIVE FILTER TOOLBAR CARD (PRIMARY & SECONDARY)          -->
<!-- ================================================================= -->
<div class="software-card" style="padding: 14px 18px; margin-bottom: 18px;">
    <form method="GET" action="contacts.php" id="contactsFilterForm">
        <input type="hidden" name="department" value="<?php echo htmlspecialchars($department_filter); ?>">
        <input type="hidden" name="department" value="<?php echo htmlspecialchars($department_filter); ?>">
        <!-- 1. Primary Filter Row -->
        <div style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between;">
            <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center; flex: 1;">
                <!-- Search Input -->
                <div style="position: relative; width: 230px;">
                    <svg style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); width: 14px; height: 14px; color: #94a3b8; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                    <input type="text" name="q" placeholder="Search name, phone, email, notes..." value="<?php echo htmlspecialchars($search); ?>" class="form-control-clean" style="padding-left: 30px; font-size: 12px;">
                </div>

                <!-- Source Channel -->
                <select name="source" class="form-control-clean" style="width: auto; padding: 7px 12px; font-size: 12px;">
                    <option value="">All Sources</option>
                    <option value="Job FB Data" <?php echo $source_filter === 'Job FB Data' ? 'selected' : ''; ?>>Job FB Data</option>
                    <option value="Work India Data" <?php echo $source_filter === 'Work India Data' ? 'selected' : ''; ?>>Work India Data</option>
                    <option value="Other Data" <?php echo $source_filter === 'Other Data' ? 'selected' : ''; ?>>Other Data</option>
                </select>

                <!-- Call Status -->
                <select name="status" class="form-control-clean" style="width: auto; padding: 7px 12px; font-size: 12px;">
                    <option value="">All Call Statuses</option>
                    <option value="Interview Interested" <?php echo $status_filter === 'Interview Interested' ? 'selected' : ''; ?>>Interview Interested</option>
                    <option value="Not Interested" <?php echo $status_filter === 'Not Interested' ? 'selected' : ''; ?>>Not Interested</option>
                    <option value="Call Received" <?php echo $status_filter === 'Call Received' ? 'selected' : ''; ?>>Call Received</option>
                    <option value="Not Received" <?php echo $status_filter === 'Not Received' ? 'selected' : ''; ?>>Not Received</option>
                    <option value="Wrong Number" <?php echo $status_filter === 'Wrong Number' ? 'selected' : ''; ?>>Wrong Number</option>
                    <option value="Pending Call" <?php echo $status_filter === 'Pending Call' ? 'selected' : ''; ?>>Pending Call</option>
                </select>

                <!-- Interest Status -->
                <select name="interest" class="form-control-clean" style="width: auto; padding: 7px 12px; font-size: 12px;">
                    <option value="">All Interest Outcomes</option>
                    <option value="interested" <?php echo $interest_filter === 'interested' ? 'selected' : ''; ?>>ðŸŸ¢ Interested Only</option>
                    <option value="not_interested" <?php echo $interest_filter === 'not_interested' ? 'selected' : ''; ?>>ðŸ”´ Not Interested Only</option>
                    <option value="pending" <?php echo $interest_filter === 'pending' ? 'selected' : ''; ?>>ðŸŸ¡ Pending Call</option>
                </select>

                <!-- Apply Filters Button -->
                <button type="submit" class="btn btn-primary btn-sm" style="padding: 7px 14px;">Apply Filter</button>

                <!-- More Filters Toggle Button -->
                <button type="button" onclick="toggleMoreFilters()" class="btn btn-secondary btn-sm" id="btnToggleMore" style="padding: 7px 12px;">
                    <svg style="width: 12px; height: 12px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/></svg>
                    More Filters â–¼
                </button>

                <?php if ($is_filtered): ?>
                    <a href="<?php echo htmlspecialchars($directory_url); ?>" class="btn btn-secondary btn-sm" style="color:#b91c1c; border-color:#fecaca; background:#fff1f2;">Reset Filters</a>
                <?php endif; ?>
            </div>

            <!-- Contacts Count -->
            <div style="font-size: 12px; color: var(--text-secondary); font-weight: 600; white-space: nowrap;">
                Found: <strong style="color: #0f172a; font-family: monospace;"><?php echo $total_filtered; ?></strong> contacts
            </div>
        </div>

        <!-- 2. Expandable Advanced Filter Row -->
        <div id="moreFiltersPanel" style="display: <?php echo ($followup_filter !== '' || $city_filter !== '' || $duration_filter !== '' || $date_from !== '' || $date_to !== '' || $sort !== 'id_desc') ? 'grid' : 'none'; ?>; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; border-top: 1px solid #f1f5f9; margin-top: 12px; padding-top: 12px;">
            <!-- City / Location Filter -->
            <div>
                <label style="display:block; font-size:10px; font-weight:700; text-transform:uppercase; color:#64748b; margin-bottom:4px;">City / Location</label>
                <select name="city" class="form-control-clean" style="padding: 6px 10px; font-size: 11px;">
                    <option value="">All Locations</option>
                    <?php foreach ($cities_list as $ct): ?>
                        <option value="<?php echo htmlspecialchars($ct); ?>" <?php echo $city_filter === $ct ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($ct); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Follow-Up Schedule Filter -->
            <div>
                <label style="display:block; font-size:10px; font-weight:700; text-transform:uppercase; color:#64748b; margin-bottom:4px;">Follow-Up Schedule</label>
                <select name="followup" class="form-control-clean" style="padding: 6px 10px; font-size: 11px;">
                    <option value="">All Contacts</option>
                    <option value="has_followup" <?php echo $followup_filter === 'has_followup' ? 'selected' : ''; ?>>ðŸ“… Has Follow-Up Scheduled</option>
                    <option value="no_followup" <?php echo $followup_filter === 'no_followup' ? 'selected' : ''; ?>>No Follow-Up</option>
                </select>
            </div>

            <!-- Call Duration Filter -->
            <div>
                <label style="display:block; font-size:10px; font-weight:700; text-transform:uppercase; color:#64748b; margin-bottom:4px;">Call Duration</label>
                <select name="duration" class="form-control-clean" style="padding: 6px 10px; font-size: 11px;">
                    <option value="">Any Duration</option>
                    <option value="0" <?php echo $duration_filter === '0' ? 'selected' : ''; ?>>0s (Unconnected / Pending)</option>
                    <option value="short" <?php echo $duration_filter === 'short' ? 'selected' : ''; ?>>Short (&lt; 60 seconds)</option>
                    <option value="medium" <?php echo $duration_filter === 'medium' ? 'selected' : ''; ?>>Medium (60 - 120s)</option>
                    <option value="long" <?php echo $duration_filter === 'long' ? 'selected' : ''; ?>>Long (&gt; 120 seconds)</option>
                </select>
            </div>

            <!-- Date Created Range: From -->
            <div>
                <label style="display:block; font-size:10px; font-weight:700; text-transform:uppercase; color:#64748b; margin-bottom:4px;">Added From</label>
                <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" class="form-control-clean" style="padding: 5px 8px; font-size: 11px; font-family: monospace;">
            </div>

            <!-- Date Created Range: To -->
            <div>
                <label style="display:block; font-size:10px; font-weight:700; text-transform:uppercase; color:#64748b; margin-bottom:4px;">Added Through</label>
                <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" class="form-control-clean" style="padding: 5px 8px; font-size: 11px; font-family: monospace;">
            </div>

            <!-- Sort By -->
            <div>
                <label style="display:block; font-size:10px; font-weight:700; text-transform:uppercase; color:#64748b; margin-bottom:4px;">Sort By</label>
                <select name="sort" class="form-control-clean" style="padding: 6px 10px; font-size: 11px;">
                    <option value="id_desc" <?php echo $sort === 'id_desc' ? 'selected' : ''; ?>>Newest First</option>
                    <option value="id_asc" <?php echo $sort === 'id_asc' ? 'selected' : ''; ?>>Oldest First</option>
                    <option value="name_asc" <?php echo $sort === 'name_asc' ? 'selected' : ''; ?>>Candidate Name (A-Z)</option>
                    <option value="duration_desc" <?php echo $sort === 'duration_desc' ? 'selected' : ''; ?>>Call Duration (High to Low)</option>
                </select>
            </div>
        </div>

        <!-- 3. Active Filter Chips Display -->
        <?php if ($is_filtered): ?>
            <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 10px; padding-top: 8px; border-top: 1px solid #f1f5f9;">
                <span style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #64748b;">Active Filters:</span>
                <?php if ($search !== ''): ?>
                    <span class="active-filter-chip">Query: "<?php echo htmlspecialchars($search); ?>" <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('q' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
                <?php if ($source_filter !== ''): ?>
                    <span class="active-filter-chip">Source: <?php echo htmlspecialchars($source_filter); ?> <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('source' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
                <?php if ($status_filter !== ''): ?>
                    <span class="active-filter-chip">Status: <?php echo htmlspecialchars($status_filter); ?> <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('status' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
                <?php if ($interest_filter !== ''): ?>
                    <span class="active-filter-chip">Interest: <?php echo ucfirst($interest_filter); ?> <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('interest' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
                <?php if ($city_filter !== ''): ?>
                    <span class="active-filter-chip">City: <?php echo htmlspecialchars($city_filter); ?> <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('city' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
                <?php if ($followup_filter !== ''): ?>
                    <span class="active-filter-chip">Follow-up: <?php echo $followup_filter === 'has_followup' ? 'Has Follow-Up' : 'No Follow-Up'; ?> <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('followup' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
                <?php if ($duration_filter !== ''): ?>
                    <span class="active-filter-chip">Duration: <?php echo htmlspecialchars($duration_filter); ?> <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('duration' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
                <?php if ($date_from !== '' || $date_to !== ''): ?>
                    <span class="active-filter-chip">Date: <?php echo htmlspecialchars($date_from); ?> to <?php echo htmlspecialchars($date_to); ?> <a href="<?php echo 'contacts.php?' . http_build_query(array_merge($_GET, array('date_from' => '', 'date_to' => ''))); ?>">âœ•</a></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </form>
</div>

<!-- ================================================================= -->
<!-- CONTACTS TABLE CARD                                               -->
<!-- ================================================================= -->
<div class="software-card" style="padding: 0; overflow: hidden; box-shadow: var(--shadow-card);">
    <!-- Sub-header bar with Pagination page-size selector & Export links -->
    <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 18px; background: #ffffff; border-bottom: 1px solid var(--border);">
        <div style="font-size: 12px; color: #64748b;">
            <?php if ($total_filtered > 0): ?>
                Showing <strong style="color: #0f172a; font-family: monospace;"><?php echo ($page - 1) * $per_page + 1; ?>-<?php echo min($page * $per_page, $total_filtered); ?></strong> of <strong style="color: #0f172a; font-family: monospace;"><?php echo $total_filtered; ?></strong> contacts
            <?php else: ?>
                <span>0 contacts found</span>
            <?php endif; ?>
        </div>

        <div style="display: flex; align-items: center; gap: 12px;">
            <button type="button" class="btn btn-primary btn-sm" onclick="createCampaignFromSelected()">Create campaign from selected</button>
            <!-- Rows per page selector -->
            <label style="display: flex; align-items: center; gap: 6px; font-size: 11px; color: #64748b;">
                Per page:
                <select onchange="location.href='contacts.php?<?php echo http_build_query(array_merge($_GET, array('page' => 1))); ?>&per_page=' + this.value" style="padding: 3px 6px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 11px;">
                    <option value="25" <?php echo $per_page_param === '25' ? 'selected' : ''; ?>>25</option>
                    <option value="50" <?php echo $per_page_param === '50' ? 'selected' : ''; ?>>50</option>
                    <option value="100" <?php echo $per_page_param === '100' ? 'selected' : ''; ?>>100</option>
                    <option value="all" <?php echo $per_page_param === 'all' ? 'selected' : ''; ?>>View All</option>
                </select>
            </label>

            <!-- Quick Export Link for current view -->
            <a href="contacts.php?<?php echo http_build_query(array_merge($_GET, array('department' => $department_filter, 'export' => 'filtered'))); ?>" class="btn btn-secondary btn-sm" style="font-size: 11px; padding: 4px 10px; color: #15803d; border-color: #86efac; background: #f0fdf4;" title="Export currently filtered department contacts">
                Export Filtered
            </a>
            <a href="<?php echo htmlspecialchars($directory_url . '&export=full'); ?>" class="btn btn-secondary btn-sm" style="font-size: 11px; padding: 4px 10px;" title="Export this department's contacts">
                Export Department Data
            </a>
        </div>
    </div>

    <!-- Contacts Table -->
    <div style="overflow-x: auto;">
        <table class="software-table">
            <thead>
                <tr>
                    <th style="width: 54px;"><input type="checkbox" id="selectVisibleContacts" title="Select visible contacts" onchange="toggleVisibleContacts(this)"></th>
                    <th style="min-width: 110px;">Source</th>
                    <th style="min-width: 180px;">Candidate Info</th>
                    <th style="min-width: 140px;">Interest Status</th>
                    <th style="min-width: 280px;">AI Summary &amp; 2-Day Follow-Up</th>
                    <th style="min-width: 260px;">Call Transcript (AI &amp; User Dialogue)</th>
                    <th style="text-align: right; min-width: 120px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($leads)): ?>
                    <tr>
                        <td colspan="7" style="padding: 48px; text-align: center; color: var(--text-secondary);">
                            <div style="font-size: 24px; margin-bottom: 6px;">ðŸ”</div>
                            <strong style="color: #0f172a; font-size: 14px;">No matching contacts found</strong>
                            <p style="font-size: 12px; margin-top: 4px; color: #64748b;">Try loosening or clearing your filter criteria.</p>
                            <a href="<?php echo htmlspecialchars($directory_url); ?>" class="btn btn-primary btn-sm" style="margin-top: 10px;">Clear All Filters</a>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($leads as $l): 
                        $lid = (int)$l['id'];
                        $status = $l['call_status'];
                        $is_interested = ($status === 'Interview Interested');
                        $is_not_interested = ($status === 'Not Interested');
                        $has_followup = !empty($l['follow_up_date']);

                        // Decode transcript JSON or parse lines
                        $transcript_raw = $l['transcript'];
                        $transcript_turns = array();
                        if (!empty($transcript_raw)) {
                            $decoded = @json_decode($transcript_raw, true);
                            if (is_array($decoded)) {
                                $transcript_turns = $decoded;
                            } else {
                                $lines = explode("\n", $transcript_raw);
                                foreach ($lines as $ln) {
                                    $ln = trim($ln);
                                    if (empty($ln)) continue;
                                    if (stripos($ln, 'assistant:') === 0 || stripos($ln, 'ai:') === 0) {
                                        $transcript_turns[] = array('role' => 'assistant', 'message' => preg_replace('/^(assistant|ai):\s*/i', '', $ln));
                                    } elseif (stripos($ln, 'user:') === 0 || stripos($ln, 'candidate:') === 0 || stripos($ln, 'caller:') === 0) {
                                        $transcript_turns[] = array('role' => 'user', 'message' => preg_replace('/^(user|candidate|caller):\s*/i', '', $ln));
                                    } else {
                                        $transcript_turns[] = array('role' => 'assistant', 'message' => $ln);
                                    }
                                }
                            }
                        }
                    ?>
                        <tr>
                            <td style="color: var(--text-secondary); font-weight: 600;">
                                <input type="checkbox" class="contact-campaign-check" value="<?php echo $lid; ?>" aria-label="Select <?php echo htmlspecialchars($l['name'], ENT_QUOTES, 'UTF-8'); ?>">
                                <div>#<?php echo $lid; ?></div>
                            </td>
                            <td>
                                <?php if ($l['source'] == 'Job FB Data'): ?>
                                    <span class="source-tag tag-fb">Job FB</span>
                                <?php elseif ($l['source'] == 'Work India Data'): ?>
                                    <span class="source-tag tag-wi">WorkIndia</span>
                                <?php else: ?>
                                    <span class="source-tag tag-ot">Other</span>
                                <?php endif; ?>
                                <div style="font-size:10px;color:#64748b;margin-top:4px;"><?php echo htmlspecialchars($l['department']); ?></div>
                            </td>
                            <td>
                                <div style="font-weight: 700; color: var(--text-heading);"><?php echo htmlspecialchars($l['name']); ?></div>
                                <?php if ($l['name'] === 'Name unavailable'): ?>
                                <form method="POST" action="<?php echo htmlspecialchars($directory_url); ?>" style="display:flex;gap:4px;margin-top:4px;">
                                    <input type="hidden" name="action" value="update_name"><input type="hidden" name="lead_id" value="<?php echo $lid; ?>"><input type="hidden" name="department" value="<?php echo htmlspecialchars($department_filter); ?>">
                                    <input type="text" name="name" required maxlength="120" placeholder="Add verified name" aria-label="Verified name for <?php echo htmlspecialchars($l['phone']); ?>" style="width:130px;padding:4px;border:1px solid #cbd5e1;border-radius:5px;font-size:11px;">
                                    <button type="submit" class="btn btn-secondary btn-sm" style="padding:3px 6px;">Save</button>
                                </form>
                                <?php endif; ?>
                                <div style="font-size: 12px; color: var(--text-secondary); font-family: monospace;"><?php echo htmlspecialchars($l['phone']); ?></div>
                                <div style="font-size: 11px; color: var(--text-muted);"><?php echo htmlspecialchars($l['city'] ? $l['city'] : 'Location not specified'); ?></div>
                            </td>
                            <td>
                                <?php if ($is_interested): ?>
                                    <span class="interest-pill-yes">
                                        <span style="font-size: 9px;">â—</span> Interested
                                    </span>
                                <?php elseif ($is_not_interested): ?>
                                    <span class="interest-pill-no">
                                        <span style="font-size: 9px;">â—</span> Not Interested
                                    </span>
                                <?php elseif ($status === 'Call Received'): ?>
                                    <span class="status-badge badge-received">Call Received</span>
                                <?php elseif ($status === 'Wrong Number'): ?>
                                    <span class="status-badge badge-wrong">Wrong Number</span>
                                <?php elseif ($status === 'Not Received'): ?>
                                    <span class="status-badge badge-notreceived">Not Received</span>
                                <?php else: ?>
                                    <span class="status-badge badge-pendingcall">Pending Call</span>
                                <?php endif; ?>

                                <?php if ($l['call_duration'] > 0): ?>
                                    <div style="font-size: 10px; color: var(--text-muted); margin-top: 3px; font-family: monospace;">
                                        â± <?php echo format_contact_duration($l['call_duration']); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <!-- AI Summary -->
                                <div style="font-size: 12px; color: #334155; line-height: 1.45; margin-bottom: 6px;">
                                    <?php 
                                        if (!empty($l['interest_summary'])) {
                                            echo htmlspecialchars($l['interest_summary']);
                                        } elseif (!empty($l['ai_notes'])) {
                                            echo htmlspecialchars($l['ai_notes']);
                                        } else {
                                            echo '<span style="color:#94a3b8; font-style:italic;">Pending call trigger</span>';
                                        }
                                    ?>
                                </div>

                                <!-- Automated 2-Day Follow-Up Banner -->
                                <?php if ($has_followup): ?>
                                    <div class="followup-badge-auto" title="Automated re-engagement follow-up scheduled">
                                        <span>ðŸ“…</span>
                                        <span>Auto Follow-Up: <strong><?php echo date('M d, Y', strtotime($l['follow_up_date'])); ?></strong> (In 2 Days)</span>
                                    </div>
                                <?php elseif ($is_not_interested): ?>
                                    <div class="followup-badge-auto" style="background:#fee2e2; border-color:#fca5a5; color:#991b1b;">
                                        <span>âš¡</span> Follow-up due in 2 days
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($transcript_turns)): ?>
                                    <!-- Transcript Preview Snippet -->
                                    <div style="font-size: 11px; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 6px 10px; margin-bottom: 6px; max-height: 65px; overflow: hidden; line-height: 1.4;">
                                        <?php 
                                            $first_ai = '';
                                            $first_user = '';
                                            foreach ($transcript_turns as $turn) {
                                                if (empty($first_ai) && in_array(strtolower($turn['role']), array('assistant', 'ai', 'agent'))) {
                                                    $first_ai = $turn['message'];
                                                }
                                                if (empty($first_user) && in_array(strtolower($turn['role']), array('user', 'candidate', 'caller'))) {
                                                    $first_user = $turn['message'];
                                                }
                                            }
                                        ?>
                                        <?php if ($first_ai): ?>
                                            <div style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-bottom: 2px;">
                                                <strong style="color: #4f46e5;">ðŸ¤– AI:</strong> <?php echo htmlspecialchars($first_ai); ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($first_user): ?>
                                            <div style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                                <strong style="color: #0f766e;">ðŸ‘¤ User:</strong> <?php echo htmlspecialchars($first_user); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <button type="button" class="btn btn-secondary btn-sm" style="font-size: 11px; padding: 3px 8px; color: #4338ca; border-color: #c7d2fe; background: #eef2ff;" onclick="viewFullTranscriptModal(<?php echo htmlspecialchars(json_encode($l)); ?>, <?php echo htmlspecialchars(json_encode($transcript_turns)); ?>)">
                                        ðŸ’¬ View Full Transcript (<?php echo count($transcript_turns); ?> turns)
                                    </button>
                                <?php else: ?>
                                    <div style="font-size: 11px; color: #94a3b8; font-style: italic;">
                                        No transcript recorded yet.
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: right;">
                                <div style="display: inline-flex; gap: 6px;">
                                    <button type="button" class="btn btn-primary btn-sm" onclick="triggerAiCall(<?php echo $lid; ?>, '<?php echo addslashes($l['name']); ?>', '<?php echo addslashes($l['phone']); ?>')">
                                        ðŸ“ž AI Call
                                    </button>
                                    <form method="POST" action="<?php echo htmlspecialchars($directory_url); ?>" style="display:inline;" onsubmit="return confirm('Remove contact #<?php echo $lid; ?>?');">
                                        <input type="hidden" name="action" value="delete_lead">
                                        <input type="hidden" name="department" value="<?php echo htmlspecialchars($department_filter); ?>">
                                        <input type="hidden" name="lead_id" value="<?php echo $lid; ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm" style="color: #dc2626;" title="Delete">âœ•</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Pagination Footer -->
    <?php if ($total_pages > 1 && !$is_view_all): ?>
        <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 18px; border-top: 1px solid var(--border); background: #f8fafc;">
            <div style="font-size: 12px; color: #64748b;">
                Page <strong style="color: #0f172a; font-family: monospace;"><?php echo $page; ?></strong> of <strong style="color: #0f172a; font-family: monospace;"><?php echo $total_pages; ?></strong>
            </div>

            <div style="display: flex; align-items: center; gap: 6px;">
                <!-- Previous Button -->
                <a href="<?php echo $page > 1 ? 'contacts.php?' . http_build_query(array_merge($_GET, array('page' => $page - 1))) : '#'; ?>" class="btn btn-secondary btn-sm" style="<?php echo $page <= 1 ? 'opacity: 0.4; pointer-events: none;' : ''; ?> padding: 5px 12px; font-size: 11px;">
                    Previous
                </a>

                <!-- Numbered Page Pills -->
                <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                    <a href="contacts.php?<?php echo http_build_query(array_merge($_GET, array('page' => $p))); ?>" class="btn" style="min-width: 28px; height: 28px; padding: 0 6px; font-size: 11px; font-weight: 700; border-radius: 6px; display: inline-flex; align-items: center; justify-content: center; <?php echo $p === $page ? 'background: #2563eb; color: #ffffff; border: 1px solid #2563eb;' : 'background: #ffffff; color: #334155; border: 1px solid #cbd5e1;'; ?>">
                        <?php echo $p; ?>
                    </a>
                <?php endfor; ?>

                <!-- Next Button -->
                <a href="<?php echo $page < $total_pages ? 'contacts.php?' . http_build_query(array_merge($_GET, array('page' => $page + 1))) : '#'; ?>" class="btn btn-secondary btn-sm" style="<?php echo $page >= $total_pages ? 'opacity: 0.4; pointer-events: none;' : ''; ?> padding: 5px 12px; font-size: 11px;">
                    Next
                </a>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- ================================================================= -->
<!-- MODAL: DETAILED FULL TRANSCRIPT & AUDIO VIEWER                    -->
<!-- ================================================================= -->
<div id="fullTranscriptModal" class="modal-overlay">
    <div class="modal-container" style="max-width: 620px;">
        <div style="background: #ffffff; padding: 18px 22px; border-bottom: 1px solid var(--border); display:flex; justify-content:space-between; align-items:center;">
            <div>
                <div style="display:flex; align-items:center; gap:8px;">
                    <h3 style="font-size: 16px; font-weight: 800; color: var(--text-heading);" id="tModalCandidateName">Candidate Transcript</h3>
                    <span id="tModalInterestBadge"></span>
                </div>
                <div style="font-size: 12px; color: var(--text-secondary); margin-top: 2px;" id="tModalContactMeta">Phone &bull; Location</div>
            </div>
            <button type="button" onclick="closeTranscriptModal()" style="background:none; border:none; color:var(--text-secondary); font-size:18px; font-weight:700; cursor:pointer;">âœ•</button>
        </div>

        <div style="padding: 22px; max-height: 75vh; overflow-y: auto;">
            <!-- AI Interest & Qualification Summary Card -->
            <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; margin-bottom: 16px;">
                <div style="font-size: 10px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 4px;">
                    AI Interest Evaluation &amp; Summary
                </div>
                <div style="font-size: 13px; font-weight: 600; color: #0f172a; line-height: 1.5;" id="tModalSummary">
                    --
                </div>
                <div id="tModalFollowUpAlert" style="margin-top: 8px; display: none;">
                    <span class="followup-badge-auto">
                        <span>ðŸ“…</span> Automated Follow-Up Scheduled in 2 Days (<span id="tModalFollowUpDate"></span>)
                    </span>
                </div>
            </div>

            <!-- Audio Recording Player -->
            <div id="tModalAudioSection" style="display:none; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px;">
                <div style="font-size: 10px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 6px;">
                    Voice Audio Recording
                </div>
                <audio id="tModalAudioPlayer" controls style="width: 100%; height: 36px;"></audio>
            </div>

            <!-- Dialogue Turns Container -->
            <div style="font-size: 11px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 10px;">
                Full Verbatim Dialogue (What User Said vs What AI Said)
            </div>
            <div id="tModalDialogueContainer" style="display: flex; flex-direction: column; gap: 8px;">
                <!-- Populated dynamically via JS -->
            </div>
        </div>

        <div style="padding: 14px 22px; border-top: 1px solid var(--border); display:flex; justify-content: flex-end; background: #f8fafc;">
            <button type="button" class="btn btn-secondary" onclick="closeTranscriptModal()">Close Transcript</button>
        </div>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL: QUICK ADD CONTACT                                          -->
<!-- ================================================================= -->
<div id="quickAddModal" class="modal-overlay">
    <div class="modal-container" style="max-width: 480px;">
        <div style="background: #ffffff; padding: 18px 22px; border-bottom: 1px solid var(--border); display:flex; justify-content:space-between; align-items:center;">
            <h3 style="font-size: 15px; font-weight: 700; color: var(--text-heading);">Add Contact Record</h3>
            <button type="button" onclick="document.getElementById('quickAddModal').style.display='none'" style="background:none; border:none; color:var(--text-secondary); font-size:16px; font-weight:700; cursor:pointer;">âœ•</button>
        </div>
        <form method="POST" action="<?php echo htmlspecialchars($directory_url); ?>" style="padding: 22px;">
            <input type="hidden" name="action" value="quick_add">
            <input type="hidden" name="department" value="<?php echo htmlspecialchars($department_filter); ?>">
            <div style="margin-bottom: 14px;">
                <label style="display:block; font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:5px;">Target Channel Source</label>
                <select name="source" class="form-control-clean">
                    <option value="Job FB Data">Job FB Data (Facebook Lead Ads)</option>
                    <option value="Work India Data">Work India Data</option>
                    <option value="Other Data">Other Data</option>
                </select>
            </div>
            <div style="margin-bottom: 14px;">
                <label style="display:block; font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:5px;">Candidate Name *</label>
                <input type="text" name="name" required placeholder="e.g. Rahul Sharma" class="form-control-clean">
            </div>
            <div style="margin-bottom: 14px;">
                <label style="display:block; font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:5px;">Phone Number *</label>
                <input type="text" name="phone" required placeholder="e.g. +91 9820012345" class="form-control-clean">
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom: 20px;">
                <div>
                    <label style="display:block; font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:5px;">City</label>
                    <input type="text" name="city" placeholder="e.g. Mumbai" class="form-control-clean">
                </div>
                <div>
                    <label style="display:block; font-size:12px; font-weight:700; color:var(--text-secondary); margin-bottom:5px;">Email</label>
                    <input type="email" name="email" placeholder="rahul.sharma@gmail.com" class="form-control-clean">
                </div>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('quickAddModal').style.display='none'">Cancel</button>
                <button type="submit" class="btn btn-primary">Save to Contacts</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleVisibleContacts(master) {
    document.querySelectorAll('.contact-campaign-check').forEach(function(box) { box.checked = master.checked; });
}

function createCampaignFromSelected() {
    var ids = Array.prototype.slice.call(document.querySelectorAll('.contact-campaign-check:checked')).map(function(box) { return box.value; });
    if (!ids.length) { alert('Select one or more contacts first.'); return; }
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = '<?php echo htmlspecialchars($directory_url); ?>';
    var action = document.createElement('input'); action.type = 'hidden'; action.name = 'action'; action.value = 'campaign_prefill'; form.appendChild(action);
    var department = document.createElement('input'); department.type = 'hidden'; department.name = 'department'; department.value = '<?php echo htmlspecialchars(addslashes($department_filter)); ?>'; form.appendChild(department);
    var selected = document.createElement('input'); selected.type = 'hidden'; selected.name = 'selected_ids'; selected.value = JSON.stringify(ids); form.appendChild(selected);
    document.body.appendChild(form);
    form.submit();
}

function toggleMoreFilters() {
    var panel = document.getElementById('moreFiltersPanel');
    var btn = document.getElementById('btnToggleMore');
    if (panel.style.display === 'none' || panel.style.display === '') {
        panel.style.display = 'grid';
        btn.innerHTML = '<svg style="width: 12px; height: 12px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7"/></svg> Less Filters â–²';
    } else {
        panel.style.display = 'none';
        btn.innerHTML = '<svg style="width: 12px; height: 12px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/></svg> More Filters â–¼';
    }
}

function viewFullTranscriptModal(lead, turns) {
    document.getElementById('tModalCandidateName').innerText = lead.name;
    document.getElementById('tModalContactMeta').innerText = lead.phone + (lead.city ? ' â€¢ ' + lead.city : '') + ' â€¢ Source: ' + lead.source;

    var badgeEl = document.getElementById('tModalInterestBadge');
    if (lead.call_status === 'Interview Interested') {
        badgeEl.innerHTML = '<span class="interest-pill-yes">â— Interested</span>';
    } else if (lead.call_status === 'Not Interested') {
        badgeEl.innerHTML = '<span class="interest-pill-no">â— Not Interested</span>';
    } else {
        badgeEl.innerHTML = '<span class="status-badge badge-pendingcall">' + (lead.call_status || 'Pending Call') + '</span>';
    }

    document.getElementById('tModalSummary').innerText = lead.interest_summary || lead.ai_notes || 'Call completed. Evaluation recorded.';

    var fAlert = document.getElementById('tModalFollowUpAlert');
    if (lead.follow_up_date) {
        document.getElementById('tModalFollowUpDate').innerText = lead.follow_up_date;
        fAlert.style.display = 'block';
    } else if (lead.call_status === 'Not Interested') {
        document.getElementById('tModalFollowUpDate').innerText = 'In 2 Days';
        fAlert.style.display = 'block';
    } else {
        fAlert.style.display = 'none';
    }

    var audioSec = document.getElementById('tModalAudioSection');
    var player = document.getElementById('tModalAudioPlayer');
    if (lead.recording_url) {
        player.src = lead.recording_url;
        audioSec.style.display = 'block';
    } else {
        player.src = '';
        audioSec.style.display = 'none';
    }

    var container = document.getElementById('tModalDialogueContainer');
    container.innerHTML = '';

    if (!turns || turns.length === 0) {
        container.innerHTML = '<div style="color: #94a3b8; font-style: italic; padding: 12px; text-align: center;">No transcript turns recorded.</div>';
    } else {
        turns.forEach(function(turn) {
            var role = (turn.role || '').toLowerCase();
            var isAssistant = (role === 'assistant' || role === 'ai' || role === 'agent');
            var bubble = document.createElement('div');
            bubble.className = isAssistant ? 'transcript-bubble-ai' : 'transcript-bubble-user';
            
            var header = document.createElement('div');
            header.style.fontSize = '10px';
            header.style.fontWeight = '800';
            header.style.textTransform = 'uppercase';
            header.style.marginBottom = '3px';
            header.style.color = isAssistant ? '#4f46e5' : '#0f766e';
            header.innerHTML = isAssistant ? 'ðŸ¤– AI Voice Agent (HR-CBO)' : 'ðŸ‘¤ ' + escapeHtml(lead.name) + ' (Candidate)';
            
            var msg = document.createElement('div');
            msg.style.fontSize = '12px';
            msg.style.color = '#1e293b';
            msg.style.lineHeight = '1.5';
            msg.innerText = turn.message || turn.text || turn.content || '';
            
            bubble.appendChild(header);
            bubble.appendChild(msg);
            container.appendChild(bubble);
        });
    }

    document.getElementById('fullTranscriptModal').style.display = 'flex';
}

function closeTranscriptModal() {
    var player = document.getElementById('tModalAudioPlayer');
    if (player) {
        player.pause();
        player.src = '';
    }
    document.getElementById('fullTranscriptModal').style.display = 'none';
}

function escapeHtml(text) {
    if (!text) return '';
    return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}

function triggerAiCall(leadId, name, phone) {
    if (!confirm('Initiate real-time AI Voice Call to ' + name + ' (' + phone + ')?')) {
        return;
    }

    var btn = event.target;
    var origText = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Calling...';

    var fd = new FormData();
    fd.append('lead_id', leadId);

    fetch('ai_caller.php', {
        method: 'POST',
        body: fd
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (data.status === 'Interview Interested') {
            alert('âœ… Call Completed! ' + name + ' is INTERESTED. Scheduled for interview.');
        } else if (data.status === 'Not Interested') {
            alert('â„¹ï¸ Call Completed: ' + name + ' is NOT INTERESTED.\nAutomated 2-Day Follow-Up has been scheduled.');
        } else {
            alert('Call finished: ' + data.status + '\n' + (data.ai_notes || ''));
        }
        window.location.reload();
    })
    .catch(function(err) {
        alert('Call initiation notice: ' + err);
        btn.disabled = false;
        btn.innerText = origText;
    });
}

<?php if (isset($_GET['add']) && $_GET['add'] === '1' && $department_filter !== ''): ?>
document.getElementById('quickAddModal').style.display = 'flex';
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
