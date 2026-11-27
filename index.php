<?php
/**
 * Master Executive Dashboard - Enterprise Software Edition
 * Dual Performance Matrices matching exact reference spreadsheet specs
 * Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
$page_title = 'Executive Performance Matrices';

require_once __DIR__ . '/includes/header.php';

// Sources list - normalized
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

if ($db_connected && $conn) {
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
            // Normalize Work India Data -> WorkIndia Data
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
        <h1 style="font-size: 20px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.4px;">Executive Performance Matrices</h1>
        <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">Multi-channel lead ingestion, AI voice qualification, and candidate interview tracking.</p>
    </div>
    <div style="display:flex; gap:10px;">
        <a href="calls.php" class="btn btn-secondary">
            📞 Call Ledger
        </a>
        <a href="campaigns.php" class="btn btn-primary">
            🚀 Voice Campaigns
        </a>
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
            <span class="kpi-label">Interview Interested</span>
            <span style="font-size: 16px;">🎯</span>
        </div>
        <div class="kpi-value" style="color: #15803d;"><?php echo $totals_call['interview_interested']; ?></div>
        <div class="kpi-meta">Qualified & routed to Section 2</div>
    </div>

    <div class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label">Final Confirmed</span>
            <span style="font-size: 16px;">✨</span>
        </div>
        <div class="kpi-value" style="color: #d97706;"><?php echo $interview_matrix['today_confirmed']; ?></div>
        <div class="kpi-meta">Scheduled for interview rounds</div>
    </div>
</div>

<!-- ======================================================= -->
<!-- SECTION 1: AI CALL PERFORMANCE REPORT MATRIX            -->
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

<?php require_once __DIR__ . '/includes/footer.php'; ?>
