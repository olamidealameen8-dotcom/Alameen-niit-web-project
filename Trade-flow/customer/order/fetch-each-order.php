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

$orderId = isset($_POST['orderId']) ? trim($_POST['orderId']) : (isset($_GET['orderId']) ? trim($_GET['orderId']) : '');

if ($orderId == '') {
    $response = [
        'success' => false,
        'message' => 'ORDER ID IS REQUIRED'
    ];
    goto end;
}

$safeOrderId = mysqli_real_escape_string($conn, $orderId);

$checkOrderQuery = mysqli_query($conn, "SELECT 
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
    WHERE order_tab.order_id = '$safeOrderId'") or die(mysqli_error($conn));

if (mysqli_num_rows($checkOrderQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'ORDER NOT FOUND'
    ];
    goto end;
}

$items = [];
$totalAmount = 0;
$customerInfo = [];
$orderStatus = '';
$statusId = 3;
$createdAt = '';

while ($row = mysqli_fetch_assoc($checkOrderQuery)) {
    if (empty($customerInfo)) {
        $customerInfo = [
            'customerId' => $row['customer_id'],
            'customerName' => trim($row['first_name'] . ' ' . $row['last_name']),
            'emailAddress' => $row['email_address'],
            'phoneNumber' => $row['phone_number'],
            'address' => $row['address']
        ];
        $orderStatus = $row['status_name'];
        $statusId = intval($row['status_id']);
        $createdAt = $row['created_at'];
    }

    $price = floatval($row['product_price']);
    $totalAmount += $price;

    $items[] = [
        'productId' => $row['product_id'],
        'productName' => $row['product_name'],
        'productPrice' => $price,
        'imageUrl' => $row['product_image'],
        'productImage' => $row['product_image'],
        'description' => $row['product_description']
    ];
}

$response = [
    'success' => true,
    'message' => "ORDER FETCHED SUCCESSFULLY",
    'data' => [
        'orderId' => $orderId,
        'customer' => $customerInfo,
        'statusId' => $statusId,
        'statusName' => $orderStatus,
        'totalAmount' => $totalAmount,
        'itemCount' => count($items),
        'items' => $items,
        'createdAt' => $createdAt
    ]
];

end:
echo json_encode($response);
?>
