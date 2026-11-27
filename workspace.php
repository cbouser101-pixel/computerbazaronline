<?php
define('APP_INIT', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/department_groups.php';
$groups = leadops_department_groups();
$group_key = isset($_GET['group']) ? trim($_GET['group']) : '';
if (!isset($groups[$group_key])) { header('Location: departments.php'); exit; }
$group = $groups[$group_key];
$_SESSION['active_business_group'] = $group_key;
$page_title = $group['label'] . ' Workspace';
$stats = array();
$recent = array();
$total_contacts = 0;
$added_today = 0;
$pending_contacts = 0;
if ($db_connected && $conn) {
    foreach ($group['departments'] as $name) {
        $stmt=$conn->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN DATE(created_at)=CURRENT_DATE THEN 1 ELSE 0 END) AS today, SUM(CASE WHEN call_status='Pending Call' THEN 1 ELSE 0 END) AS pending FROM `leads` WHERE department=?");
        if ($stmt) { $stmt->bind_param('s',$name);$stmt->execute();$stats[$name]=$stmt->get_result()->fetch_assoc();$stmt->close(); }
        $row = isset($stats[$name]) ? $stats[$name] : array();
        $total_contacts += isset($row['total']) ? (int)$row['total'] : 0;
        $added_today += isset($row['today']) ? (int)$row['today'] : 0;
        $pending_contacts += isset($row['pending']) ? (int)$row['pending'] : 0;
    }
    $names=array_map(function($name) use ($conn){return "'".$conn->real_escape_string($name)."'";},$group['departments']);
    $query=$conn->query('SELECT id,name,phone,department,department_stage,call_status,created_at FROM `leads` WHERE department IN ('.implode(',',$names).') ORDER BY id DESC LIMIT 12');
    if ($query) { while($row=$query->fetch_assoc()) $recent[]=$row;$query->free(); }
}
require_once __DIR__ . '/includes/header.php';
?>
<style>
.work-hero{background:<?php echo $group['tint']; ?>;border:1px solid <?php echo $group['color']; ?>33;border-radius:15px;padding:22px 25px;margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}.work-hero h1{font-size:25px;color:#0f172a}.work-hero p{color:#475569;margin-top:5px}.work-back{color:<?php echo $group['color']; ?>;font-weight:700;text-decoration:none}.work-hero-links{display:flex;gap:8px;flex-wrap:wrap}.work-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin-bottom:18px}.work-metric{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:17px 20px}.work-metric span{display:block;color:#64748b;font-size:12px;font-weight:700;text-transform:uppercase}.work-metric strong{display:block;color:#0f172a;font-size:26px;margin-top:7px}.work-table-wrap{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden}.work-table-head{padding:15px 18px;display:flex;justify-content:space-between;gap:8px;align-items:center}.work-table-head h2{font-size:16px}.work-table-scroll{overflow:auto}.work-table{width:100%;border-collapse:collapse;min-width:730px}.work-table th,.work-table td{text-align:left;padding:11px 16px;border-top:1px solid #e2e8f0}.work-table th{background:#f8fafc;color:#64748b;font-size:11px;text-transform:uppercase}.work-table a{color:<?php echo $group['color']; ?>;font-weight:700;text-decoration:none}@media(max-width:700px){.work-metrics{grid-template-columns:1fr}}
</style>
<div class="work-hero"><div><a class="work-back" href="departments.php">&larr; Back to Home</a><h1><?php echo htmlspecialchars($group['label']); ?></h1><p><?php echo htmlspecialchars($group['description']); ?></p></div><div class="work-hero-links"><a class="btn btn-secondary" href="calls.php?group=<?php echo rawurlencode($group_key); ?>">Call Ledger</a><a class="btn btn-secondary" href="department_settings.php">Agent setup</a></div></div>
<div class="work-metrics">
 <div class="work-metric"><span><?php echo htmlspecialchars($group['short']); ?> contacts</span><strong><?php echo $total_contacts; ?></strong></div>
 <div class="work-metric"><span>Added today</span><strong><?php echo $added_today; ?></strong></div>
 <div class="work-metric"><span>Pending calls</span><strong><?php echo $pending_contacts; ?></strong></div>
</div>
<section class="work-table-wrap"><div class="work-table-head"><h2>Recent <?php echo htmlspecialchars($group['short']); ?> contacts</h2><span><?php echo count($recent); ?> shown</span></div><div class="work-table-scroll"><table class="work-table"><thead><tr><th>Name</th><th>Phone</th><th>Section</th><th>Stage</th><th>Call result</th><th>Added</th></tr></thead><tbody><?php if(!$recent): ?><tr><td colspan="6">No contacts have arrived for this department yet.</td></tr><?php endif; ?><?php foreach($recent as $lead): ?><tr><td><a href="contacts.php?q=<?php echo rawurlencode($lead['phone']); ?>&amp;department=<?php echo rawurlencode($lead['department']); ?>"><?php echo htmlspecialchars($lead['name']); ?></a></td><td><?php echo htmlspecialchars($lead['phone']); ?></td><td><?php echo htmlspecialchars($lead['department']); ?></td><td><?php echo htmlspecialchars($lead['department_stage']); ?></td><td><?php echo htmlspecialchars($lead['call_status']); ?></td><td><?php echo htmlspecialchars($lead['created_at']); ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
