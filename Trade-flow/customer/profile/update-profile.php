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
$firstName = isset($_POST['firstName']) ? trim($_POST['firstName']) : '';
$lastName = isset($_POST['lastName']) ? trim($_POST['lastName']) : '';
$fullName = isset($_POST['fullName']) ? trim($_POST['fullName']) : '';
$phoneNumber = isset($_POST['phoneNumber']) ? trim($_POST['phoneNumber']) : '';
$address = isset($_POST['address']) ? trim($_POST['address']) : '';

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);

$checkCust = mysqli_query($conn, "SELECT * FROM customer_tab WHERE customer_id = '$safeCustomerId'");
if (mysqli_num_rows($checkCust) == 0) {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER NOT FOUND'
    ];
    goto end;
}

$current = mysqli_fetch_assoc($checkCust);

// If fullName provided instead of first and last
if ($fullName != '' && $firstName == '' && $lastName == '') {
    $parts = explode(' ', $fullName, 2);
    $firstName = $parts[0];
    $lastName = isset($parts[1]) ? $parts[1] : '';
}

if ($firstName == '') $firstName = $current['first_name'];
if ($lastName == '') $lastName = $current['last_name'];
if ($phoneNumber == '') $phoneNumber = $current['phone_number'];
if ($address == '') $address = $current['address'];

$safeFirst = mysqli_real_escape_string($conn, $firstName);
$safeLast = mysqli_real_escape_string($conn, $lastName);
$safePhone = mysqli_real_escape_string($conn, $phoneNumber);
$safeAddress = mysqli_real_escape_string($conn, $address);

$update = mysqli_query($conn, "UPDATE customer_tab SET 
    first_name = '$safeFirst',
    last_name = '$safeLast',
    phone_number = '$safePhone',
    address = '$safeAddress',
    updated_at = NOW()
    WHERE customer_id = '$safeCustomerId'");

if ($update) {
    $response = [
        'success' => true,
        'message' => 'PROFILE UPDATED SUCCESSFULLY',
        'data' => [
            'customerId' => $customerId,
            'firstName' => $firstName,
            'lastName' => $lastName,
            'fullName' => trim($firstName . ' ' . $lastName),
            'phoneNumber' => $phoneNumber,
            'address' => $address,
            'emailAddress' => $current['email_address'],
            'profileImage' => isset($current['profile_image']) ? $current['profile_image'] : '',
            'imageUrl' => isset($current['profile_image']) ? $current['profile_image'] : ''
        ]
    ];
} else {
    $response = [
        'success' => false,
        'message' => 'FAILED TO UPDATE PROFILE: ' . mysqli_error($conn)
    ];
}

end:
echo json_encode($response);
?>
