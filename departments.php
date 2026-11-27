<?php
define('APP_INIT', true);
$page_title = 'Home';
$body_layout_class = 'department-hub-layout';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/department_groups.php';
$groups = leadops_department_groups();
unset($_SESSION['active_business_group']);
$counts = array();
if ($db_connected && $conn) {
    $result = $conn->query('SELECT department, COUNT(*) AS total, SUM(CASE WHEN DATE(created_at) = CURRENT_DATE THEN 1 ELSE 0 END) AS today FROM `leads` GROUP BY department');
    if ($result) { while ($row = $result->fetch_assoc()) $counts[$row['department']] = $row; $result->free(); }
}
require_once __DIR__ . '/includes/header.php';
?>
<style>
.chooser{max-width:1300px;margin:28px auto 0}.chooser-head{margin-bottom:28px}.chooser-head h1{font-size:30px;letter-spacing:-.7px;color:#0f172a}.chooser-head p{color:#64748b;margin-top:7px;font-size:14px}.chooser-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px}.chooser-card{background:#fff;border:1px solid #e2e8f0;border-top:5px solid var(--group-color);border-radius:15px;padding:23px;box-shadow:0 5px 18px rgba(15,23,42,.045);min-height:200px;transition:transform .15s,box-shadow .15s}.chooser-card-head{display:flex;align-items:center;gap:13px}.chooser-icon{width:48px;height:48px;border-radius:12px;display:grid;place-items:center;background:var(--group-tint);color:var(--group-color);font-weight:800;font-size:16px}.chooser-card h2{color:#0f172a;font-size:18px}.chooser-card p{color:#64748b;margin:14px 0 18px;min-height:32px}.chooser-card-meta{display:flex;gap:18px;align-items:center;color:#475569;font-size:12px}.chooser-card-meta strong{font-size:18px;color:#0f172a;margin-right:4px}.chooser-open{display:inline-block;color:#fff;background:var(--group-color);font-weight:700;margin-top:17px;padding:9px 12px;border-radius:8px;text-decoration:none}.chooser-sub{display:flex;gap:7px;flex-wrap:wrap;margin-top:12px}.chooser-sub a{font-size:11px;border-radius:20px;padding:5px 9px;background:var(--group-tint);color:var(--group-color);text-decoration:none;font-weight:700}.chooser-sub a:hover{text-decoration:underline}@media(max-width:1000px){.chooser-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:620px){.chooser{margin-top:4px}.chooser-grid{grid-template-columns:1fr}.chooser-head h1{font-size:24px}}
</style>
<div class="chooser">
 <div class="chooser-head" style="display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;"><div><h1>Home</h1><p>Open executive performance matrices or choose a department workspace.</p></div><div style="display:flex;gap:8px;"><a class="btn btn-primary" href="index.php">Performance Matrices</a><a class="btn btn-secondary" href="performance.php">Full Analytics</a></div></div>
 <div class="chooser-grid">
 <?php foreach ($groups as $key => $group): ?>
 <?php $total=0;$today=0;foreach ($group['departments'] as $name) { $total+=isset($counts[$name])?(int)$counts[$name]['total']:0; $today+=isset($counts[$name])?(int)$counts[$name]['today']:0; } ?>
 <article class="chooser-card" style="--group-color:<?php echo $group['color']; ?>;--group-tint:<?php echo $group['tint']; ?>">
  <div class="chooser-card-head"><span class="chooser-icon"><?php echo htmlspecialchars($group['icon']); ?></span><h2><?php echo htmlspecialchars($group['label']); ?></h2></div>
  <p><?php echo htmlspecialchars($group['description']); ?></p>
  <div class="chooser-card-meta"><span><strong><?php echo $total; ?></strong> contacts</span><span><strong><?php echo $today; ?></strong> added today</span></div>
  <a class="chooser-open" href="workspace.php?group=<?php echo rawurlencode($key); ?>">Open department &rarr;</a>
 </article>
 <?php endforeach; ?>
 </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
