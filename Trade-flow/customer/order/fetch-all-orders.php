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
        'message' => 'CUSTOMER ID IS REQUIRED, Kindly provide your customer ID to view orders'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);

$fetchAllOrdersQuery = mysqli_query($conn, "SELECT 
        order_tab.*, 
        product_tab.product_name, 
        product_tab.product_price, 
        product_tab.image_url AS product_image,
        product_tab.description AS product_description,
        status_tab.status_name,
        customer_tab.first_name, 
        customer_tab.last_name, 
        customer_tab.phone_number, 
        customer_tab.email_address, 
        customer_tab.address
    FROM order_tab
    LEFT JOIN product_tab ON order_tab.product_id = product_tab.product_id
    LEFT JOIN status_tab ON order_tab.status_id = status_tab.status_id
    LEFT JOIN customer_tab ON order_tab.customer_id = customer_tab.customer_id
    WHERE order_tab.customer_id = '$safeCustomerId'
    ORDER BY order_tab.created_at DESC") or die(mysqli_error($conn));

if (mysqli_num_rows($fetchAllOrdersQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'NO ORDERS FOUND FOR THIS CUSTOMER'
    ];
    goto end;
}

$rawData = mysqli_fetch_all($fetchAllOrdersQuery, MYSQLI_ASSOC);

// Format with camelCase aliases for clean React frontend mapping
$formattedOrders = [];
foreach ($rawData as $row) {
    $formattedOrders[] = [
        'orderId' => $row['order_id'],
        'customerId' => $row['customer_id'],
        'customerName' => trim($row['first_name'] . ' ' . $row['last_name']),
        'emailAddress' => $row['email_address'],
        'phoneNumber' => $row['phone_number'],
        'address' => $row['address'],
        'productId' => $row['product_id'],
        'productName' => $row['product_name'],
        'productPrice' => floatval($row['product_price']),
        'productImage' => $row['product_image'],
        'imageUrl' => $row['product_image'],
        'statusId' => intval($row['status_id']),
        'statusName' => $row['status_name'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at']
    ];
}

$response = [
    'success' => true,
    'message' => "ORDERS FETCHED SUCCESSFULLY",
    'count' => count($formattedOrders),
    'data' => $formattedOrders
];

end:
echo json_encode($response);
?>
