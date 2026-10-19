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
    die("Invalid order ID.");
}

/*
|--------------------------------------------------------------------------
| GET PHARMACY
|--------------------------------------------------------------------------
|
| orders.p_id = pharmacies.id
|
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
| GET ORDER
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        id,
        p_id,
        status,
        payment_method,
        payment_status,
        transaction_id
    FROM orders
    WHERE id = ?
      AND p_id = ?
    LIMIT 1
");

$stmt->bind_param(
    "ii",
    $order_id,
    $pharmacy_id
);

$stmt->execute();

$result = $stmt->get_result();
$order = $result->fetch_assoc();

$stmt->close();

if (!$order) {
    die("Order not found.");
}

/*
|--------------------------------------------------------------------------
| VALIDATE ORDER
|--------------------------------------------------------------------------
*/

if ($order['payment_method'] !== 'esewa') {
    die("This order is not an eSewa order.");
}

if ($order['payment_status'] !== 'pending') {
    die("This order is not awaiting eSewa payment.");
}

/*
|--------------------------------------------------------------------------
| CALCULATE ORDER TOTAL
|--------------------------------------------------------------------------
|
| orders
|   ↓
| supplier_orders
|   ↓
| orders_items
|
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        COALESCE(
            SUM(oi.quantity * oi.unit_price),
            0
        ) AS total_amount
    FROM supplier_orders so

    INNER JOIN orders_items oi
        ON oi.supplier_order_id = so.id

    WHERE so.order_id = ?
");

$stmt->bind_param("i", $order_id);
$stmt->execute();

$result = $stmt->get_result();
$total = $result->fetch_assoc();

$stmt->close();

$total_amount = (float) $total['total_amount'];

/*
|--------------------------------------------------------------------------
| CHECK TOTAL
|--------------------------------------------------------------------------
*/

if ($total_amount <= 0) {
    die("Invalid order amount.");
}

/*
|--------------------------------------------------------------------------
| ESEWA CONFIGURATION
|--------------------------------------------------------------------------
*/

$product_code = 'EPAYTEST';

$secret_key = '8gBm/:&EnhH.1/q';

$transaction_uuid =
    'ORDER-' .
    $order_id .
    '-' .
    time();

$signed_field_names =
    'total_amount,transaction_uuid,product_code';

$message =
    'total_amount=' .
    number_format($total_amount, 2, '.', '') .
    ',transaction_uuid=' .
    $transaction_uuid .
    ',product_code=' .
    $product_code;

$signature = base64_encode(
    hash_hmac(
        'sha256',
        $message,
        $secret_key,
        true
    )
);

/*
|--------------------------------------------------------------------------
| STORE TRANSACTION UUID
-----------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    UPDATE orders
    SET
        transaction_uuid = ?,
        updated_at = CURRENT_TIMESTAMP
    WHERE id = ?
      AND p_id = ?
      AND payment_method = 'esewa'
      AND payment_status = 'pending'
");

$stmt->bind_param(
    "sii",
    $transaction_uuid,
    $order_id,
    $pharmacy_id
);

$stmt->execute();
$stmt->close();

/*
|--------------------------------------------------------------------------
| ESEWA UAT PAYMENT FORM
|--------------------------------------------------------------------------
*/

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <title>Redirecting to eSewa | Pharmalyze</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #f5f7f9;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .box {
            background: #ffffff;
            width: 420px;
            max-width: 90%;
            padding: 40px;
            border-radius: 14px;
            text-align: center;
            box-shadow: 0 5px 25px rgba(0, 0, 0, 0.08);
        }

        .icon {
            width: 65px;
            height: 65px;
            margin: 0 auto 20px;
            border-radius: 50%;
            background: #e8f8f4;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #00a98f;
            font-size: 28px;
        }

        h2 {
            color: #173f3a;
            margin-bottom: 10px;
        }

        p {
            color: #7a8589;
            font-size: 14px;
            line-height: 1.6;
        }

        .amount {
            margin: 20px 0;
            font-size: 20px;
            font-weight: 700;
            color: #173f3a;
        }

        .loader {
            margin: 20px auto 0;
            width: 30px;
            height: 30px;
            border: 3px solid #dce8e5;
            border-top-color: #00a98f;
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

    </style>

</head>

<body>

<div class="box">

    <div class="icon">
        ₹
    </div>

    <h2>Connecting to eSewa</h2>

    <p>
        You are being redirected to eSewa
        to complete your payment.
    </p>

    <div class="amount">
        NPR <?= number_format($total_amount, 2) ?>
    </div>

    <div class="loader"></div>

    <!--
    |--------------------------------------------------------------------------
    | ESEWA PAYMENT FORM
    |--------------------------------------------------------------------------
    -->

    <form
        id="esewaForm"
        action="https://rc-epay.esewa.com.np/api/epay/main/v2/form"
        method="POST"
    >

        <input
            type="hidden"
            name="amount"
            value="<?= number_format($total_amount, 2, '.', '') ?>"
        >

        <input
            type="hidden"
            name="tax_amount"
            value="0"
        >

        <input
            type="hidden"
            name="total_amount"
            value="<?= number_format($total_amount, 2, '.', '') ?>"
        >

        <input
            type="hidden"
            name="transaction_uuid"
            value="<?= htmlspecialchars($transaction_uuid) ?>"
        >

        <input
            type="hidden"
            name="product_code"
            value="<?= htmlspecialchars($product_code) ?>"
        >

        <input
            type="hidden"
            name="product_service_charge"
            value="0"
        >

        <input
            type="hidden"
            name="product_delivery_charge"
            value="0"
        >

        <input
            type="hidden"
            name="success_url"
            value="http://localhost/Pharmalyze/layouts/pharmacist/esewa_success.php"
        >

        <input
            type="hidden"
            name="failure_url"
            value="http://localhost/Pharmalyze/layouts/pharmacist/esewa_failure.php"
        >

        <input
            type="hidden"
            name="signed_field_names"
            value="<?= htmlspecialchars($signed_field_names) ?>"
        >

        <input
            type="hidden"
            name="signature"
            value="<?= htmlspecialchars($signature) ?>"
        >
    </form>
</div>
<script>

    /*
    |--------------------------------------------------------------------------
    | AUTOMATICALLY SUBMIT TO ESEWA
    |--------------------------------------------------------------------------
    */

    document.getElementById('esewaForm').submit();

</script>

</body>

</html>