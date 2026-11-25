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

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

if ($productId == '' && $wishlistId == '') {
    $response = [
        'success' => false,
        'message' => 'PRODUCT ID OR WISHLIST ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);

// If wishlistId provided, resolve productId
if ($productId == '' && $wishlistId != '') {
    $safeWishlistId = mysqli_real_escape_string($conn, $wishlistId);
    $getWishlist = mysqli_query($conn, "SELECT product_id FROM wishlist_tab WHERE wishlist_id = '$safeWishlistId' LIMIT 1");
    if ($getWishlist && mysqli_num_rows($getWishlist) > 0) {
        $wRow = mysqli_fetch_assoc($getWishlist);
        $productId = $wRow['product_id'];
    } else {
        $response = [
            'success' => false,
            'message' => 'WISHLIST ITEM NOT FOUND'
        ];
        goto end;
    }
}

$safeProductId = mysqli_real_escape_string($conn, $productId);

// Fetch product details for pricing and status
$productQuery = mysqli_query($conn, "SELECT * FROM product_tab WHERE product_id = '$safeProductId'");
if (mysqli_num_rows($productQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'PRODUCT NOT FOUND'
    ];
    goto end;
}

$product = mysqli_fetch_assoc($productQuery);
$price = floatval($product['product_price']);
$statusId = intval($product['status_id']) > 0 ? intval($product['status_id']) : 1;

// 1. ADD / UPDATE IN cart_tab
$checkCart = mysqli_query($conn, "SELECT * FROM cart_tab WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId' LIMIT 1");
if (mysqli_num_rows($checkCart) > 0) {
    // If already in cart, increment quantity
    mysqli_query($conn, "UPDATE cart_tab SET quantity = quantity + 1 WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");
} else {
    // Insert new cart row
    $cartId = 'CRT' . date("YmdHis") . rand(10, 99);
    $sessionId = 'SES' . substr($safeCustomerId, -6);
    mysqli_query($conn, "INSERT INTO `cart_tab` 
        (`cart_id`, `product_id`, `quantity`, `customer_id`, `session_id`, `price`, `status_id`, `created_at`) 
        VALUES ('$cartId', '$safeProductId', 1, '$safeCustomerId', '$sessionId', '$price', '$statusId', NOW())") or die(mysqli_error($conn));
}

// 2. REMOVE FROM wishlist_tab
mysqli_query($conn, "DELETE FROM `wishlist_tab` WHERE customer_id = '$safeCustomerId' AND product_id = '$safeProductId'");

$response = [
    'success' => true,
    'message' => 'PRODUCT MOVED TO CART SUCCESSFULLY',
    'data' => [
        'productId' => $product['product_id'],
        'productName' => $product['product_name'],
        'price' => $price
    ]
];

end:
echo json_encode($response);
?>
