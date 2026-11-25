<?php require_once __DIR__ . '/../../config/connection.php'; ?>

<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$customerId = isset($_POST['customerId']) ? trim($_POST['customerId']) : (isset($_GET['customerId']) ? trim($_GET['customerId']) : '');

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);

// Query wishlist items joined with product_tab and categories_tab
$wishlistQuery = mysqli_query($conn, "SELECT 
        wishlist_tab.wishlist_id,
        wishlist_tab.customer_id,
        wishlist_tab.product_id,
        wishlist_tab.created_at AS saved_at,
        product_tab.product_name,
        product_tab.product_price,
        product_tab.description,
        product_tab.image_url AS product_image,
        categories_tab.categories_name AS category_name
    FROM wishlist_tab
    LEFT JOIN product_tab ON wishlist_tab.product_id = product_tab.product_id
    LEFT JOIN categories_tab ON product_tab.categories_id = categories_tab.categories_id
    WHERE wishlist_tab.customer_id = '$safeCustomerId'
    ORDER BY wishlist_tab.created_at DESC") or die(mysqli_error($conn));

if (mysqli_num_rows($wishlistQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'NO WISHLIST ITEMS FOUND',
        'count' => 0,
        'data' => []
    ];
    goto end;
}

$items = [];
while ($row = mysqli_fetch_assoc($wishlistQuery)) {
    $price = floatval($row['product_price']);
    // Calculate realistic original price (e.g. ~15% discount for UI display)
    $originalPrice = round($price * 1.15);

    $items[] = [
        'wishlistId' => $row['wishlist_id'],
        'productId' => $row['product_id'],
        'productName' => $row['product_name'],
        'categoryName' => !empty($row['category_name']) ? strtoupper($row['category_name']) : 'GENERAL',
        'productPrice' => $price,
        'originalPrice' => $originalPrice,
        'rating' => 5.0,
        'imageUrl' => $row['product_image'],
        'productImage' => $row['product_image'],
        'description' => $row['description'],
        'savedAt' => $row['saved_at']
    ];
}

$response = [
    'success' => true,
    'message' => 'WISHLIST ITEMS FETCHED SUCCESSFULLY',
    'count' => count($items),
    'data' => $items
];

end:
echo json_encode($response);
?>
