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
    $order_id = 0;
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
| RETURN FAILED ESEWA ORDER TO CART
|--------------------------------------------------------------------------
|
| The order was:
|
| in_cart
|     ↓
| pending
|     ↓
| eSewa payment
|
| If payment is cancelled/failed, we return it to:
|
| status = in_cart
| payment_status = failed
|
| This makes the medicines appear in purchase_cart.php again.
|
|--------------------------------------------------------------------------
*/

if ($order_id > 0) {

    $conn->begin_transaction();

    try {

        /*
        |--------------------------------------------------------------------------
        | LOCK AND VERIFY ORDER
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            SELECT id, status, payment_status, payment_method
            FROM orders
            WHERE id = ?
              AND p_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->bind_param("ii", $order_id, $pharmacy_id);
        $stmt->execute();

        $result = $stmt->get_result();
        $order = $result->fetch_assoc();

        $stmt->close();

        if (!$order) {
            throw new Exception("Order not found.");
        }

        /*
        |--------------------------------------------------------------------------
        | ONLY HANDLE ESEWA ORDERS
        |--------------------------------------------------------------------------
        */

        if ($order['payment_method'] !== 'esewa') {
            throw new Exception("This is not an eSewa order.");
        }

        /*
        |--------------------------------------------------------------------------
        | RETURN ORDER TO CART
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            UPDATE orders
            SET
                status = 'in_cart',
                payment_status = 'failed',
                transaction_id = NULL,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
              AND p_id = ?
        ");

        $stmt->bind_param("ii", $order_id, $pharmacy_id);
        $stmt->execute();

        $stmt->close();

        /*
        |--------------------------------------------------------------------------
        | RETURN SUPPLIER ORDERS TO CART
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            UPDATE supplier_orders
            SET
                status = 'in_cart',
                updated_at = CURRENT_TIMESTAMP
            WHERE order_id = ?
              AND status IN ('pending', 'processing')
        ");

        $stmt->bind_param("i", $order_id);
        $stmt->execute();

        $stmt->close();

        /*
        |--------------------------------------------------------------------------
        | CLEAR OLD TRANSACTION UUID
        |--------------------------------------------------------------------------
        |
        | A new UUID will be generated when the user tries eSewa again.
        |
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            UPDATE orders
            SET transaction_uuid = NULL
            WHERE id = ?
              AND p_id = ?
        ");

        $stmt->bind_param("ii", $order_id, $pharmacy_id);
        $stmt->execute();

        $stmt->close();

        $conn->commit();

    } catch (Exception $e) {

        $conn->rollback();

        die("Unable to return the order to cart: " . htmlspecialchars($e->getMessage()));
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Payment Failed | Pharmalyze</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f5f7f9;
            font-family: Arial, sans-serif;
            color: #173f3a;
        }

        .container {
            width: 90%;
            max-width: 520px;
            background: #ffffff;
            border-radius: 16px;
            padding: 40px;
            text-align: center;
            box-shadow: 0 10px 35px rgba(0, 0, 0, 0.08);
        }

        .icon {
            width: 70px;
            height: 70px;
            margin: 0 auto 20px;
            border-radius: 50%;
            background: #ffe5e5;
            color: #dc3545;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 42px;
            font-weight: bold;
        }

        h1 {
            margin-bottom: 12px;
            color: #173f3a;
        }

        .message {
            color: #666;
            line-height: 1.6;
            margin-bottom: 20px;
        }

        .order-box {
            background: #f5f7f9;
            border-radius: 10px;
            padding: 15px;
            margin: 20px 0;
            color: #555;
        }

        .order-box strong {
            color: #173f3a;
        }

        .notice {
            background: #e8f8f5;
            color: #173f3a;
            padding: 15px;
            border-radius: 10px;
            font-size: 14px;
            line-height: 1.5;
            margin-bottom: 25px;
        }

        .actions {
            display: flex;
            gap: 12px;
            justify-content: center;
            flex-wrap: wrap;
        }

        .btn {
            text-decoration: none;
            padding: 12px 20px;
            border-radius: 8px;
            font-weight: 600;
            transition: 0.2s;
        }

        .btn-primary {
            background: #00a98f;
            color: white;
        }

        .btn-primary:hover {
            background: #008f79;
        }

        .btn-secondary {
            background: #e9ecef;
            color: #333;
        }

        .btn-secondary:hover {
            background: #dfe3e6;
        }

        .security-note {
            margin-top: 25px;
            font-size: 12px;
            color: #888;
        }

    </style>

</head>

<body>

<div class="container">

    <div class="icon">×</div>

    <h1>Payment Failed</h1>

    <p class="message">
        Your eSewa payment could not be completed.
        No payment has been recorded for this order.
    </p>

    <?php if ($order_id > 0): ?>

        <div class="order-box">

            Order Number:

            <strong>
                #<?= htmlspecialchars($order_id) ?>
            </strong>

        </div>

    <?php endif; ?>

    <div class="notice">

        Your payment was not completed and
        your medicine stock has not been reduced.

        Your order has been returned to your cart,
        so you can try the payment again.

    </div>

    <div class="actions">

        <!-- <a
            href="purchase_cart.php"
            class="btn btn-secondary"
        >
            Back to Cart
        </a> -->

        <?php if ($order_id > 0): ?>

            <a
                href="esewa_retry.php?order_id=<?= $order_id ?>"
                class="btn btn-primary"
            >
                Try Again
            </a>

        <?php else: ?>

            <a
                href="purchase_cart.php"
                class="btn btn-primary"
            >
                Return to Cart
            </a>

        <?php endif; ?>

    </div>

    <div class="security-note">

        Your payment information is securely handled.

    </div>

</div>

</body>

</html>