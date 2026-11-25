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

// Accept orderId, orderReference, trackingNumber, or search keyword from POST or GET
$searchKey = '';
if (isset($_POST['orderId'])) $searchKey = trim($_POST['orderId']);
elseif (isset($_GET['orderId'])) $searchKey = trim($_GET['orderId']);
elseif (isset($_POST['orderReference'])) $searchKey = trim($_POST['orderReference']);
elseif (isset($_GET['orderReference'])) $searchKey = trim($_GET['orderReference']);
elseif (isset($_POST['trackingNumber'])) $searchKey = trim($_POST['trackingNumber']);
elseif (isset($_GET['trackingNumber'])) $searchKey = trim($_GET['trackingNumber']);
elseif (isset($_POST['search'])) $searchKey = trim($_POST['search']);
elseif (isset($_GET['search'])) $searchKey = trim($_GET['search']);

$customerIdFilter = isset($_POST['customerId']) ? trim($_POST['customerId']) : (isset($_GET['customerId']) ? trim($_GET['customerId']) : '');

if ($searchKey == '') {
    $response = [
        'success' => false,
        'message' => 'ORDER REFERENCE OR TRACKING NUMBER IS REQUIRED'
    ];
    goto end;
}

$safeKey = mysqli_real_escape_string($conn, $searchKey);
$extraCustomerFilter = '';
if ($customerIdFilter != '') {
    $safeCust = mysqli_real_escape_string($conn, $customerIdFilter);
    $extraCustomerFilter = " AND order_tab.customer_id = '$safeCust'";
}

// 1. QUERY THE ORDER
$orderQuery = mysqli_query($conn, "SELECT 
        order_tab.*, 
        product_tab.product_name, 
        product_tab.product_price, 
        product_tab.image_url AS product_image,
        product_tab.description AS product_description,
        status_tab.status_name,
        customer_tab.customer_id,
        customer_tab.first_name, 
        customer_tab.last_name, 
        customer_tab.phone_number, 
        customer_tab.email_address, 
        customer_tab.address
    FROM order_tab
    LEFT JOIN product_tab ON order_tab.product_id = product_tab.product_id
    LEFT JOIN status_tab ON order_tab.status_id = status_tab.status_id
    LEFT JOIN customer_tab ON order_tab.customer_id = customer_tab.customer_id
    WHERE (order_tab.order_id = '$safeKey' 
       OR order_tab.customer_id = '$safeKey'
       OR CONCAT('TF-TRK-', SUBSTRING(ABS(CRC32(order_tab.order_id)), 1, 7)) = '$safeKey')
       $extraCustomerFilter
    ORDER BY order_tab.created_at DESC") or die(mysqli_error($conn));

if (mysqli_num_rows($orderQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'NO ORDER FOUND WITH REFERENCE: ' . $searchKey
    ];
    goto end;
}

// 2. PARSE ORDER ITEMS & CUSTOMER INFO
$items = [];
$totalAmount = 0;
$orderId = '';
$customerId = '';
$customerName = '';
$deliveryAddress = '';
$phoneNumber = '';
$statusId = 3;
$statusName = 'Pending';
$createdAt = null;

while ($row = mysqli_fetch_assoc($orderQuery)) {
    if ($orderId == '') {
        $orderId = $row['order_id'];
        $customerId = $row['customer_id'];
        $customerName = trim($row['first_name'] . ' ' . $row['last_name']);
        $deliveryAddress = $row['address'];
        $phoneNumber = $row['phone_number'];
        $statusId = intval($row['status_id']);
        $statusName = $row['status_name'];
        $createdAt = strtotime($row['created_at']);
    }

    $price = floatval($row['product_price']);
    $totalAmount += $price;

    $items[] = [
        'productId' => $row['product_id'],
        'productName' => $row['product_name'],
        'quantity' => 1,
        'price' => $price,
        'image' => $row['product_image'],
        'imageUrl' => $row['product_image'],
        'productImage' => $row['product_image'],
        'description' => $row['product_description']
    ];
}

if (!$createdAt) {
    $createdAt = time();
}

// 3. FETCH PAYMENT INFO FROM transaction_tab
$paymentMethodName = "Moniepoint Bank Transfer";
$txnQuery = mysqli_query($conn, "SELECT transaction_tab.*, payment_method_tab.payment_method_name 
    FROM transaction_tab 
    LEFT JOIN payment_method_tab ON transaction_tab.payment_method_id = payment_method_tab.payment_method_id 
    WHERE transaction_tab.customer_id = '$customerId' 
    ORDER BY transaction_tab.created_at DESC LIMIT 1");
if ($txnQuery && mysqli_num_rows($txnQuery) > 0) {
    $txnRow = mysqli_fetch_assoc($txnQuery);
    if (!empty($txnRow['payment_method_name'])) {
        $paymentMethodName = $txnRow['payment_method_name'];
    }
}

// 4. GENERATE DETERMINISTIC TRACKING NUMBER (e.g. TF-TRK-8829104)
$numericHash = substr(abs(crc32($orderId)), 0, 7);
if (strlen($numericHash) < 7) {
    $numericHash = str_pad($numericHash, 7, '8', STR_PAD_RIGHT);
}
$trackingNumber = 'TF-TRK-' . $numericHash;

// 5. DETERMINE CURRENT STATUS
$isCanceled = ($statusId == 12);
$currentStep = 4;
$displayStatus = "In Transit";

if ($isCanceled) {
    $currentStep = 0;
    $displayStatus = "Canceled";
} elseif ($statusId == 3) {
    $currentStep = 1;
    $displayStatus = "Order Placed";
} elseif ($statusId == 8) {
    $currentStep = 2;
    $displayStatus = "Payment Verified";
} elseif ($statusId == 4) {
    $currentStep = 3;
    $displayStatus = "Processed & Packed";
} elseif ($statusId == 5 || $statusId == 10) {
    $currentStep = 6;
    $displayStatus = "Delivered";
} else {
    $currentStep = 4;
    $displayStatus = "In Transit";
}

// 6. TIMESTAMPS
$timePlaced = $createdAt;
$timePaid = $timePlaced + (60 * 1);
$timePacked = $timePlaced + (60 * 60 * 4);
$timeInTransit = $timePlaced + (60 * 60 * 22);
$timeOutForDelivery = $timePlaced + (60 * 60 * 70);
$timeDelivered = $timePlaced + (60 * 60 * 96);

$estimatedDeliveryDate = date("Y-m-d", $timeDelivered);
$estimatedDeliveryFormatted = date("l, M j, Y", $timeDelivered);

// 7. BUILD 6 MILESTONES (SUPPORTING BOTH SPEC SCHEMA AND EXPANDED SCHEMA)
$milestones = [
    [
        'step' => 1,
        'title' => 'Order Placed & Confirmed',
        'time' => date("Y-m-d h:i A", $timePlaced),
        'timestamp' => date("D, M j • h:i A", $timePlaced),
        'completed' => ($currentStep >= 1 && !$isCanceled),
        'isCompleted' => ($currentStep >= 1 && !$isCanceled),
        'isCurrent' => ($currentStep == 1 && !$isCanceled),
        'description' => 'Your order was received and logged into our inventory system.'
    ],
    [
        'step' => 2,
        'title' => 'Payment Verified',
        'time' => date("Y-m-d h:i A", $timePaid),
        'timestamp' => date("D, M j • h:i A", $timePaid),
        'completed' => ($currentStep >= 2 && !$isCanceled),
        'isCompleted' => ($currentStep >= 2 && !$isCanceled),
        'isCurrent' => ($currentStep == 2 && !$isCanceled),
        'description' => 'Payment verified via ' . $paymentMethodName . '.'
    ],
    [
        'step' => 3,
        'title' => 'Processed & Packed',
        'time' => date("Y-m-d h:i A", $timePacked),
        'timestamp' => date("D, M j • h:i A", $timePacked),
        'completed' => ($currentStep >= 3 && !$isCanceled),
        'isCompleted' => ($currentStep >= 3 && !$isCanceled),
        'isCurrent' => ($currentStep == 3 && !$isCanceled),
        'description' => 'Quality inspection passed. Package sealed at TradeFlow Central Hub.'
    ],
    [
        'step' => 4,
        'title' => 'In Transit / Dispatched',
        'time' => ($currentStep >= 4) ? date("Y-m-d h:i A", $timeInTransit) : 'Expected ' . date("M j", $timeInTransit),
        'timestamp' => ($currentStep >= 4) ? date("D, M j • h:i A", $timeInTransit) : 'Expected ' . date("D, M j", $timeInTransit),
        'completed' => ($currentStep >= 4 && !$isCanceled),
        'isCompleted' => ($currentStep >= 4 && !$isCanceled),
        'isCurrent' => ($currentStep == 4 && !$isCanceled),
        'description' => 'Package handed over to TradeFlow Express courier for interstate transit.'
    ],
    [
        'step' => 5,
        'title' => 'Out for Delivery',
        'time' => ($currentStep >= 5) ? date("Y-m-d h:i A", $timeOutForDelivery) : 'Expected ' . date("M j", $timeOutForDelivery),
        'timestamp' => ($currentStep >= 5) ? date("D, M j • h:i A", $timeOutForDelivery) : 'Expected ' . date("D, M j", $timeOutForDelivery),
        'completed' => ($currentStep >= 5 && !$isCanceled),
        'isCompleted' => ($currentStep >= 5 && !$isCanceled),
        'isCurrent' => ($currentStep == 5 && !$isCanceled),
        'description' => 'Courier will arrive at your destination address with your package.'
    ],
    [
        'step' => 6,
        'title' => 'Delivered & Signed',
        'time' => ($currentStep >= 6) ? date("Y-m-d h:i A", $timeDelivered) : 'Expected ' . date("M j", $timeDelivered),
        'timestamp' => ($currentStep >= 6) ? date("D, M j • h:i A", $timeDelivered) : 'Expected ' . date("D, M j", $timeDelivered),
        'completed' => ($currentStep >= 6 && !$isCanceled),
        'isCompleted' => ($currentStep >= 6 && !$isCanceled),
        'isCurrent' => ($currentStep == 6 && !$isCanceled),
        'description' => 'Package handed over to recipient and delivery confirmed.'
    ]
];

// 8. FINAL JSON RESPONSE (MATCHING SPEC EXACTLY)
$response = [
    'success' => true,
    'message' => 'ORDER TRACKING RETRIEVED',
    'data' => [
        'orderId' => $orderId,
        'orderReference' => $orderId,
        'status' => $displayStatus,
        'statusId' => $statusId,
        'carrier' => 'TradeFlow Express Logistics',
        'trackingNumber' => $trackingNumber,
        'estimatedDelivery' => $estimatedDeliveryDate,
        'estimatedDeliveryFormatted' => $estimatedDeliveryFormatted,
        'shippingAddress' => $deliveryAddress,
        'deliveryAddress' => $deliveryAddress,
        'recipientName' => $customerName,
        'recipientPhone' => $phoneNumber,
        'currentStatus' => $displayStatus,
        'statusBadge' => strtolower(str_replace(' ', '-', $displayStatus)),
        'currentStep' => $currentStep,
        'totalSteps' => 6,
        'isCanceled' => $isCanceled,
        'items' => $items,
        'milestones' => $milestones,
        'customer' => [
            'customerId' => $customerId,
            'name' => $customerName,
            'deliveryAddress' => $deliveryAddress,
            'phoneNumber' => $phoneNumber
        ],
        'payment' => [
            'method' => $paymentMethodName,
            'totalAmount' => $totalAmount
        ]
    ]
];

end:
echo json_encode($response);
?>
