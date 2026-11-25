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

// Ensure table exists
mysqli_query($conn, "CREATE TABLE IF NOT EXISTS customer_support_ticket_tab (
    sn INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id VARCHAR(50) NOT NULL UNIQUE,
    customer_id VARCHAR(50) NOT NULL,
    order_id VARCHAR(50) DEFAULT NULL,
    category VARCHAR(60) NOT NULL,
    subject VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    status VARCHAR(30) DEFAULT 'Open',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cust_ticket (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$query = mysqli_query($conn, "SELECT * FROM customer_support_ticket_tab WHERE customer_id = '$safeCustomerId' ORDER BY created_at DESC");

$tickets = [];
while ($row = mysqli_fetch_assoc($query)) {
    $tickets[] = [
        'ticketId' => $row['ticket_id'],
        'orderId' => $row['order_id'],
        'category' => $row['category'],
        'subject' => $row['subject'],
        'message' => $row['message'],
        'status' => $row['status'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at']
    ];
}

$response = [
    'success' => true,
    'message' => 'SUPPORT TICKETS RETRIEVED',
    'count' => count($tickets),
    'data' => $tickets
];

end:
echo json_encode($response);
?>
