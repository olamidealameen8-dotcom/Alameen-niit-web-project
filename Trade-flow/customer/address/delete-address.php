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
$addressId = isset($_POST['addressId']) ? trim($_POST['addressId']) : '';

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

if ($addressId == '') {
    $response = [
        'success' => false,
        'message' => 'ADDRESS ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);
$safeAddressId = mysqli_real_escape_string($conn, $addressId);

$delete = mysqli_query($conn, "DELETE FROM customer_address_tab WHERE address_id = '$safeAddressId' AND customer_id = '$safeCustomerId'");

if ($delete && mysqli_affected_rows($conn) > 0) {
    $response = [
        'success' => true,
        'message' => 'ADDRESS DELETED SUCCESSFULLY'
    ];
} else {
    $response = [
        'success' => false,
        'message' => 'ADDRESS NOT FOUND OR ALREADY DELETED'
    ];
}

end:
echo json_encode($response);
?>
