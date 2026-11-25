<?php require_once __DIR__ . '/../../config/connection.php'; ?>
<?php require_once __DIR__ . '/../../config/admin-notification-helper.php'; ?>

<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

ensureAdminNotificationsTable($conn);

// Read parameters from POST or GET
$category = isset($_POST['category']) ? trim($_POST['category']) : (isset($_GET['category']) ? trim($_GET['category']) : 'all');
$status = isset($_POST['status']) ? trim($_POST['status']) : (isset($_GET['status']) ? trim($_GET['status']) : 'all');
$limit = isset($_POST['limit']) ? intval($_POST['limit']) : (isset($_GET['limit']) ? intval($_GET['limit']) : 50);

if ($limit <= 0) $limit = 50;

// Seed initial demo notifications if table is completely empty
$totalCheck = mysqli_query($conn, "SELECT COUNT(*) AS total FROM `admin_notifications`");
$totalRow = mysqli_fetch_assoc($totalCheck);
if (intval($totalRow['total']) == 0) {
    $now = time();
    $d1 = date("Y-m-d H:i:s", $now - 300); // 5 mins ago
    $d2 = date("Y-m-d H:i:s", $now - 720); // 12 mins ago
    $d3 = date("Y-m-d H:i:s", $now - 3600); // 1 hr ago
    $d4 = date("Y-m-d H:i:s", $now - 7200); // 2 hrs ago
    $d5 = date("Y-m-d H:i:s", $now - 86400); // yesterday

    mysqli_query($conn, "INSERT INTO `admin_notifications` 
        (`notification_id`, `type`, `category`, `title`, `message`, `severity`, `entity_id`, `action_link`, `action_text`, `is_read`, `created_at`) VALUES
        ('NOTIF-105', 'stock_out', 'stock', 'Out of Stock: Samsung Galaxy A15', 'Item inventory reached 0 units. Customer orders are blocked until restocked.', 'danger', 'PROD20261109083122', '/products?search=Samsung+Galaxy+A15', 'Restock Product', 0, '$d1'),
        ('NOTIF-104', 'order', 'orders', 'New Order #ORD20261123104501', 'Quadri Lasisi placed an order for ₦185,000 via Wallet Balance.', 'success', 'ORD20261123104501', '/orders?search=ORD20261123104501', 'View Order', 0, '$d2'),
        ('NOTIF-103', 'stock_low', 'stock', 'Low Stock Warning: Nike Air Max', 'Only 3 units remaining in inventory.', 'warning', 'PROD20261109083199', '/products?search=Nike+Air+Max', 'Restock Product', 0, '$d3'),
        ('NOTIF-102', 'support', 'support', 'New Support Ticket #TCK-849201', 'Quadri Lasisi: \'Orders & Delivery: Delayed shipping status\'', 'info', 'TCK-849201', '/customer-support', 'Review Ticket', 1, '$d4'),
        ('NOTIF-101', 'user', 'users', 'New Customer Registered', 'Quadri Lasisi (quadri@example.com) created an account.', 'info', 'CUST202611200001', '/customers?search=quadri%40example.com', 'View Customer', 1, '$d5')");
}

// 1. Compute Category Counts
$catCounts = [
    'all' => 0,
    'orders' => 0,
    'stock' => 0,
    'users' => 0,
    'support' => 0
];

$countQuery = mysqli_query($conn, "SELECT category, COUNT(*) as cnt FROM `admin_notifications` GROUP BY category");
if ($countQuery) {
    while ($r = mysqli_fetch_assoc($countQuery)) {
        $c = $r['category'];
        if (isset($catCounts[$c])) {
            $catCounts[$c] = intval($r['cnt']);
        }
        $catCounts['all'] += intval($r['cnt']);
    }
}

// 2. Compute Total Unread Count
$unreadQuery = mysqli_query($conn, "SELECT COUNT(*) as unread FROM `admin_notifications` WHERE is_read = 0");
$unreadRow = mysqli_fetch_assoc($unreadQuery);
$totalUnread = intval($unreadRow['unread']);

// 3. Build Filters
$whereConditions = [];

if ($category != '' && $category != 'all') {
    $safeCategory = mysqli_real_escape_string($conn, $category);
    $whereConditions[] = "category = '$safeCategory'";
}

if ($status == 'unread') {
    $whereConditions[] = "is_read = 0";
} elseif ($status == 'read') {
    $whereConditions[] = "is_read = 1";
}

$whereClause = "";
if (!empty($whereConditions)) {
    $whereClause = "WHERE " . implode(' AND ', $whereConditions);
}

// 4. Fetch Notifications
$notificationsQuery = mysqli_query($conn, "SELECT * FROM `admin_notifications` $whereClause ORDER BY created_at DESC LIMIT $limit") or die(mysqli_error($conn));

$data = [];
while ($row = mysqli_fetch_assoc($notificationsQuery)) {
    $data[] = [
        'id' => $row['notification_id'],
        'notificationId' => $row['notification_id'],
        'type' => $row['type'],
        'category' => $row['category'],
        'title' => $row['title'],
        'message' => $row['message'],
        'severity' => $row['severity'],
        'isRead' => (intval($row['is_read']) === 1),
        'entityId' => $row['entity_id'],
        'actionLink' => $row['action_link'],
        'actionText' => !empty($row['action_text']) ? $row['action_text'] : 'View Details',
        'time' => formatNotificationTimeAgo($row['created_at']),
        'createdAt' => $row['created_at']
    ];
}

$response = [
    'success' => true,
    'message' => 'ADMIN NOTIFICATIONS FETCHED SUCCESSFULLY',
    'unreadCount' => $totalUnread,
    'categoryCounts' => $catCounts,
    'count' => count($data),
    'data' => $data
];

echo json_encode($response);
?>
