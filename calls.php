<?php
/**
 * Calls Page - Call Ledger
 * Switchboard Theme: High-legibility call intelligence and voice record review
 * Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
$page_title = 'Call Ledger';

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/department_groups.php';

$group_key = isset($_REQUEST['group']) ? trim($_REQUEST['group']) : '';
$call_department = isset($_REQUEST['department']) ? trim($_REQUEST['department']) : '';
$business_groups = leadops_department_groups();
$known_call_departments = array();
foreach ($business_groups as $business_group) $known_call_departments = array_merge($known_call_departments, $business_group['departments']);
if ($call_department !== '') {
    if (!in_array($call_department, $known_call_departments, true)) { header('Location: departments.php'); exit; }
    $allowed_call_departments = array($call_department);
    $ledger_action_url = 'calls.php?department=' . rawurlencode($call_department);
    $ledger_title = $call_department . ' Call Ledger';
    $safe_departments = array();
    foreach ($allowed_call_departments as $department_name) $safe_departments[] = "'" . ($conn ? $conn->real_escape_string($department_name) : addslashes($department_name)) . "'";
    $call_scope_sql = "`department` IN (" . implode(',', $safe_departments) . ')';
} elseif ($group_key !== '' && isset($business_groups[$group_key])) {
    $allowed_call_departments = $business_groups[$group_key]['departments'];
    $ledger_action_url = 'calls.php?group=' . rawurlencode($group_key);
    $ledger_title = $business_groups[$group_key]['label'] . ' Call Ledger';
    $safe_departments = array();
    foreach ($allowed_call_departments as $department_name) $safe_departments[] = "'" . ($conn ? $conn->real_escape_string($department_name) : addslashes($department_name)) . "'";
    $call_scope_sql = "`department` IN (" . implode(',', $safe_departments) . ')';
} else {
    // Default: Global / All Calls Ledger across all departments
    $allowed_call_departments = $known_call_departments;
    $ledger_action_url = 'calls.php';
    $ledger_title = 'Executive Call Ledger';
    $call_scope_sql = '1 = 1';
}
$page_title = $ledger_title;

// Helper: Status bucket for styling
function get_status_bucket($status) {
    $s = strtolower(trim($status));
    if (in_array($s, array('completed', 'user-ended', 'agent-ended', 'ended', 'success'))) return 'completed';
    if (in_array($s, array('ongoing', 'in-progress', 'ringing', 'live'))) return 'live';
    if (in_array($s, array('missed', 'no-answer', 'busy', 'failed'))) return 'missed';
    return 'other';
}

// Helper: Format duration (seconds to mm:ss)
function format_duration_mmss($sec) {
    $sec = (int)$sec;
    if ($sec <= 0) return '00:00';
    $m = floor($sec / 60);
    $s = $sec % 60;
    return sprintf('%02d:%02d', $m, $s);
}

// Handle POST actions: Delete call, Clear all calls
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if ($action === 'delete_call' && isset($_POST['call_id'])) {
        $cid = (int)$_POST['call_id'];
        if ($db_connected && $conn) {
            $conn->query("DELETE FROM `calls` WHERE id = $cid AND ($call_scope_sql)");
        }
        if (isset($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(array('success' => true));
            exit;
        }
        $_SESSION['flash_msg'] = "Call record #$cid deleted successfully.";
        header('Location: ' . $ledger_action_url);
        exit;
    }

    if ($action === 'clear_all') {
        if ($db_connected && $conn) {
            $conn->query("DELETE FROM `calls` WHERE $call_scope_sql");
        }
        if (isset($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(array('success' => true));
            exit;
        }
        $_SESSION['flash_msg'] = "All calls cleared from the Call Ledger.";
        header('Location: ' . $ledger_action_url);
        exit;
    }
}

// Extract filter parameters
$search    = isset($_GET['search']) ? trim($_GET['search']) : '';
$agent_id  = isset($_GET['agent_id']) ? trim($_GET['agent_id']) : '';
$status    = isset($_GET['status']) ? trim($_GET['status']) : '';
$direction = isset($_GET['direction']) ? trim($_GET['direction']) : '';
$phone     = isset($_GET['phone']) ? trim($_GET['phone']) : '';
$start_date = isset($_GET['start_date']) ? trim($_GET['start_date']) : '';
$end_date   = isset($_GET['end_date']) ? trim($_GET['end_date']) : '';
$page      = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$per_page  = 15;

// Build SQL conditions
$where = array();
$where[] = $call_scope_sql;
if ($search !== '') {
    $esc = $conn->real_escape_string($search);
    $where[] = "(`session_id` LIKE '%$esc%' OR `from_number` LIKE '%$esc%' OR `to_number` LIKE '%$esc%' OR `agent_name` LIKE '%$esc%' OR `agent_id` LIKE '%$esc%')";
}
if ($agent_id !== '') {
    $esc = $conn->real_escape_string($agent_id);
    $where[] = "`agent_id` = '$esc'";
}
if ($status !== '') {
    $esc = $conn->real_escape_string($status);
    $where[] = "LOWER(`status`) = LOWER('$esc')";
}
if ($direction !== '') {
    $esc = $conn->real_escape_string($direction);
    $where[] = "LOWER(`direction`) = LOWER('$esc')";
}
if ($phone !== '') {
    $esc = $conn->real_escape_string($phone);
    $where[] = "(`from_number` LIKE '%$esc%' OR `to_number` LIKE '%$esc%')";
}
if ($start_date !== '') {
    $esc = $conn->real_escape_string($start_date);
    $where[] = "`start_time` >= '$esc 00:00:00'";
}
if ($end_date !== '') {
    $esc = $conn->real_escape_string($end_date);
    $where[] = "`start_time` <= '$esc 23:59:59'";
}

$where_sql = count($where) > 0 ? "WHERE " . implode(" AND ", $where) : "";

// Handle CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="calls-' . date('Y-m-d') . '.csv"');
    
    $out = fopen('php://output', 'w');
    // Output BOM for Excel UTF-8 compatibility
    fputs($out, "\xEF\xBB\xBF");
    fputcsv($out, array('Department', 'Caller Number', 'Called To Number', 'Direction', 'Call Duration', 'Status', 'Agent Name', 'Call Date & Time', 'Call Session ID'));
    
    $res = $conn->query("SELECT * FROM `calls` $where_sql ORDER BY id DESC");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            fputcsv($out, array(
                $r['department'],
                $r['from_number'],
                $r['to_number'],
                ucfirst($r['direction']),
                format_duration_mmss($r['duration']),
                ucfirst($r['status']),
                $r['agent_name'],
                $r['start_time'],
                $r['session_id']
            ));
        }
        $res->free();
    }
    fclose($out);
    exit;
}

// Compute Overall Summary Metrics
$summary_total = 0;
$summary_done  = 0;
$summary_avg_sec = 0;
$summary_inbound = 0;

if ($db_connected && $conn) {
    $stat_res = $conn->query("SELECT 
        COUNT(*) as total_calls,
        SUM(CASE WHEN LOWER(status) IN ('completed', 'user-ended', 'agent-ended', 'ended', 'success') THEN 1 ELSE 0 END) as done_calls,
        AVG(CASE WHEN duration > 0 THEN duration ELSE 0 END) as avg_duration,
        SUM(CASE WHEN LOWER(direction) = 'inbound' THEN 1 ELSE 0 END) as inbound_calls
        FROM `calls` $where_sql");
    if ($stat_res && $st = $stat_res->fetch_assoc()) {
        $summary_total   = (int)$st['total_calls'];
        $summary_done    = (int)$st['done_calls'];
        $summary_avg_sec = (int)round($st['avg_duration']);
        $summary_inbound = (int)$st['inbound_calls'];
        $stat_res->free();
    }
}

// Available Agents list for filter dropdown
$agents_list = array();
if ($db_connected && $conn) {
    $ag_res = $conn->query("SELECT DISTINCT agent_id, agent_name FROM `calls` WHERE agent_id IS NOT NULL AND agent_id != '' AND ($call_scope_sql)");
    if ($ag_res) {
        while ($a = $ag_res->fetch_assoc()) {
            $agents_list[] = $a;
        }
        $ag_res->free();
    }
}

// Fetch Filtered Calls with Pagination
$total_filtered = 0;
$calls_rows = array();

if ($db_connected && $conn) {
    $c_res = $conn->query("SELECT COUNT(*) as cnt FROM `calls` $where_sql");
    if ($c_res && $cr = $c_res->fetch_assoc()) {
        $total_filtered = (int)$cr['cnt'];
        $c_res->free();
    }

    $total_pages = max(1, (int)ceil($total_filtered / $per_page));
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $per_page;

    $calls_query = $conn->query("SELECT * FROM `calls` $where_sql ORDER BY id DESC LIMIT $offset, $per_page");
    if ($calls_query) {
        while ($row = $calls_query->fetch_assoc()) {
            $calls_rows[] = $row;
        }
        $calls_query->free();
    }
} else {
    $total_pages = 1;
}

// AJAX Polling handler for live switchboard refresh
if (isset($_GET['ajax']) && $_GET['ajax'] == '1') {
    header('Content-Type: application/json');
    echo json_encode(array(
        'summary' => array(
            'total' => $summary_total,
            'done' => $summary_done,
            'avg_duration' => format_duration_mmss($summary_avg_sec),
            'inbound' => $summary_inbound
        ),
        'total_filtered' => $total_filtered,
        'page' => $page,
        'total_pages' => $total_pages,
        'calls' => $calls_rows
    ));
    exit;
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
/* Switchboard Theme Styling (matching reference Digitalbot Ledger) */
.switchboard-rail-completed { background-color: #2dd4bf; }
.switchboard-rail-live { background-color: #fbbf24; }
.switchboard-rail-missed { background-color: #fb7185; }
.switchboard-rail-other { background-color: #cbd5e1; }

.status-tag-completed { background: #f0fdfa; color: #0f766e; border: 1px solid #99f6e4; }
.status-tag-live { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
.status-tag-missed { background: #fff1f2; color: #be123c; border: 1px solid #fecdd3; }
.status-tag-other { background: #f8fafc; color: #475569; border: 1px solid #e2e8f0; }

.pulse-dot-live { animation: pulseAnim 2s infinite; }
@keyframes pulseAnim {
    0%, 100% { opacity: 1; transform: scale(1); }
    50% { opacity: 0.4; transform: scale(1.2); }
}

.call-row-card {
    transition: all 0.15s ease;
    border-bottom: 1px solid var(--border);
}
.call-row-card:hover {
    background-color: #f8fafc;
}
.call-details-drawer {
    display: none;
    background: #f8fafc;
    border-top: 1px solid #e2e8f0;
    padding: 20px 24px;
}
.call-details-drawer.open {
    display: block;
}
.transcript-thread {
    width: 100%;
    max-width: 920px;
    max-height: 360px;
    overflow-y: auto;
    margin: 0 auto;
    padding: 4px 2px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.transcript-turn { max-width: min(78%, 700px); padding: 10px 13px; border: 1px solid #e2e8f0; border-radius: 12px; }
.transcript-turn.agent { align-self: flex-start; background: #f8faff; border-color: #dbeafe; border-bottom-left-radius: 4px; }
.transcript-turn.customer { align-self: flex-end; background: #f0fdfa; border-color: #ccfbf1; border-bottom-right-radius: 4px; }
.transcript-turn.unknown { align-self: center; background: #f8fafc; }
.transcript-speaker { margin-bottom: 4px; color: #64748b; font-size: 10px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
.transcript-message { color: #1e293b; font-size: 13px; line-height: 1.65; white-space: pre-wrap; overflow-wrap: anywhere; }
@media (max-width: 700px) {
    .call-details-drawer { padding: 14px; }
    .transcript-turn { max-width: 92%; }
}
</style>

<!-- Top Ledger Header Banner -->
<div style="background:#ffffff; border: 1px solid var(--border); border-radius: 12px; padding: 14px 20px; margin-bottom: 16px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 16px;">
    <div style="display: flex; align-items: center; gap: 14px;">
        <div style="width: 40px; height: 40px; border-radius: 8px; background: #0f172a; display: flex; align-items: center; justify-content: center; color: #ffffff;">
            <svg style="width: 20px; height: 20px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
        </div>
        <div>
            <div style="display: flex; align-items: center; gap: 8px;">
                <h1 style="font-size: 18px; font-weight: 800; color: #0f172a; letter-spacing: -0.3px; margin: 0;"><?php echo htmlspecialchars($ledger_title); ?></h1>
                <span style="display: inline-flex; align-items: center; gap: 5px; background: #ecfdf5; border: 1px solid #a7f3d0; color: #047857; font-size: 10px; font-weight: 800; text-transform: uppercase; padding: 2px 8px; border-radius: 9999px;">
                    <span style="width: 6px; height: 6px; border-radius: 50%; background: #10b981;" class="pulse-dot-live"></span>
                    Live
                </span>
            </div>
            <p style="font-size: 11px; color: #64748b; font-family: monospace; margin-top: 2px;" id="lastRefreshDisplay">
                Updated just now &bull; Realtime Switchboard Active
            </p>
        </div>
    </div>

    <!-- Summary Metrics -->
    <div style="display: flex; align-items: center; gap: 24px;">
        <div style="text-align: center;">
            <div style="font-size: 17px; font-weight: 800; color: #0f172a; font-family: monospace; line-height: 1;" id="metricTotal"><?php echo $summary_total; ?></div>
            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; margin-top: 4px; letter-spacing: 0.5px;">Total</div>
        </div>
        <div style="height: 28px; width: 1px; background: #e2e8f0;"></div>
        <div style="text-align: center;">
            <div style="font-size: 17px; font-weight: 800; color: #0f766e; font-family: monospace; line-height: 1;" id="metricDone"><?php echo $summary_done; ?></div>
            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; margin-top: 4px; letter-spacing: 0.5px;">Done</div>
        </div>
        <div style="height: 28px; width: 1px; background: #e2e8f0;"></div>
        <div style="text-align: center;">
            <div style="font-size: 17px; font-weight: 800; color: #0f172a; font-family: monospace; line-height: 1;" id="metricAvg"><?php echo format_duration_mmss($summary_avg_sec); ?></div>
            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; margin-top: 4px; letter-spacing: 0.5px;">Avg</div>
        </div>
        <div style="height: 28px; width: 1px; background: #e2e8f0;"></div>
        <div style="text-align: center;">
            <div style="font-size: 17px; font-weight: 800; color: #0284c7; font-family: monospace; line-height: 1;" id="metricInbound"><?php echo $summary_inbound; ?></div>
            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; margin-top: 4px; letter-spacing: 0.5px;">In</div>
        </div>

        <button type="button" onclick="triggerManualRefresh()" title="Refresh Call Records" style="margin-left: 8px; width: 34px; height: 34px; border-radius: 8px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; display: flex; align-items: center; justify-content: center; cursor: pointer; transition: all 0.15s ease;" onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background='#ffffff'">
            <svg id="refreshSpinIcon" style="width: 15px; height: 15px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
        </button>
    </div>
</div>

<!-- Search & Filters Toolbar -->
<div style="background: #ffffff; border: 1px solid var(--border); border-radius: 12px; padding: 12px 16px; margin-bottom: 16px;">
    <form method="GET" action="calls.php" id="callsFilterForm"><?php if ($group_key !== ''): ?><input type="hidden" name="group" value="<?php echo htmlspecialchars($group_key); ?>"><?php endif; ?>
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px;">
            <!-- Search Query Input -->
            <div style="flex: 1; min-width: 220px; position: relative;">
                <svg style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); width: 14px; height: 14px; color: #94a3b8; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search call ID, number, agent..." style="width: 100%; padding: 7px 12px 7px 32px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px; color: #0f172a;">
            </div>

            <!-- Agent Filter Dropdown -->
            <select name="agent_id" style="padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px; color: #334155; background: #ffffff;">
                <option value="">All Agents</option>
                <?php foreach ($agents_list as $ag): ?>
                    <option value="<?php echo htmlspecialchars($ag['agent_id']); ?>" <?php echo $agent_id === $ag['agent_id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($ag['agent_name'] ? $ag['agent_name'] : $ag['agent_id']); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <!-- Status Filter Dropdown -->
            <select name="status" style="padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px; color: #334155; background: #ffffff;">
                <option value="">All Status</option>
                <option value="completed" <?php echo strtolower($status) === 'completed' ? 'selected' : ''; ?>>Completed</option>
                <option value="agent-ended" <?php echo strtolower($status) === 'agent-ended' ? 'selected' : ''; ?>>Agent Ended</option>
                <option value="user-ended" <?php echo strtolower($status) === 'user-ended' ? 'selected' : ''; ?>>User Ended</option>
                <option value="missed" <?php echo strtolower($status) === 'missed' ? 'selected' : ''; ?>>Missed</option>
                <option value="no-answer" <?php echo strtolower($status) === 'no-answer' ? 'selected' : ''; ?>>No Answer</option>
            </select>

            <!-- Direction Filter Dropdown -->
            <select name="direction" style="padding: 7px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px; color: #334155; background: #ffffff;">
                <option value="">In & Out</option>
                <option value="inbound" <?php echo strtolower($direction) === 'inbound' ? 'selected' : ''; ?>>Inbound</option>
                <option value="outbound" <?php echo strtolower($direction) === 'outbound' ? 'selected' : ''; ?>>Outbound</option>
                <option value="unknown" <?php echo strtolower($direction) === 'unknown' ? 'selected' : ''; ?>>Unknown</option>
            </select>

            <button type="submit" class="btn btn-primary" style="padding: 7px 14px; font-size: 12px;">
                Search
            </button>

            <!-- Toggle More Filters -->
            <button type="button" onclick="toggleAdvancedFilters()" id="btnToggleMore" class="btn btn-secondary" style="padding: 7px 12px; font-size: 12px;">
                <svg style="width: 13px; height: 13px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/></svg>
                More
            </button>
        </div>

        <!-- Advanced Filter Row (More) -->
        <div id="advancedFilterRow" style="display: <?php echo ($phone !== '' || $start_date !== '' || $end_date !== '') ? 'flex' : 'none'; ?>; flex-wrap: wrap; align-items: center; gap: 12px; border-top: 1px solid #f1f5f9; margin-top: 10px; padding-top: 10px;">
            <input type="text" name="phone" value="<?php echo htmlspecialchars($phone); ?>" placeholder="Phone number" style="width: 140px; padding: 6px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px;">

            <label style="display: flex; align-items: center; gap: 6px; font-size: 12px; color: #64748b;">
                From
                <input type="date" name="start_date" value="<?php echo htmlspecialchars($start_date); ?>" style="padding: 5px 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px; font-family: monospace;">
            </label>

            <span style="font-size: 12px; color: #94a3b8;">through</span>

            <label style="display: flex; align-items: center; gap: 6px; font-size: 12px; color: #64748b;">
                Through
                <input type="date" name="end_date" value="<?php echo htmlspecialchars($end_date); ?>" style="padding: 5px 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px; font-family: monospace;">
            </label>

            <!-- Auto-refresh interval -->
            <label style="display: flex; align-items: center; gap: 6px; font-size: 12px; color: #475569; margin-left: 6px;">
                <input type="checkbox" id="chkAutoRefresh" checked onchange="toggleAutoRefresh(this.checked)" style="cursor: pointer;">
                Auto-refresh
                <select id="selRefreshInterval" onchange="changeRefreshInterval(this.value)" style="padding: 4px 6px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 11px;">
                    <option value="5000">5s</option>
                    <option value="10000">10s</option>
                    <option value="30000" selected>30s</option>
                    <option value="60000">60s</option>
                </select>
            </label>

            <div style="margin-left: auto; display: flex; gap: 8px;">
                <a href="<?php echo htmlspecialchars($ledger_action_url); ?>" class="btn btn-secondary" style="padding: 6px 12px; font-size: 11px;">
                    Clear
                </a>
                <button type="submit" class="btn btn-primary" style="padding: 6px 14px; font-size: 11px; background:#0d9488;">
                    Apply
                </button>
            </div>
        </div>
    </form>
</div>

<!-- Call List Container -->
<div style="background: #ffffff; border: 1px solid var(--border); border-radius: 12px; overflow: hidden; box-shadow: var(--shadow-card);">
    <!-- List Action Header -->
    <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 18px; border-bottom: 1px solid var(--border); background: #ffffff;">
        <div style="font-size: 12px; color: #64748b;">
            <?php if ($total_filtered > 0): ?>
                Showing <strong style="color: #0f172a; font-family: monospace;"><?php echo ($page - 1) * $per_page + 1; ?>-<?php echo min($page * $per_page, $total_filtered); ?></strong> of <strong style="color: #0f172a; font-family: monospace;"><?php echo $total_filtered; ?></strong> calls
            <?php else: ?>
                <span>0 calls found</span>
            <?php endif; ?>
        </div>

        <div style="display: flex; align-items: center; gap: 8px;">
            <!-- Clear All Calls Button -->
            <form method="POST" action="<?php echo htmlspecialchars($ledger_action_url); ?>" onsubmit="return confirm('Delete every call in the ledger? This action cannot be undone.');" style="display:inline;">
                <input type="hidden" name="group" value="<?php echo htmlspecialchars($group_key); ?>">
                <input type="hidden" name="action" value="clear_all">
                <button type="submit" class="btn btn-secondary" style="color: #b91c1c; border-color: #fecaca; padding: 6px 12px; font-size: 11px;">
                    <svg style="width: 13px; height: 13px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    Clear all calls
                </button>
            </form>

            <!-- Export CSV Button -->
            <a href="calls.php?<?php echo http_build_query(array_merge($_GET, array('export' => 'csv'))); ?>" class="btn btn-primary" style="background:#0f172a; color:#ffffff; padding: 6px 14px; font-size: 11px;">
                <svg style="width: 13px; height: 13px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                Export CSV
            </a>
        </div>
    </div>

    <!-- Calls Rows -->
    <div id="callsListTableBody">
        <?php if (empty($calls_rows)): ?>
            <div style="padding: 48px; text-align: center;">
                <div style="width: 56px; height: 56px; border-radius: 50%; background: #f1f5f9; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px; color: #94a3b8;">
                    <svg style="width: 24px; height: 24px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                </div>
                <h3 style="font-size: 15px; font-weight: 700; color: #0f172a; margin-bottom: 4px;">No calls found</h3>
                <p style="font-size: 13px; color: #64748b;">No call records match your current filter selection.</p>
            </div>
        <?php else: ?>
            <?php foreach ($calls_rows as $c): 
                $cid = (int)$c['id'];
                $bucket = get_status_bucket($c['status']);
                $is_inbound = strtolower($c['direction']) === 'inbound';
                $phone_display = $is_inbound ? $c['from_number'] : $c['to_number'];
                $has_recording = !empty($c['recording_url']);
                
                // Decode JSON comfort analysis and transcripts
                $comfort_data = !empty($c['comfort_analysis']) ? @json_decode($c['comfort_analysis'], true) : null;
                $transcript_raw = isset($c['transcription']) ? trim(str_replace("\r", "", $c['transcription'])) : '';
                $trans_data = $transcript_raw !== '' ? @json_decode($transcript_raw, true) : null;
                if (is_array($trans_data) && isset($trans_data['transcript']) && is_array($trans_data['transcript'])) {
                    $trans_data = $trans_data['transcript'];
                } elseif (is_array($trans_data) && isset($trans_data['messages']) && is_array($trans_data['messages'])) {
                    $trans_data = $trans_data['messages'];
                }
                if (!is_array($trans_data) && $transcript_raw !== '') {
                    $parsed_turns = array();
                    $lines = preg_split('/\n+/', $transcript_raw);
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if ($line === '') continue;
                        if (preg_match('/^(agent|assistant|ai|bot|customer|caller|user|candidate)\s*:\s*(.*)$/iu', $line, $parts)) {
                            $speaker = strtolower($parts[1]);
                            $role = in_array($speaker, array('agent', 'assistant', 'ai', 'bot'), true) ? 'assistant' : 'user';
                            $parsed_turns[] = array('role' => $role, 'message' => trim($parts[2]));
                        } elseif (!empty($parsed_turns)) {
                            $last_turn = count($parsed_turns) - 1;
                            $parsed_turns[$last_turn]['message'] .= "\n" . $line;
                        } else {
                            $parsed_turns[] = array('role' => 'unknown', 'message' => $line);
                        }
                    }
                    $trans_data = count($parsed_turns) ? $parsed_turns : null;
                }
            ?>
                <div class="call-row-card" id="call-card-<?php echo $cid; ?>">
                    <div style="display: flex; align-items: center; padding: 12px 18px; cursor: pointer; gap: 14px;" onclick="toggleCallDrawer(<?php echo $cid; ?>)">
                        <!-- Status Rail Indicator -->
                        <div class="switchboard-rail-<?php echo $bucket; ?>" style="width: 4px; height: 38px; border-radius: 4px; flex-shrink: 0;"></div>

                        <!-- Direction Icon Avatar -->
                        <div style="width: 32px; height: 32px; border-radius: 8px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; background: <?php echo $is_inbound ? '#f0f9ff; color: #0284c7;' : '#f5f3ff; color: #7c3aed;'; ?>">
                            <?php if ($is_inbound): ?>
                                <svg style="width: 15px; height: 15px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 14l-7 7m0 0l-7-7m7 7V3"/></svg>
                            <?php else: ?>
                                <svg style="width: 15px; height: 15px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 10l7-7m0 0l7 7m-7-7v18"/></svg>
                            <?php endif; ?>
                        </div>

                        <!-- Call ID Column -->
                        <div style="min-width: 140px;">
                            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px;">Call ID</div>
                            <div style="font-size: 12px; font-weight: 700; color: #0f172a; font-family: monospace;"><?php echo htmlspecialchars($c['session_id']); ?></div>
                        </div>

                        <!-- Agent Column -->
                        <div style="min-width: 150px; flex: 1;">
                            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px;">Agent</div>
                            <div style="font-size: 12px; font-weight: 600; color: #1e293b; display: flex; align-items: center; gap: 5px;">
                                <span style="font-size: 11px;">🤖</span>
                                <span><?php echo htmlspecialchars($c['agent_name'] ? $c['agent_name'] : $c['agent_id']); ?></span>
                            </div>
                            <div style="font-size:10px;color:#64748b;margin-top:2px;"><?php echo htmlspecialchars($c['department'] ? $c['department'] : 'Unassigned'); ?></div>
                        </div>

                        <!-- Caller / Called To Number -->
                        <div style="min-width: 140px; flex: 1;">
                            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px;">
                                <?php echo $is_inbound ? 'Caller Number' : 'Called Number'; ?>
                            </div>
                            <div style="font-size: 12px; font-weight: 600; color: #0f172a; font-family: monospace;">
                                <?php echo htmlspecialchars($phone_display); ?>
                            </div>
                        </div>

                        <!-- Status Badge -->
                        <div style="min-width: 130px;">
                            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px; margin-bottom: 2px;">Status</div>
                            <span class="status-tag-<?php echo $bucket; ?>" style="display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 4px; text-transform: capitalize;">
                                <span style="width: 5px; height: 5px; border-radius: 50%; background: currentColor;"></span>
                                <?php echo htmlspecialchars($c['status']); ?>
                            </span>
                            <?php if ($comfort_data && isset($comfort_data['comfort']) && $comfort_data['comfort'] !== 'not_assessed'): ?>
                                <span style="display:block; font-size: 10px; font-weight: 600; color: <?php echo $comfort_data['comfort'] === 'comfortable' ? '#059669' : '#dc2626'; ?>; margin-top: 2px;">
                                    <?php echo ucfirst($comfort_data['comfort']); ?>
                                </span>
                            <?php endif; ?>
                        </div>

                        <!-- Duration -->
                        <div style="min-width: 90px;">
                            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px;">Duration</div>
                            <div style="font-size: 12px; font-weight: 700; color: #334155; font-family: monospace; display: flex; align-items: center; gap: 4px;">
                                <svg style="width: 12px; height: 12px; color: #94a3b8; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <?php echo format_duration_mmss($c['duration']); ?>
                            </div>
                        </div>

                        <!-- Timestamp -->
                        <div style="min-width: 140px; text-align: right;">
                            <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px;">Timestamp</div>
                            <div style="font-size: 11px; font-weight: 500; color: #64748b; font-family: monospace;">
                                <?php echo date('M d, H:i', strtotime($c['start_time'])); ?>
                            </div>
                        </div>

                        <!-- Recording Indicator -->
                        <div style="width: 24px; text-align: center;">
                            <?php if ($has_recording): ?>
                                <svg style="width: 16px; height: 16px; color: #0d9488; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24" title="Audio Recording Available"><path stroke-linecap="round" stroke-linejoin="round" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 100-6 3 3 0 000 6z"/></svg>
                            <?php endif; ?>
                        </div>

                        <!-- Individual Delete Action -->
                        <form method="POST" action="<?php echo htmlspecialchars($ledger_action_url); ?>" onsubmit="return confirm('Delete this call record?');" onclick="event.stopPropagation();" style="display:inline; margin-left: 4px;">
                            <input type="hidden" name="group" value="<?php echo htmlspecialchars($group_key); ?>">
                            <input type="hidden" name="action" value="delete_call">
                            <input type="hidden" name="call_id" value="<?php echo $cid; ?>">
                            <button type="submit" title="Delete Call" style="background:none; border:none; color: #94a3b8; cursor:pointer; padding: 4px;" onmouseover="this.style.color='#dc2626'" onmouseout="this.style.color='#94a3b8'">
                                <svg style="width: 14px; height: 14px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            </button>
                        </form>
                    </div>

                    <!-- Accordion Details Drawer -->
                    <div id="drawer-<?php echo $cid; ?>" class="call-details-drawer">
                        <!-- Top Metadata Cards Grid -->
                        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; margin-bottom: 16px;">
                            <div style="font-size: 11px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
                                <svg style="width: 14px; height: 14px; color: #0d9488; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                                Full Call Specification
                            </div>
                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px;">
                                <div>
                                    <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8;">From Number</div>
                                    <div style="font-size: 13px; font-weight: 700; color: #0f172a; font-family: monospace; margin-top: 2px;"><?php echo htmlspecialchars($c['from_number']); ?></div>
                                </div>
                                <div>
                                    <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8;">To Number</div>
                                    <div style="font-size: 13px; font-weight: 700; color: #0f172a; font-family: monospace; margin-top: 2px;"><?php echo htmlspecialchars($c['to_number']); ?></div>
                                </div>
                                <div>
                                    <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8;">Direction</div>
                                    <div style="font-size: 13px; font-weight: 600; color: #0f172a; text-transform: capitalize; margin-top: 2px;"><?php echo htmlspecialchars($c['direction']); ?></div>
                                </div>
                                <div>
                                    <div style="font-size: 10px; font-weight: 700; text-transform: uppercase; color: #94a3b8;">Call Session ID</div>
                                    <div style="font-size: 13px; font-weight: 700; color: #0f172a; font-family: monospace; margin-top: 2px;"><?php echo htmlspecialchars($c['session_id']); ?></div>
                                </div>
                            </div>
                        </div>

                        <!-- Customer Comfort & Feedback Analysis (if available) -->
                        <?php if ($comfort_data): ?>
                            <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; margin-bottom: 16px;">
                                <div style="font-size: 11px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 10px;">
                                    Customer Comfort &amp; Feedback Analysis
                                </div>
                                <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px;">
                                    <span style="font-size: 11px; font-weight: 700; padding: 3px 10px; border-radius: 4px; <?php echo (isset($comfort_data['comfort']) && $comfort_data['comfort'] === 'comfortable') ? 'background:#ecfdf5; color:#047857;' : 'background:#fef2f2; color:#b91c1c;'; ?>">
                                        Comfort: <?php echo htmlspecialchars(ucfirst(isset($comfort_data['comfort']) ? $comfort_data['comfort'] : 'Not assessed')); ?>
                                    </span>
                                    <span style="font-size: 11px; font-weight: 700; padding: 3px 10px; border-radius: 4px; <?php echo (isset($comfort_data['sentiment']) && $comfort_data['sentiment'] === 'positive') ? 'background:#ecfdf5; color:#047857;' : 'background:#f1f5f9; color:#475569;'; ?>">
                                        Feedback Sentiment: <?php echo htmlspecialchars(ucfirst(isset($comfort_data['sentiment']) ? $comfort_data['sentiment'] : 'Neutral')); ?>
                                    </span>
                                </div>
                                <?php if (!empty($comfort_data['reason'])): ?>
                                    <p style="font-size: 12px; color: #334155; margin-bottom: 6px;">
                                        <strong>Analysis:</strong> <?php echo htmlspecialchars($comfort_data['reason']); ?>
                                    </p>
                                <?php endif; ?>
                                <?php if (!empty($comfort_data['evidence'])): ?>
                                    <blockquote style="font-size: 12px; color: #475569; font-style: italic; border-left: 3px solid #cbd5e1; padding-left: 10px; margin: 6px 0 0;">
                                        “<?php echo htmlspecialchars($comfort_data['evidence']); ?>”
                                    </blockquote>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Audio Recording Player -->
                        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; margin-bottom: 16px;">
                            <div style="font-size: 11px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 10px; display: flex; align-items: center; gap: 6px;">
                                <svg style="width: 14px; height: 14px; color: #0d9488; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15.536 8.464a5 5 0 010 7.072m2.828-9.9a9 9 0 010 12.728M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/></svg>
                                Voice Recording
                            </div>
                            <?php if ($has_recording): ?>
                                <audio controls style="width: 100%; height: 38px; margin-bottom: 10px;">
                                    <source src="<?php echo htmlspecialchars($c['recording_url']); ?>" type="audio/ogg">
                                    <source src="<?php echo htmlspecialchars($c['recording_url']); ?>" type="audio/mpeg">
                                    Your browser does not support audio playback.
                                </audio>
                                <div style="display: flex; gap: 8px;">
                                    <a href="<?php echo htmlspecialchars($c['recording_url']); ?>" target="_blank" class="btn btn-primary" style="background:#0f766e; padding: 5px 12px; font-size: 11px;">
                                        Open Recording ↗
                                    </a>
                                    <a href="<?php echo htmlspecialchars($c['recording_url']); ?>" download class="btn btn-secondary" style="padding: 5px 12px; font-size: 11px;">
                                        Download Audio ⬇
                                    </a>
                                </div>
                            <?php else: ?>
                                <div style="font-size: 12px; color: #94a3b8; font-style: italic;">
                                    No voice recording available for this call session.
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Call Transcription with Speaker Labels -->
                        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px;">
                            <div style="font-size: 11px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
                                <svg style="width: 14px; height: 14px; color: #64748b; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                Full Transcript
                            </div>
                            <?php if ($trans_data && is_array($trans_data)): ?>
                                <div class="transcript-thread">
                                    <?php foreach ($trans_data as $turn):
                                        $role = isset($turn['role']) ? strtolower($turn['role']) : (isset($turn['speaker']) ? strtolower($turn['speaker']) : 'unknown');
                                        $msg = isset($turn['message']) ? $turn['message'] : (isset($turn['text']) ? $turn['text'] : (isset($turn['content']) ? $turn['content'] : ''));
                                        $is_agent = in_array($role, array('assistant', 'agent', 'ai', 'bot'), true);
                                        $is_customer = in_array($role, array('user', 'customer', 'caller', 'candidate'), true);
                                        $turn_class = $is_agent ? 'agent' : ($is_customer ? 'customer' : 'unknown');
                                        $speaker_label = $is_agent ? 'Agent' : ($is_customer ? 'Customer' : 'Speaker');
                                        if (is_array($msg) || is_object($msg)) $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
                                    ?>
                                        <div class="transcript-turn <?php echo $turn_class; ?>">
                                            <div class="transcript-speaker"><?php echo $speaker_label; ?></div>
                                            <div class="transcript-message"><?php echo htmlspecialchars((string)$msg, ENT_QUOTES, 'UTF-8'); ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php elseif (!empty($c['transcription'])): ?>
                                <p class="transcript-message" style="max-width: 920px; margin: 0 auto;">
                                    <?php echo htmlspecialchars(trim($c['transcription']), ENT_QUOTES, 'UTF-8'); ?>
                                </p>
                            <?php else: ?>
                                <div style="font-size: 12px; color: #94a3b8; font-style: italic;">
                                    No transcript recorded for this call.
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- Pagination Footer -->
    <?php if ($total_pages > 1): ?>
        <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 18px; border-top: 1px solid var(--border); background: #f8fafc;">
            <div style="font-size: 12px; color: #64748b;">
                Page <strong style="color: #0f172a; font-family: monospace;"><?php echo $page; ?></strong> of <strong style="color: #0f172a; font-family: monospace;"><?php echo $total_pages; ?></strong>
            </div>

            <div style="display: flex; align-items: center; gap: 6px;">
                <!-- Previous Button -->
                <a href="<?php echo $page > 1 ? 'calls.php?' . http_build_query(array_merge($_GET, array('page' => $page - 1))) : '#'; ?>" class="btn btn-secondary" style="<?php echo $page <= 1 ? 'opacity: 0.4; pointer-events: none;' : ''; ?> padding: 6px 12px; font-size: 11px;">
                    Previous
                </a>

                <!-- Numbered Page Pills -->
                <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                    <a href="calls.php?<?php echo http_build_query(array_merge($_GET, array('page' => $p))); ?>" class="btn" style="min-width: 30px; height: 30px; padding: 0 8px; font-size: 11px; font-weight: 700; border-radius: 6px; display: inline-flex; align-items: center; justify-content: center; <?php echo $p === $page ? 'background: #0f766e; color: #ffffff; border: 1px solid #0f766e;' : 'background: #ffffff; color: #334155; border: 1px solid #cbd5e1;'; ?>">
                        <?php echo $p; ?>
                    </a>
                <?php endfor; ?>

                <!-- Next Button -->
                <a href="<?php echo $page < $total_pages ? 'calls.php?' . http_build_query(array_merge($_GET, array('page' => $page + 1))) : '#'; ?>" class="btn btn-secondary" style="<?php echo $page >= $total_pages ? 'opacity: 0.4; pointer-events: none;' : ''; ?> padding: 6px 12px; font-size: 11px;">
                    Next
                </a>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
// Toggle Accordion Details Drawer
function toggleCallDrawer(callId) {
    var drawer = document.getElementById('drawer-' + callId);
    if (!drawer) return;
    if (drawer.classList.contains('open')) {
        drawer.classList.remove('open');
    } else {
        drawer.classList.add('open');
    }
}

// Toggle More Filter Section
function toggleAdvancedFilters() {
    var row = document.getElementById('advancedFilterRow');
    if (row.style.display === 'none' || row.style.display === '') {
        row.style.display = 'flex';
    } else {
        row.style.display = 'none';
    }
}

// Auto-Refresh & Background Polling
var autoRefreshTimer = null;
var refreshIntervalMs = 30000;
var lastRefreshTime = new Date();

function updateRefreshTimestamp() {
    var now = new Date();
    var diffSec = Math.floor((now - lastRefreshTime) / 1000);
    var label = 'Updated just now';
    if (diffSec >= 60) {
        label = 'Updated ' + Math.floor(diffSec / 60) + 'm ago';
    } else if (diffSec > 0) {
        label = 'Updated ' + diffSec + 's ago';
    }
    document.getElementById('lastRefreshDisplay').innerText = label + ' • Realtime Switchboard Active';
}
setInterval(updateRefreshTimestamp, 2000);

function triggerManualRefresh() {
    var icon = document.getElementById('refreshSpinIcon');
    if (icon) {
        icon.style.animation = 'pulseAnim 0.6s linear infinite';
    }
    // Fetch updated metrics via AJAX
    var url = window.location.href + (window.location.href.indexOf('?') > -1 ? '&' : '?') + 'ajax=1';
    fetch(url)
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (data && data.summary) {
                document.getElementById('metricTotal').innerText = data.summary.total;
                document.getElementById('metricDone').innerText = data.summary.done;
                document.getElementById('metricAvg').innerText = data.summary.avg_duration;
                document.getElementById('metricInbound').innerText = data.summary.inbound;
            }
            lastRefreshTime = new Date();
            updateRefreshTimestamp();
        })
        .catch(function(e) {
            console.log('Background poll error', e);
        })
        .finally(function() {
            if (icon) icon.style.animation = 'none';
        });
}

function toggleAutoRefresh(enabled) {
    if (autoRefreshTimer) {
        clearInterval(autoRefreshTimer);
        autoRefreshTimer = null;
    }
    if (enabled) {
        autoRefreshTimer = setInterval(triggerManualRefresh, refreshIntervalMs);
    }
}

function changeRefreshInterval(newVal) {
    refreshIntervalMs = parseInt(newVal, 10) || 30000;
    var chk = document.getElementById('chkAutoRefresh');
    if (chk && chk.checked) {
        toggleAutoRefresh(true);
    }
}

// Start auto-refresh by default
autoRefreshTimer = setInterval(triggerManualRefresh, refreshIntervalMs);
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
