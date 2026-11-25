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

// 1. Verify customer exists
$checkCustomer = mysqli_query($conn, "SELECT * FROM customer_tab WHERE customer_id = '$safeCustomerId'");
if (mysqli_num_rows($checkCustomer) == 0) {
    $response = [
        'success' => false,
        'message' => 'INVALID CUSTOMER ID'
    ];
    goto end;
}

// 2. Verify product exists
$checkProduct = mysqli_query($conn, "SELECT * FROM product_tab WHERE product_id = '$safeProductId'");
if (mysqli_num_rows($checkProduct) == 0) {
    $response = [
        'success' => false,
        'message' => 'INVALID PRODUCT ID'
    ];
    goto end;
}

// 3. Check if already in wishlist
$checkWishlist = mysqli_query($conn, "SELECT * FROM wishlist_tab WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");
if (mysqli_num_rows($checkWishlist) > 0) {
    $row = mysqli_fetch_assoc($checkWishlist);
    $response = [
        'success' => true,
        'message' => 'PRODUCT IS ALREADY IN WISHLIST',
        'isSaved' => true,
        'data' => [
            'wishlistId' => $row['wishlist_id'],
            'productId' => $row['product_id']
        ]
    ];
    goto end;
}

// 4. Insert into wishlist_tab
$wishlistId = 'WSH' . date("YmdHis") . rand(10, 99);
$insertQuery = mysqli_query($conn, "INSERT INTO `wishlist_tab` 
    (`wishlist_id`, `customer_id`, `product_id`, `created_at`) 
    VALUES ('$wishlistId', '$safeCustomerId', '$safeProductId', NOW())");

if ($insertQuery) {
    $response = [
        'success' => true,
        'message' => 'PRODUCT SAVED TO WISHLIST',
        'isSaved' => true,
        'data' => [
            'wishlistId' => $wishlistId,
            'customerId' => $safeCustomerId,
            'productId' => $safeProductId
        ]
    ];
} else {
    $response = [
        'success' => false,
        'message' => 'FAILED TO SAVE PRODUCT TO WISHLIST: ' . mysqli_error($conn)
    ];
}

end:
echo json_encode($response);
?>
