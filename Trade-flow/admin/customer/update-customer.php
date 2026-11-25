<?php require_once __DIR__ . '/../../config/connection.php'; ?>
<?php require_once __DIR__ . '/../../config/upload-helper.php'; ?>

<?php
// DECLARATION OF VARIABLES
$customerId = trim($_POST['customerId']);
$titleId = isset($_POST['titleId']) ? trim($_POST['titleId']) : '';
$firstName = isset($_POST['firstName']) ? trim($_POST['firstName']) : '';
$lastName = isset($_POST['lastName']) ? trim($_POST['lastName']) : '';
$fullName = isset($_POST['fullName']) ? trim($_POST['fullName']) : '';
$emailAddress = isset($_POST['emailAddress']) ? trim($_POST['emailAddress']) : '';
$phoneNumber = isset($_POST['phoneNumber']) ? trim($_POST['phoneNumber']) : '';
$address = isset($_POST['address']) ? $_POST['address'] : '';
$roleId = isset($_POST['roleId']) ? trim($_POST['roleId']) : '';
$statusId = isset($_POST['statusId']) ? trim($_POST['statusId']) : '';
$profileImage = isset($_POST['profileImage']) ? trim($_POST['profileImage']) : (isset($_POST['imageUrl']) ? trim($_POST['imageUrl']) : '');

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

$checkCustomerQuery = mysqli_query($conn, "SELECT * FROM customer_tab WHERE customer_id = '$customerId'") or die(mysqli_error($conn));
if (mysqli_num_rows($checkCustomerQuery) == 0) {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER NOT FOUND'
    ];
    goto end;
}

$currentCustomer = mysqli_fetch_assoc($checkCustomerQuery);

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

// Preserve existing profile image if none was provided
if ($profileImage == '') {
    $profileImage = isset($currentCustomer['profile_image']) ? $currentCustomer['profile_image'] : '';
}

// Split full name if provided
if ($fullName != '' && $firstName == '' && $lastName == '') {
    $parts = explode(' ', $fullName, 2);
    $firstName = $parts[0];
    $lastName = isset($parts[1]) ? $parts[1] : '';
}

// Preserve existing values if omitted
if ($titleId === '') {
    $titleId = $currentCustomer['title_id'];
}
if ($firstName === '') {
    $firstName = $currentCustomer['first_name'];
}
if ($lastName === '') {
    $lastName = $currentCustomer['last_name'];
}
if ($emailAddress === '') {
    $emailAddress = $currentCustomer['email_address'];
}
if ($phoneNumber === '') {
    $phoneNumber = $currentCustomer['phone_number'];
}
if ($address === '') {
    $address = $currentCustomer['address'];
}
if ($roleId === '') {
    $roleId = $currentCustomer['role_id'];
}
if ($statusId === '') {
    $statusId = $currentCustomer['status_id'];
}

if ($firstName == '') {
    $response = [
        'success' => false,
        'message' => 'FIRST NAME IS REQUIRED'
    ];
    goto end;
}

if ($lastName == '') {
    $response = [
        'success' => false,
        'message' => 'LAST NAME IS REQUIRED'
    ];
    goto end;
}

if ($emailAddress == '') {
    $response = [
        'success' => false,
        'message' => 'EMAIL ADDRESS IS REQUIRED'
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
        'message' => 'PHONE NUMBER IS REQUIRED'
    ];
    goto end;
}

if ($address == '') {
    $response = [
        'success' => false,
        'message' => 'ADDRESS IS REQUIRED'
    ];
    goto end;
}

$safeCustomerId = mysqli_real_escape_string($conn, $customerId);
$safeTitleId = intval($titleId);
$safeFirstName = mysqli_real_escape_string($conn, $firstName);
$safeLastName = mysqli_real_escape_string($conn, $lastName);
$safeEmail = mysqli_real_escape_string($conn, $emailAddress);
$safePhone = mysqli_real_escape_string($conn, $phoneNumber);
$safeAddress = mysqli_real_escape_string($conn, $address);
$safeRoleId = intval($roleId);
$safeStatusId = intval($statusId);
$safeProfileImage = mysqli_real_escape_string($conn, $profileImage);

// Validate unique email
$emailCheck = mysqli_query($conn, "SELECT * FROM customer_tab WHERE email_address = '$safeEmail' AND customer_id != '$safeCustomerId' LIMIT 1") or die(mysqli_error($conn));
if (mysqli_num_rows($emailCheck) > 0) {
    $response = [
        'success' => false,
        'message' => "EMAIL ALREADY EXISTS! This email ($emailAddress) is already in use by another customer"
    ];
    goto end;
}

// UPDATE QUERY
$updateQuery = "UPDATE customer_tab SET 
    title_id = '$safeTitleId',
    first_name = '$safeFirstName',
    last_name = '$safeLastName',
    email_address = '$safeEmail',
    phone_number = '$safePhone',
    address = '$safeAddress',
    profile_image = '$safeProfileImage',
    role_id = '$safeRoleId',
    status_id = '$safeStatusId',
    updated_at = NOW() 
    WHERE customer_id = '$safeCustomerId'";

mysqli_query($conn, $updateQuery) or die(mysqli_error($conn));

$fetchUpdatedCustomer = mysqli_query($conn, "SELECT customer_tab.*, title_tab.title_name, role_tab.role_name, status_tab.status_name 
    FROM customer_tab 
    LEFT JOIN title_tab ON customer_tab.title_id = title_tab.title_id 
    LEFT JOIN role_tab ON customer_tab.role_id = role_tab.role_id 
    LEFT JOIN status_tab ON customer_tab.status_id = status_tab.status_id 
    WHERE customer_tab.customer_id = '$safeCustomerId'") or die(mysqli_error($conn));
$customerData = mysqli_fetch_assoc($fetchUpdatedCustomer);

unset($customerData['password']);
$customerData['profileImage'] = isset($customerData['profile_image']) ? $customerData['profile_image'] : '';
$customerData['imageUrl'] = isset($customerData['profile_image']) ? $customerData['profile_image'] : '';
$customerData['fullName'] = trim(($customerData['first_name'] ?? '') . ' ' . ($customerData['last_name'] ?? ''));

$response = [
    'success' => true,
    'message' => 'CUSTOMER UPDATED SUCCESSFULLY',
    'data' => $customerData
];

end:
echo json_encode($response);
?>
