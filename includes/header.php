<?php
/**
 * LeadOps Enterprise - Light Theme Software Layout
 * Clean SaaS / ERP Interface (Core PHP 5.6 - 8.2 Compatible)
 */
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/department_groups.php';

$curr = basename($_SERVER['PHP_SELF'], ".php");
$body_layout_class = isset($body_layout_class) ? $body_layout_class : '';
$active_department_name = ($curr === 'department' && isset($_GET['name'])) ? trim($_GET['name']) : ((in_array($curr, array('contacts', 'campaigns', 'upload'), true) && isset($_GET['department'])) ? trim($_GET['department']) : '');
$active_department_row = null;
$is_department_hub = false;
$all_business_groups = leadops_department_groups();
$current_group_key = in_array($curr, array('workspace', 'calls', 'campaigns'), true) && isset($_GET['group']) ? trim($_GET['group']) : ($curr === 'calls' ? '' : ($curr === 'department' ? leadops_group_for_department($active_department_name) : (isset($_GET['department']) ? leadops_group_for_department(trim($_GET['department'])) : (isset($_SESSION['active_business_group']) ? $_SESSION['active_business_group'] : ''))));
if ($curr === 'department' && isset($all_business_groups[$current_group_key])) $_SESSION['active_business_group'] = $current_group_key;
$current_group = isset($all_business_groups[$current_group_key]) ? $all_business_groups[$current_group_key] : null;

// Fetch sidebar counters
$side_fb_count = 0;
$side_wi_count = 0;
$side_ot_count = 0;
$side_int_count = 50;
$side_calls_count = 0;
$side_campaigns_count = 0;
$side_departments = array();

if ($db_connected && $conn) {
    $res = $conn->query("SELECT source, COUNT(*) as cnt FROM `leads` GROUP BY source");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            if ($row['source'] === 'Job FB Data') $side_fb_count = (int)$row['cnt'];
            elseif ($row['source'] === 'Work India Data' || $row['source'] === 'WorkIndia Data') $side_wi_count = (int)$row['cnt'];
            elseif ($row['source'] === 'Other Data') $side_ot_count = (int)$row['cnt'];
        }
        $res->free();
    }
    $res_i = $conn->query("SELECT COUNT(*) as cnt FROM `interviews`");
    if ($res_i && $i_row = $res_i->fetch_assoc()) {
        $side_int_count = (int)$i_row['cnt'];
        $res_i->free();
    }
    $res_c = $conn->query("SELECT COUNT(*) as cnt FROM `calls`");
    if ($res_c && $c_row = $res_c->fetch_assoc()) {
        $side_calls_count = (int)$c_row['cnt'];
        $res_c->free();
    }
    $res_cmp = $conn->query("SELECT COUNT(*) as cnt FROM `campaigns`");
    if ($res_cmp && $cmp_row = $res_cmp->fetch_assoc()) {
        $side_campaigns_count = (int)$cmp_row['cnt'];
        $res_cmp->free();
    }
    $res_dept = $conn->query("SELECT d.name, COUNT(l.id) AS cnt FROM `departments` d LEFT JOIN `leads` l ON l.department = d.name GROUP BY d.id, d.name ORDER BY d.id ASC");
    if ($res_dept) {
        while ($dept_row = $res_dept->fetch_assoc()) $side_departments[] = $dept_row;
        $res_dept->free();
    }
    if ($active_department_name !== '') {
        foreach ($side_departments as $dept_item) {
            if ($dept_item['name'] === $active_department_name) { $active_department_row = $dept_item; break; }
        }
    }
}
$is_department_workspace = isset($all_business_groups[$current_group_key]) && in_array($curr, array('workspace', 'department', 'contacts', 'upload', 'interviews', 'calls', 'campaigns'), true);
if (!$is_department_workspace && $body_layout_class === '') $body_layout_class = 'department-hub-layout';
$show_home_navigation = !$is_department_workspace && $curr !== 'departments';
$calls_href = $active_department_name !== '' ? 'calls.php?department=' . rawurlencode($active_department_name) : ($is_department_workspace ? 'calls.php?group=' . rawurlencode($current_group_key) : 'calls.php');
$campaigns_href = $active_department_name !== '' ? 'campaigns.php?department=' . rawurlencode($active_department_name) : ($is_department_workspace ? 'departments.php' : 'campaigns.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo isset($page_title) ? htmlspecialchars($page_title) . ' - ' . APP_NAME : APP_NAME; ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            /* Light Theme Enterprise Software Palette */
            --bg-body: #f8fafc;
            --bg-sidebar: #ffffff;
            --bg-card: #ffffff;
            --border: #e2e8f0;
            --border-dark: #cbd5e1;
            --text-heading: #0f172a;
            --text-body: #334155;
            --text-secondary: #64748b;
            --text-muted: #94a3b8;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --primary-light: #eff6ff;

            /* Spreadsheet Colors (Exact User Reference Colors) */
            --th-today-data: #3b82f6;
            --th-today-call: #22c55e;
            --th-not-receive: #f87171;
            --th-call-receive: #16a34a;
            --th-wrong-number: #dc2626;
            --th-interview-interested: #15803d;
            --th-not-interested: #1d4ed8;

            --th-int-total: #f43f5e;
            --th-int-today: #3b82f6;
            --th-int-confirmed: #f59e0b;
            --th-int-cancel: #ef4444;
            --th-int-pending: #facc15;
            --th-int-followup: #06b6d4;

            --radius-sm: 4px;
            --radius-md: 6px;
            --radius-lg: 8px;
            --shadow-card: 0 1px 3px 0 rgba(0, 0, 0, 0.06), 0 1px 2px -1px rgba(0, 0, 0, 0.04);
            --shadow-elevated: 0 4px 6px -1px rgba(0, 0, 0, 0.07), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
        body { background: var(--bg-body); color: var(--text-body); display: flex; min-height: 100vh; font-size: 13px; line-height: 1.5; -webkit-font-smoothing: antialiased; }

        /* Left Enterprise Sidebar */
        .sidebar {
            width: 250px;
            background: var(--bg-sidebar);
            border-right: 1px solid var(--border);
            position: fixed;
            top: 0;
            bottom: 0;
            left: 0;
            display: flex;
            flex-direction: column;
            z-index: 50;
            overflow-y: auto;
        }

        .sidebar-brand {
            padding: 18px 20px;
            display: flex;
            align-items: center;
            gap: 12px;
            border-bottom: 1px solid var(--border);
            text-decoration: none;
        }
        .brand-icon {
            width: 32px;
            height: 32px;
            border-radius: 6px;
            background: #2563eb;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-size: 15px;
            font-weight: 800;
        }
        .brand-text { font-size: 15px; font-weight: 700; color: var(--text-heading); letter-spacing: -0.3px; }
        .brand-sub { font-size: 11px; color: var(--text-secondary); }

        .sidebar-menu { padding: 16px 12px; flex: 1; display: flex; flex-direction: column; gap: 2px; }
        .menu-title { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.6px; color: var(--text-secondary); padding: 8px 10px 4px; }

        .nav-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 12px;
            border-radius: var(--radius-md);
            color: #475569;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            transition: all 0.12s ease;
        }
        .nav-item-left { display: flex; align-items: center; gap: 10px; }
        .nav-icon { width: 17px; height: 17px; fill: none; stroke: currentColor; stroke-width: 2; flex-shrink: 0; }
        .nav-item:hover { background: #f1f5f9; color: var(--text-heading); }
        .nav-item.active {
            background: var(--primary-light);
            color: var(--primary);
            font-weight: 600;
            border-left: 3px solid var(--primary);
        }
        .nav-count {
            font-size: 11px;
            font-weight: 700;
            padding: 1px 7px;
            border-radius: 9999px;
            background: #f1f5f9;
            color: #64748b;
        }
        .nav-item.active .nav-count { background: #dbeafe; color: #1d4ed8; }

        .source-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 7px 12px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 500;
            color: #475569;
            text-decoration: none;
        }
        .source-link:hover { background: #f1f5f9; color: var(--text-heading); }
        .source-dot { width: 7px; height: 7px; border-radius: 50%; }
        .dot-fb { background: #3b82f6; }
        .dot-wi { background: #f59e0b; }
        .dot-ot { background: #8b5cf6; }

        .sidebar-footer {
            padding: 14px 18px;
            border-top: 1px solid var(--border);
            background: #f8fafc;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 12px;
            color: var(--text-secondary);
        }
        .status-dot { width: 7px; height: 7px; border-radius: 50%; background: #10b981; }

        /* Main Workspace Wrapper */
        .main-wrapper {
            margin-left: 250px;
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }

        /* Top Application Bar */
        .topbar {
            height: 56px;
            background: #ffffff;
            border-bottom: 1px solid var(--border);
            position: sticky;
            top: 0;
            z-index: 40;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 28px;
        }
        .topbar-left {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
        }
        .breadcrumb-root { color: var(--text-secondary); font-weight: 500; }
        .breadcrumb-sep { color: var(--text-muted); }
        .breadcrumb-current { color: var(--text-heading); font-weight: 600; }

        .topbar-right { display: flex; align-items: center; gap: 10px; }
        .system-pill {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            color: #15803d;
            background: #dcfce7;
            padding: 3px 10px;
            border-radius: 4px;
        }

        /* Workspace Content */
        .content-area {
            padding: 24px 28px 60px;
            flex: 1;
            width: 100%;
            min-width: 0;
            max-width: 100%;
        }

        /* Buttons (Standard Software Buttons) */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 14px;
            border-radius: var(--radius-md);
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
            transition: all 0.1s ease;
        }
        .btn-primary {
            background: var(--primary);
            color: #ffffff;
            border-color: var(--primary);
        }
        .btn-primary:hover { background: var(--primary-hover); border-color: var(--primary-hover); }
        .btn-secondary {
            background: #ffffff;
            border-color: #d1d5db;
            color: #374151;
        }
        .btn-secondary:hover { background: #f9fafb; border-color: #9ca3af; }
        .btn-danger { background: #dc2626; color: white; }
        .btn-sm { padding: 4px 10px; font-size: 11px; }

        /* Real Enterprise Cards */
        .software-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 20px;
            box-shadow: var(--shadow-card);
            margin-bottom: 20px;
        }
        .card-header-clean {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
        }
        .card-title-clean {
            font-size: 15px;
            font-weight: 700;
            color: var(--text-heading);
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Spreadsheet Matrix Grid (Exact Reference Replica) */
        .spreadsheet-container {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border-dark);
            border-radius: 4px;
            background: #ffffff;
        }
        .spreadsheet-grid {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
            text-align: center;
        }
        .spreadsheet-grid th, .spreadsheet-grid td {
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            font-weight: 600;
        }

        /* Section 1 Headers */
        .th-src { background: #1e293b; color: #ffffff; font-weight: 700; text-align: left; min-width: 160px; font-size: 11px; text-transform: uppercase; }
        .th-data { background: var(--th-today-data); color: #ffffff; font-weight: 700; min-width: 110px; }
        .th-call { background: var(--th-today-call); color: #ffffff; font-weight: 700; min-width: 110px; }
        .th-notrec { background: var(--th-not-receive); color: #ffffff; font-weight: 700; min-width: 110px; }
        .th-callrec { background: var(--th-call-receive); color: #ffffff; font-weight: 700; min-width: 110px; }
        .th-wrong { background: var(--th-wrong-number); color: #ffffff; font-weight: 700; min-width: 110px; }
        .th-intint { background: var(--th-interview-interested); color: #ffffff; font-weight: 700; min-width: 130px; }
        .th-notint { background: var(--th-not-interested); color: #ffffff; font-weight: 700; min-width: 120px; }

        /* Section 2 Headers */
        .th-itot { background: var(--th-int-total); color: #ffffff; font-weight: 700; min-width: 120px; }
        .th-itoday { background: var(--th-int-today); color: #ffffff; font-weight: 700; min-width: 120px; }
        .th-iconf { background: var(--th-int-confirmed); color: #1e293b; font-weight: 800; min-width: 140px; }
        .th-icanc { background: var(--th-int-cancel); color: #ffffff; font-weight: 700; min-width: 120px; }
        .th-ipend { background: var(--th-int-pending); color: #1e293b; font-weight: 800; min-width: 120px; }
        .th-ifoll { background: var(--th-int-followup); color: #ffffff; font-weight: 700; min-width: 130px; }

        .row-label { text-align: left; font-weight: 600; color: var(--text-heading); background: #f8fafc; }
        .cell-data { font-size: 14px; font-weight: 700; color: #0f172a; background: #ffffff; }

        /* Badges */
        .status-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-interested { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
        .badge-received { background: #dbeafe; color: #1e40af; border: 1px solid #bfdbfe; }
        .badge-notreceived { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
        .badge-wrong { background: #fef2f2; color: #991b1b; border: 1px solid #fee2e2; }
        .badge-notinterested { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }
        .badge-pendingcall { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }

        /* Clean Alert Banner */
        .software-alert {
            padding: 12px 16px;
            border-radius: var(--radius-md);
            margin-bottom: 20px;
            font-size: 13px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .alert-success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .alert-info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; }

        /* Forms */
        .form-control-clean {
            width: 100%;
            padding: 8px 12px;
            background: #ffffff;
            border: 1px solid #d1d5db;
            border-radius: var(--radius-md);
            font-size: 13px;
            color: #111827;
            transition: border 0.15s;
        }
        .form-control-clean:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(37,99,235,0.1); }

        /* Grid Utilities */
        .grid-1-1 { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        @media (max-width: 960px) { .grid-1-1 { grid-template-columns: 1fr; } }

        /* Modals */
        .modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(15, 23, 42, 0.4);
            backdrop-filter: blur(2px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }
        .modal-container {
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            width: 100%;
            max-width: 520px;
            overflow: hidden;
        }

        /* KPI Cards */
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .kpi-card { background: #ffffff; border: 1px solid var(--border); border-radius: var(--radius-lg); padding: 18px 20px; box-shadow: var(--shadow-card); }
        .kpi-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-secondary); }
        .kpi-value { font-size: 26px; font-weight: 800; color: var(--text-heading); margin-top: 6px; letter-spacing: -0.5px; }
        .kpi-meta { font-size: 12px; color: var(--text-muted); margin-top: 4px; }

        /* Software Table */
        .software-table { width: 100%; border-collapse: collapse; font-size: 13px; text-align: left; }
        .software-table thead th { background: #f8fafc; padding: 12px 16px; font-weight: 600; color: #475569; border-bottom: 1px solid var(--border); font-size: 12px; }
        .software-table tbody td { padding: 12px 16px; border-bottom: 1px solid var(--border); color: #334155; vertical-align: middle; }
        .software-table tbody tr:hover { background: #f8fafc; }

        @media (max-width: 1100px) {
            .content-area { padding: 18px 16px 44px; }
            .topbar { padding: 0 16px; }
            .kpi-grid { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); }
        }
        @media (max-width: 760px) {
            .sidebar { width: 210px; }
            .main-wrapper { margin-left: 210px; }
            .topbar { gap: 10px; }
            .topbar-right { gap: 6px; }
            .topbar-right .btn { padding: 7px 9px; font-size: 11px; }
            .content-area { padding: 14px 12px 36px; }
        }
        .department-hub-layout .sidebar { display:none; }
        .department-hub-layout .main-wrapper { margin-left:0;width:100%; }
        .department-hub-layout .content-area { max-width:1450px;margin:0 auto;width:100%; }
        .department-hub-layout .global-topbar-action { display:none; }

        .source-tag { display: inline-flex; align-items: center; gap: 6px; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
        .tag-fb { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
        .tag-wi { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
        .tag-ot { background: #f3e8ff; color: #7e22ce; border: 1px solid #e9d5ff; }
    </style>
</head>
<body class="<?php echo htmlspecialchars($body_layout_class); ?>">
    <!-- 1. Enterprise Light Sidebar -->
    <aside class="sidebar">
        <a href="index.php" class="sidebar-brand">
            <div class="brand-icon">L</div>
            <div>
                <div class="brand-text"><?php echo APP_NAME; ?></div>
                <div class="brand-sub">Platform v<?php echo APP_VERSION; ?></div>
            </div>
        </a>

        <div class="sidebar-menu">
            <?php if ($is_department_workspace): ?>
                <div class="menu-title"><?php echo htmlspecialchars($current_group['label']); ?></div>
                <a href="workspace.php?group=<?php echo rawurlencode($current_group_key); ?>" class="nav-item <?php echo $curr === 'workspace' ? 'active' : ''; ?>"><div class="nav-item-left"><span>Overview</span></div></a>
                <?php foreach ($current_group['departments'] as $section_name): ?>
                <div class="menu-title" style="margin-top:12px;"><?php echo htmlspecialchars($section_name); ?></div>
                <a href="department.php?name=<?php echo rawurlencode($section_name); ?>" class="nav-item <?php echo $curr === 'department' && $active_department_name === $section_name ? 'active' : ''; ?>"><div class="nav-item-left"><span>Dashboard</span></div></a>
                <a href="contacts.php?department=<?php echo rawurlencode($section_name); ?>" class="nav-item <?php echo $curr === 'contacts' && $active_department_name === $section_name ? 'active' : ''; ?>"><div class="nav-item-left"><span>Directory</span></div></a>
                <a href="campaigns.php?department=<?php echo rawurlencode($section_name); ?>" class="nav-item <?php echo $curr === 'campaigns' && $active_department_name === $section_name ? 'active' : ''; ?>"><div class="nav-item-left"><span>Voice Campaigns</span></div></a>
                <?php if ($section_name === 'HR Interview'): ?><a href="interviews.php" class="nav-item <?php echo $curr === 'interviews' ? 'active' : ''; ?>"><div class="nav-item-left"><span>Interview schedule</span></div></a><?php endif; ?>
                <?php endforeach; ?>
                <div class="menu-title" style="margin-top:14px;">Shared tools</div>
                <a href="<?php echo htmlspecialchars($calls_href); ?>" class="nav-item <?php echo $curr === 'calls' ? 'active' : ''; ?>"><div class="nav-item-left"><span>Call Ledger</span></div></a>
                <a href="department_settings.php" class="nav-item"><div class="nav-item-left"><span>Agent setup</span></div></a>
                <div class="menu-title" style="margin-top:14px;">Navigation</div>
                <a href="departments.php" class="nav-item"><div class="nav-item-left"><span>Back to Home</span></div></a>
            <?php else: ?>
            <div class="menu-title">Reporting & Analytics</div>
            <a href="index.php" class="nav-item <?php echo $curr == 'index' ? 'active' : ''; ?>">
                <div class="nav-item-left">
                    <svg class="nav-icon" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    <span>Performance Matrices</span>
                </div>
            </a>
            <a href="performance.php" class="nav-item <?php echo $curr == 'performance' ? 'active' : ''; ?>">
                <div class="nav-item-left">
                    <svg class="nav-icon" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13h8V3H3v10zm0 8h8v-6H3v6zm10 0h8V11h-8v10zm0-18v6h8V3h-8z"/></svg>
                    <span>Full Analytics</span>
                </div>
            </a>
<div class="menu-title" style="margin-top: 14px;">Voice & Calling AI</div>
            <a href="calls.php" class="nav-item <?php echo $curr == 'calls' ? 'active' : ''; ?>">
                <div class="nav-item-left">
                    <svg class="nav-icon" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                    <span>Call Ledger</span>
                </div>
                <span class="nav-count"><?php echo $side_calls_count; ?></span>
            </a>

            <a href="campaigns.php" class="nav-item <?php echo $curr == 'campaigns' ? 'active' : ''; ?>">
                <div class="nav-item-left">
                    <svg class="nav-icon" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 100-6 3 3 0 000 6z"/></svg>
                    <span>Voice Campaigns</span>
                </div>
                <span class="nav-count"><?php echo $side_campaigns_count; ?></span>
            </a>

            <div class="menu-title" style="margin-top: 14px;">Lead Management</div>
            <a href="departments.php" class="nav-item <?php echo $curr == 'departments' ? 'active' : ''; ?>">
                <div class="nav-item-left">
                    <svg class="nav-icon" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7h8v6H3zM13 7h8v6h-8zM3 15h8v6H3zM13 15h8v6h-8z"/></svg>
                    <span>Departments</span>
                </div>
            </a>

            <div class="menu-title" style="margin-top: 14px;">Calling setup</div>
            <a href="department_settings.php" class="nav-item <?php echo $curr === 'department_settings' ? 'active' : ''; ?>"><div class="nav-item-left"><span>Calling &amp; agents</span></div></a>
            <div class="menu-title" style="margin-top: 14px;">Configuration</div>
            <a href="settings.php" class="nav-item <?php echo $curr == 'settings' ? 'active' : ''; ?>">
                <div class="nav-item-left">
                    <svg class="nav-icon" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    <span>Settings & Webhooks</span>
                </div>
            </a>
            <?php endif; ?>
        </div>

        <div class="sidebar-footer">
            <div style="display:flex; align-items:center; gap:8px;">
                <span class="status-dot"></span>
                <span>DB: <strong><?php echo ucfirst($db_driver); ?> Active</strong></span>
            </div>
            <span>PHP <?php echo PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION; ?></span>
        </div>
    </aside>

    <!-- 2. Workspace Wrapper -->
    <div class="main-wrapper">
        <!-- Topbar -->
        <header class="topbar">
            <div class="topbar-left">
                <span class="breadcrumb-root">CRM</span>
                <span class="breadcrumb-sep">/</span>
                <span class="breadcrumb-current"><?php echo isset($page_title) ? htmlspecialchars($page_title) : 'Overview'; ?></span>
            </div>

            <div class="topbar-right">
                <?php if ($show_home_navigation): ?><a href="departments.php" class="btn btn-secondary">&larr; Back to Home</a><?php endif; ?>
                <div class="system-pill">
                    <span style="width:6px; height:6px; border-radius:50%; background:#15803d;"></span>
                    <span>System Online</span>
                </div>
                <a href="<?php echo htmlspecialchars($calls_href); ?>" class="btn btn-secondary global-topbar-action">
                    📞 Call Ledger
                </a>
                <a href="<?php echo htmlspecialchars($campaigns_href); ?>" class="btn btn-primary global-topbar-action">
                    🚀 Voice Campaigns
                </a>
            </div>
        </header>

        <!-- Main Body -->
        <main class="content-area">
            <?php if (isset($_SESSION['flash_msg'])): ?>
                <div class="software-alert alert-success">
                    <span><?php echo htmlspecialchars($_SESSION['flash_msg']); ?></span>
                    <button type="button" onclick="this.parentElement.style.display='none'" style="background:none; border:none; color:inherit; font-weight:700; cursor:pointer;">✕</button>
                </div>
                <?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']); ?>
            <?php endif; ?>
            <?php if (isset($_SESSION['flash_err'])): ?>
                <div class="software-alert" style="background:#fff1f2;border-color:#fecdd3;color:#9f1239;">
                    <span><?php echo htmlspecialchars($_SESSION['flash_err'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <button type="button" onclick="this.parentElement.style.display='none'" style="background:none;border:none;color:inherit;font-weight:700;cursor:pointer;">&times;</button>
                </div>
                <?php unset($_SESSION['flash_err']); ?>
            <?php endif; ?>
