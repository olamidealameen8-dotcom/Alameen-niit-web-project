<?php require_once __DIR__ . '/../../config/connection.php'; ?>
<?php require_once __DIR__ . '/../../config/upload-helper.php'; ?>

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

// Check uploaded file (support either 'profile_image', 'image', or 'profileImage')
$file = null;
if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] === UPLOAD_ERR_OK) {
    $file = $_FILES['profile_image'];
} elseif (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
    $file = $_FILES['image'];
} elseif (isset($_FILES['profileImage']) && $_FILES['profileImage']['error'] === UPLOAD_ERR_OK) {
    $file = $_FILES['profileImage'];
}

if (!$file) {
    $response = [
        'success' => false,
        'message' => 'NO IMAGE FILE UPLOADED. Please choose a JPG, PNG, or WEBP image file.'
    ];
    goto end;
}

// Upload using centralized upload helper into 'profiles' subfolder
$uploadResult = uploadImageFile($file, 'profiles');
if (!$uploadResult['success']) {
    $response = $uploadResult;
    goto end;
}

$newImageUrl = $uploadResult['data']['imageUrl'];
$safeImageUrl = mysqli_real_escape_string($conn, $newImageUrl);

$update = mysqli_query($conn, "UPDATE customer_tab SET profile_image = '$safeImageUrl', updated_at = NOW() WHERE customer_id = '$safeCustomerId'");

if ($update) {
    $response = [
        'success' => true,
        'message' => 'PROFILE PICTURE UPLOADED SUCCESSFULLY',
        'data' => [
            'customerId' => $customerId,
            'profileImage' => $newImageUrl,
            'imageUrl' => $newImageUrl,
            'fileName' => $uploadResult['data']['fileName'],
            'fileSize' => $uploadResult['data']['fileSize']
        ]
    ];
} else {
    $response = [
        'success' => false,
        'message' => 'FAILED TO SAVE PROFILE IMAGE: ' . mysqli_error($conn)
    ];
}

end:
echo json_encode($response);
?>
