<?php

session_start();

require_once __DIR__ . '/../../config/conn.php';

if (!isset($_SESSION['user_id'])) {

    header("Location: ../../sign_in");

    exit;

}

$user_id = (int) $_SESSION['user_id'];

// Find the logged-in supplier's company.
$supplier_stmt = mysqli_prepare(

    $conn,

    "SELECT id FROM supply_companies WHERE user_id = ? LIMIT 1"

);

mysqli_stmt_bind_param($supplier_stmt, "i", $user_id);

mysqli_stmt_execute($supplier_stmt);

$supplier_result = mysqli_stmt_get_result($supplier_stmt);

$supplier = mysqli_fetch_assoc($supplier_result);

if (!$supplier) {

    http_response_code(403);

    exit("Supplier account not found.");

}

$supplier_id = (int) $supplier['id'];

$supplier_order_id = filter_input(

    INPUT_GET,

    'id',

    FILTER_VALIDATE_INT

);

if (!$supplier_order_id || $supplier_order_id < 1) {

    http_response_code(400);

    exit("Invalid order ID.");

}

$success = '';

$error = '';

// Verify that this supplier owns the requested order and load payment info.
$check_stmt = mysqli_prepare(
    $conn,
    "SELECT
        so.id,
        so.order_id,
        so.status,
        so.payment_status,
        o.payment_method
     FROM supplier_orders so
     INNER JOIN orders o ON o.id = so.order_id
     WHERE so.id = ? AND so.supplier_id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param($check_stmt, "ii", $supplier_order_id, $supplier_id);
mysqli_stmt_execute($check_stmt);
$check_result = mysqli_stmt_get_result($check_stmt);
$supplier_order = mysqli_fetch_assoc($check_result);

if (!$supplier_order) {
    http_response_code(404);
    exit("Order not found or access denied.");
}

// Create a CSRF token for both update forms.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Handle order status or COD payment status update.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';
    $current_status = $supplier_order['status'];

    if (
        !is_string($csrf_token) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $error = "Invalid request. Please refresh the page.";
    } elseif ($action === 'payment') {
        $new_payment_status = $_POST['payment_status'] ?? '';
        $current_payment_status = $supplier_order['payment_status'];
        $payment_method = strtolower((string) $supplier_order['payment_method']);

        // Suppliers can confirm COD cash receipt only. Online payments must
        // be confirmed by the verified payment gateway response.
        if ($payment_method !== 'cod') {
            $error = "Only Cash on Delivery payments can be updated by the supplier.";
        } elseif ($current_status !== 'delivered') {
            $error = "COD payment can be marked as paid only after the order is delivered.";
        } elseif ($current_payment_status !== 'unpaid') {
            $error = "Only an unpaid COD order can be marked as paid.";
        } elseif ($new_payment_status !== 'paid') {
            $error = "Invalid payment status.";
        } else {
            // Enforce the delivery and COD rules in the database query too,
            // so a forged POST request cannot bypass the page checks.
            $payment_stmt = mysqli_prepare(
                $conn,
                "UPDATE supplier_orders so
                 INNER JOIN orders o ON o.id = so.order_id
                 SET so.payment_status = 'paid'
                 WHERE so.id = ?
                   AND so.supplier_id = ?
                   AND so.status = 'delivered'
                   AND so.payment_status = 'unpaid'
                   AND LOWER(o.payment_method) = 'cod'"
            );

            mysqli_stmt_bind_param(
                $payment_stmt,
                "ii",
                $supplier_order_id,
                $supplier_id
            );

            mysqli_stmt_execute($payment_stmt);

            if (mysqli_stmt_affected_rows($payment_stmt) === 1) {
                header(
                    "Location: order_details?id=" .
                    $supplier_order_id . "&payment_updated=1"
                );
                exit;
            }

            $error = "Payment status could not be updated. Confirm that this COD order is delivered and still unpaid, then refresh the page.";
        }
    } elseif ($action === 'order_status') {

        $new_status = $_POST['status'] ?? '';

        // Define the allowed order status transitions.
        $allowed_transitions = [
            'pending' => ['processing', 'cancelled'],
            'processing' => ['delivered', 'cancelled']
        ];

        // Validate the requested status change.
        if (
            !isset($allowed_transitions[$current_status]) ||
            !in_array($new_status, $allowed_transitions[$current_status], true)
        ) {
            $error = "Invalid order status change.";

        } elseif ($new_status === 'delivered') {

            // Delivery involves multiple stock updates, so use a transaction.
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

            try {

                $conn->begin_transaction();

                // 1. Lock the order and verify that it is still processing.
                $lock_stmt = mysqli_prepare(
                    $conn,
                    "SELECT so.status, o.p_id
                 FROM supplier_orders so
                 INNER JOIN orders o ON o.id = so.order_id
                 WHERE so.id = ? AND so.supplier_id = ?
                 FOR UPDATE"
                );

                mysqli_stmt_bind_param($lock_stmt, "ii", $supplier_order_id, $supplier_id);
                mysqli_stmt_execute($lock_stmt);

                $locked_order = mysqli_fetch_assoc(
                    mysqli_stmt_get_result($lock_stmt)
                );

                if (!$locked_order || $locked_order['status'] !== 'processing') {
                    throw new Exception("Order is no longer available for delivery.");
                }

                $pharmacy_id = (int) $locked_order['p_id'];

                // 2. Lock the pharmacy record to prevent simultaneous stock updates.
                $pharmacy_stmt = mysqli_prepare(
                    $conn,
                    "SELECT id FROM pharmacies WHERE id = ? FOR UPDATE"
                );

                mysqli_stmt_bind_param($pharmacy_stmt, "i", $pharmacy_id);
                mysqli_stmt_execute($pharmacy_stmt);

                if (!mysqli_fetch_assoc(mysqli_stmt_get_result($pharmacy_stmt))) {
                    throw new Exception("Pharmacy not found.");
                }

                // 3. Get all medicines included in this supplier order.
                $items_stmt = mysqli_prepare(
                    $conn,
                    "SELECT oi.quantity, sm.batch_id
                 FROM orders_items oi
                 INNER JOIN supplier_medicine sm ON sm.sm_id = oi.sm_id
                 WHERE oi.supplier_order_id = ?
                   AND sm.s_id = ?
                 ORDER BY sm.batch_id, oi.id
                 FOR UPDATE"
                );

                mysqli_stmt_bind_param($items_stmt, "ii", $supplier_order_id, $supplier_id);
                mysqli_stmt_execute($items_stmt);

                $items_result = mysqli_stmt_get_result($items_stmt);

                if (mysqli_num_rows($items_result) === 0) {
                    throw new Exception("No medicines found in this order.");
                }

                // 4. Process each medicine in the order.
                while ($item = mysqli_fetch_assoc($items_result)) {

                    $quantity = (int) $item['quantity'];
                    $batch_id = (int) $item['batch_id'];

                    if ($quantity <= 0) {
                        throw new Exception("Invalid medicine quantity.");
                    }

                    // Lock and get the supplier's batch information.
                    $batch_stmt = mysqli_prepare(
                        $conn,
                        "SELECT *
                     FROM batches
                     WHERE id = ?
                     FOR UPDATE"
                    );

                    mysqli_stmt_bind_param($batch_stmt, "i", $batch_id);
                    mysqli_stmt_execute($batch_stmt);

                    $batch = mysqli_fetch_assoc(
                        mysqli_stmt_get_result($batch_stmt)
                    );

                    if (!$batch) {
                        throw new Exception("Supplier batch not found.");
                    }

                    // Deduct the delivered quantity from supplier stock.
                    // The quantity condition prevents negative stock.
                    $deduct_stmt = mysqli_prepare(
                        $conn,
                        "UPDATE batches
                     SET quantity = quantity - ?
                     WHERE id = ? AND quantity >= ?"
                    );

                    mysqli_stmt_bind_param(
                        $deduct_stmt,
                        "iii",
                        $quantity,
                        $batch_id,
                        $quantity
                    );

                    mysqli_stmt_execute($deduct_stmt);

                    if (mysqli_stmt_affected_rows($deduct_stmt) !== 1) {
                        throw new Exception(
                            "Insufficient supplier stock for batch " . $batch['batch_number']
                        );
                    }

                    // 5. Check whether the pharmacy already has the same batch.
                    $pharmacy_batch_stmt = mysqli_prepare(
                        $conn,
                        "SELECT b.id
                     FROM pharmacies_medicine pm
                     INNER JOIN batches b ON b.id = pm.batch_id
                     WHERE pm.p_id = ?
                       AND b.medicine_id = ?
                       AND b.batch_number = ?
                       AND b.mfg_date <=> ?
                       AND b.expiry_date <=> ?
                     LIMIT 1
                     FOR UPDATE"
                    );

                    mysqli_stmt_bind_param(
                        $pharmacy_batch_stmt,
                        "iisss",
                        $pharmacy_id,
                        $batch['medicine_id'],
                        $batch['batch_number'],
                        $batch['mfg_date'],
                        $batch['expiry_date']
                    );

                    mysqli_stmt_execute($pharmacy_batch_stmt);

                    $existing_batch = mysqli_fetch_assoc(
                        mysqli_stmt_get_result($pharmacy_batch_stmt)
                    );

                    if ($existing_batch) {

                        // 6. If the batch exists, simply increase its quantity.
                        $pharmacy_batch_id = (int) $existing_batch['id'];

                        $add_stmt = mysqli_prepare(
                            $conn,
                            "UPDATE batches
                         SET quantity = quantity + ?
                         WHERE id = ?"
                        );

                        mysqli_stmt_bind_param(
                            $add_stmt,
                            "ii",
                            $quantity,
                            $pharmacy_batch_id
                        );

                        mysqli_stmt_execute($add_stmt);

                    } else {

                        // 7. Otherwise, create a separate batch for the pharmacy.
                        $insert_stmt = mysqli_prepare(
                            $conn,
                            "INSERT INTO batches (
                            medicine_id,
                            batch_number,
                            mfg_date,
                            expiry_date,
                            cost_price,
                            selling_price,
                            quantity,
                            status
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                        );

                        mysqli_stmt_bind_param(
                            $insert_stmt,
                            "isssssis",
                            $batch['medicine_id'],
                            $batch['batch_number'],
                            $batch['mfg_date'],
                            $batch['expiry_date'],
                            $batch['cost_price'],
                            $batch['selling_price'],
                            $quantity,
                            $batch['status']
                        );

                        mysqli_stmt_execute($insert_stmt);

                        // Get the newly created pharmacy batch ID.
                        $pharmacy_batch_id = mysqli_insert_id($conn);

                        // Link the new batch with the pharmacy.
                        $link_stmt = mysqli_prepare(
                            $conn,
                            "INSERT INTO pharmacies_medicine (p_id, batch_id)
                         VALUES (?, ?)"
                        );

                        mysqli_stmt_bind_param(
                            $link_stmt,
                            "ii",
                            $pharmacy_id,
                            $pharmacy_batch_id
                        );

                        mysqli_stmt_execute($link_stmt);
                    }
                }

                // 8. Mark the order as delivered after all stock updates succeed.
                $deliver_stmt = mysqli_prepare(
                    $conn,
                    "UPDATE supplier_orders
                 SET status = 'delivered'
                 WHERE id = ?
                   AND supplier_id = ?
                   AND status = 'processing'"
                );

                mysqli_stmt_bind_param(
                    $deliver_stmt,
                    "ii",
                    $supplier_order_id,
                    $supplier_id
                );

                mysqli_stmt_execute($deliver_stmt);

                if (mysqli_stmt_affected_rows($deliver_stmt) !== 1) {
                    throw new Exception("Could not update delivery status.");
                }

                // 9. Commit all changes together.
                $conn->commit();

                header("Location: order_details.php?id=" . $supplier_order_id . "&updated=1");
                exit;

            } catch (Throwable $e) {

                // If anything fails, undo every database change.
                $conn->rollback();

                error_log("Order delivery error: " . $e->getMessage());

                $error = $e->getMessage();
            }

        } else {

            // For processing or cancellation, only the order status needs updating.
            // The WHERE condition prevents overwriting a status changed by another request.
            $update_stmt = mysqli_prepare(
                $conn,
                "UPDATE supplier_orders
             SET status = ?
             WHERE id = ?
               AND supplier_id = ?
               AND status = ?"
            );

            mysqli_stmt_bind_param(
                $update_stmt,
                "siis",
                $new_status,
                $supplier_order_id,
                $supplier_id,
                $current_status
            );

            mysqli_stmt_execute($update_stmt);

            if (mysqli_stmt_affected_rows($update_stmt) === 1) {

                header("Location: order_details.php?id=" . $supplier_order_id . "&updated=1");
                exit;

            } else {
                $error = "The order status changed or could not be updated.";
            }
        }
    } else {
        $error = "Invalid update action.";
    }
}

if (isset($_GET['updated'])) {
    $success = "Order status successfully.";
} elseif (isset($_GET['payment_updated'])) {
    $success = "Payment status updated successfully.";
}

// Fetch order, pharmacy and supplier-order details.
$detail_stmt = mysqli_prepare(

    $conn,

    "SELECT

        so.id AS supplier_order_id,

        so.order_id,

        so.status,

        so.notes,

        so.payment_status,

        o.payment_method,

        so.created_at AS supplier_order_date,

        o.created_at AS order_date,

        p.name AS pharmacy_name,
        p.registration_no AS pharmacy_registration_no,
        p.email AS pharmacy_email,
        p.phone AS pharmacy_phone,
        p.province AS pharmacy_province,
        p.district AS pharmacy_district,
        p.municipality AS pharmacy_municipality,
        p.ward AS pharmacy_ward,
        p.street AS pharmacy_street

     FROM supplier_orders so

     INNER JOIN orders o ON o.id = so.order_id

     LEFT JOIN pharmacies p ON p.id = o.p_id

     WHERE so.id = ? AND so.supplier_id = ?

     LIMIT 1"

);

mysqli_stmt_bind_param(

    $detail_stmt,

    "ii",

    $supplier_order_id,

    $supplier_id

);

mysqli_stmt_execute($detail_stmt);

$detail_result = mysqli_stmt_get_result($detail_stmt);

$order = mysqli_fetch_assoc($detail_result);

if (!$order) {

    http_response_code(404);

    exit("Order details could not be loaded.");

}

// Fetch medicines belonging to this supplier order.
// Assumes supplier_medicine.batch_id references batches.id,
// and batches.medicine_id references medicines.id.
$items_stmt = mysqli_prepare(
    $conn,
    "SELECT
        oi.id AS item_id,
        oi.quantity,
        oi.unit_price,
        bn.name AS medicine_name,
        gn.name AS generic_name,
        b.batch_number,
        b.expiry_date
    FROM orders_items oi
    INNER JOIN supplier_medicine sm
        ON sm.sm_id = oi.sm_id
    LEFT JOIN batches b
        ON b.id = sm.batch_id
    LEFT JOIN medicines m
        ON m.id = b.medicine_id
    LEFT JOIN brand_names bn
        ON bn.id = m.brand_id
    LEFT JOIN generic_names gn
        ON gn.id = m.generic_id
    WHERE oi.supplier_order_id = ?
    ORDER BY oi.id ASC"
);

mysqli_stmt_bind_param(
    $items_stmt,
    "i",
    $supplier_order_id
);

mysqli_stmt_execute($items_stmt);
$items_result = mysqli_stmt_get_result($items_stmt);
$items = [];
$total_amount = 0;
$total_quantity = 0;
while ($item = mysqli_fetch_assoc($items_result)) {
    $item['subtotal'] =
        (float) $item['quantity'] * (float) $item['unit_price'];
    $total_amount += $item['subtotal'];
    $total_quantity += (int) $item['quantity'];
    $items[] = $item;
}

$item_count = count($items);
$status = $order['status'];
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function statusClass(string $status): string
{
    return match ($status) {
        'pending' => 'pending',
        'processing' => 'processing',
        'delivered' => 'delivered',
        'cancelled' => 'cancelled',
        default => 'default',
    };
}

function statusLabel(string $status): string
{
    return ucfirst($status);
}
$title = "Order Details";
include 'partials/header.php';
?>

<style>
    .order-details-page {
        margin-left: 245px;
        padding: 25px 30px;
        background: #f8fafc;
        min-height: calc(100vh - 70px);
        color: #1e293b;
    }

    .details-topbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 16px;
        margin-bottom: 24px;
        flex-wrap: wrap;
    }

    .details-topbar h1 {
        margin: 0;
        font-size: 25px;
        font-weight: 700;
    }

    .details-topbar p {
        color: #64748b;
        margin: 7px 0 0;
        font-size: 14px;
    }

    .back-link {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        text-decoration: none;
        color: #475569;
        border: 1px solid #dbe2ea;
        background: #fff;
        border-radius: 8px;
        padding: 10px 14px;
        font-size: 13px;
        font-weight: 600;
    }

    .back-link:hover {
        color: #059669;
        border-color: #00b894;
    }

    .details-grid {
        display: grid;
        grid-template-columns: minmax(0, 1fr) 310px;
        gap: 20px;
        align-items: start;
    }

    .details-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        margin-bottom: 20px;
        overflow: hidden;
    }

    .card-heading {
        padding: 19px 21px;
        border-bottom: 1px solid #e2e8f0;
    }

    .card-heading h2 {
        font-size: 16px;
        margin: 0;
    }

    .card-body {

        padding: 21px;

    }

    .info-grid {

        display: grid;

        grid-template-columns: repeat(2, minmax(0, 1fr));

        gap: 22px;

    }

    .info-label {

        color: #64748b;

        font-size: 12px;

        margin-bottom: 7px;

    }

    .info-value {

        font-size: 14px;

        font-weight: 600;

        overflow-wrap: anywhere;

    }

    .order-reference {

        color: #0984e3;

        font-weight: 700;

    }

    .status-badge {

        display: inline-flex;

        align-items: center;

        gap: 6px;

        border-radius: 20px;

        padding: 6px 11px;

        font-size: 12px;

        font-weight: 600;

    }

    .status-badge::before {

        content: "";

        width: 6px;

        height: 6px;

        border-radius: 50%;

        background: currentColor;

    }

    .status-badge.pending {

        background: #fff7ed;

        color: #c2410c;

    }

    .status-badge.processing {

        background: #eff6ff;

        color: #1d4ed8;

    }

    .status-badge.delivered {

        background: #ecfdf5;

        color: #047857;

    }

    .status-badge.cancelled {

        background: #fef2f2;

        color: #b91c1c;

    }

    .status-badge.default {

        background: #f1f5f9;

        color: #475569;

    }

    .table-scroll {

        overflow-x: auto;

    }

    .items-table {

        width: 100%;

        border-collapse: collapse;

    }

    .items-table th {

        background: #f8fafc;

        color: #64748b;

        font-size: 11px;

        text-transform: uppercase;

        letter-spacing: .3px;

        text-align: left;

        padding: 13px 18px;

        white-space: nowrap;

    }

    .items-table td {

        padding: 16px 18px;

        border-top: 1px solid #eef2f6;

        font-size: 13px;

        white-space: nowrap;

    }

    .items-table .medicine-name {

        font-weight: 600;

        color: #1e293b;

    }

    .items-table .muted {

        color: #94a3b8;

        font-size: 12px;

        margin-top: 5px;

    }

    .text-right {

        text-align: right !important;

    }

    .summary-row {

        display: flex;

        justify-content: space-between;

        gap: 15px;

        margin-bottom: 15px;

        color: #64748b;

        font-size: 13px;

    }

    .summary-row strong {

        color: #1e293b;

    }

    .summary-total {

        border-top: 1px solid #e2e8f0;

        padding-top: 16px;

        margin-top: 18px;

        font-size: 15px;

        font-weight: 700;

        color: #1e293b;

    }

    .status-select {

        width: 100%;

        height: 43px;

        border: 1px solid #dbe2ea;

        border-radius: 8px;

        padding: 0 12px;

        margin: 10px 0 14px;

        background: #fff;

        color: #334155;

        font-size: 13px;

    }

    .update-btn {

        width: 100%;

        height: 43px;

        background: #00b894;

        color: #fff;

        border: 0;

        border-radius: 8px;

        font-weight: 600;

        cursor: pointer;

    }

    .update-btn:hover {

        background: #00a383;

    }

    .update-btn:disabled {

        background: #cbd5e1;

        cursor: not-allowed;

    }

    .notice {

        border-radius: 8px;

        padding: 13px 15px;

        margin-bottom: 18px;

        font-size: 13px;

    }

    .notice.success {

        color: #047857;

        background: #ecfdf5;

        border: 1px solid #a7f3d0;

    }

    .notice.error {

        color: #b91c1c;

        background: #fef2f2;

        border: 1px solid #fecaca;

    }

    .helper-text {

        color: #64748b;

        font-size: 12px;

        line-height: 1.6;

        margin: 12px 0 0;

    }

    .empty-items {

        text-align: center;

        color: #64748b;

        padding: 30px 15px;

        font-size: 13px;

    }

    @media (max-width: 1100px) {

        .details-grid {

            grid-template-columns: 1fr;

        }

    }

    @media (max-width: 650px) {

        .order-details-page {

            margin-left: 0;

            padding: 20px 14px;

        }

        .details-topbar h1 {

            font-size: 22px;

        }

        .info-grid {

            grid-template-columns: 1fr;

        }

    }
</style>

<div class="order-details-page">

    <div class="details-topbar">

        <div>

            <h1>Order Details</h1>

            <p>Review order details, delivery progress, and payment status.</p>

        </div>

        <a href="order.php" class="back-link">

            <i class="fa-solid fa-arrow-left"></i>

            Back to Orders

        </a>

    </div>

    <?php if ($success): ?>

        <div class="notice success">

            <i class="fa-solid fa-circle-check"></i>

            <?= e($success) ?>

        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="notice error">

            <i class="fa-solid fa-circle-exclamation"></i>

            <?= e($error) ?>

        </div>

    <?php endif; ?>

    <div class="details-grid">

        <div class="details-main">

            <section class="details-card">

                <div class="card-heading">

                    <h2>Order Information</h2>

                </div>

                <div class="card-body">

                    <div class="info-grid">

                        <div>

                            <div class="info-label">Supplier Order ID</div>

                            <div class="info-value order-reference">

                                #ORD-<?= str_pad(

                                    (string) $order['supplier_order_id'],

                                    4,

                                    '0',

                                    STR_PAD_LEFT

                                ) ?>

                            </div>

                        </div>

                        <div>

                            <div class="info-label">Pharmacy Order ID</div>

                            <div class="info-value">

                                #ORD-<?= str_pad(

                                    (string) $order['order_id'],

                                    4,

                                    '0',

                                    STR_PAD_LEFT

                                ) ?>

                            </div>

                        </div>

                        <div>

                            <div class="info-label">Pharmacy</div>

                            <div class="info-value">

                                <?= e($order['pharmacy_name'] ?? 'Unknown Pharmacy') ?>

                            </div>

                        </div>

                        <div>

                            <div class="info-label">Order Date</div>

                            <div class="info-value">

                                <?= e(date(

                                    'M d, Y h:i A',

                                    strtotime($order['order_date'])

                                )) ?>

                            </div>

                        </div>

                        <div>

                            <div class="info-label">Current Status</div>

                            <div class="info-value">

                                <span class="status-badge <?= e(statusClass($status)) ?>">

                                    <?= e(statusLabel($status)) ?>

                                </span>

                            </div>

                        </div>

                        <div>

                            <div class="info-label">Items Ordered</div>

                            <div class="info-value">

                                <?= $item_count ?> item<?= $item_count === 1 ? '' : 's' ?>

                            </div>

                        </div>

                    </div>

                </div>

            </section>

            <section class="details-card">

                <div class="card-heading">

                    <h2>Pharmacy Delivery Information</h2>

                </div>

                <div class="card-body">

                    <div class="info-grid">

                        <div>
                            <div class="info-label">Pharmacy Name</div>
                            <div class="info-value"><?= e($order['pharmacy_name'] ?? 'Unknown Pharmacy') ?></div>
                        </div>

                        <div>
                            <div class="info-label">Registration Number</div>
                            <div class="info-value"><?= e($order['pharmacy_registration_no'] ?? '—') ?></div>
                        </div>

                        <div>
                            <div class="info-label">Contact Phone</div>
                            <div class="info-value">
                                <?php if (!empty($order['pharmacy_phone'])): ?>
                                    <a href="tel:<?= e($order['pharmacy_phone']) ?>"><?= e($order['pharmacy_phone']) ?></a>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </div>
                        </div>

                        <div>
                            <div class="info-label">Email</div>
                            <div class="info-value">
                                <?php if (!empty($order['pharmacy_email'])): ?>
                                    <a
                                        href="mailto:<?= e($order['pharmacy_email']) ?>"><?= e($order['pharmacy_email']) ?></a>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </div>
                        </div>

                        <div style="grid-column: 1 / -1;">
                            <div class="info-label">Delivery Address</div>
                            <div class="info-value">
                                <?= e(implode(', ', array_filter([
                                    $order['pharmacy_street'] ?? '',
                                    !empty($order['pharmacy_ward']) ? 'Ward ' . $order['pharmacy_ward'] : '',
                                    $order['pharmacy_municipality'] ?? '',
                                    $order['pharmacy_district'] ?? '',
                                    $order['pharmacy_province'] ?? '',
                                ], static fn($part) => trim((string) $part) !== '')) ?: 'Address not available') ?>
                            </div>
                        </div>

                    </div>

                    <p class="helper-text">This information is taken from the pharmacy's current profile. If the
                        pharmacy updates its address, this page will show the updated address for existing orders too.
                    </p>

                </div>

            </section>

            <section class="details-card">

                <div class="card-heading">

                    <h2>Ordered Medicines</h2>

                </div>

                <div class="table-scroll">

                    <table class="items-table">

                        <thead>

                            <tr>

                                <th>Medicine</th>

                                <th>Batch</th>

                                <th>Expiry</th>

                                <th>Qty</th>

                                <th>Unit Price</th>

                                <th class="text-right">Subtotal</th>

                            </tr>

                        </thead>

                        <tbody>

                            <?php if (!empty($items)): ?>

                                <?php foreach ($items as $item): ?>

                                    <tr>

                                        <td>

                                            <div class="medicine-name">

                                                <?= e($item['medicine_name'] ?? 'Medicine unavailable') ?>

                                            </div>

                                            <div class="muted">

                                                <?= e($item['generic_name'] ?? '') ?>

                                            </div>

                                        </td>

                                        <td>

                                            <?= e($item['batch_number'] ?? '—') ?>

                                        </td>

                                        <td>

                                            <?= !empty($item['expiry_date'])

                                                ? e(date(

                                                    'M Y',

                                                    strtotime($item['expiry_date'])

                                                ))

                                                : '—' ?>

                                        </td>

                                        <td><?= (int) $item['quantity'] ?></td>

                                        <td>

                                            NPR <?= number_format(

                                                (float) $item['unit_price'],

                                                2

                                            ) ?>

                                        </td>

                                        <td class="text-right">

                                            <strong>

                                                NPR <?= number_format(

                                                    $item['subtotal'],

                                                    2

                                                ) ?>

                                            </strong>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>

                                    <td colspan="6" class="empty-items">

                                        No medicine items were found for this order.

                                    </td>

                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

            <?php if (!empty($order['notes'])): ?>

                <section class="details-card">

                    <div class="card-heading">

                        <h2>Order Notes</h2>

                    </div>

                    <div class="card-body">

                        <?= nl2br(e($order['notes'])) ?>

                    </div>

                </section>

            <?php endif; ?>

        </div>

        <aside class="details-sidebar">

            <section class="details-card">

                <div class="card-heading">

                    <h2>Order Summary</h2>

                </div>

                <div class="card-body">

                    <div class="summary-row">

                        <span>Medicine types</span>

                        <strong><?= $item_count ?></strong>

                    </div>

                    <div class="summary-row">

                        <span>Total quantity</span>

                        <strong><?= $total_quantity ?></strong>

                    </div>

                    <div class="summary-row summary-total">

                        <span>Total Amount</span>

                        <strong>

                            NPR <?= number_format($total_amount, 2) ?>

                        </strong>

                    </div>

                </div>

            </section>

            <section class="details-card">
                <div class="card-heading">
                    <h2>Payment Information</h2>
                </div>

                <div class="card-body">
                    <div class="info-grid">
                        <div>
                            <div class="info-label">Payment Method</div>
                            <div class="info-value">
                                <?= e(strtoupper((string) ($order['payment_method'] ?? 'Not specified'))) ?>
                            </div>
                        </div>
                        <div>
                            <div class="info-label">Payment Status</div>
                            <div class="info-value">
                                <?php
                                $payment_status = strtolower((string) ($order['payment_status'] ?? 'unpaid'));
                                $payment_badge_class = match ($payment_status) {
                                    'paid' => 'paid',
                                    'pending' => 'payment-pending',
                                    'failed' => 'failed',
                                    default => 'unpaid',
                                };
                                ?>
                                <span class="status-badge <?= e($payment_badge_class) ?>">
                                    <?= e(ucfirst($payment_status)) ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <?php if (strtolower((string) ($order['payment_method'] ?? '')) === 'cod'): ?>
                        <?php if ($payment_status === 'paid'): ?>
                            <p class="helper-text">Payment has been marked as received. Contact the administrator if this needs
                                correction.</p>
                        <?php elseif ($status === 'delivered' && $payment_status === 'unpaid'): ?>
                            <form method="POST" action="order_details.php?id=<?= (int) $supplier_order_id ?>"
                                style="margin-top: 20px;">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="payment">
                                <input type="hidden" name="payment_status" value="paid">
                                <button type="submit" class="update-btn"
                                    onclick="return confirm('Confirm that you have delivered this order and received the COD cash payment?');">
                                    <i class="fa-solid fa-circle-check"></i>
                                    Mark Payment as Paid
                                </button>
                            </form>
                            <p class="helper-text">
                                You can mark COD as paid only after delivery and after you have actually received the cash.
                            </p>
                        <?php else: ?>
                            <p class="helper-text">
                                COD payment can be marked as paid only after the order is delivered. No payment update is
                                available while the order is pending, processing, or cancelled.
                            </p>
                        <?php endif; ?>
                    <?php else: ?>
                        <p class="helper-text">
                            Online payment status is controlled by verified payment confirmation and cannot be changed
                            manually by the supplier.
                        </p>
                    <?php endif; ?>
                </div>
            </section>

            <section class="details-card">

                <div class="card-heading">

                    <h2>Update Order Status</h2>

                </div>

                <div class="card-body">

                    <?php

                    $next_statuses = [

                        'pending' => ['processing', 'cancelled'],

                        'processing' => ['delivered', 'cancelled'],

                    ];

                    $options = $next_statuses[$status] ?? [];

                    ?>

                    <?php if (!empty($options)): ?>

                        <form method="POST" action="order_details.php?id=<?= (int) $supplier_order_id ?>">
                            <input type="hidden" name="action" value="order_status">

                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                            <label for="status" class="info-label">

                                Select new status

                            </label>

                            <select name="status" id="status" class="status-select" required>

                                <?php foreach ($options as $option): ?>

                                    <option value="<?= e($option) ?>">

                                        <?= e(statusLabel($option)) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <button type="submit" class="update-btn">

                                <i class="fa-solid fa-arrows-rotate"></i>

                                Update Status

                            </button>

                        </form>

                        <p class="helper-text">

                            Update the status when the order begins processing,

                            is delivered, or needs to be cancelled.

                        </p>

                    <?php else: ?>

                        <p class="helper-text">

                            This order is <?= e($status) ?>.

                            Its status can no longer be changed.

                        </p>

                    <?php endif; ?>

                </div>

            </section>

        </aside>

    </div>

</div>

<?php include 'partials/footer.php'; ?>