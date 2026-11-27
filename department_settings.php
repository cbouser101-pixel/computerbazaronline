<?php
define('APP_INIT', true);
$page_title = 'Department Setup';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['department_settings']) && $db_connected && $conn) {
    $names = isset($_POST['name']) && is_array($_POST['name']) ? $_POST['name'] : array();
    $start_values = isset($_POST['calling_start']) && is_array($_POST['calling_start']) ? $_POST['calling_start'] : array();
    $end_values = isset($_POST['calling_end']) && is_array($_POST['calling_end']) ? $_POST['calling_end'] : array();
    $agents = isset($_POST['agent_id']) && is_array($_POST['agent_id']) ? $_POST['agent_id'] : array();
    $auto_call_values = isset($_POST['auto_call_enabled']) && is_array($_POST['auto_call_enabled']) ? $_POST['auto_call_enabled'] : array();
    $save = $conn->prepare('UPDATE `departments` SET `calling_start` = ?, `calling_end` = ?, `agent_id` = ?, `auto_call_enabled` = ? WHERE `name` = ?');
    $saved = 0;
    foreach ($names as $id => $name) {
        $start = isset($start_values[$id]) ? trim($start_values[$id]) : '09:00';
        $end = isset($end_values[$id]) ? trim($end_values[$id]) : '18:00';
        $agent = isset($agents[$id]) ? trim($agents[$id]) : '';
        $auto_call_enabled = !empty($auto_call_values[$id]) ? 1 : 0;
        if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $start) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end)) continue;
        if ($save) { $save->bind_param('sssis', $start, $end, $agent, $auto_call_enabled, $name); $save->execute(); $saved++; }
    }
    if ($save) $save->close();
    $_SESSION['flash_msg'] = 'Saved calling windows and agent assignments for ' . $saved . ' departments.';
    header('Location: department_settings.php');
    exit;
}

$departments = array();
if ($db_connected && $conn) {
    $res = $conn->query('SELECT d.id, d.name, d.calling_start, d.calling_end, d.agent_id, d.auto_call_enabled, COUNT(l.id) AS contact_count FROM `departments` d LEFT JOIN `leads` l ON l.department = d.name WHERE d.enabled = 1 GROUP BY d.id, d.name, d.calling_start, d.calling_end, d.agent_id, d.auto_call_enabled ORDER BY d.id');
    if ($res) { while ($row = $res->fetch_assoc()) $departments[] = $row; $res->free(); }
}
require_once __DIR__ . '/includes/header.php';
?>
<div style="margin-bottom:18px;"><h1 style="font-size:22px;font-weight:800;color:var(--text-heading);">Department Setup</h1><p style="margin-top:5px;color:var(--text-secondary);">Assign Vozon agents by department and set calling hours. Call history syncs for assigned agents; automatic calls are sent only while an agent is Live in Vozon.</p></div>
<form method="POST" action="department_settings.php" class="software-card" style="padding:0;overflow:hidden;">
    <input type="hidden" name="department_settings" value="1">
    <div style="overflow:auto;"><table class="software-table"><thead><tr><th>Department</th><th>Contacts</th><th>Calling starts</th><th>Calling ends</th><th>Vozon agent</th><th>Auto-call new contacts</th><th>Workspace</th></tr></thead><tbody>
    <?php foreach ($departments as $index => $department): ?>
        <tr><td><strong><?php echo htmlspecialchars($department['name']); ?></strong><input type="hidden" name="name[<?php echo $index; ?>]" value="<?php echo htmlspecialchars($department['name']); ?>"></td>
        <td><?php echo (int)$department['contact_count']; ?></td>
        <td><input type="time" class="form-control-clean" name="calling_start[<?php echo $index; ?>]" value="<?php echo htmlspecialchars($department['calling_start']); ?>"></td>
        <td><input type="time" class="form-control-clean" name="calling_end[<?php echo $index; ?>]" value="<?php echo htmlspecialchars($department['calling_end']); ?>"></td>
        <td><select class="form-control-clean department-agent" name="agent_id[<?php echo $index; ?>]" data-selected="<?php echo htmlspecialchars($department['agent_id']); ?>"><option value="">Loading agents…</option></select></td>
        <td><input type="hidden" name="auto_call_enabled[<?php echo $index; ?>]" value="0"><label style="display:flex;align-items:center;gap:7px;"><input type="checkbox" name="auto_call_enabled[<?php echo $index; ?>]" value="1" <?php echo (int)$department['auto_call_enabled'] === 1 ? 'checked' : ''; ?>>Enabled</label></td>
        <td><a class="btn btn-secondary btn-sm" href="department.php?name=<?php echo rawurlencode($department['name']); ?>">Open workspace</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div style="display:flex;justify-content:flex-end;padding:14px 16px;border-top:1px solid var(--border);"><button class="btn btn-primary" type="submit">Save department setup</button></div>
</form>
<script>
fetch('ai_caller.php?action=vozon_agents').then(function(r){return r.json();}).then(function(data){
    document.querySelectorAll('.department-agent').forEach(function(select){
        select.innerHTML='<option value="">Choose agent</option>';
        if (data.success && data.agents) data.agents.forEach(function(agent){var option=document.createElement('option');option.value=agent.id;option.textContent=agent.name+(agent.status?' ? '+agent.status:'');if(select.dataset.selected===String(agent.id)) option.selected=true;select.appendChild(option);});
    });
}).catch(function(){document.querySelectorAll('.department-agent').forEach(function(s){s.innerHTML='<option value="">Unable to load agents</option>';});});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
