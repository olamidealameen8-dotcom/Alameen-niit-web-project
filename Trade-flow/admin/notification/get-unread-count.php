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

$unreadQuery = mysqli_query($conn, "SELECT COUNT(*) as unread FROM `admin_notifications` WHERE `is_read` = 0");
$unreadRow = mysqli_fetch_assoc($unreadQuery);
$totalUnread = $unreadRow ? intval($unreadRow['unread']) : 0;

echo json_encode([
    'success' => true,
    'unreadCount' => $totalUnread
]);
?>
