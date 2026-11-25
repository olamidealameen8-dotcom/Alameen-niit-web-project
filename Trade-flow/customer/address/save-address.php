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
$addressId = isset($_POST['addressId']) ? trim($_POST['addressId']) : '';
$label = isset($_POST['label']) ? trim($_POST['label']) : 'Home';
$recipientName = isset($_POST['recipientName']) ? trim($_POST['recipientName']) : '';
$phoneNumber = isset($_POST['phoneNumber']) ? trim($_POST['phoneNumber']) : '';
$streetAddress = isset($_POST['streetAddress']) ? trim($_POST['streetAddress']) : '';
$city = isset($_POST['city']) ? trim($_POST['city']) : '';
$state = isset($_POST['state']) ? trim($_POST['state']) : '';
$isDefault = isset($_POST['isDefault']) ? intval($_POST['isDefault']) : 0;

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

if ($recipientName == '') {
    $response = [
        'success' => false,
        'message' => 'RECIPIENT NAME IS REQUIRED'
    ];
    goto end;
}

if ($phoneNumber == '') {
    $response = [
        'success' => false,
        'message' => 'PHONE NUMBER IS REQUIRED'
    ];
    goto end;
}

if ($streetAddress == '') {
    $response = [
        'success' => false,
        'message' => 'STREET ADDRESS IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);
$safeLabel = mysqli_real_escape_string($conn, $label);
$safeRecipient = mysqli_real_escape_string($conn, $recipientName);
$safePhone = mysqli_real_escape_string($conn, $phoneNumber);
$safeStreet = mysqli_real_escape_string($conn, $streetAddress);
$safeCity = mysqli_real_escape_string($conn, !empty($city) ? $city : 'Abeokuta');
$safeState = mysqli_real_escape_string($conn, !empty($state) ? $state : 'Ogun State');

// If marked as default, unset other addresses' is_default
if ($isDefault === 1) {
    mysqli_query($conn, "UPDATE customer_address_tab SET is_default = 0 WHERE customer_id = '$safeCustomerId'");
}

if ($addressId != '') {
    // UPDATE EXISTING ADDRESS
    $safeAddressId = mysqli_real_escape_string($conn, $addressId);
    $update = mysqli_query($conn, "UPDATE customer_address_tab SET 
        label = '$safeLabel',
        recipient_name = '$safeRecipient',
        phone_number = '$safePhone',
        street_address = '$safeStreet',
        city = '$safeCity',
        state = '$safeState',
        is_default = '$isDefault'
        WHERE address_id = '$safeAddressId' AND customer_id = '$safeCustomerId'");

    $response = [
        'success' => true,
        'message' => 'ADDRESS SAVED SUCCESSFULLY',
        'data' => [
            'addressId' => $addressId
        ]
    ];
} else {
    // INSERT NEW ADDRESS
    $newAddressId = 'ADDR' . date("YmdHis") . rand(10, 99);
    $insert = mysqli_query($conn, "INSERT INTO customer_address_tab 
        (address_id, customer_id, label, recipient_name, phone_number, street_address, city, state, is_default, created_at) VALUES 
        ('$newAddressId', '$safeCustomerId', '$safeLabel', '$safeRecipient', '$safePhone', '$safeStreet', '$safeCity', '$safeState', '$isDefault', NOW())");

    $response = [
        'success' => true,
        'message' => 'ADDRESS SAVED SUCCESSFULLY',
        'data' => [
            'addressId' => $newAddressId
        ]
    ];
}

end:
echo json_encode($response);
?>
