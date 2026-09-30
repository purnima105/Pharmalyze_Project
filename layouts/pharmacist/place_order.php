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
| ONLY PHARMACIST CAN PLACE ORDERS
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
| DATABASE CONNECTION
|--------------------------------------------------------------------------
*/

if (!isset($conn) || !$conn) {
    die("Database connection failed.");
}

/*
|--------------------------------------------------------------------------
| GET PHARMACY
|--------------------------------------------------------------------------
|
| orders.p_id references pharmacies.id
|
*/

$pharmacy = null;

$stmt = $conn->prepare("
    SELECT
        id,
        name,
        registration_no,
        email,
        phone,
        pan_no,
        province,
        district,
        municipality,
        ward,
        street,
        logo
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
| FIND CURRENT CART ORDER
|--------------------------------------------------------------------------
|
| The cart is stored in the database.
|
| We find the latest order belonging to this pharmacy
| whose status is 'in_cart'.
|
*/

$cartOrder = null;

$stmt = $conn->prepare("
    SELECT
        id,
        p_id,
        order_date,
        status,
        notes,
        payment_method,
        payment_status,
        transaction_id
    FROM orders
    WHERE p_id = ?
      AND status = 'in_cart'
    ORDER BY id DESC
    LIMIT 1
");

$stmt->bind_param("i", $pharmacy_id);
$stmt->execute();

$result = $stmt->get_result();
$cartOrder = $result->fetch_assoc();

$stmt->close();

/*
|--------------------------------------------------------------------------
| NO CART
|--------------------------------------------------------------------------
*/

if (!$cartOrder) {

    $_SESSION['error_message'] = "Your cart is empty.";

    header("Location: purchase_cart.php");
    exit;
}

$order_id = (int) $cartOrder['id'];

/*
|--------------------------------------------------------------------------
| GET CART ITEMS
|--------------------------------------------------------------------------
|
| orders
|   ↓
| supplier_orders
|   ↓
| orders_items
|   ↓
| supplier_medicine
|   ↓
| batches
|   ↓
| medicines
|
|--------------------------------------------------------------------------
*/

$cartItems = [];
$grandTotal = 0;

$stmt = $conn->prepare("
    SELECT

        oi.id AS order_item_id,
        oi.supplier_order_id,
        oi.sm_id,
        oi.quantity,
        oi.unit_price,

        so.supplier_id,
        sc.name AS supplier_name,

        sm.batch_id,

        b.batch_number,
        b.cost_price,
        b.selling_price,
        b.quantity AS available_quantity,

        m.id AS medicine_id,
        m.generic_name,
        m.brand_name,
        m.strength,

        df.name AS dosage_form,

        man.name AS manufacturer

    FROM orders_items oi

    INNER JOIN supplier_orders so
        ON so.id = oi.supplier_order_id

    INNER JOIN supplier_medicine sm
        ON sm.sm_id = oi.sm_id

    INNER JOIN supply_companies sc
        ON sc.id = so.supplier_id

    INNER JOIN batches b
        ON b.id = sm.batch_id

    INNER JOIN medicines m
        ON m.id = b.medicine_id

    LEFT JOIN dosage_forms df
        ON df.id = m.dosage_form_id

    LEFT JOIN manufacturers man
        ON man.id = m.manufacturer_id

    WHERE so.order_id = ?
      AND so.status = 'in_cart'
      AND sc.status = 'active'
      AND b.status = 'active'
      AND m.status = 'active'

    ORDER BY oi.id ASC
");

$stmt->bind_param("i", $order_id);
$stmt->execute();

$result = $stmt->get_result();

while ($item = $result->fetch_assoc()) {

    $quantity = (int) $item['quantity'];

    if ($quantity <= 0) {
        continue;
    }

    /*
    |--------------------------------------------------------------------------
    | USE PRICE STORED IN ORDERS_ITEMS
    |--------------------------------------------------------------------------
    */

    $unitPrice = (float) $item['unit_price'];

    $itemTotal = $unitPrice * $quantity;

    $item['order_quantity'] = $quantity;
    $item['item_total'] = $itemTotal;

    $cartItems[] = $item;

    $grandTotal += $itemTotal;
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| CART EMPTY
|--------------------------------------------------------------------------
*/

if (count($cartItems) === 0) {

    $_SESSION['error_message'] =
        "Your cart is empty or the medicines are no longer available.";

    header("Location: purchase_cart.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| PLACE ORDER
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $payment_method = $_POST['payment_method'] ?? '';

    /*
    |--------------------------------------------------------------------------
    | VALID PAYMENT METHOD
    |--------------------------------------------------------------------------
    */

    if (!in_array($payment_method, ['cod', 'esewa'], true)) {

        $_SESSION['error_message'] =
            "Please select a payment method.";

        header("Location: place_order.php");
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | START TRANSACTION
    |--------------------------------------------------------------------------
    */

    $conn->begin_transaction();

    try {

        /*
        |--------------------------------------------------------------------------
        | LOCK MAIN ORDER
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            SELECT
                id,
                p_id,
                status,
                payment_status
            FROM orders
            WHERE id = ?
              AND p_id = ?
            FOR UPDATE
        ");

        $stmt->bind_param(
            "ii",
            $order_id,
            $pharmacy_id
        );

        $stmt->execute();

        $result = $stmt->get_result();
        $lockedOrder = $result->fetch_assoc();

        $stmt->close();

        if (!$lockedOrder) {
            throw new Exception(
                "Order could not be found."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | MAKE SURE CART HAS NOT ALREADY BEEN PROCESSED
        |--------------------------------------------------------------------------
        */

        if ($lockedOrder['status'] !== 'in_cart') {

            throw new Exception(
                "This cart has already been processed."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | RECHECK STOCK
        |--------------------------------------------------------------------------
        |
        | We check stock before confirming the order.
        |
        | IMPORTANT:
        | For eSewa we DO NOT reduce the stock here.
        | Stock will be reduced after successful payment.
        |
        */

        foreach ($cartItems as $item) {

            $batch_id = (int) $item['batch_id'];
            $quantity = (int) $item['order_quantity'];

            $stmt = $conn->prepare("
                SELECT
                    id,
                    quantity,
                    status
                FROM batches
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->bind_param(
                "i",
                $batch_id
            );

            $stmt->execute();

            $result = $stmt->get_result();
            $stock = $result->fetch_assoc();

            $stmt->close();

            if (!$stock) {

                throw new Exception(
                    "The selected medicine is no longer available."
                );
            }

            if ($stock['status'] !== 'active') {

                throw new Exception(
                    "One of the medicines in your cart is no longer active."
                );
            }

            if ((int) $stock['quantity'] < $quantity) {

                throw new Exception(
                    "Insufficient stock for " .
                    $item['brand_name']
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | PAYMENT INFORMATION
        |--------------------------------------------------------------------------
        */

        $notes =
            "Payment Method: " .
            strtoupper($payment_method);

        /*
        |--------------------------------------------------------------------------
        | SET PAYMENT STATUS
        |--------------------------------------------------------------------------
        |
        | COD:
        | payment_status = unpaid
        |
        | eSewa:
        | payment_status = pending
        |
        */

        if ($payment_method === 'cod') {

            $payment_status = 'unpaid';

        } else {

            $payment_status = 'pending';
        }

        /*
        |--------------------------------------------------------------------------
        | UPDATE MAIN ORDER
        |--------------------------------------------------------------------------
        |
        | in_cart → pending
        |
        | payment_method:
        | cod / esewa
        |
        | payment_status:
        | unpaid / pending
        |
        */

        $stmt = $conn->prepare("
            UPDATE orders
            SET
                status = 'pending',
                notes = ?,
                payment_method = ?,
                payment_status = ?,
                transaction_id = NULL,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
              AND p_id = ?
              AND status = 'in_cart'
        ");

        $stmt->bind_param(
            "sssii",
            $notes,
            $payment_method,
            $payment_status,
            $order_id,
            $pharmacy_id
        );

        if (!$stmt->execute() || $stmt->affected_rows !== 1) {

            throw new Exception(
                "Unable to confirm the order."
            );
        }

        $stmt->close();

        /*
        |--------------------------------------------------------------------------
        | UPDATE SUPPLIER ORDERS
        |--------------------------------------------------------------------------
        |
        | in_cart → pending
        |
        */

        $stmt = $conn->prepare("
            UPDATE supplier_orders
            SET
                status = 'pending',
                notes = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE order_id = ?
              AND status = 'in_cart'
        ");

        $stmt->bind_param(
            "si",
            $notes,
            $order_id
        );

        if (!$stmt->execute()) {

            throw new Exception(
                "Unable to update supplier orders."
            );
        }

        $stmt->close();

        /*
        |--------------------------------------------------------------------------
        | COD ONLY
        |--------------------------------------------------------------------------
        |
        | For COD, order is confirmed immediately.
        |
        | Therefore stock is reduced now.
        |
        */

        if ($payment_method === 'cod') {

            foreach ($cartItems as $item) {

                $batch_id = (int) $item['batch_id'];
                $quantity = (int) $item['order_quantity'];

                $stmt = $conn->prepare("
                    UPDATE batches
                    SET quantity = quantity - ?
                    WHERE id = ?
                      AND quantity >= ?
                ");

                $stmt->bind_param(
                    "iii",
                    $quantity,
                    $batch_id,
                    $quantity
                );

                if (
                    !$stmt->execute() ||
                    $stmt->affected_rows !== 1
                ) {

                    $stmt->close();

                    throw new Exception(
                        "Unable to update stock for " .
                        $item['brand_name']
                    );
                }

                $stmt->close();
            }
        }

        /*
        |--------------------------------------------------------------------------
        | COMMIT
        |--------------------------------------------------------------------------
        */

        $conn->commit();

        /*
        |--------------------------------------------------------------------------
        | COD
        |--------------------------------------------------------------------------
        */

        if ($payment_method === 'cod') {

            $_SESSION['success_message'] =
                "Order #" .
                $order_id .
                " has been placed successfully with Cash on Delivery.";

            header(
                "Location: order_success.php?order_id=" .
                $order_id
            );

            exit;
        }

        /*
        |--------------------------------------------------------------------------
        | ESEWA
        |--------------------------------------------------------------------------
        |
        | At this point:
        |
        | orders.status       = pending
        | payment_method      = esewa
        | payment_status      = pending
        |
        | Stock has NOT been reduced.
        |
        | Now send the user to eSewa.
        |
        */

        if ($payment_method === 'esewa') {

            $_SESSION['esewa_order_id'] = $order_id;
            $_SESSION['esewa_amount'] = $grandTotal;

            header(
                "Location: esewa.php?order_id=" .
                $order_id
            );

            exit;
        }

    } catch (Exception $e) {

        /*
        |--------------------------------------------------------------------------
        | ROLLBACK
        |--------------------------------------------------------------------------
        */

        $conn->rollback();

        $_SESSION['error_message'] =
            $e->getMessage();

        header("Location: place_order.php");
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| ERROR / SUCCESS MESSAGE
|--------------------------------------------------------------------------
*/

$error_message =
    $_SESSION['error_message'] ?? '';

$success_message =
    $_SESSION['success_message'] ?? '';

unset($_SESSION['error_message']);
unset($_SESSION['success_message']);

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Place Order | Pharmalyze</title>

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #f5f7f9;
            color: #263238;
        }

        .page-wrapper {
            max-width: 1250px;
            margin: 0 auto;
            padding: 35px 25px;
        }

        .page-header {
            margin-bottom: 25px;
        }

        .page-header h1 {
            font-size: 27px;
            color: #173f3a;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #7a8589;
            font-size: 14px;
        }

        .checkout-grid {
            display: grid;
            grid-template-columns: 1.15fr 0.85fr;
            gap: 25px;
            align-items: start;
        }

        .card {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid #e5e9eb;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .card-header {
            padding: 20px 22px;
            border-bottom: 1px solid #edf0f1;
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .card-header i {
            color: #00a98f;
            font-size: 18px;
        }

        .card-header h2 {
            font-size: 18px;
            color: #183d38;
        }

        .card-body {
            padding: 22px;
        }

        .pharmacy-profile {
            display: flex;
            align-items: center;
            gap: 15px;
            margin-bottom: 22px;
            padding-bottom: 18px;
            border-bottom: 1px solid #edf0f1;
        }

        .pharmacy-logo {
            width: 58px;
            height: 58px;
            border-radius: 10px;
            background: #e7f7f3;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #00a98f;
            font-size: 23px;
            overflow: hidden;
        }

        .pharmacy-logo img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .pharmacy-profile h3 {
            font-size: 17px;
            color: #173f3a;
            margin-bottom: 5px;
        }

        .pharmacy-profile span {
            font-size: 13px;
            color: #7b8588;
        }

        .details {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px 25px;
        }

        .detail-item {
            display: flex;
            gap: 12px;
        }

        .detail-icon {
            width: 34px;
            height: 34px;
            border-radius: 8px;
            background: #f0faf8;
            color: #00a98f;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .detail-content small {
            display: block;
            color: #899397;
            font-size: 11px;
            margin-bottom: 4px;
        }

        .detail-content strong {
            display: block;
            color: #334448;
            font-size: 13px;
            font-weight: 600;
        }

        .full-width {
            grid-column: 1 / -1;
        }

        .order-items {
            margin-bottom: 20px;
        }

        .order-item {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 13px 0;
            border-bottom: 1px solid #edf0f1;
        }

        .medicine-info {
            min-width: 0;
        }

        .medicine-name {
            font-size: 13px;
            font-weight: 600;
            color: #334448;
            margin-bottom: 4px;
        }

        .medicine-meta {
            color: #8a9498;
            font-size: 11px;
        }

        .item-price {
            text-align: right;
            white-space: nowrap;
        }

        .item-price strong {
            display: block;
            font-size: 13px;
            color: #173f3a;
        }

        .item-price span {
            font-size: 11px;
            color: #8a9498;
        }

        .total-box {
            margin-top: 20px;
            padding-top: 18px;
            border-top: 2px solid #e9eeee;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 9px;
            color: #667276;
            font-size: 13px;
        }

        .total-row.grand {
            margin-top: 13px;
            padding-top: 14px;
            border-top: 1px solid #edf0f1;
            color: #173f3a;
            font-size: 19px;
            font-weight: 700;
        }

        .payment-title {
            font-size: 14px;
            font-weight: 600;
            color: #334448;
            margin-bottom: 12px;
        }

        .payment-option {
            position: relative;
            margin-bottom: 11px;
        }

        .payment-option input {
            position: absolute;
            opacity: 0;
        }

        .payment-label {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 15px;
            border: 1px solid #dfe5e6;
            border-radius: 9px;
            cursor: pointer;
            transition: 0.2s;
        }

        .payment-label:hover {
            border-color: #00a98f;
            background: #f8fcfb;
        }

        .payment-option input:checked + .payment-label {
            border-color: #00a98f;
            background: #effaf7;
        }

        .radio-circle {
            width: 18px;
            height: 18px;
            border: 2px solid #b7c1c3;
            border-radius: 50%;
            position: relative;
            flex-shrink: 0;
        }

        .payment-option input:checked
        + .payment-label
        .radio-circle {
            border-color: #00a98f;
        }

        .payment-option input:checked
        + .payment-label
        .radio-circle::after {
            content: "";
            position: absolute;
            width: 8px;
            height: 8px;
            background: #00a98f;
            border-radius: 50%;
            top: 3px;
            left: 3px;
        }

        .payment-icon {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1f5f5;
            color: #42615d;
            font-size: 16px;
        }

        .payment-info strong {
            display: block;
            color: #344448;
            font-size: 13px;
            margin-bottom: 3px;
        }

        .payment-info span {
            display: block;
            color: #8b9699;
            font-size: 11px;
        }

        .actions {
            display: flex;
            gap: 10px;
            margin-top: 22px;
        }

        .btn {
            border: none;
            border-radius: 8px;
            padding: 13px 18px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: 0.2s;
        }

        .btn-cancel {
            flex: 0.7;
            background: #f2f4f4;
            color: #667276;
        }

        .btn-cancel:hover {
            background: #e8ebeb;
        }

        .btn-payment {
            flex: 1.3;
            background: #00a98f;
            color: #ffffff;
        }

        .btn-payment:hover {
            background: #008f79;
        }

        .btn-payment:disabled {
            opacity: 0.7;
            cursor: not-allowed;
        }

        .notice {
            padding: 11px 13px;
            border-radius: 7px;
            font-size: 12px;
            margin-bottom: 18px;
        }

        .error {
            background: #fff0f0;
            color: #b42318;
            border: 1px solid #ffd3d3;
        }

        .success {
            background: #effaf5;
            color: #087443;
            border: 1px solid #c8efdc;
        }

        .security-note {
            margin-top: 17px;
            text-align: center;
            color: #929b9e;
            font-size: 11px;
        }

        .security-note i {
            color: #00a98f;
            margin-right: 4px;
        }

        @media (max-width: 850px) {

            .checkout-grid {
                grid-template-columns: 1fr;
            }

            .details {
                grid-template-columns: 1fr;
            }

            .full-width {
                grid-column: auto;
            }
        }

        @media (max-width: 500px) {

            .page-wrapper {
                padding: 20px 15px;
            }

            .card-body {
                padding: 17px;
            }

            .actions {
                flex-direction: column-reverse;
            }

            .btn-cancel,
            .btn-payment {
                flex: 1;
                width: 100%;
            }
        }

    </style>

</head>

<body>

<div class="page-wrapper">

    <div class="page-header">

        <h1>Place Order</h1>

        <p>
            Review your pharmacy details and select your preferred payment method.
        </p>

    </div>

    <?php if ($error_message): ?>

        <div class="notice error">

            <i class="fa-solid fa-circle-exclamation"></i>

            <?= htmlspecialchars($error_message) ?>

        </div>

    <?php endif; ?>

    <?php if ($success_message): ?>

        <div class="notice success">

            <i class="fa-solid fa-circle-check"></i>

            <?= htmlspecialchars($success_message) ?>

        </div>

    <?php endif; ?>


    <form method="POST" id="orderForm">

        <div class="checkout-grid">

            <!-- LEFT SIDE -->

            <div>

                <div class="card">

                    <div class="card-header">

                        <i class="fa-solid fa-hospital"></i>

                        <h2>Pharmacy Details</h2>

                    </div>

                    <div class="card-body">

                        <div class="pharmacy-profile">

                            <div class="pharmacy-logo">

                                <?php if (!empty($pharmacy['logo'])): ?>

                                    <img
                                        src="<?= htmlspecialchars($pharmacy['logo']) ?>"
                                        alt="Pharmacy Logo"
                                    >

                                <?php else: ?>

                                    <i class="fa-solid fa-prescription-bottle-medical"></i>

                                <?php endif; ?>

                            </div>

                            <div>

                                <h3>
                                    <?= htmlspecialchars($pharmacy['name']) ?>
                                </h3>

                                <span>
                                    Registration No:
                                    <?= htmlspecialchars($pharmacy['registration_no']) ?>
                                </span>

                            </div>

                        </div>


                        <div class="details">

                            <div class="detail-item">

                                <div class="detail-icon">
                                    <i class="fa-solid fa-phone"></i>
                                </div>

                                <div class="detail-content">

                                    <small>Phone</small>

                                    <strong>
                                        <?= htmlspecialchars($pharmacy['phone']) ?>
                                    </strong>

                                </div>

                            </div>


                            <div class="detail-item">

                                <div class="detail-icon">
                                    <i class="fa-solid fa-envelope"></i>
                                </div>

                                <div class="detail-content">

                                    <small>Email</small>

                                    <strong>
                                        <?= htmlspecialchars($pharmacy['email']) ?>
                                    </strong>

                                </div>

                            </div>


                            <div class="detail-item">

                                <div class="detail-icon">
                                    <i class="fa-solid fa-file-invoice"></i>
                                </div>

                                <div class="detail-content">

                                    <small>PAN Number</small>

                                    <strong>
                                        <?= htmlspecialchars($pharmacy['pan_no']) ?>
                                    </strong>

                                </div>

                            </div>


                            <div class="detail-item">

                                <div class="detail-icon">
                                    <i class="fa-solid fa-location-dot"></i>
                                </div>

                                <div class="detail-content">

                                    <small>Location</small>

                                    <strong>
                                        <?= htmlspecialchars($pharmacy['municipality']) ?>,
                                        <?= htmlspecialchars($pharmacy['district']) ?>
                                    </strong>

                                </div>

                            </div>


                            <div class="detail-item full-width">

                                <div class="detail-icon">
                                    <i class="fa-solid fa-map-location-dot"></i>
                                </div>

                                <div class="detail-content">

                                    <small>Address</small>

                                    <strong>

                                        Ward
                                        <?= htmlspecialchars($pharmacy['ward']) ?>,

                                        <?= htmlspecialchars($pharmacy['street'] ?? '') ?>,

                                        <?= htmlspecialchars($pharmacy['municipality']) ?>,

                                        <?= htmlspecialchars($pharmacy['district']) ?>,

                                        <?= htmlspecialchars($pharmacy['province']) ?>

                                    </strong>

                                </div>

                            </div>

                        </div>

                    </div>

                </div>

            </div>


            <!-- RIGHT SIDE -->

            <div>

                <!-- ORDER SUMMARY -->

                <div class="card">

                    <div class="card-header">

                        <i class="fa-solid fa-receipt"></i>

                        <h2>Order Summary</h2>

                    </div>

                    <div class="card-body">

                        <div class="order-items">

                            <?php foreach ($cartItems as $item): ?>

                                <div class="order-item">

                                    <div class="medicine-info">

                                        <div class="medicine-name">

                                            <?= htmlspecialchars($item['brand_name']) ?>

                                            <?php if (!empty($item['strength'])): ?>

                                                <?= htmlspecialchars($item['strength']) ?>

                                            <?php endif; ?>

                                        </div>

                                        <div class="medicine-meta">

                                            <?= htmlspecialchars($item['generic_name']) ?>

                                            · Qty:
                                            <?= (int) $item['order_quantity'] ?>

                                        </div>

                                    </div>

                                    <div class="item-price">

                                        <strong>
                                            NPR
                                            <?= number_format($item['item_total'], 2) ?>
                                        </strong>

                                        <span>
                                            NPR
                                            <?= number_format($item['unit_price'], 2) ?>
                                            / unit
                                        </span>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>


                        <div class="total-box">

                            <div class="total-row">

                                <span>Subtotal</span>

                                <span>
                                    NPR <?= number_format($grandTotal, 2) ?>
                                </span>

                            </div>

                            <div class="total-row">

                                <span>Delivery</span>

                                <span>Free</span>

                            </div>

                            <div class="total-row grand">

                                <span>Total</span>

                                <span>
                                    NPR <?= number_format($grandTotal, 2) ?>
                                </span>

                            </div>

                        </div>

                    </div>

                </div>


                <!-- PAYMENT -->

                <div
                    class="card"
                    style="margin-top: 20px;"
                >

                    <div class="card-header">

                        <i class="fa-solid fa-credit-card"></i>

                        <h2>Payment Method</h2>

                    </div>

                    <div class="card-body">

                        <div class="payment-title">
                            Choose how you want to pay
                        </div>


                        <!-- COD -->

                        <div class="payment-option">

                            <input
                                type="radio"
                                name="payment_method"
                                id="cod"
                                value="cod"
                                checked
                            >

                            <label
                                for="cod"
                                class="payment-label"
                            >

                                <div class="radio-circle"></div>

                                <div class="payment-icon">
                                    <i class="fa-solid fa-truck"></i>
                                </div>

                                <div class="payment-info">

                                    <strong>
                                        Cash on Delivery
                                    </strong>

                                    <span>
                                        Pay when the order is delivered.
                                    </span>

                                </div>

                            </label>

                        </div>


                        <!-- ESEWA -->

                        <div class="payment-option">

                            <input
                                type="radio"
                                name="payment_method"
                                id="esewa"
                                value="esewa"
                            >

                            <label
                                for="esewa"
                                class="payment-label"
                            >

                                <div class="radio-circle"></div>

                                <div class="payment-icon">
                                    <i class="fa-solid fa-wallet"></i>
                                </div>

                                <div class="payment-info">

                                    <strong>
                                        eSewa
                                    </strong>

                                    <span>
                                        Pay securely using eSewa.
                                    </span>

                                </div>

                            </label>

                        </div>


                        <!-- BUTTONS -->

                        <div class="actions">

                            <a
                                href="purchase_cart.php"
                                class="btn btn-cancel"
                            >

                                <i class="fa-solid fa-arrow-left"></i>

                                Cancel

                            </a>

                            <button
                                type="submit"
                                class="btn btn-payment"
                                id="paymentButton"
                            >

                                <i class="fa-solid fa-lock"></i>

                                <span id="buttonText">
                                    Place Order
                                </span>

                            </button>

                        </div>


                        <div class="security-note">

                            <i class="fa-solid fa-shield-halved"></i>

                            Your order information is securely processed.

                        </div>

                    </div>

                </div>

            </div>

        </div>

    </form>

</div>


<script>

    const codRadio = document.getElementById('cod');
    const esewaRadio = document.getElementById('esewa');
    const buttonText = document.getElementById('buttonText');
    const paymentButton = document.getElementById('paymentButton');
    const orderForm = document.getElementById('orderForm');

    /*
    |--------------------------------------------------------------------------
    | UPDATE BUTTON TEXT
    |--------------------------------------------------------------------------
    */

    function updateButton() {

        if (esewaRadio.checked) {

            buttonText.textContent = 'Pay with eSewa';

        } else {

            buttonText.textContent = 'Place Order';

        }
    }

    codRadio.addEventListener(
        'change',
        updateButton
    );

    esewaRadio.addEventListener(
        'change',
        updateButton
    );

    updateButton();


    /*
    |--------------------------------------------------------------------------
    | PREVENT DOUBLE SUBMISSION
    |--------------------------------------------------------------------------
    */

    orderForm.addEventListener(
        'submit',
        function () {

            paymentButton.disabled = true;

            paymentButton.style.opacity = '0.7';

            paymentButton.style.cursor = 'not-allowed';

            if (esewaRadio.checked) {

                buttonText.textContent =
                    'Connecting to eSewa...';

            } else {

                buttonText.textContent =
                    'Placing Order...';

            }

        }
    );

</script>

</body>

</html>