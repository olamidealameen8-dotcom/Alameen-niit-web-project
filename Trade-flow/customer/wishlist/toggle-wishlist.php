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
$productId = isset($_POST['productId']) ? trim($_POST['productId']) : '';

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

if ($productId == '') {
    $response = [
        'success' => false,
        'message' => 'PRODUCT ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);
$safeProductId = mysqli_real_escape_string($conn, $productId);

// Use customer_wishlist_tab if available, else wishlist_tab
$tableName = 'customer_wishlist_tab';
$tableCheck = mysqli_query($conn, "SHOW TABLES LIKE 'customer_wishlist_tab'");
if (!$tableCheck || mysqli_num_rows($tableCheck) == 0) {
    $tableName = 'wishlist_tab';
}

$check = mysqli_query($conn, "SELECT * FROM `$tableName` WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");

if ($check && mysqli_num_rows($check) > 0) {
    // Already in wishlist -> remove it (toggle off)
    mysqli_query($conn, "DELETE FROM `$tableName` WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");
    // Also clean from wishlist_tab if both exist
    @mysqli_query($conn, "DELETE FROM `wishlist_tab` WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");

    $response = [
        'success' => true,
        'message' => 'WISHLIST UPDATED',
        'action' => 'removed'
    ];
} else {
    // Not in wishlist -> add it (toggle on)
    if ($tableName === 'customer_wishlist_tab') {
        mysqli_query($conn, "INSERT INTO `customer_wishlist_tab` (`customer_id`, `product_id`, `created_at`) VALUES ('$safeCustomerId', '$safeProductId', NOW())") or die(mysqli_error($conn));
    } else {
        $wishlistId = 'WSH' . date("YmdHis") . rand(10, 99);
        mysqli_query($conn, "INSERT INTO `wishlist_tab` (`wishlist_id`, `customer_id`, `product_id`, `created_at`) VALUES ('$wishlistId', '$safeCustomerId', '$safeProductId', NOW())") or die(mysqli_error($conn));
    }

    $response = [
        'success' => true,
        'message' => 'WISHLIST UPDATED',
        'action' => 'added'
    ];
}

end:
echo json_encode($response);
?>
