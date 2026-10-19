<?php

session_start();

require_once __DIR__ . '/../../config/conn.php';

/*
|--------------------------------------------------------------------------
| LOGIN CHECK
|--------------------------------------------------------------------------
*/

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../login.php");
    exit;
}

$user_id = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| PHARMACIST CHECK
|--------------------------------------------------------------------------
*/

if (
    !isset($_SESSION['user_role']) ||
    strtolower($_SESSION['user_role']) !== 'pharmacist'
) {
    header("Location: ../dashboard.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| DATABASE CHECK
|--------------------------------------------------------------------------
*/

if (!isset($conn) || !$conn) {
    die("Database connection failed.");
}

/*
|--------------------------------------------------------------------------
| GET ORDER ID
|--------------------------------------------------------------------------
*/

$order_id = isset($_GET['order_id'])
    ? (int) $_GET['order_id']
    : 0;

if ($order_id <= 0) {
    header("Location: purchase_cart.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| FIND ACTIVE PHARMACY
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT id
    FROM pharmacies
    WHERE user_id = ?
      AND status = 'active'
    LIMIT 1
");

$stmt->bind_param("i", $user_id);
$stmt->execute();

$result = $stmt->get_result();
$pharmacy = $result->fetch_assoc();

$stmt->close();

if (!$pharmacy) {
    die("No active pharmacy is associated with this account.");
}

$pharmacy_id = (int) $pharmacy['id'];

/*
|--------------------------------------------------------------------------
| VERIFY ORDER
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        id,
        status,
        payment_method,
        payment_status
    FROM orders
    WHERE id = ?
      AND p_id = ?
    LIMIT 1
");

$stmt->bind_param("ii", $order_id, $pharmacy_id);
$stmt->execute();

$result = $stmt->get_result();
$order = $result->fetch_assoc();

$stmt->close();

if (!$order) {
    die("Order not found.");
}

/*
|--------------------------------------------------------------------------
| ONLY ALLOW ESEWA RETRY
|--------------------------------------------------------------------------
*/

if ($order['payment_method'] !== 'esewa') {
    die("This order is not an eSewa order.");
}

/*
|--------------------------------------------------------------------------
| ORDER MUST BE IN CART
|--------------------------------------------------------------------------
*/

if ($order['status'] !== 'in_cart') {
    die("This order is not available for retry.");
}

/*
|--------------------------------------------------------------------------
| CHECK CART HAS ITEMS
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT COUNT(*) AS item_count
    FROM supplier_orders so
    INNER JOIN orders_items oi
        ON oi.supplier_order_id = so.id
    WHERE so.order_id = ?
      AND so.status = 'in_cart'
");

$stmt->bind_param("i", $order_id);
$stmt->execute();

$result = $stmt->get_result();
$row = $result->fetch_assoc();

$stmt->close();

$item_count = (int) $row['item_count'];

if ($item_count <= 0) {
    header("Location: purchase_cart.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| REDIRECT TO PLACE ORDER
|--------------------------------------------------------------------------
|
| The order is already back in the cart.
|
| place_order.php will display the order and allow the pharmacist
| to select eSewa again.
|
|--------------------------------------------------------------------------
*/

header("Location: place_order.php");
exit;