<?php require_once __DIR__ . '/../../config/connection.php'; ?>

<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$customerId = isset($_POST['customerId']) ? trim($_POST['customerId']) : '';
$notificationId = isset($_POST['notificationId']) ? trim($_POST['notificationId']) : '';
$markAll = isset($_POST['all']) ? intval($_POST['all']) : 0;

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);

if ($markAll === 1 || $notificationId == '') {
    mysqli_query($conn, "UPDATE customer_notification_tab SET is_read = 1 WHERE customer_id = '$safeCustomerId'");
} else {
    $safeNotifId = mysqli_real_escape_string($conn, $notificationId);
    mysqli_query($conn, "UPDATE customer_notification_tab SET is_read = 1 WHERE customer_id = '$safeCustomerId' AND notification_id = '$safeNotifId'");
}

$response = [
    'success' => true,
    'message' => 'NOTIFICATIONS MARKED AS READ'
];

end:
echo json_encode($response);
?>
