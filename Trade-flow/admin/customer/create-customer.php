<?php require_once __DIR__ . '/../../config/connection.php'; ?>
<?php require_once __DIR__ . '/../../config/upload-helper.php'; ?>

<?php
// DECLARATION OF VARIABLES
$titleId = isset($_POST['titleId']) ? trim($_POST['titleId']) : '';
$firstName = isset($_POST['firstName']) ? trim($_POST['firstName']) : '';
$lastName = isset($_POST['lastName']) ? trim($_POST['lastName']) : '';
$fullName = isset($_POST['fullName']) ? trim($_POST['fullName']) : '';
$emailAddress = isset($_POST['emailAddress']) ? trim($_POST['emailAddress']) : '';
$phoneNumber = isset($_POST['phoneNumber']) ? trim($_POST['phoneNumber']) : '';
$address = isset($_POST['address']) ? $_POST['address'] : '';
$statusId = isset($_POST['statusId']) ? trim($_POST['statusId']) : '1';
$roleId = isset($_POST['roleId']) ? trim($_POST['roleId']) : '19';
$profileImage = isset($_POST['profileImage']) ? trim($_POST['profileImage']) : (isset($_POST['imageUrl']) ? trim($_POST['imageUrl']) : '');

// Handle direct file upload for profile image
if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
    $uploadResult = uploadImageFile($_FILES['image'], 'profiles');
    if (!$uploadResult['success']) {
        $response = $uploadResult;
        goto end;
    }
    $profileImage = $uploadResult['data']['imageUrl'];
} elseif (isset($_FILES['profileImage']) && $_FILES['profileImage']['error'] === UPLOAD_ERR_OK) {
    $uploadResult = uploadImageFile($_FILES['profileImage'], 'profiles');
    if (!$uploadResult['success']) {
        $response = $uploadResult;
        goto end;
    }
    $profileImage = $uploadResult['data']['imageUrl'];
}

// Split full name if provided
if ($fullName != '' && $firstName == '' && $lastName == '') {
    $parts = explode(' ', $fullName, 2);
    $firstName = $parts[0];
    $lastName = isset($parts[1]) ? $parts[1] : '';
}

if ($firstName == '') {
    $response = [
        'success' => false,
        'message' => "FIRST NAME IS REQUIRED, Kindly fill in the first name to continue"
    ];
    goto end;
}

if ($lastName == '') {
    $response = [
        'success' => false,
        'message' => "LAST NAME IS REQUIRED, Kindly fill in the last name to continue"
    ];
    goto end;
}

if ($emailAddress == '') {
    $response = [
        'success' => false,
        'message' => "EMAIL ADDRESS IS REQUIRED, Kindly fill in the email address to continue"
    ];
    goto end;
}

if (!filter_var($emailAddress, FILTER_VALIDATE_EMAIL)) {
    $response = [
        'success' => false,
        'message' => "INVALID EMAIL ADDRESS! Enter a valid email address and try again"
    ];
    goto end;
}

if ($phoneNumber == '') {
    $response = [
        'success' => false,
        'message' => "PHONE NUMBER IS REQUIRED, Kindly fill in the phone number to continue"
    ];
    goto end;
}

if ($address == '') {
    $response = [
        'success' => false,
        'message' => "ADDRESS IS REQUIRED, Kindly fill in the address to continue"
    ];
    goto end;
}

$safeTitleId = intval($titleId);
$safeFirstName = mysqli_real_escape_string($conn, $firstName);
$safeLastName = mysqli_real_escape_string($conn, $lastName);
$safeEmail = mysqli_real_escape_string($conn, $emailAddress);
$safePhone = mysqli_real_escape_string($conn, $phoneNumber);
$safeAddress = mysqli_real_escape_string($conn, $address);
$safeStatusId = intval($statusId);
$safeRoleId = intval($roleId);
$safeProfileImage = mysqli_real_escape_string($conn, $profileImage);

$emailCheck = mysqli_query($conn, "SELECT * FROM customer_tab WHERE email_address = '$safeEmail'") or die(mysqli_error($conn));
if (mysqli_num_rows($emailCheck) > 0) {
    $response = [
        'success' => false,
        'message' => "EMAIL ADDRESS ALREADY EXISTS! Kindly proceed to sign in or reset password"
    ];
    goto end;
}

$customerId = 'CUST' . date("YmdHis");

mysqli_query($conn, "INSERT INTO `customer_tab` 
    (`customer_id`, `title_id`, `first_name`, `last_name`, `email_address`, `phone_number`, `address`, `profile_image`, `status_id`, `role_id`, `created_at`, `updated_at`) VALUES 
    ('$customerId', '$safeTitleId', '$safeFirstName', '$safeLastName', '$safeEmail', '$safePhone', '$safeAddress', '$safeProfileImage', '$safeStatusId', '$safeRoleId', NOW(), NOW())") or die(mysqli_error($conn));

$fetchCustomerQuery = mysqli_query($conn, "SELECT customer_tab.*, title_tab.title_name, role_tab.role_name, status_tab.status_name 
    FROM customer_tab 
    LEFT JOIN title_tab ON customer_tab.title_id = title_tab.title_id 
    LEFT JOIN role_tab ON customer_tab.role_id = role_tab.role_id 
    LEFT JOIN status_tab ON customer_tab.status_id = status_tab.status_id 
    WHERE customer_tab.customer_id = '$customerId'") or die(mysqli_error($conn));
$customerData = mysqli_fetch_assoc($fetchCustomerQuery);

unset($customerData['password']);
$customerData['profileImage'] = isset($customerData['profile_image']) ? $customerData['profile_image'] : '';
$customerData['imageUrl'] = isset($customerData['profile_image']) ? $customerData['profile_image'] : '';
$customerData['fullName'] = trim(($customerData['first_name'] ?? '') . ' ' . ($customerData['last_name'] ?? ''));

$response = [
    'success' => true,
    'message' => "CUSTOMER CREATED SUCCESSFULLY",
    'data' => $customerData
 ];

end:
echo json_encode($response);
?>
