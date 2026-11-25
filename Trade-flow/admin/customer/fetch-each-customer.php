<?php require_once __DIR__ . '/../../config/connection.php'; ?>

<?php

$customerId = isset($_POST['customerId']) ? trim($_POST['customerId']) : '';

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);

$checkCustomerQuery = mysqli_query($conn, "SELECT customer_tab.*, title_tab.title_name, role_tab.role_name, status_tab.status_name 
    FROM customer_tab 
    LEFT JOIN title_tab ON customer_tab.title_id = title_tab.title_id 
    LEFT JOIN role_tab ON customer_tab.role_id = role_tab.role_id 
    LEFT JOIN status_tab ON customer_tab.status_id = status_tab.status_id 
    WHERE customer_tab.customer_id = '$safeCustomerId'") or die(mysqli_error($conn));

if (mysqli_num_rows($checkCustomerQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER NOT FOUND'
    ];
    goto end;
}

$customerData = mysqli_fetch_assoc($checkCustomerQuery);

// Remove sensitive password hash
unset($customerData['password']);

// Provide both camelCase and snake_case aliases so frontend never breaks
$customerData['profileImage'] = isset($customerData['profile_image']) ? $customerData['profile_image'] : '';
$customerData['imageUrl'] = isset($customerData['profile_image']) ? $customerData['profile_image'] : '';
$customerData['fullName'] = trim(($customerData['first_name'] ?? '') . ' ' . ($customerData['last_name'] ?? ''));

$response = [
    'success' => true,
    'message' => "CUSTOMER FETCHED SUCCESSFULLY",
    'data' => $customerData
];

end:
echo json_encode($response);
?>
