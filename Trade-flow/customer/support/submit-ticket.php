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
$orderId = isset($_POST['orderId']) ? trim($_POST['orderId']) : '';
$category = isset($_POST['category']) ? trim($_POST['category']) : 'General Inquiry';
$subject = isset($_POST['subject']) ? trim($_POST['subject']) : '';
$message = isset($_POST['message']) ? trim($_POST['message']) : '';

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

if ($subject == '') {
    $response = [
        'success' => false,
        'message' => 'SUBJECT IS REQUIRED'
    ];
    goto end;
}

if ($message == '') {
    $response = [
        'success' => false,
        'message' => 'MESSAGE IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);
$safeOrderId = !empty($orderId) ? "'" . mysqli_real_escape_string($conn, $orderId) . "'" : "NULL";
$safeCategory = mysqli_real_escape_string($conn, $category);
$safeSubject = mysqli_real_escape_string($conn, $subject);
$safeMessage = mysqli_real_escape_string($conn, $message);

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

$ticketId = 'TCK' . date("YmdHis") . rand(10, 99);
$now = date("Y-m-d H:i:s");

$insert = mysqli_query($conn, "INSERT INTO customer_support_ticket_tab 
    (ticket_id, customer_id, order_id, category, subject, message, status, created_at, updated_at) VALUES 
    ('$ticketId', '$safeCustomerId', $safeOrderId, '$safeCategory', '$safeSubject', '$safeMessage', 'Open', '$now', '$now')");

if ($insert) {
    // TRIGGER: Create Admin Notification for New Support Ticket
    if (file_exists(__DIR__ . '/../../config/admin-notification-helper.php')) {
        require_once __DIR__ . '/../../config/admin-notification-helper.php';
        $custName = "Customer";
        $cQuery = mysqli_query($conn, "SELECT first_name, last_name FROM customer_tab WHERE customer_id = '$safeCustomerId'");
        if ($cQuery && $cRow = mysqli_fetch_assoc($cQuery)) {
            $custName = trim($cRow['first_name'] . ' ' . $cRow['last_name']);
        }
        $ticketTitle = "New Support Ticket #" . $ticketId;
        $ticketMsg = $custName . ': "' . $category . ' - ' . $subject . '"';
        createAdminNotification(
            $conn,
            'support',
            'support',
            $ticketTitle,
            $ticketMsg,
            'info',
            $ticketId,
            '/customers',
            'Review Ticket'
        );
    }

    $response = [
        'success' => true,
        'message' => 'SUPPORT TICKET SUBMITTED SUCCESSFULLY',
        'data' => [
            'ticketId' => $ticketId,
            'status' => 'Open',
            'createdAt' => $now
        ]
    ];
} else {
    $response = [
        'success' => false,
        'message' => 'FAILED TO SUBMIT SUPPORT TICKET: ' . mysqli_error($conn)
    ];
}

end:
echo json_encode($response);
?>
