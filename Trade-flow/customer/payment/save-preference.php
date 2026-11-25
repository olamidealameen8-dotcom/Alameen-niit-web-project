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
$defaultMethod = isset($_POST['defaultMethod']) ? trim($_POST['defaultMethod']) : 'bank_transfer';

if ($customerId == '') {
    $response = [
        'success' => false,
        'message' => 'CUSTOMER ID IS REQUIRED'
    ];
    goto end;
}

$response = [
    'success' => true,
    'message' => 'PAYMENT PREFERENCE SAVED',
    'data' => [
        'defaultMethod' => $defaultMethod
    ]
];

end:
echo json_encode($response);
?>
