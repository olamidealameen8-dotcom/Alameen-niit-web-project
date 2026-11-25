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

$orderId = isset($_POST['orderId']) ? trim($_POST['orderId']) : '';
$customerId = isset($_POST['customerId']) ? trim($_POST['customerId']) : '';

if ($orderId == '') {
    $response = [
        'success' => false,
        'message' => 'ORDER ID IS REQUIRED'
    ];
    goto end;
}

$safeOrderId = mysqli_real_escape_string($conn, $orderId);
$customerFilter = "";
if ($customerId != '') {
    $safeCustomerId = mysqli_real_escape_string($conn, $customerId);
    $customerFilter = " AND customer_id = '$safeCustomerId'";
}

$checkOrderQuery = mysqli_query($conn, "SELECT * FROM order_tab WHERE order_id = '$safeOrderId' $customerFilter") or die(mysqli_error($conn));
if (mysqli_num_rows($checkOrderQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'ORDER NOT FOUND'
    ];
    goto end;
}

$orderRow = mysqli_fetch_assoc($checkOrderQuery);
// Check if order is already delivered or processed
if (intval($orderRow['status_id']) == 5 || intval($orderRow['status_id']) == 10) {
    $response = [
        'success' => false,
        'message' => 'ORDER HAS ALREADY BEEN COMPLETED OR DELIVERED AND CANNOT BE CANCELED'
    ];
    goto end;
}

// 12 is CANCELED in status_tab
mysqli_query($conn, "UPDATE order_tab SET status_id = 12, updated_at = NOW() WHERE order_id = '$safeOrderId'") or die(mysqli_error($conn));

$response = [
    'success' => true,
    'message' => 'ORDER CANCELED SUCCESSFULLY',
    'data' => [
        'orderId' => $orderId,
        'statusId' => 12,
        'statusName' => 'Canceled'
    ]
];

end:
echo json_encode($response);
?>
