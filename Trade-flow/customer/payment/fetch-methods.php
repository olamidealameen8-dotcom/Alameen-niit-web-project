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

// Calculate dynamic wallet balance or fallback to default
$walletBalance = 25000.00;

// Official company bank account for TradeFlow bank transfer payments
$officialBank = [
    'bankName' => 'Moniepoint Microfinance Bank',
    'accountNumber' => '8108725967',
    'accountName' => 'TradeFlow Global Retail / NIIT Tech Hub'
];

// Saved cards placeholder / structure matching specification
$savedCards = [
    [
        'cardId' => 'CARD' . date("Ymd") . '01',
        'brand' => 'mastercard',
        'last4' => '4242',
        'expiry' => '12/28',
        'isDefault' => true
    ]
];

$response = [
    'success' => true,
    'message' => 'PAYMENT METHODS RETRIEVED',
    'data' => [
        'defaultMethod' => 'bank_transfer',
        'walletBalance' => $walletBalance,
        'officialBank' => $officialBank,
        'savedCards' => $savedCards,
        'availableMethods' => [
            ['id' => 1, 'key' => 'wallet', 'name' => 'TradeFlow Wallet'],
            ['id' => 2, 'key' => 'bank_transfer', 'name' => 'Bank Transfer (Moniepoint)'],
            ['id' => 3, 'key' => 'cash', 'name' => 'Cash on Delivery']
        ]
    ]
];

end:
echo json_encode($response);
?>
