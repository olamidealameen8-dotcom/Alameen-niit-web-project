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

$input = json_decode(file_get_contents('php://input'), true);
$notificationId = isset($_POST['notificationId']) ? trim($_POST['notificationId']) : (isset($input['notificationId']) ? trim($input['notificationId']) : (isset($_GET['notificationId']) ? trim($_GET['notificationId']) : ''));

if (empty($notificationId)) {
    $notificationId = isset($_POST['notification_id']) ? trim($_POST['notification_id']) : (isset($input['notification_id']) ? trim($input['notification_id']) : '');
}

if ($notificationId === '') {
    echo json_encode([
        'success' => false,
        'message' => 'Notification ID is required.'
    ]);
    exit;
}

if (strtolower($notificationId) === 'all') {
    $updateQuery = mysqli_query($conn, "UPDATE `admin_notifications` SET `is_read` = 1 WHERE `is_read` = 0");
} else {
    $safeId = mysqli_real_escape_string($conn, $notificationId);
    $updateQuery = mysqli_query($conn, "UPDATE `admin_notifications` SET `is_read` = 1 WHERE `notification_id` = '$safeId'");
}

// Compute remaining unread count
$unreadQuery = mysqli_query($conn, "SELECT COUNT(*) as unread FROM `admin_notifications` WHERE `is_read` = 0");
$unreadRow = mysqli_fetch_assoc($unreadQuery);
$totalUnread = intval($unreadRow['unread']);

echo json_encode([
    'success' => true,
    'message' => 'NOTIFICATIONS MARKED AS READ',
    'unreadCount' => $totalUnread
]);
?>
