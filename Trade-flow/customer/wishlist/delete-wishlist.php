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

$wishlistId = isset($_POST['wishlistId']) ? trim($_POST['wishlistId']) : '';
$customerId = isset($_POST['customerId']) ? trim($_POST['customerId']) : '';
$productId = isset($_POST['productId']) ? trim($_POST['productId']) : '';

if ($wishlistId == '' && ($customerId == '' || $productId == '')) {
    $response = [
        'success' => false,
        'message' => 'WISHLIST ID OR (CUSTOMER ID & PRODUCT ID) IS REQUIRED'
    ];
    goto end;
}

$whereClause = "";
if ($wishlistId != '') {
    $safeWishlistId = mysqli_real_escape_string($conn, $wishlistId);
    $whereClause = "wishlist_id = '$safeWishlistId'";
} else {
    $safeCustomerId = mysqli_real_escape_string($conn, $customerId);
    $safeProductId = mysqli_real_escape_string($conn, $productId);
    $whereClause = "customer_id = '$safeCustomerId' AND product_id = '$safeProductId'";
}

$deleteQuery = mysqli_query($conn, "DELETE FROM `wishlist_tab` WHERE $whereClause");

if ($deleteQuery && mysqli_affected_rows($conn) > 0) {
    $response = [
        'success' => true,
        'message' => 'PRODUCT REMOVED FROM WISHLIST SUCCESSFULLY'
    ];
} else {
    $response = [
        'success' => false,
        'message' => 'ITEM NOT FOUND IN WISHLIST OR ALREADY REMOVED'
    ];
}

end:
echo json_encode($response);
?>
