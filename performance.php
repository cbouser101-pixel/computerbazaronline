<?php
/**
 * Master Executive Dashboard - Enterprise Software Edition
 * Dual Performance Matrices matching exact reference spreadsheet specs
 * Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
$page_title = 'Full Analytics';
$body_layout_class = 'department-hub-layout';

require_once __DIR__ . '/includes/header.php';

// Sources list
$sources_list = array('Job FB Data', 'WorkIndia Data', 'Other Data');

// Initialize Matrix A (Call Section)
$call_matrix = array();
$totals_call = array(
    'today_data' => 0,
    'today_call' => 0,
    'not_received' => 0,
    'call_received' => 0,
    'wrong_number' => 0,
    'interview_interested' => 0,
    'not_interested' => 0
);

foreach ($sources_list as $s) {
    $call_matrix[$s] = array(
        'today_data' => 0,
        'today_call' => 0,
        'not_received' => 0,
        'call_received' => 0,
        'wrong_number' => 0,
        'interview_interested' => 0,
        'not_interested' => 0
    );
}

// Initialize Matrix B (Interview Section)
$interview_matrix = array(
    'total_interview' => 0,
    'today_total' => 0,
    'today_confirmed' => 0,
    'cancelled' => 0,
    'old_pending' => 0,
    'next_followup' => 0
);

$department_overview = array();
$business_overview = array();

if ($db_connected && $conn) {
    $dept_overview_result = $conn->query("SELECT d.name, COUNT(l.id) AS total_contacts, SUM(CASE WHEN l.call_status = 'Pending Call' THEN 1 ELSE 0 END) AS pending_calls, SUM(CASE WHEN l.call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS interested, SUM(CASE WHEN l.call_status = 'Call Received' THEN 1 ELSE 0 END) AS call_received, SUM(CASE WHEN l.call_status = 'Not Received' THEN 1 ELSE 0 END) AS not_received, SUM(CASE WHEN DATE(l.created_at) = CURRENT_DATE THEN 1 ELSE 0 END) AS added_today FROM `departments` d LEFT JOIN `leads` l ON l.department = d.name WHERE d.enabled = 1 GROUP BY d.id, d.name ORDER BY d.id");
    if ($dept_overview_result) { while ($dept_row = $dept_overview_result->fetch_assoc()) $department_overview[] = $dept_row; $dept_overview_result->free(); }

    $overview_by_department = array();
    foreach ($department_overview as $dept_row) $overview_by_department[$dept_row['name']] = $dept_row;
    foreach (leadops_department_groups() as $group_key => $group) {
        $summary = array('key' => $group_key, 'label' => $group['label'], 'color' => $group['color'], 'tint' => $group['tint'], 'departments' => $group['departments'], 'total_contacts' => 0, 'pending_calls' => 0, 'interested' => 0, 'call_received' => 0, 'not_received' => 0, 'added_today' => 0, 'interview_total' => 0, 'interview_confirmed' => 0, 'interview_cancelled' => 0, 'interview_old_pending' => 0, 'interview_followup' => 0);
        foreach ($group['departments'] as $dept_name) {
            if (!isset($overview_by_department[$dept_name])) continue;
            $dept_row = $overview_by_department[$dept_name];
            foreach (array('total_contacts', 'pending_calls', 'interested', 'call_received', 'not_received', 'added_today') as $metric) $summary[$metric] += (int)$dept_row[$metric];
        }
        if ($group_key === 'hr') {
            $interview_result = $conn->query("SELECT COUNT(*) AS total_interview, SUM(CASE WHEN stage = 'Today Final Confirmed' THEN 1 ELSE 0 END) AS confirmed, SUM(CASE WHEN stage = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled, SUM(CASE WHEN stage = 'Old Pending' THEN 1 ELSE 0 END) AS old_pending, SUM(CASE WHEN stage = 'Next Followup' THEN 1 ELSE 0 END) AS followup FROM `interviews` i INNER JOIN `leads` l ON l.id = i.lead_id WHERE l.department IN ('HR Calling', 'HR Interview')");
            if ($interview_result && $interview_row = $interview_result->fetch_assoc()) {
                $summary['interview_total'] = (int)$interview_row['total_interview'];
                $summary['interview_confirmed'] = (int)$interview_row['confirmed'];
                $summary['interview_cancelled'] = (int)$interview_row['cancelled'];
                $summary['interview_old_pending'] = (int)$interview_row['old_pending'];
                $summary['interview_followup'] = (int)$interview_row['followup'];
                $interview_result->free();
            }
        }
        $business_overview[] = $summary;
    }
    foreach ($department_overview as $dept_row) {
        if (leadops_group_for_department($dept_row['name']) !== '') continue;
        $business_overview[] = array('key' => 'department', 'label' => $dept_row['name'], 'color' => '#475569', 'tint' => '#f1f5f9', 'departments' => array($dept_row['name']), 'total_contacts' => (int)$dept_row['total_contacts'], 'pending_calls' => (int)$dept_row['pending_calls'], 'interested' => (int)$dept_row['interested'], 'call_received' => (int)$dept_row['call_received'], 'not_received' => (int)$dept_row['not_received'], 'added_today' => (int)$dept_row['added_today'], 'interview_total' => 0, 'interview_confirmed' => 0, 'interview_cancelled' => 0, 'interview_old_pending' => 0, 'interview_followup' => 0);
    }

    // 1. Fetch Call Section Metrics grouped by source
    $sql_calls = "SELECT 
        source,
        COUNT(*) as total_data,
        SUM(CASE WHEN call_status != 'Pending Call' THEN 1 ELSE 0 END) as total_calls,
        SUM(CASE WHEN call_status = 'Not Received' THEN 1 ELSE 0 END) as not_recv,
        SUM(CASE WHEN call_status = 'Call Received' THEN 1 ELSE 0 END) as call_recv,
        SUM(CASE WHEN call_status = 'Wrong Number' THEN 1 ELSE 0 END) as wrong_num,
        SUM(CASE WHEN call_status = 'Interview Interested' THEN 1 ELSE 0 END) as int_interest,
        SUM(CASE WHEN call_status = 'Not Interested' THEN 1 ELSE 0 END) as not_interest
        FROM `leads`
        GROUP BY source";

    $res_calls = $conn->query($sql_calls);
    if ($res_calls) {
        while ($row = $res_calls->fetch_assoc()) {
            $src = $row['source'];
            if ($src === 'Work India Data') $src = 'WorkIndia Data';
            if (isset($call_matrix[$src])) {
                $call_matrix[$src]['today_data']           += (int)$row['total_data'];
                $call_matrix[$src]['today_call']           += (int)$row['total_calls'];
                $call_matrix[$src]['not_received']         += (int)$row['not_recv'];
                $call_matrix[$src]['call_received']        += (int)$row['call_recv'];
                $call_matrix[$src]['wrong_number']         += (int)$row['wrong_num'];
                $call_matrix[$src]['interview_interested'] += (int)$row['int_interest'];
                $call_matrix[$src]['not_interested']       += (int)$row['not_interest'];

                // Accumulate totals
                $totals_call['today_data']           += (int)$row['total_data'];
                $totals_call['today_call']           += (int)$row['total_calls'];
                $totals_call['not_received']         += (int)$row['not_recv'];
                $totals_call['call_received']        += (int)$row['call_recv'];
                $totals_call['wrong_number']         += (int)$row['wrong_num'];
                $totals_call['interview_interested'] += (int)$row['int_interest'];
                $totals_call['not_interested']       += (int)$row['not_interest'];
            }
        }
        $res_calls->free();
    }

    // 2. Fetch Interview Section Metrics
    $sql_int = "SELECT 
        COUNT(*) as total_int,
        SUM(CASE WHEN stage IN ('Today Final Confirmed', 'Today Total', 'Cancelled') OR scheduled_date = CURRENT_DATE THEN 1 ELSE 0 END) as today_tot,
        SUM(CASE WHEN stage = 'Today Final Confirmed' THEN 1 ELSE 0 END) as today_conf,
        SUM(CASE WHEN stage = 'Cancelled' THEN 1 ELSE 0 END) as cancal,
        SUM(CASE WHEN stage = 'Old Pending' THEN 1 ELSE 0 END) as old_pend,
        SUM(CASE WHEN stage = 'Next Followup' THEN 1 ELSE 0 END) as next_foll
        FROM `interviews`";

    $res_int = $conn->query($sql_int);
    if ($res_int && $irow = $res_int->fetch_assoc()) {
        $interview_matrix['total_interview']  = (int)$irow['total_int'];
        $interview_matrix['today_total']      = (int)$irow['today_tot'];
        $interview_matrix['today_confirmed']  = (int)$irow['today_conf'];
        $interview_matrix['cancelled']        = (int)$irow['cancal'];
        $interview_matrix['old_pending']      = (int)$irow['old_pend'];
        $interview_matrix['next_followup']    = (int)$irow['next_foll'];
        if ($interview_matrix['today_total'] === 0) {
            $interview_matrix['today_total'] = $interview_matrix['today_confirmed'] + $interview_matrix['cancelled'];
        }
        $res_int->free();
    }


}
?>

<!-- Page Header Bar -->
<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 22px; padding-bottom: 16px; border-bottom: 1px solid var(--border);">
    <div>
        <h1 style="font-size: 20px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.4px;">Full analytics</h1>
        <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">Department contacts, calling activity, and workflow performance in one place.</p>
    </div>
    <div style="display:flex; gap:10px;">
        <a href="departments.php" class="btn btn-secondary">&larr; Back to Home</a>
    </div>
</div>

<!-- 4 Clean Software KPI Metric Cards -->
<div class="kpi-grid">
    <div class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label">Today Total Data</span>
            <span style="font-size: 16px;">📥</span>
        </div>
        <div class="kpi-value" style="color: #2563eb;"><?php echo $totals_call['today_data']; ?></div>
        <div class="kpi-meta">Ingested across all 3 source streams</div>
    </div>

    <div class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label">Today Total Calls</span>
            <span style="font-size: 16px;">📞</span>
        </div>
        <div class="kpi-value" style="color: #16a34a;"><?php echo $totals_call['today_call']; ?></div>
        <div class="kpi-meta">AI Dialing Rate: <strong><?php echo $totals_call['today_data'] > 0 ? round(($totals_call['today_call'] / $totals_call['today_data']) * 100) : 0; ?>%</strong> completed</div>
    </div>

    <div class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label">HR Interview Interested</span>
            <span style="font-size: 16px;">🎯</span>
        </div>
        <div class="kpi-value" style="color: #15803d;"><?php echo $totals_call['interview_interested']; ?></div>
        <div class="kpi-meta">Qualified candidates in the HR workflow</div>
    </div>

    <div class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label">HR Interviews Confirmed</span>
            <span style="font-size: 16px;">✨</span>
        </div>
        <div class="kpi-value" style="color: #d97706;"><?php echo isset($business_overview[0]) ? (int)$business_overview[0]['interview_confirmed'] : 0; ?></div>
        <div class="kpi-meta">Confirmed in the HR department</div>
    </div>
</div>

<!-- ======================================================= -->
<div class="software-card" style="margin-bottom:18px;">
    <div class="card-header-clean">
        <div>
            <div class="card-title-clean"><span>Department dashboards</span></div>
            <div style="font-size:12px;color:var(--text-secondary);margin-top:5px;">Each card shows department contacts, call outcomes, and workflow counts. HR Calling and HR Interview are combined.</div>
        </div>
        <a href="department_settings.php" class="btn btn-secondary btn-sm">Department setup</a>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px;padding:14px;">
        <?php foreach ($business_overview as $overview): ?>
        <section style="border:1px solid var(--border);border-top:4px solid <?php echo htmlspecialchars($overview['color']); ?>;border-radius:12px;padding:16px;background:#fff;">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:13px;">
                <h2 style="font-size:16px;margin:0;color:var(--text-heading);"><?php echo htmlspecialchars($overview['label']); ?></h2>
                <span style="background:<?php echo htmlspecialchars($overview['tint']); ?>;color:<?php echo htmlspecialchars($overview['color']); ?>;padding:5px 9px;border-radius:999px;font-size:11px;font-weight:700;"><?php echo count($overview['departments']); ?> team<?php echo count($overview['departments']) === 1 ? '' : 's'; ?></span>
            </div>
            <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;">
                <?php foreach (array('Contacts' => 'total_contacts', 'Added today' => 'added_today', 'Pending calls' => 'pending_calls', 'Call received' => 'call_received', 'Not received' => 'not_received', 'Interview interested' => 'interested') as $label => $metric): ?>
                <div style="background:#f8fafc;padding:10px;border-radius:8px;"><strong style="display:block;font-size:18px;color:var(--text-heading);"><?php echo (int)$overview[$metric]; ?></strong><span style="font-size:10px;color:var(--text-secondary);"><?php echo htmlspecialchars($label); ?></span></div>
                <?php endforeach; ?>
            </div>
            <?php if ($overview['key'] === 'hr'): ?>
            <div style="margin-top:12px;padding:11px;background:#fffbeb;border-radius:8px;">
                <strong style="font-size:12px;color:#92400e;">Interview workflow</strong>
                <div style="display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:5px;margin-top:7px;text-align:center;">
                    <?php foreach (array('Total' => 'interview_total', 'Confirmed' => 'interview_confirmed', 'Cancelled' => 'interview_cancelled', 'Old pending' => 'interview_old_pending', 'Follow-up' => 'interview_followup') as $label => $metric): ?>
                    <div><strong style="display:block;font-size:15px;color:#78350f;"><?php echo (int)$overview[$metric]; ?></strong><span style="font-size:9px;color:#92400e;"><?php echo htmlspecialchars($label); ?></span></div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:13px;">
                <?php foreach ($overview['departments'] as $department_name): ?>
                <a href="contacts.php?department=<?php echo rawurlencode($department_name); ?>" class="btn btn-secondary btn-sm"><?php echo htmlspecialchars($department_name); ?> contacts</a>
                <?php endforeach; ?>
                <?php if ($overview['key'] === 'hr'): ?><a href="interviews.php" class="btn btn-secondary btn-sm">Manage HR interviews</a><?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </div>
</div>


<!-- SECTION 1: AI CALL REPORT MATRIX                        -->
<!-- ======================================================= -->
<div class="software-card">
    <div class="card-header-clean">
        <div class="card-title-clean">
            <span style="width:10px; height:10px; border-radius:50%; background:#2563eb;"></span>
            <span>SECTION 1: AI CALL PERFORMANCE REPORT MATRIX</span>
        </div>
        <span style="font-size: 12px; color: var(--text-secondary); font-weight: 500;">
            Source Breakdown: Job FB &bull; WorkIndia &bull; Other Data
        </span>
    </div>

    <div class="spreadsheet-container">
        <table class="spreadsheet-grid">
            <thead>
                <tr>
                    <th class="th-src" style="text-align:left; padding-left:14px;">SOURCE / CHANNEL</th>
                    <th class="th-data">TODAY TOTAL DATA</th>
                    <th class="th-call">TODAY TOTAL CALLS</th>
                    <th class="th-notrec">NOT RECEIVED</th>
                    <th class="th-callrec" title="Call Answered / In Review / Callback">CALL RECEIVED</th>
                    <th class="th-wrong">WRONG NUMBER</th>
                    <th class="th-intint">INTERVIEW INTERESTED</th>
                    <th class="th-notint">NOT INTERESTED</th>
                </tr>
            </thead>
            <tbody>
                <!-- JOB FB DATA -->
                <tr>
                    <td class="row-label" style="padding-left:14px;">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <span class="source-dot dot-fb"></span>
                            <span style="font-weight:700;">Job FB Data</span>
                        </div>
                    </td>
                    <td class="cell-data"><?php echo $call_matrix['Job FB Data']['today_data']; ?></td>
                    <td class="cell-data"><?php echo $call_matrix['Job FB Data']['today_call']; ?></td>
                    <td class="cell-data" style="color:#b91c1c;"><?php echo $call_matrix['Job FB Data']['not_received']; ?></td>
                    <td class="cell-data" style="color:#15803d;"><?php echo $call_matrix['Job FB Data']['call_received']; ?></td>
                    <td class="cell-data" style="color:#991b1b;"><?php echo $call_matrix['Job FB Data']['wrong_number']; ?></td>
                    <td class="cell-data" style="color:#15803d; background:#ecfdf5; font-size:15px; font-weight:800;"><?php echo $call_matrix['Job FB Data']['interview_interested']; ?></td>
                    <td class="cell-data" style="color:#475569;"><?php echo $call_matrix['Job FB Data']['not_interested']; ?></td>
                </tr>

                <!-- WORKINDIA DATA -->
                <tr>
                    <td class="row-label" style="padding-left:14px;">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <span class="source-dot dot-wi"></span>
                            <span style="font-weight:700;">WorkIndia Data</span>
                        </div>
                    </td>
                    <td class="cell-data"><?php echo $call_matrix['WorkIndia Data']['today_data']; ?></td>
                    <td class="cell-data"><?php echo $call_matrix['WorkIndia Data']['today_call']; ?></td>
                    <td class="cell-data" style="color:#b91c1c;"><?php echo $call_matrix['WorkIndia Data']['not_received']; ?></td>
                    <td class="cell-data" style="color:#15803d;"><?php echo $call_matrix['WorkIndia Data']['call_received']; ?></td>
                    <td class="cell-data" style="color:#991b1b;"><?php echo $call_matrix['WorkIndia Data']['wrong_number']; ?></td>
                    <td class="cell-data" style="color:#15803d; background:#ecfdf5; font-size:15px; font-weight:800;"><?php echo $call_matrix['WorkIndia Data']['interview_interested']; ?></td>
                    <td class="cell-data" style="color:#475569;"><?php echo $call_matrix['WorkIndia Data']['not_interested']; ?></td>
                </tr>

                <!-- OTHER DATA -->
                <tr>
                    <td class="row-label" style="padding-left:14px;">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <span class="source-dot dot-ot"></span>
                            <span style="font-weight:700;">Other Data</span>
                        </div>
                    </td>
                    <td class="cell-data"><?php echo $call_matrix['Other Data']['today_data']; ?></td>
                    <td class="cell-data"><?php echo $call_matrix['Other Data']['today_call']; ?></td>
                    <td class="cell-data" style="color:#b91c1c;"><?php echo $call_matrix['Other Data']['not_received']; ?></td>
                    <td class="cell-data" style="color:#15803d;"><?php echo $call_matrix['Other Data']['call_received']; ?></td>
                    <td class="cell-data" style="color:#991b1b;"><?php echo $call_matrix['Other Data']['wrong_number']; ?></td>
                    <td class="cell-data" style="color:#15803d; background:#ecfdf5; font-size:15px; font-weight:800;"><?php echo $call_matrix['Other Data']['interview_interested']; ?></td>
                    <td class="cell-data" style="color:#475569;"><?php echo $call_matrix['Other Data']['not_interested']; ?></td>
                </tr>

                <!-- TOTAL ROW -->
                <tr style="background: #f1f5f9; border-top: 2px solid #cbd5e1;">
                    <td class="row-label" style="padding-left:14px; font-weight:800; color:#0f172a; background:#e2e8f0;">TOTAL SUMMARY</td>
                    <td class="cell-data" style="font-weight:800; color:#1d4ed8; background:#eff6ff;"><?php echo $totals_call['today_data']; ?></td>
                    <td class="cell-data" style="font-weight:800; color:#15803d; background:#f0fdf4;"><?php echo $totals_call['today_call']; ?></td>
                    <td class="cell-data" style="font-weight:800; color:#b91c1c; background:#fef2f2;"><?php echo $totals_call['not_received']; ?></td>
                    <td class="cell-data" style="font-weight:800; color:#166534; background:#f0fdf4;"><?php echo $totals_call['call_received']; ?></td>
                    <td class="cell-data" style="font-weight:800; color:#991b1b; background:#fef2f2;"><?php echo $totals_call['wrong_number']; ?></td>
                    <td class="cell-data" style="font-weight:900; color:#15803d; background:#dcfce7; font-size:16px;"><?php echo $totals_call['interview_interested']; ?></td>
                    <td class="cell-data" style="font-weight:800; color:#1e40af; background:#eff6ff;"><?php echo $totals_call['not_interested']; ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<!-- ======================================================= -->
<!-- SECTION 2: CANDIDATE INTERVIEW PIPELINE REPORT MATRIX  -->
<!-- ======================================================= -->
<div class="software-card">
    <div class="card-header-clean">
        <div class="card-title-clean">
            <span style="width:10px; height:10px; border-radius:50%; background:#f59e0b;"></span>
            <span>SECTION 2: CANDIDATE INTERVIEW PIPELINE REPORT MATRIX</span>
        </div>
        <a href="interviews.php" class="btn btn-secondary btn-sm">
            Manage Interview Schedule &rarr;
        </a>
    </div>

    <div class="spreadsheet-container">
        <table class="spreadsheet-grid">
            <thead>
                <tr>
                    <th class="th-src" style="text-align:left; padding-left:14px;">PIPELINE STATUS</th>
                    <th class="th-itot">TOTAL INTERVIEWS</th>
                    <th class="th-itoday">TODAY TOTAL INTERVIEWS</th>
                    <th class="th-iconf">TODAY FINAL CONFIRMED</th>
                    <th class="th-icanc">CANCELLED INTERVIEWS</th>
                    <th class="th-ipend">OLD PENDING INTERVIEWS</th>
                    <th class="th-ifoll">NEXT FOLLOW-UP INTERVIEWS</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="row-label" style="padding-left:14px; font-weight:800; font-size:13px; color:#0f172a;">
                        🎯 INTERVIEW
                    </td>
                    <td class="cell-data" style="color:#be123c; font-size:18px; font-weight:800; background:#fff1f2;">
                        <a href="interviews.php" style="color:inherit; text-decoration:none;"><?php echo $interview_matrix['total_interview']; ?></a>
                    </td>
                    <td class="cell-data" style="color:#1d4ed8; font-size:18px; font-weight:800; background:#eff6ff;">
                        <a href="interviews.php?stage=Today Total" style="color:inherit; text-decoration:none;"><?php echo $interview_matrix['today_total']; ?></a>
                    </td>
                    <td class="cell-data" style="color:#b45309; font-size:18px; font-weight:800; background:#fef3c7;">
                        <a href="interviews.php?stage=Today Final Confirmed" style="color:inherit; text-decoration:none;"><?php echo $interview_matrix['today_confirmed']; ?></a>
                    </td>
                    <td class="cell-data" style="color:#b91c1c; font-size:18px; font-weight:800; background:#fef2f2;">
                        <a href="interviews.php?stage=Cancelled" style="color:inherit; text-decoration:none;"><?php echo $interview_matrix['cancelled']; ?></a>
                    </td>
                    <td class="cell-data" style="color:#854d0e; font-size:18px; font-weight:800; background:#fefce8;">
                        <a href="interviews.php?stage=Old Pending" style="color:inherit; text-decoration:none;"><?php echo $interview_matrix['old_pending']; ?></a>
                    </td>
                    <td class="cell-data" style="color:#0e7490; font-size:18px; font-weight:800; background:#ecfeff;">
                        <a href="interviews.php?stage=Next Followup" style="color:inherit; text-decoration:none;"><?php echo $interview_matrix['next_followup']; ?></a>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <?php
        $total_answered = $totals_call['call_received'] + $totals_call['interview_interested'] + $totals_call['not_interested'];
        $ans_conversion = ($total_answered > 0) ? round(($totals_call['interview_interested'] / $total_answered) * 100, 1) : 0;
        $dial_conversion = ($totals_call['today_call'] > 0) ? round(($totals_call['interview_interested'] / $totals_call['today_call']) * 100, 1) : 0;
    ?>
    <div style="display:flex; justify-content:space-between; align-items:center; margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--border); font-size: 12px;">
        <span style="color: var(--text-secondary);">
            AI Conversion Metric: <strong style="color: #15803d;"><?php echo $ans_conversion; ?>%</strong> of answered calls qualified for Interview (<strong><?php echo $dial_conversion; ?>%</strong> of total dialed calls).
        </span>
        <span style="color: var(--text-muted);">
            Connected Database: <?php echo ucfirst($db_driver); ?> &bull; Active Real-Time Sync
        </span>
    </div>
</div>

<!-- ======================================================= -->
<?php require_once __DIR__ . '/includes/footer.php'; ?>
