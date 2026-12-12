<?php
session_start();

$title = "Supplier Reports";
require_once __DIR__ . '/../../config/conn.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection is not available. Please check config/conn.php.');
}

$userId = (int) $_SESSION['user_id'];

// Find the active supplier company belonging to this account.
$supplierStmt = $conn->prepare("SELECT id, name FROM supply_companies WHERE user_id = ? AND status = 'active' LIMIT 1");
$supplierStmt->bind_param('i', $userId);
$supplierStmt->execute();
$supplier = $supplierStmt->get_result()->fetch_assoc();
$supplierStmt->close();

if (!$supplier) {
    http_response_code(403);
    exit('Your supplier account is not active or is not linked to a supplier company.');
}

$supplierId = (int) $supplier['id'];

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'Rs. ' . number_format((float) ($value ?? 0), 2);
}

// Default to the current month. Accept only valid YYYY-MM-DD dates.
$today = date('Y-m-d');
$firstDay = date('Y-m-01');
$startDate = $_GET['start_date'] ?? $firstDay;
$endDate = $_GET['end_date'] ?? $today;
$statusFilter = $_GET['status'] ?? 'all';
$allowedStatuses = ['all', 'pending', 'processing', 'delivered', 'cancelled'];

$dateValidator = static function ($date): bool {
    if (!is_string($date)) {
        return false;
    }
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date;
};

if (!$dateValidator($startDate))
    $startDate = $firstDay;
if (!$dateValidator($endDate))
    $endDate = $today;
if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'all';
}

// Reusable date/status filter. Supplier scoping is applied separately in every query.
$filterSql = "DATE(o.order_date) BETWEEN ? AND ? AND (? = 'all' OR so.status = ?)";

// Summary counts. This query does not join line items, so order counts are not duplicated.
$summarySql = "SELECT
    COUNT(*) AS total_orders,
    COALESCE(SUM(so.status = 'delivered'), 0) AS delivered_orders,
    COALESCE(SUM(so.status = 'pending'), 0) AS pending_orders,
    COALESCE(SUM(so.status = 'processing'), 0) AS processing_orders,
    COALESCE(SUM(so.status = 'cancelled'), 0) AS cancelled_orders
FROM supplier_orders so
INNER JOIN orders o ON o.id = so.order_id
WHERE so.supplier_id = ? AND $filterSql";
$summaryStmt = $conn->prepare($summarySql);
$summaryStmt->bind_param('issss', $supplierId, $startDate, $endDate, $statusFilter, $statusFilter);
$summaryStmt->execute();
$summary = $summaryStmt->get_result()->fetch_assoc() ?: [];
$summaryStmt->close();

// Revenue is counted only for delivered supplier orders.
$revenueSql = "SELECT COALESCE(SUM(oi.quantity * oi.unit_price), 0) AS total_sales
FROM supplier_orders so
INNER JOIN orders o ON o.id = so.order_id
INNER JOIN orders_items oi ON oi.supplier_order_id = so.id
WHERE so.supplier_id = ? AND so.status = 'delivered'
AND DATE(o.order_date) BETWEEN ? AND ?
AND (? = 'all' OR so.status = ?)";
$revenueStmt = $conn->prepare($revenueSql);
$revenueStmt->bind_param('issss', $supplierId, $startDate, $endDate, $statusFilter, $statusFilter);
$revenueStmt->execute();
$revenueRow = $revenueStmt->get_result()->fetch_assoc() ?: [];
$totalSales = (float) ($revenueRow['total_sales'] ?? 0);
$revenueStmt->close();

// Sales report grouped by order date. Only delivered supplier orders count as sales.
// This report is intentionally independent of the order-status filter above.
$salesReportSql = "SELECT
    DATE(o.order_date) AS sales_date,
    COUNT(DISTINCT so.id) AS delivered_orders,
    COALESCE(SUM(oi.quantity), 0) AS items_sold,
    COALESCE(SUM(oi.quantity * oi.unit_price), 0) AS sales_amount
FROM supplier_orders so
INNER JOIN orders o ON o.id = so.order_id
INNER JOIN orders_items oi ON oi.supplier_order_id = so.id
WHERE so.supplier_id = ?
  AND so.status = 'delivered'
  AND DATE(o.order_date) BETWEEN ? AND ?
GROUP BY DATE(o.order_date)
ORDER BY sales_date DESC";
$salesReportStmt = $conn->prepare($salesReportSql);
$salesReportStmt->bind_param('iss', $supplierId, $startDate, $endDate);
$salesReportStmt->execute();
$salesReportResult = $salesReportStmt->get_result();
$salesReport = [];
while ($row = $salesReportResult->fetch_assoc()) {
    $salesReport[] = $row;
}
$salesReportStmt->close();

// Order report. Item totals are aggregated per supplier order to avoid duplicate order rows.
$ordersSql = "SELECT
    so.id AS supplier_order_id,
    o.id AS order_id,
    o.order_date,
    so.status,
    so.payment_status,
    o.payment_method,
    p.name AS pharmacy_name,
    COALESCE(items.order_total, 0) AS order_total
FROM supplier_orders so
INNER JOIN orders o ON o.id = so.order_id
INNER JOIN pharmacies p ON p.id = o.p_id
LEFT JOIN (
    SELECT supplier_order_id, SUM(quantity * unit_price) AS order_total
    FROM orders_items
    GROUP BY supplier_order_id
) items ON items.supplier_order_id = so.id
WHERE so.supplier_id = ? AND $filterSql
ORDER BY o.order_date DESC, so.id DESC";
$ordersStmt = $conn->prepare($ordersSql);
$ordersStmt->bind_param('issss', $supplierId, $startDate, $endDate, $statusFilter, $statusFilter);
$ordersStmt->execute();
$ordersResult = $ordersStmt->get_result();
$orders = [];
while ($row = $ordersResult->fetch_assoc()) {
    $orders[] = $row;
}
$ordersStmt->close();

// CSV export uses the same filtered, supplier-scoped order data.
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="supplier-orders-report-' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Supplier Order ID', 'Main Order ID', 'Date', 'Pharmacy', 'Order Status', 'Payment Method', 'Payment Status', 'Order Total (NPR)']);
    foreach ($orders as $order) {
        fputcsv($output, [
            $order['supplier_order_id'],
            $order['order_id'],
            $order['order_date'],
            $order['pharmacy_name'],
            ucfirst($order['status']),
            strtoupper((string) ($order['payment_method'] ?? 'Not specified')),
            ucfirst((string) ($order['payment_status'] ?? 'unpaid')),
            number_format((float) $order['order_total'], 2, '.', '')
        ]);
    }
    fclose($output);
    exit;
}

$baseQuery = http_build_query([
    'start_date' => $startDate,
    'end_date' => $endDate,
    'status' => $statusFilter,
]);

include __DIR__ . '../partials/header.php';
?>

<style>
    .supplier-reports {
        padding: 24px;
        margin-left: 245px;
        padding-top: 0;
        color: #1f2937;
    }

    .reports-heading {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 16px;
        flex-wrap: wrap;
        margin-bottom: 22px;
    }

    .reports-heading h1 {
        margin: 0 0 6px;
        font-size: 26px;
        font-weight: 700;
    }

    .reports-heading p {
        margin: 0;
        color: #64748b;
    }

    .reports-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 10px 14px;
        border: 1px solid #dbe3ea;
        border-radius: 8px;
        background: #fff;
        color: #334155;
        text-decoration: none;
        cursor: pointer;
        font-size: 14px;
    }

    .reports-btn.primary {
        background: #00B894;
        border-color: #00B894;
        color: #fff;
    }

    .reports-filters {
        display: flex;
        align-items: end;
        flex-wrap: wrap;
        gap: 12px;
        padding: 16px;
        margin-bottom: 20px;
        background: #fff;
        border: 1px solid #e5eaf0;
        border-radius: 12px;
    }

    .reports-filters label {
        display: block;
        margin-bottom: 6px;
        color: #475569;
        font-size: 13px;
        font-weight: 600;
    }

    .reports-filters input,
    .reports-filters select {
        min-height: 40px;
        padding: 8px 10px;
        border: 1px solid #d7dee7;
        border-radius: 7px;
        background: #fff;
        color: #1f2937;
    }

    .report-cards {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 16px;
        margin-bottom: 22px;
    }

    .report-card {
        background: #fff;
        border: 1px solid #e5eaf0;
        border-radius: 12px;
        padding: 18px;
        min-width: 0;
    }

    .report-card-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        color: #64748b;
        font-size: 13px;
    }

    .report-card-icon {
        display: grid;
        place-items: center;
        width: 38px;
        height: 38px;
        border-radius: 10px;
        background: #e8fbf5;
        color: #00a982;
        font-size: 18px;
    }

    .report-card strong {
        display: block;
        margin-top: 14px;
        font-size: 25px;
        color: #111827;
        overflow-wrap: anywhere;
    }

    .report-card small {
        display: block;
        margin-top: 5px;
        color: #64748b;
    }

    .report-panel {
        background: #fff;
        border: 1px solid #e5eaf0;
        border-radius: 12px;
        overflow: hidden;
        margin-bottom: 22px;
    }

    .report-panel-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        padding: 18px 20px;
        border-bottom: 1px solid #edf0f4;
        flex-wrap: wrap;
    }

    .report-panel-header h2 {
        margin: 0;
        font-size: 17px;
        font-weight: 700;
    }

    .report-table-wrap {
        width: 100%;
        overflow-x: auto;
    }

    .report-table {
        width: 100%;
        border-collapse: collapse;
        white-space: nowrap;
    }

    .report-table th,
    .report-table td {
        padding: 13px 16px;
        text-align: left;
        border-bottom: 1px solid #edf0f4;
        font-size: 13px;
    }

    .report-table th {
        color: #64748b;
        font-weight: 600;
        background: #f8fafc;
    }

    .report-table tr:last-child td {
        border-bottom: 0;
    }

    .status-pill {
        display: inline-block;
        border-radius: 20px;
        padding: 5px 9px;
        font-size: 12px;
        font-weight: 600;
        text-transform: capitalize;
        background: #f1f5f9;
        color: #475569;
    }

    .status-delivered,
    .status-paid {
        background: #dcfce7;
        color: #166534;
    }

    .status-pending,
    .status-unpaid {
        background: #fef3c7;
        color: #92400e;
    }

    .status-processing,
    .status-pending-payment {
        background: #dbeafe;
        color: #1d4ed8;
    }

    .status-cancelled,
    .status-failed {
        background: #fee2e2;
        color: #991b1b;
    }

    .empty-report {
        padding: 32px 16px;
        text-align: center;
        color: #64748b;
    }

    .report-note {
        color: #64748b;
        font-size: 12px;
        margin: 0 0 16px;
    }

    @media(max-width:1050px) {
        .report-cards {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    @media(max-width:600px) {
        .supplier-reports {
            padding: 14px;
        }

        .report-cards {
            grid-template-columns: 1fr;
        }

        .reports-filters>div {
            width: 100%;
        }

        .reports-filters input,
        .reports-filters select {
            width: 100%;
        }
    }

    @media print {

        .reports-filters,
        .reports-actions,
        .sidebar,
        header {
            display: none !important;
        }

        .supplier-reports {
            padding: 0;
        }

        .report-panel,
        .report-card {
            break-inside: avoid;
        }
    }
</style>

<main class="supplier-reports">
    <div class="reports-heading">
        <div>
            <h1>Reports</h1>
            <p>Review your order performance and delivered sales, <?= e($supplier['name']) ?>.</p>
        </div>
        <div class="reports-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
            <button type="button" class="reports-btn" onclick="window.print()"><i class="fas fa-print"></i>
                Print</button>
            <a class="reports-btn primary" href="?<?= e($baseQuery) ?>&export=csv"><i class="fas fa-file-csv"></i>
                Export CSV</a>
        </div>
    </div>

    <form class="reports-filters" method="GET" action="">
        <div>
            <label for="start_date">From date</label>
            <input type="date" id="start_date" name="start_date" value="<?= e($startDate) ?>" required>
        </div>
        <div>
            <label for="end_date">To date</label>
            <input type="date" id="end_date" name="end_date" value="<?= e($endDate) ?>" required>
        </div>
        <div>
            <label for="status">Order status</label>
            <select id="status" name="status">
                <?php foreach ($allowedStatuses as $statusOption): ?>
                    <option value="<?= e($statusOption) ?>" <?= $statusFilter === $statusOption ? 'selected' : '' ?>>
                        <?= e(ucfirst($statusOption === 'all' ? 'All statuses' : $statusOption)) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="reports-btn primary" type="submit"><i class="fas fa-filter"></i> Apply Filters</button>
        <a class="reports-btn" href="report">Reset</a>
    </form>

    <p class="report-note">Sales revenue includes delivered supplier orders only. Order totals are calculated from saved
        item quantities and unit prices.</p>

    <section class="report-cards" aria-label="Report summary">
        <article class="report-card">
            <div class="report-card-top"><span>Delivered Sales</span><span class="report-card-icon"><i
                        class="fas fa-wallet"></i></span></div>
            <strong><?= e(money($totalSales)) ?></strong>
            <small>Delivered orders in the selected date range</small>
        </article>
        <article class="report-card">
            <div class="report-card-top"><span>Total Orders</span><span class="report-card-icon"><i
                        class="fas fa-shopping-bag"></i></span></div>
            <strong><?= number_format((int) ($summary['total_orders'] ?? 0)) ?></strong>
            <small>Matching supplier orders</small>
        </article>
        <article class="report-card">
            <div class="report-card-top"><span>Delivered Orders</span><span class="report-card-icon"><i
                        class="fas fa-check-circle"></i></span></div>
            <strong><?= number_format((int) ($summary['delivered_orders'] ?? 0)) ?></strong>
            <small>Successfully delivered</small>
        </article>
        <article class="report-card">
            <div class="report-card-top"><span>Pending Orders</span><span class="report-card-icon"><i
                        class="fas fa-clock"></i></span></div>
            <strong><?= number_format((int) ($summary['pending_orders'] ?? 0)) ?></strong>
            <small>Awaiting supplier action</small>
        </article>
    </section>

    <section class="report-panel">
        <div class="report-panel-header">
            <h2>Order Report</h2>
            <span style="color:#64748b;font-size:13px;"><?= count($orders) ?> record(s)</span>
        </div>
        <div class="report-table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Supplier Order</th>
                        <th>Order Date</th>
                        <th>Pharmacy</th>
                        <th>Order Total</th>
                        <th>Order Status</th>
                        <th>Payment Method</th>
                        <th>Payment Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$orders): ?>
                        <tr>
                            <td colspan="7" class="empty-report">No orders found for the selected filters.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $order): ?>
                            <?php
                            $orderStatusClass = 'status-' . strtolower((string) $order['status']);
                            $paymentStatus = strtolower((string) ($order['payment_status'] ?? 'unpaid'));
                            $paymentStatusClass = 'status-' . $paymentStatus;
                            $paymentMethod = strtolower((string) ($order['payment_method'] ?? ''));
                            ?>
                            <tr>
                                <td>#<?= (int) $order['supplier_order_id'] ?></td>
                                <td><?= e(date('d M Y, h:i A', strtotime($order['order_date']))) ?></td>
                                <td><?= e($order['pharmacy_name']) ?></td>
                                <td><?= e(money($order['order_total'])) ?></td>
                                <td><span class="status-pill <?= e($orderStatusClass) ?>"><?= e($order['status']) ?></span></td>
                                <td><?= e($paymentMethod !== '' ? strtoupper($paymentMethod) : 'Not specified') ?></td>
                                <td><span class="status-pill <?= e($paymentStatusClass) ?>"><?= e($paymentStatus) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="report-panel">
        <div class="report-panel-header">
            <h2>Sales Report</h2>
            <span style="color:#64748b;font-size:13px;">Delivered orders only</span>
        </div>
        <div class="report-table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th>Sales Date</th>
                        <th>Delivered Orders</th>
                        <th>Items Sold</th>
                        <th>Sales Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$salesReport): ?>
                        <tr>
                            <td colspan="4" class="empty-report">No delivered sales found for the selected date range.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($salesReport as $salesRow): ?>
                            <tr>
                                <td><?= e(date('d M Y', strtotime($salesRow['sales_date']))) ?></td>
                                <td><?= number_format((int) $salesRow['delivered_orders']) ?></td>
                                <td><?= number_format((int) $salesRow['items_sold']) ?></td>
                                <td><strong><?= e(money($salesRow['sales_amount'])) ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<?php include 'partials/footer.php'; ?>