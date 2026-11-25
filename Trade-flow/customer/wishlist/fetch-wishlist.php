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

// Check if customer_wishlist_tab exists, else fallback to wishlist_tab
$tableName = 'customer_wishlist_tab';
$tableCheck = mysqli_query($conn, "SHOW TABLES LIKE 'customer_wishlist_tab'");
if (!$tableCheck || mysqli_num_rows($tableCheck) == 0) {
    $tableName = 'wishlist_tab';
}

$query = mysqli_query($conn, "SELECT 
        w.product_id,
        w.created_at AS added_at,
        p.product_name,
        p.product_price,
        p.image_url,
        p.quantity AS stock_quantity,
        c.categories_name AS category_name
    FROM `$tableName` w
    LEFT JOIN product_tab p ON w.product_id = p.product_id
    LEFT JOIN categories_tab c ON p.categories_id = c.categories_id
    WHERE w.customer_id = '$safeCustomerId'
    ORDER BY w.created_at DESC") or die(mysqli_error($conn));

$items = [];
while ($row = mysqli_fetch_assoc($query)) {
    $price = floatval($row['product_price']);
    $inStock = (intval($row['stock_quantity']) > 0 || $row['stock_quantity'] === null || $row['stock_quantity'] === '');

    $items[] = [
        'productId' => $row['product_id'],
        'productName' => $row['product_name'],
        'categoryName' => !empty($row['category_name']) ? $row['category_name'] : 'General',
        'price' => $price,
        'productPrice' => $price,
        'originalPrice' => round($price * 1.15),
        'imageUrl' => $row['image_url'],
        'productImage' => $row['image_url'],
        'inStock' => $inStock,
        'addedAt' => $row['added_at']
    ];
}

$response = [
    'success' => true,
    'message' => 'WISHLIST FETCHED',
    'count' => count($items),
    'data' => $items
];

end:
echo json_encode($response);
?>
