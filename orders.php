<?php
/**
 * Orders & Sales Management
 * Core PHP 5.6 - 8.2 Compatible with MySQLi Prepared Statements
 */

define('APP_INIT', true);
$page_title = 'Orders & Transactions';

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

// Handle Add Order
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_order') {
    if (!$db_connected || !$conn) {
        $_SESSION['flash_msg'] = "Database not connected. Please configure DB settings.";
        $_SESSION['flash_type'] = "danger";
    } else {
        $customer = isset($_POST['customer_name']) ? trim($_POST['customer_name']) : '';
        $product  = isset($_POST['product']) ? trim($_POST['product']) : '';
        $amount   = isset($_POST['amount']) ? (float)$_POST['amount'] : 0.00;
        $status   = isset($_POST['status']) ? trim($_POST['status']) : 'Pending';

        if (empty($customer) || empty($product) || $amount <= 0) {
            $_SESSION['flash_msg'] = "Please provide valid customer name, product, and positive amount.";
            $_SESSION['flash_type'] = "warning";
        } else {
            $stmt = $conn->prepare("INSERT INTO `orders` (`customer_name`, `product`, `amount`, `status`) VALUES (?, ?, ?, ?)");
            if ($stmt) {
                $stmt->bind_param("ssds", $customer, $product, $amount, $status);
                if ($stmt->execute()) {
                    log_activity($conn, "Order Created", "Order for $customer ($$amount) recorded.");
                    $_SESSION['flash_msg'] = "New order for '$customer' recorded successfully!";
                    $_SESSION['flash_type'] = "success";
                } else {
                    $_SESSION['flash_msg'] = "Error creating order: " . $stmt->error;
                    $_SESSION['flash_type'] = "danger";
                }
                $stmt->close();
            }
        }
    }
    header("Location: orders.php");
    exit;
}

// Handle Delete Order
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_order') {
    if ($db_connected && $conn) {
        $order_id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        if ($order_id > 0) {
            $stmt = $conn->prepare("DELETE FROM `orders` WHERE `id` = ?");
            if ($stmt) {
                $stmt->bind_param("i", $order_id);
                if ($stmt->execute()) {
                    log_activity($conn, "Order Deleted", "Order #$order_id was removed.");
                    $_SESSION['flash_msg'] = "Order #$order_id removed.";
                    $_SESSION['flash_type'] = "info";
                }
                $stmt->close();
            }
        }
    }
    header("Location: orders.php");
    exit;
}

// Fetch Filtered Orders
$status_filter = isset($_GET['status']) ? trim($_GET['status']) : '';
$orders = array();
$total_sum = 0.00;

if ($db_connected && $conn) {
    if (!empty($status_filter)) {
        $stmt = $conn->prepare("SELECT id, customer_name, product, amount, status, created_at FROM `orders` WHERE `status` = ? ORDER BY id DESC");
        if ($stmt) {
            $stmt->bind_param("s", $status_filter);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $orders[] = $row;
                $total_sum += (float)$row['amount'];
            }
            $stmt->close();
        }
    } else {
        $res = $conn->query("SELECT id, customer_name, product, amount, status, created_at FROM `orders` ORDER BY id DESC");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $orders[] = $row;
                $total_sum += (float)$row['amount'];
            }
            $res->free();
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Quick Filter Tabs -->
<div style="display: flex; gap: 8px; margin-bottom: 20px;">
    <a href="orders.php" class="btn <?php echo empty($status_filter) ? 'btn-primary' : 'btn-secondary'; ?>">All Orders</a>
    <a href="orders.php?status=Completed" class="btn <?php echo $status_filter == 'Completed' ? 'btn-primary' : 'btn-secondary'; ?>">Completed</a>
    <a href="orders.php?status=Pending" class="btn <?php echo $status_filter == 'Pending' ? 'btn-primary' : 'btn-secondary'; ?>">Pending</a>
    <a href="orders.php?status=Cancelled" class="btn <?php echo $status_filter == 'Cancelled' ? 'btn-primary' : 'btn-secondary'; ?>">Cancelled</a>
</div>

<div class="card">
    <div class="card-header">
        <span class="card-title">Record New Order</span>
    </div>
    <form method="POST" action="orders.php">
        <input type="hidden" name="action" value="add_order">
        <div class="form-grid">
            <div class="form-group">
                <label for="customer_name">Customer / Client Name</label>
                <input type="text" id="customer_name" name="customer_name" class="form-control" placeholder="e.g. Acme Corp" required>
            </div>
            <div class="form-group">
                <label for="product">Product or Service</label>
                <input type="text" id="product" name="product" class="form-control" placeholder="e.g. Cloud Subscription" required>
            </div>
            <div class="form-group">
                <label for="amount">Amount ($ USD)</label>
                <input type="number" step="0.01" id="amount" name="amount" class="form-control" placeholder="499.00" required>
            </div>
            <div class="form-group">
                <label for="status">Order Status</label>
                <select id="status" name="status" class="form-control">
                    <option value="Completed">Completed</option>
                    <option value="Pending">Pending</option>
                    <option value="Cancelled">Cancelled</option>
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary" <?php echo !$db_connected ? 'disabled style="opacity:0.6; cursor:not-allowed;"' : ''; ?>>
            + Save Order
        </button>
    </form>
</div>

<div class="card">
    <div class="card-header">
        <span class="card-title">Transaction History (<?php echo count($orders); ?> orders &bull; Total: $<?php echo number_format($total_sum, 2); ?>)</span>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Customer</th>
                    <th>Product / Item</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Date</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr>
                        <td colspan="7" style="text-align:center; padding: 28px; color: var(--text-muted);">
                            <?php echo $db_connected ? 'No orders found in this filter view.' : 'Database not connected. Please configure your MySQL credentials in DB Settings.'; ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($orders as $o): ?>
                        <tr>
                            <td><strong>#<?php echo htmlspecialchars($o['id']); ?></strong></td>
                            <td><?php echo htmlspecialchars($o['customer_name']); ?></td>
                            <td><?php echo htmlspecialchars($o['product']); ?></td>
                            <td><strong>$<?php echo number_format((float)$o['amount'], 2); ?></strong></td>
                            <td>
                                <span class="badge badge-<?php echo strtolower($o['status']); ?>">
                                    <?php echo htmlspecialchars($o['status']); ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars($o['created_at']); ?></td>
                            <td>
                                <form method="POST" action="orders.php" style="display:inline;" onsubmit="return confirm('Delete order #<?php echo $o['id']; ?>?');">
                                    <input type="hidden" name="action" value="delete_order">
                                    <input type="hidden" name="id" value="<?php echo htmlspecialchars($o['id']); ?>">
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
