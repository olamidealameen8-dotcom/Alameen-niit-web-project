<?php require_once __DIR__ . '/../../config/connection.php'; ?>

<?php
// DECLARATION OF VARIABLE
$searchContent = isset($_POST['searchContent']) ? trim($_POST['searchContent']) : '';

if ($searchContent == '') {
    $response = [
        'success' => false,
        'message' => "SEARCH CONTENT IS REQUIRED, Kindly fill in the search content to continue"
    ];
    goto end;
}

$safeSearch = mysqli_real_escape_string($conn, $searchContent);

$searchCustomerQuery = mysqli_query($conn, "SELECT customer_tab.*, title_tab.title_name, role_tab.role_name, status_tab.status_name 
    FROM customer_tab 
    LEFT JOIN title_tab ON customer_tab.title_id = title_tab.title_id 
    LEFT JOIN role_tab ON customer_tab.role_id = role_tab.role_id 
    LEFT JOIN status_tab ON customer_tab.status_id = status_tab.status_id 
    WHERE (customer_tab.customer_id LIKE '%$safeSearch%' 
       OR customer_tab.first_name LIKE '%$safeSearch%' 
       OR customer_tab.last_name LIKE '%$safeSearch%' 
       OR customer_tab.email_address LIKE '%$safeSearch%' 
       OR customer_tab.phone_number LIKE '%$safeSearch%'
       OR role_tab.role_name LIKE '%$safeSearch%' 
       OR status_tab.status_name LIKE '%$safeSearch%') 
    ORDER BY customer_tab.created_at DESC") or die(mysqli_error($conn));

if (mysqli_num_rows($searchCustomerQuery) == 0) {
    $response = [
        'success' => false,
        'message' => "NO CUSTOMERS FOUND"
    ];
    goto end;
}

$fetchData = mysqli_fetch_all($searchCustomerQuery, MYSQLI_ASSOC);

foreach ($fetchData as &$item) {
    unset($item['password']);
    $item['profileImage'] = isset($item['profile_image']) ? $item['profile_image'] : '';
    $item['imageUrl'] = isset($item['profile_image']) ? $item['profile_image'] : '';
    $item['fullName'] = trim(($item['first_name'] ?? '') . ' ' . ($item['last_name'] ?? ''));
}
unset($item);

$response = [
    'success' => true,
    'message' => "CUSTOMERS SEARCHED SUCCESSFULLY",
    'data' => $fetchData
];

end:
echo json_encode($response);
?>
