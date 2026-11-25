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
$wishlistId = isset($_POST['wishlistId']) ? trim($_POST['wishlistId']) : '';

if ($customerId == '' && $wishlistId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID OR WISHLIST ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);
$safeProductId = mysqli_real_escape_string($conn, $productId);
$safeWishlistId = mysqli_real_escape_string($conn, $wishlistId);

$tableName = 'customer_wishlist_tab';
$tableCheck = mysqli_query($conn, "SHOW TABLES LIKE 'customer_wishlist_tab'");
if (!$tableCheck || mysqli_num_rows($tableCheck) == 0) {
    $tableName = 'wishlist_tab';
}

if ($productId != '' && $customerId != '') {
    mysqli_query($conn, "DELETE FROM `$tableName` WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");
    @mysqli_query($conn, "DELETE FROM `wishlist_tab` WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");
} elseif ($wishlistId != '') {
    @mysqli_query($conn, "DELETE FROM `wishlist_tab` WHERE wishlist_id = '$safeWishlistId'");
    @mysqli_query($conn, "DELETE FROM `customer_wishlist_tab` WHERE sn = '$safeWishlistId'");
}

$response = [
    'success' => true,
    'message' => 'WISHLIST ITEM REMOVED'
];

end:
echo json_encode($response);
?>
