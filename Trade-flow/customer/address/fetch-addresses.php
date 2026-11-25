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
mysqli_query($conn, "CREATE TABLE IF NOT EXISTS customer_address_tab (
    sn INT AUTO_INCREMENT PRIMARY KEY,
    address_id VARCHAR(50) NOT NULL UNIQUE,
    customer_id VARCHAR(50) NOT NULL,
    label VARCHAR(50) DEFAULT 'Home',
    recipient_name VARCHAR(100) NOT NULL,
    phone_number VARCHAR(30) NOT NULL,
    street_address TEXT NOT NULL,
    city VARCHAR(60) NOT NULL,
    state VARCHAR(60) NOT NULL,
    is_default TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cust_addr (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$query = mysqli_query($conn, "SELECT * FROM customer_address_tab WHERE customer_id = '$safeCustomerId' ORDER BY is_default DESC, created_at DESC");

// If no saved addresses exist yet, create default address from customer_tab
if (mysqli_num_rows($query) == 0) {
    $custQuery = mysqli_query($conn, "SELECT * FROM customer_tab WHERE customer_id = '$safeCustomerId' LIMIT 1");
    if ($custQuery && mysqli_num_rows($custQuery) > 0) {
        $cRow = mysqli_fetch_assoc($custQuery);
        $addrId = 'ADDR' . date("YmdHis") . '01';
        $recName = trim($cRow['first_name'] . ' ' . $cRow['last_name']);
        $pPhone = $cRow['phone_number'];
        $fullAddr = !empty($cRow['address']) ? $cRow['address'] : 'Abeokuta, Ogun State, Nigeria';
        
        $safeRecName = mysqli_real_escape_string($conn, $recName);
        $safePPhone = mysqli_real_escape_string($conn, $pPhone);
        $safeFullAddr = mysqli_real_escape_string($conn, $fullAddr);

        mysqli_query($conn, "INSERT INTO customer_address_tab 
            (address_id, customer_id, label, recipient_name, phone_number, street_address, city, state, is_default, created_at) VALUES 
            ('$addrId', '$safeCustomerId', 'Home', '$safeRecName', '$safePPhone', '$safeFullAddr', 'Abeokuta', 'Ogun State', 1, NOW())");

        $query = mysqli_query($conn, "SELECT * FROM customer_address_tab WHERE customer_id = '$safeCustomerId' ORDER BY is_default DESC");
    }
}

$addresses = [];
while ($row = mysqli_fetch_assoc($query)) {
    $addresses[] = [
        'addressId' => $row['address_id'],
        'label' => $row['label'],
        'recipientName' => $row['recipient_name'],
        'phoneNumber' => $row['phone_number'],
        'streetAddress' => $row['street_address'],
        'city' => $row['city'],
        'state' => $row['state'],
        'isDefault' => (intval($row['is_default']) === 1)
    ];
}

$response = [
    'success' => true,
    'message' => 'ADDRESSES RETRIEVED',
    'count' => count($addresses),
    'data' => $addresses
];

end:
echo json_encode($response);
?>
