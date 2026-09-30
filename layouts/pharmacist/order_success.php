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
| GET ORDER ID
|--------------------------------------------------------------------------
*/
$order_id = isset($_GET['order_id']) ? (int) $_GET['order_id'] : 0;

if ($order_id <= 0) {
    header("Location: purchase.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| GET ORDER DETAILS
|--------------------------------------------------------------------------
*/
$sql = "
    SELECT 
        o.id,
        o.order_date,
        o.status,
        o.notes,
        COALESCE(SUM(oi.quantity * oi.unit_price), 0) AS total_amount,
        COUNT(oi.id) AS total_items
    FROM orders o
    LEFT JOIN supplier_orders so 
        ON so.order_id = o.id
    LEFT JOIN orders_items oi 
        ON oi.supplier_order_id = so.id
    WHERE o.id = ?
    AND o.p_id = ?
    GROUP BY o.id, o.order_date, o.status, o.notes
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database error: " . $conn->error);
}

$stmt->bind_param("ii", $order_id, $user_id);
$stmt->execute();

$result = $stmt->get_result();
$order = $result->fetch_assoc();

$stmt->close();

/*
|--------------------------------------------------------------------------
| ORDER NOT FOUND
|--------------------------------------------------------------------------
*/
if (!$order) {
    header("Location: purchase.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| PAYMENT METHOD
|--------------------------------------------------------------------------
|
| If your orders table doesn't have payment_method yet,
| this will simply display "Not specified".
|
*/
$payment_method = "Not specified";

if (!empty($order['notes'])) {
    $notes_lower = strtolower($order['notes']);

    if (strpos($notes_lower, 'esewa') !== false) {
        $payment_method = "eSewa";
    } elseif (strpos($notes_lower, 'cod') !== false) {
        $payment_method = "Cash on Delivery";
    }
}

/*
|--------------------------------------------------------------------------
| STATUS
|--------------------------------------------------------------------------
*/
$status = strtolower($order['status']);

$status_text = ucfirst($status);

if ($status === 'pending') {
    $status_class = 'pending';
} elseif ($status === 'processing') {
    $status_class = 'processing';
} elseif ($status === 'delivered') {
    $status_class = 'delivered';
} elseif ($status === 'cancelled') {
    $status_class = 'cancelled';
} else {
    $status_class = 'pending';
}

/*
|--------------------------------------------------------------------------
| FORMAT DATE
|--------------------------------------------------------------------------
*/
$order_date = date("d M Y, h:i A", strtotime($order['order_date']));
$total_amount = number_format((float)$order['total_amount'], 2);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Order Successful | Pharmalyze</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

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
            font-family: 'Inter', sans-serif;
            background: #f8fafc;
            color: #1e293b;
        }

        .success-wrapper {
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 40px 20px;
        }

        .success-card {
            width: 100%;
            max-width: 720px;
            background: #ffffff;
            border-radius: 18px;
            padding: 45px;
            box-shadow: 0 10px 35px rgba(15, 23, 42, 0.08);
            text-align: center;
        }

        /* SUCCESS ICON */

        .success-icon {
            width: 82px;
            height: 82px;
            margin: 0 auto 22px;
            border-radius: 50%;
            background: #e8f8f3;
            color: #00B894;
            display: flex;
            justify-content: center;
            align-items: center;
            font-size: 38px;
        }

        .success-card h1 {
            font-size: 28px;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 10px;
        }

        .success-message {
            color: #64748b;
            font-size: 15px;
            line-height: 1.6;
            margin-bottom: 30px;
        }

        /* ORDER INFO */

        .order-info {
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            text-align: left;
            overflow: hidden;
            margin-bottom: 30px;
        }

        .order-header {
            background: #f8fafc;
            padding: 17px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e2e8f0;
        }

        .order-header span:first-child {
            font-size: 14px;
            color: #64748b;
        }

        .order-id {
            font-weight: 700;
            color: #0984E3;
        }

        .details {
            padding: 20px;
        }

        .detail-row {
            display: flex;
            justify-content: space-between;
            gap: 20px;
            padding: 13px 0;
            border-bottom: 1px solid #f1f5f9;
        }

        .detail-row:last-child {
            border-bottom: none;
        }

        .detail-label {
            color: #64748b;
            font-size: 14px;
        }

        .detail-value {
            color: #0f172a;
            font-size: 14px;
            font-weight: 600;
            text-align: right;
        }

        .total-row {
            margin-top: 5px;
            padding-top: 17px;
        }

        .total-row .detail-label {
            font-weight: 600;
            color: #334155;
        }

        .total-row .detail-value {
            font-size: 20px;
            color: #00B894;
        }

        /* STATUS */

        .status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
        }

        .status.pending {
            background: #fff7ed;
            color: #ea580c;
        }

        .status.processing {
            background: #eff6ff;
            color: #2563eb;
        }

        .status.delivered {
            background: #ecfdf5;
            color: #059669;
        }

        .status.cancelled {
            background: #fef2f2;
            color: #dc2626;
        }

        /* BUTTONS */

        .actions {
            display: flex;
            justify-content: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 12px 20px;
            border-radius: 9px;
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
            transition: 0.2s ease;
        }

        .btn-primary {
            background: #00B894;
            color: #ffffff;
        }

        .btn-primary:hover {
            background: #00a884;
        }

        .btn-secondary {
            background: #ffffff;
            color: #334155;
            border: 1px solid #cbd5e1;
        }

        .btn-secondary:hover {
            background: #f8fafc;
        }

        /* SMALL NOTE */

        .bottom-note {
            margin-top: 25px;
            font-size: 12px;
            color: #94a3b8;
        }

        @media (max-width: 600px) {

            .success-card {
                padding: 30px 20px;
            }

            .success-card h1 {
                font-size: 24px;
            }

            .order-header {
                align-items: flex-start;
                flex-direction: column;
                gap: 5px;
            }

            .detail-row {
                flex-direction: column;
                gap: 5px;
            }

            .detail-value {
                text-align: left;
            }

            .btn {
                width: 100%;
            }
        }
    </style>
</head>

<body>

<div class="success-wrapper">

    <div class="success-card">

        <!-- SUCCESS ICON -->

        <div class="success-icon">
            <i class="fa-solid fa-check"></i>
        </div>

        <h1>Order Placed Successfully!</h1>

        <p class="success-message">
            Your order has been successfully placed.
            You can track your order from your orders section.
        </p>

        <!-- ORDER INFORMATION -->

        <div class="order-info">

            <div class="order-header">

                <span>Order ID</span>

                <span class="order-id">
                    #ORD-<?php echo str_pad($order['id'], 5, '0', STR_PAD_LEFT); ?>
                </span>

            </div>

            <div class="details">

                <div class="detail-row">

                    <span class="detail-label">
                        <i class="fa-regular fa-calendar"></i>
                        Order Date
                    </span>

                    <span class="detail-value">
                        <?php echo htmlspecialchars($order_date); ?>
                    </span>

                </div>

                <div class="detail-row">

                    <span class="detail-label">
                        <i class="fa-solid fa-box"></i>
                        Items
                    </span>

                    <span class="detail-value">
                        <?php echo (int)$order['total_items']; ?>
                    </span>

                </div>

                <div class="detail-row">

                    <span class="detail-label">
                        <i class="fa-solid fa-credit-card"></i>
                        Payment Method
                    </span>

                    <span class="detail-value">
                        <?php echo htmlspecialchars($payment_method); ?>
                    </span>

                </div>

                <div class="detail-row">

                    <span class="detail-label">
                        <i class="fa-solid fa-truck"></i>
                        Order Status
                    </span>

                    <span class="detail-value">

                        <span class="status <?php echo $status_class; ?>">

                            <?php if ($status === 'pending'): ?>

                                <i class="fa-regular fa-clock"></i>

                            <?php elseif ($status === 'processing'): ?>

                                <i class="fa-solid fa-spinner"></i>

                            <?php elseif ($status === 'delivered'): ?>

                                <i class="fa-solid fa-check"></i>

                            <?php else: ?>

                                <i class="fa-solid fa-xmark"></i>

                            <?php endif; ?>

                            <?php echo htmlspecialchars($status_text); ?>

                        </span>

                    </span>

                </div>

                <div class="detail-row total-row">

                    <span class="detail-label">
                        Total Amount
                    </span>

                    <span class="detail-value">
                        NPR <?php echo $total_amount; ?>
                    </span>

                </div>

            </div>

        </div>

        <!-- ACTION BUTTONS -->

        <div class="actions">

            <a
                href="order.php"
                class="btn btn-primary"
            >
                <i class="fa-solid fa-receipt"></i>
                View My Orders
            </a>

            <a
                href="purchase.php"
                class="btn btn-secondary"
            >
                <i class="fa-solid fa-cart-shopping"></i>
                Continue Shopping
            </a>

        </div>

        <p class="bottom-note">
            Thank you for using Pharmalyze.
        </p>

    </div>

</div>

</body>
</html>