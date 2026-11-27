<?php
/**
 * User & Team Management
 * Core PHP 5.6 - 8.2 Compatible with MySQLi Prepared Statements
 */

define('APP_INIT', true);
$page_title = 'User & Team Management';

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

// Handle Add User
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_user') {
    if (!$db_connected || !$conn) {
        $_SESSION['flash_msg'] = "Database not connected. Please configure DB settings.";
        $_SESSION['flash_type'] = "danger";
    } else {
        $name   = isset($_POST['name']) ? trim($_POST['name']) : '';
        $email  = isset($_POST['email']) ? trim($_POST['email']) : '';
        $role   = isset($_POST['role']) ? trim($_POST['role']) : 'Member';
        $status = isset($_POST['status']) ? trim($_POST['status']) : 'Active';

        if (empty($name) || empty($email)) {
            $_SESSION['flash_msg'] = "Name and Email are required fields.";
            $_SESSION['flash_type'] = "warning";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_msg'] = "Please provide a valid email address.";
            $_SESSION['flash_type'] = "warning";
        } else {
            // Prepared Statement with MySQLi
            $stmt = $conn->prepare("INSERT INTO `users` (`name`, `email`, `role`, `status`) VALUES (?, ?, ?, ?)");
            if ($stmt) {
                $stmt->bind_param("ssss", $name, $email, $role, $status);
                if ($stmt->execute()) {
                    log_activity($conn, "User Added", "New user $name ($email) added as $role.");
                    $_SESSION['flash_msg'] = "User '$name' added successfully!";
                    $_SESSION['flash_type'] = "success";
                } else {
                    $_SESSION['flash_msg'] = "Error saving user: " . $stmt->error;
                    $_SESSION['flash_type'] = "danger";
                }
                $stmt->close();
            } else {
                $_SESSION['flash_msg'] = "Prepare statement failed: " . $conn->error;
                $_SESSION['flash_type'] = "danger";
            }
        }
    }
    header("Location: users.php");
    exit;
}

// Handle Delete User
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_user') {
    if ($db_connected && $conn) {
        $user_id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        if ($user_id > 0) {
            $stmt = $conn->prepare("DELETE FROM `users` WHERE `id` = ?");
            if ($stmt) {
                $stmt->bind_param("i", $user_id);
                if ($stmt->execute()) {
                    log_activity($conn, "User Deleted", "User #$user_id was deleted.");
                    $_SESSION['flash_msg'] = "User #$user_id removed successfully.";
                    $_SESSION['flash_type'] = "info";
                }
                $stmt->close();
            }
        }
    }
    header("Location: users.php");
    exit;
}

// Fetch Users (with search filter)
$search = isset($_GET['q']) ? trim($_GET['q']) : '';
$users = array();

if ($db_connected && $conn) {
    if (!empty($search)) {
        $stmt = $conn->prepare("SELECT id, name, email, role, status, created_at FROM `users` WHERE `name` LIKE ? OR `email` LIKE ? ORDER BY id DESC");
        if ($stmt) {
            $term = "%" . $search . "%";
            $stmt->bind_param("ss", $term, $term);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $users[] = $row;
            }
            $stmt->close();
        }
    } else {
        $res = $conn->query("SELECT id, name, email, role, status, created_at FROM `users` ORDER BY id DESC");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $users[] = $row;
            }
            $res->free();
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-header">
        <span class="card-title">Add New Team Member</span>
    </div>
    <form method="POST" action="users.php">
        <input type="hidden" name="action" value="add_user">
        <div class="form-grid">
            <div class="form-group">
                <label for="name">Full Name</label>
                <input type="text" id="name" name="name" class="form-control" placeholder="e.g. Sarah Miller" required>
            </div>
            <div class="form-group">
                <label for="email">Email Address</label>
                <input type="email" id="email" name="email" class="form-control" placeholder="sarah.sharma@company.com" required>
            </div>
            <div class="form-group">
                <label for="role">Role</label>
                <select id="role" name="role" class="form-control">
                    <option value="Member">Member</option>
                    <option value="Manager">Manager</option>
                    <option value="Admin">Admin</option>
                </select>
            </div>
            <div class="form-group">
                <label for="status">Status</label>
                <select id="status" name="status" class="form-control">
                    <option value="Active">Active</option>
                    <option value="Inactive">Inactive</option>
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary" <?php echo !$db_connected ? 'disabled style="opacity:0.6; cursor:not-allowed;"' : ''; ?>>
            + Add User to Database
        </button>
    </form>
</div>

<div class="card">
    <div class="card-header">
        <span class="card-title">Team Directory (<?php echo count($users); ?>)</span>
        
        <!-- Search filter -->
        <form method="GET" action="users.php" style="display:flex; gap: 8px;">
            <input type="text" name="q" class="form-control" placeholder="Search name or email..." value="<?php echo htmlspecialchars($search); ?>" style="padding: 6px 10px; font-size: 13px; width: 220px;">
            <button type="submit" class="btn btn-secondary btn-sm">Search</button>
            <?php if (!empty($search)): ?>
                <a href="users.php" class="btn btn-secondary btn-sm">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>User</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Joined</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($users)): ?>
                    <tr>
                        <td colspan="7" style="text-align:center; padding: 28px; color: var(--text-muted);">
                            <?php echo $db_connected ? 'No users found matching your query.' : 'Database not connected. Please configure your MySQL credentials in DB Settings.'; ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td><strong>#<?php echo htmlspecialchars($u['id']); ?></strong></td>
                            <td><strong><?php echo htmlspecialchars($u['name']); ?></strong></td>
                            <td><?php echo htmlspecialchars($u['email']); ?></td>
                            <td>
                                <span class="badge badge-<?php echo strtolower($u['role']); ?>">
                                    <?php echo htmlspecialchars($u['role']); ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge badge-<?php echo strtolower($u['status']); ?>">
                                    <?php echo htmlspecialchars($u['status']); ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars($u['created_at']); ?></td>
                            <td>
                                <form method="POST" action="users.php" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete user #<?php echo $u['id']; ?>?');">
                                    <input type="hidden" name="action" value="delete_user">
                                    <input type="hidden" name="id" value="<?php echo htmlspecialchars($u['id']); ?>">
                                    <button type="submit" class="btn btn-danger">Delete</button>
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
