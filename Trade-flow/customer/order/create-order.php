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

// DECLARATION OF INPUT VARIABLES
$customerId = isset($_POST['customerId']) ? trim($_POST['customerId']) : '';
$paymentMethodId = isset($_POST['paymentMethodId']) ? trim($_POST['paymentMethodId']) : '3'; // Default: Cash on Delivery
$deliveryAddress = isset($_POST['deliveryAddress']) ? trim($_POST['deliveryAddress']) : (isset($_POST['address']) ? trim($_POST['address']) : '');
$deliveryPhone = isset($_POST['deliveryPhone']) ? trim($_POST['deliveryPhone']) : (isset($_POST['phoneNumber']) ? trim($_POST['phoneNumber']) : '');
$productId = isset($_POST['productId']) ? trim($_POST['productId']) : '';
$quantity = isset($_POST['quantity']) ? intval($_POST['quantity']) : 1;

// 1. VALIDATE CUSTOMER
if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => "CUSTOMER ID IS REQUIRED, Kindly provide your customer ID to place order"
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);
$checkCustomerQuery = mysqli_query($conn, "SELECT * FROM customer_tab WHERE customer_id = '$safeCustomerId'") or die(mysqli_error($conn));
if (mysqli_num_rows($checkCustomerQuery) == 0) {
    $response = [
        'success' => false,
        'message' => "INVALID CUSTOMER ID! Selected customer ID does not exist in customer_tab"
    ];
    goto end;
}

$customerData = mysqli_fetch_assoc($checkCustomerQuery);
$fullName = trim($customerData['first_name'] . ' ' . $customerData['last_name']);

// Use customer defaults if not provided in request
if ($deliveryAddress == '') {
    $deliveryAddress = $customerData['address'];
}
if ($deliveryPhone == '') {
    $deliveryPhone = $customerData['phone_number'];
}

// 2. VALIDATE PAYMENT METHOD
$safePaymentMethodId = intval($paymentMethodId);
if ($safePaymentMethodId <= 0) {
    $safePaymentMethodId = 3; // Default to Cash / Cash on Delivery
}

$paymentCheck = mysqli_query($conn, "SELECT * FROM payment_method_tab WHERE payment_method_id = '$safePaymentMethodId'");
$paymentMethodName = "Cash on Delivery";
if ($paymentCheck && mysqli_num_rows($paymentCheck) > 0) {
    $pmRow = mysqli_fetch_assoc($paymentCheck);
    $paymentMethodName = $pmRow['payment_method_name'];
}

$orderId = 'ORD' . date("YmdHis") . rand(10, 99);
$orderItems = [];
$totalPrice = 0;

// 3. CHECK ORDER MODE (DIRECT "BUY NOW" VS CART CHECKOUT)
if ($productId != '') {
    // === MODE A: DIRECT SINGLE PRODUCT CHECKOUT ===
    $safeProductId = mysqli_real_escape_string($conn, $productId);
    $checkProduct = mysqli_query($conn, "SELECT * FROM product_tab WHERE product_id = '$safeProductId'");
    if (mysqli_num_rows($checkProduct) == 0) {
        $response = [
            'success' => false,
            'message' => "INVALID PRODUCT ID! Product not found"
        ];
        goto end;
    }

    $productRow = mysqli_fetch_assoc($checkProduct);
    $itemPrice = floatval($productRow['product_price']);
    $itemQty = ($quantity > 0) ? $quantity : 1;
    $totalPrice = $itemPrice * $itemQty;

    // Insert order (status_id = 3 for PENDING)
    mysqli_query($conn, "INSERT INTO `order_tab` 
        (`order_id`, `customer_id`, `product_id`, `status_id`, `created_at`, `updated_at`) 
        VALUES ('$orderId', '$safeCustomerId', '$safeProductId', 3, NOW(), NOW())") or die(mysqli_error($conn));

    $orderItems[] = [
        'productId' => $productRow['product_id'],
        'productName' => $productRow['product_name'],
        'productPrice' => $itemPrice,
        'quantity' => $itemQty,
        'imageUrl' => isset($productRow['image_url']) ? $productRow['image_url'] : ''
    ];

} else {
    // === MODE B: CART CHECKOUT (STANDARD) ===
    $cartQuery = mysqli_query($conn, "SELECT cart_tab.*, product_tab.product_name, product_tab.product_price, product_tab.image_url 
        FROM cart_tab 
        JOIN product_tab ON cart_tab.product_id = product_tab.product_id 
        WHERE cart_tab.customer_id = '$safeCustomerId'") or die(mysqli_error($conn));

    if (mysqli_num_rows($cartQuery) == 0) {
        $response = [
            'success' => false,
            'message' => "YOUR CART IS EMPTY! Kindly add items to your cart before proceeding to checkout"
        ];
        goto end;
    }

    // Insert each cart item into order_tab
    while ($cartItem = mysqli_fetch_assoc($cartQuery)) {
        $prodId = mysqli_real_escape_string($conn, $cartItem['product_id']);
        $itemPrice = floatval($cartItem['product_price']);
        $itemQty = intval($cartItem['quantity']) > 0 ? intval($cartItem['quantity']) : 1;
        $totalPrice += ($itemPrice * $itemQty);

        mysqli_query($conn, "INSERT INTO `order_tab` 
            (`order_id`, `customer_id`, `product_id`, `status_id`, `created_at`, `updated_at`) 
            VALUES ('$orderId', '$safeCustomerId', '$prodId', 3, NOW(), NOW())") or die(mysqli_error($conn));

        $orderItems[] = [
            'productId' => $cartItem['product_id'],
            'productName' => $cartItem['product_name'],
            'productPrice' => $itemPrice,
            'quantity' => $itemQty,
            'imageUrl' => isset($cartItem['image_url']) ? $cartItem['image_url'] : ''
        ];
    }

    // Clear cart items for this customer now that order is placed
    mysqli_query($conn, "DELETE FROM cart_tab WHERE customer_id = '$safeCustomerId'") or die(mysqli_error($conn));
}

// 4. RECORD TRANSACTION IN transaction_tab
$transactionId = 'TXN' . date("YmdHis") . rand(10, 99);
$safeTotalPrice = floatval($totalPrice);

mysqli_query($conn, "INSERT INTO `transaction_tab` 
    (`transactions_id`, `customer_id`, `price`, `payment_method_id`, `status_id`, `created_at`, `updated_at`) 
    VALUES ('$transactionId', '$safeCustomerId', '$safeTotalPrice', '$safePaymentMethodId', 3, NOW(), NOW())") or die(mysqli_error($conn));

// TRIGGER: Create Admin Notification for New Order
if (file_exists(__DIR__ . '/../../config/admin-notification-helper.php')) {
    require_once __DIR__ . '/../../config/admin-notification-helper.php';
    $notifTitle = "New Order #" . $orderId;
    $notifMsg = $fullName . " placed an order for ₦" . number_format($safeTotalPrice, 2) . " via " . $paymentMethodName . ".";
    createAdminNotification($conn, 'order', 'orders', $notifTitle, $notifMsg, 'success', $orderId, '/orders?search=' . $orderId, 'View Order');
}

// 5. SUCCESS RESPONSE
$response = [
    'success' => true,
    'message' => "ORDER PLACED SUCCESSFULLY",
    'data' => [
        'orderId' => $orderId,
        'transactionId' => $transactionId,
        'customerId' => $customerData['customer_id'],
        'customerName' => $fullName,
        'deliveryAddress' => $deliveryAddress,
        'deliveryPhone' => $deliveryPhone,
        'paymentMethodId' => $safePaymentMethodId,
        'paymentMethodName' => $paymentMethodName,
        'totalAmount' => $safeTotalPrice,
        'itemCount' => count($orderItems),
        'statusId' => 3,
        'statusName' => 'PENDING',
        'items' => $orderItems,
        'createdAt' => date("Y-m-d H:i:s")
    ]
];

end:
echo json_encode($response);
?>
