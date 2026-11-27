<?php
/**
 * Candidate Interview Pipeline Manager - Enterprise Software Edition
 * Real-time progression tracking for candidates interested in interviews
 * Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
$page_title = 'Interview Pipeline';

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

// Handle Stage Change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_stage') {
    if ($db_connected && $conn) {
        $int_id = isset($_POST['interview_id']) ? (int)$_POST['interview_id'] : 0;
        $new_stage = isset($_POST['stage']) ? trim($_POST['stage']) : '';

        $valid_stages = array('Today Total', 'Today Final Confirmed', 'Cancelled', 'Old Pending', 'Next Followup');
        if ($int_id > 0 && in_array($new_stage, $valid_stages)) {
            $stmt = $conn->prepare("UPDATE `interviews` SET `stage` = ? WHERE `id` = ?");
            if ($stmt) {
                $stmt->bind_param("si", $new_stage, $int_id);
                $stmt->execute();
                $stmt->close();
                $_SESSION['flash_msg'] = "Candidate interview moved to '$new_stage'.";
            }
        }
    }
    header("Location: interviews.php");
    exit;
}

// Stage Filter
$stage_filter = isset($_GET['stage']) ? trim($_GET['stage']) : '';
$interviews = array();

// Summary Counts
$counts = array(
    'Total Interview' => 0,
    'Today Total' => 0,
    'Today Final Confirmed' => 0,
    'Cancelled' => 0,
    'Old Pending' => 0,
    'Next Followup' => 0
);

if ($db_connected && $conn) {
    // 1. Fetch counts
    $res = $conn->query("SELECT stage, COUNT(*) as cnt FROM `interviews` GROUP BY stage");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $s = $row['stage'];
            if (isset($counts[$s])) {
                $counts[$s] = (int)$row['cnt'];
            }
            $counts['Total Interview'] += (int)$row['cnt'];
        }
        $res->free();
    }
    // Today Total = Confirmed + Cancelled (scheduled for today)
    $counts['Today Total'] = $counts['Today Final Confirmed'] + $counts['Cancelled'];

    // 2. Fetch list with joined lead information
    $sql = "SELECT i.id, i.stage, i.scheduled_date, i.scheduled_time, i.interview_notes, 
                   l.name, l.phone, l.source, l.city 
            FROM `interviews` i
            JOIN `leads` l ON i.lead_id = l.id";
    
    if ($stage_filter === 'Today Total') {
        $sql .= " WHERE (i.stage = 'Today Total' OR i.stage = 'Today Final Confirmed' OR i.stage = 'Cancelled' OR i.scheduled_date = CURRENT_DATE)";
    } elseif (!empty($stage_filter)) {
        $sql .= " WHERE i.stage = '" . $conn->real_escape_string($stage_filter) . "'";
    }
    $sql .= " ORDER BY i.id DESC LIMIT 100";

    $res = $conn->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $interviews[] = $row;
        }
        $res->free();
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Header -->
<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 22px; padding-bottom: 16px; border-bottom: 1px solid var(--border);">
    <div>
        <h1 style="font-size: 20px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.4px;">Candidate Interview Pipeline Board</h1>
        <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">Section 2 Pipeline Management: Track and advance qualified candidates through interview stages.</p>
    </div>
    <div>
        <a href="performance.php" class="btn btn-secondary">
            📊 View Performance Matrices
        </a>
    </div>
</div>

<!-- 6 Pipeline Stage Filter Chips -->
<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin-bottom: 22px;">
    <a href="interviews.php" style="text-decoration:none;" class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label" style="color: #be123c;">Total Interview</span>
            <span>🎯</span>
        </div>
        <div class="kpi-value" style="color: #be123c; font-size: 24px;"><?php echo $counts['Total Interview']; ?></div>
    </a>

    <a href="interviews.php?stage=Today Total" style="text-decoration:none;" class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label" style="color: #2563eb;">Today Total</span>
            <span>📅</span>
        </div>
        <div class="kpi-value" style="color: #2563eb; font-size: 24px;"><?php echo $counts['Today Total']; ?></div>
    </a>

    <a href="interviews.php?stage=Today Final Confirmed" style="text-decoration:none;" class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label" style="color: #d97706;">Today Confirmed</span>
            <span>✨</span>
        </div>
        <div class="kpi-value" style="color: #d97706; font-size: 24px;"><?php echo $counts['Today Final Confirmed']; ?></div>
    </a>

    <a href="interviews.php?stage=Cancelled" style="text-decoration:none;" class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label" style="color: #dc2626;">Cancelled</span>
            <span>✕</span>
        </div>
        <div class="kpi-value" style="color: #dc2626; font-size: 24px;"><?php echo $counts['Cancelled']; ?></div>
    </a>

    <a href="interviews.php?stage=Old Pending" style="text-decoration:none;" class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label" style="color: #ca8a04;">Old Pending</span>
            <span>⏳</span>
        </div>
        <div class="kpi-value" style="color: #ca8a04; font-size: 24px;"><?php echo $counts['Old Pending']; ?></div>
    </a>

    <a href="interviews.php?stage=Next Followup" style="text-decoration:none;" class="kpi-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <span class="kpi-label" style="color: #0891b2;">Next Follow-up</span>
            <span>🔄</span>
        </div>
        <div class="kpi-value" style="color: #0891b2; font-size: 24px;"><?php echo $counts['Next Followup']; ?></div>
    </a>
</div>

<!-- Interviews Table Card -->
<div class="software-card" style="padding: 0; overflow: hidden;">
    <div style="overflow-x: auto;">
        <table class="software-table">
            <thead>
                <tr>
                    <th style="width: 50px;">#</th>
                    <th style="min-width: 180px;">Candidate & Phone</th>
                    <th style="min-width: 130px;">Inbound Source</th>
                    <th style="min-width: 150px;">Pipeline Stage</th>
                    <th style="min-width: 130px;">Scheduled Time</th>
                    <th style="min-width: 220px;">Interview Notes</th>
                    <th style="text-align: right; min-width: 140px;">Advance Stage</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($interviews)): ?>
                    <tr>
                        <td colspan="7" style="padding: 40px; text-align: center; color: var(--text-secondary);">
                            No candidates found in this stage. When AI classifies a call as "Interview Interested", candidates populate here automatically.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($interviews as $i): ?>
                        <tr>
                            <td style="color: var(--text-secondary); font-weight: 600;">
                                #<?php echo $i['id']; ?>
                            </td>
                            <td>
                                <div style="font-weight: 700; color: var(--text-heading);"><?php echo htmlspecialchars($i['name']); ?></div>
                                <div style="font-size: 12px; color: var(--text-secondary);"><?php echo htmlspecialchars($i['phone']); ?> &bull; <?php echo htmlspecialchars($i['city']); ?></div>
                            </td>
                            <td>
                                <span class="source-tag <?php echo $i['source'] == 'Job FB Data' ? 'tag-fb' : ($i['source'] == 'Work India Data' ? 'tag-wi' : 'tag-ot'); ?>">
                                    <?php echo htmlspecialchars($i['source']); ?>
                                </span>
                            </td>
                            <td>
                                <?php
                                    $st = $i['stage'];
                                    $badge_class = 'badge-received';
                                    if ($st == 'Today Final Confirmed') $badge_class = 'badge-pendingcall';
                                    elseif ($st == 'Cancelled') $badge_class = 'badge-wrong';
                                    elseif ($st == 'Old Pending') $badge_class = 'badge-notinterested';
                                    elseif ($st == 'Next Followup') $badge_class = 'badge-interested';
                                ?>
                                <span class="status-badge <?php echo $badge_class; ?>">
                                    <?php echo htmlspecialchars($st); ?>
                                </span>
                            </td>
                            <td style="color: var(--text-body); font-weight: 500;">
                                <?php echo htmlspecialchars($i['scheduled_date'] . ' ' . substr($i['scheduled_time'], 0, 5)); ?>
                            </td>
                            <td style="font-size: 12px; color: var(--text-secondary); line-height: 1.4;">
                                <?php echo htmlspecialchars($i['interview_notes']); ?>
                            </td>
                            <td style="text-align: right;">
                                <form method="POST" action="interviews.php" style="display: inline-flex; gap: 6px;">
                                    <input type="hidden" name="action" value="update_stage">
                                    <input type="hidden" name="interview_id" value="<?php echo $i['id']; ?>">
                                    <select name="stage" class="form-control-clean" style="padding: 4px 8px; font-size: 11px; width: auto;" onchange="this.form.submit();">
                                        <option value="Today Total" <?php echo $i['stage'] == 'Today Total' ? 'selected' : ''; ?>>Today Total</option>
                                        <option value="Today Final Confirmed" <?php echo $i['stage'] == 'Today Final Confirmed' ? 'selected' : ''; ?>>Confirmed</option>
                                        <option value="Cancelled" <?php echo $i['stage'] == 'Cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                                        <option value="Old Pending" <?php echo $i['stage'] == 'Old Pending' ? 'selected' : ''; ?>>Old Pending</option>
                                        <option value="Next Followup" <?php echo $i['stage'] == 'Next Followup' ? 'selected' : ''; ?>>Next Follow-up</option>
                                    </select>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
