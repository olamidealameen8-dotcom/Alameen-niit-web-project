<?php require_once __DIR__ . '/../../config/connection.php'; ?>

<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$customerId = isset($_POST['customerId']) ? trim($_POST['customerId']) : (isset($_GET['customerId']) ? trim($_GET['customerId']) : '');
$unreadOnly = isset($_POST['unreadOnly']) ? intval($_POST['unreadOnly']) : (isset($_GET['unreadOnly']) ? intval($_GET['unreadOnly']) : 0);

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);

// Ensure table exists
mysqli_query($conn, "CREATE TABLE IF NOT EXISTS customer_notification_tab (
    sn INT AUTO_INCREMENT PRIMARY KEY,
    notification_id VARCHAR(50) NOT NULL UNIQUE,
    customer_id VARCHAR(50) NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    type VARCHAR(30) DEFAULT 'order',
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cust_notif (customer_id, is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$filter = "";
if ($unreadOnly === 1) {
    $filter = " AND is_read = 0";
}

$query = mysqli_query($conn, "SELECT * FROM customer_notification_tab WHERE customer_id = '$safeCustomerId' $filter ORDER BY created_at DESC");

// If customer has zero notifications, seed initial welcome notifications
if (mysqli_num_rows($query) == 0 && $unreadOnly === 0) {
    $n1 = 'NOTIF' . date("YmdHis") . '01';
    $n2 = 'NOTIF' . date("YmdHis") . '02';
    mysqli_query($conn, "INSERT INTO customer_notification_tab (notification_id, customer_id, title, message, type, is_read, created_at) VALUES 
        ('$n1', '$safeCustomerId', 'Welcome to TradeFlow!', 'Your customer account is fully verified. Start shopping and explore our catalog.', 'system', 0, NOW()),
        ('$n2', '$safeCustomerId', 'Exclusive Deals Available', 'Check out our seasonal discounts on solar panels and smart tech today.', 'promo', 0, NOW())");
    $query = mysqli_query($conn, "SELECT * FROM customer_notification_tab WHERE customer_id = '$safeCustomerId' ORDER BY created_at DESC");
}

$notifications = [];
$unreadCount = 0;
while ($row = mysqli_fetch_assoc($query)) {
    $isRead = (intval($row['is_read']) === 1);
    if (!$isRead) $unreadCount++;

    $notifications[] = [
        'notificationId' => $row['notification_id'],
        'title' => $row['title'],
        'message' => $row['message'],
        'type' => $row['type'],
        'isRead' => $isRead,
        'createdAt' => $row['created_at']
    ];
}

$response = [
    'success' => true,
    'message' => 'NOTIFICATIONS FETCHED',
    'unreadCount' => $unreadCount,
    'totalCount' => count($notifications),
    'data' => $notifications
];

end:
echo json_encode($response);
?>
