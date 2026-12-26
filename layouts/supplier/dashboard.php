<?php
$title = "Supplier Dashboard";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../config/conn.php';

// Authentication
if (!isset($_SESSION['user_id'], $_SESSION['user_role'])) {
    header("Location: ../../sign_in");
    exit;
}

if (strtolower(trim($_SESSION['user_role'])) !== 'supplier') {
    header("Location: ../../sign_in");
    exit;
}

$user_id = (int) $_SESSION['user_id'];

// Check supplier account and document verification
$stmt = $conn->prepare("
    SELECT
        sc.id AS supplier_id,
        sc.status AS supplier_status,
        bd.verification_status
    FROM supply_companies sc
    LEFT JOIN business_documents bd
        ON bd.supplier_id = sc.id
    WHERE sc.user_id = ?
    LIMIT 1
");

$stmt->bind_param("i", $user_id);
$stmt->execute();

$result = $stmt->get_result();
$supplier = $result->fetch_assoc();

$stmt->close();

// Supplier record does not exist
if (!$supplier) {
    header("Location: add_supplier");
    exit;
}

// Allow dashboard access only when both conditions are satisfied
if (
    $supplier['supplier_status'] !== 'active' ||
    $supplier['verification_status'] !== 'verified'
) {
    header("Location: ../common/pending");
    exit;
}

$supplier_id = (int) $supplier['supplier_id'];

// Helper function for fetching dashboard counts
function getDashboardCount($conn, $sql, $supplier_id) {

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param("i", $supplier_id);
    $stmt->execute();
    $stmt->bind_result($count);

    $stmt->fetch();
    $stmt->close();

    return (int) ($count ?? 0);
}

// Default values
$totalMedicines = 0;
$totalStock = 0;
$lowStock = 0;
$expiringMedicines = 0;
$expiredMedicines = 0;
$ordersReceived = 0;

if ($supplier_id > 0) {

    // 1. Total Medicines supplied
    $totalMedicines = getDashboardCount(
        $conn,
        "SELECT COUNT(DISTINCT m.id)
         FROM supplier_medicine sm
         INNER JOIN batches b ON sm.batch_id = b.id
         INNER JOIN medicines m ON b.medicine_id = m.id
         WHERE sm.s_id = ?",
        $supplier_id
    );

    // 2. Total Stock Quantity
    $totalStock = getDashboardCount(
        $conn,
        "SELECT COALESCE(SUM(b.quantity), 0)
         FROM supplier_medicine sm
         INNER JOIN batches b ON sm.batch_id = b.id
         WHERE sm.s_id = ?
         AND b.status = 'active'",
        $supplier_id
    );

    // 3. Low Stock Medicines
    // Compares supplier's total active batch quantity
    // against the medicine's minimum stock level.
    $lowStock = getDashboardCount(
        $conn,
        "SELECT COUNT(*)
         FROM (
             SELECT m.id,
                    m.min_stock_level,
                    SUM(
                        CASE
                            WHEN b.status = 'active' THEN b.quantity
                            ELSE 0
                        END
                    ) AS total_stock
             FROM supplier_medicine sm
             INNER JOIN batches b ON sm.batch_id = b.id
             INNER JOIN medicines m ON b.medicine_id = m.id
             WHERE sm.s_id = ?
             GROUP BY m.id, m.min_stock_level
             HAVING total_stock < m.min_stock_level
         ) AS low_stock_medicines",
        $supplier_id
    );

    // 4. Expiring Medicines (within 30 days)
    $expiringMedicines = getDashboardCount(
        $conn,
        "SELECT COUNT(DISTINCT b.medicine_id)
         FROM supplier_medicine sm
         INNER JOIN batches b ON sm.batch_id = b.id
         WHERE sm.s_id = ?
         AND b.status = 'active'
         AND b.quantity > 0
         AND b.expiry_date BETWEEN CURDATE()
             AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)",
        $supplier_id
    );

    // 5. Expired Medicines
    $expiredMedicines = getDashboardCount(
        $conn,
        "SELECT COUNT(DISTINCT b.medicine_id)
         FROM supplier_medicine sm
         INNER JOIN batches b ON sm.batch_id = b.id
         WHERE sm.s_id = ?
         AND b.status = 'active'
         AND b.quantity > 0
         AND b.expiry_date < CURDATE()",
        $supplier_id
    );

    // 6. Orders Received
    // Excludes items that are still in the cart.
    $ordersReceived = getDashboardCount(
        $conn,
        "SELECT COUNT(*)
         FROM supplier_orders
         WHERE supplier_id = ?
         AND status != 'in_cart'",
        $supplier_id
    );
}

include 'partials/header.php';
?>

<link rel="stylesheet" href="../../config/dashboard.css">

<div class="main-dashboard">

    <h2>Supplier Dashboard</h2>

    <div class="dashboard-content">

        <div class="card blue">
            <i class="fa-solid fa-capsules"></i>
            <div>
                <h4>Total Medicines</h4>
                <h2><?= number_format($totalMedicines) ?></h2>
            </div>
        </div>

        <div class="card purple">
            <i class="fa-solid fa-boxes-stacked"></i>
            <div>
                <h4>Total Stock Quantity</h4>
                <h2><?= number_format($totalStock) ?></h2>
            </div>
        </div>

        <div class="card orange">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <div>
                <h4>Low Stock Medicines</h4>
                <h2><?= number_format($lowStock) ?></h2>
            </div>
        </div>

        <div class="card yellow">
            <i class="fa-solid fa-clock"></i>
            <div>
                <h4>Expiring Medicines</h4>
                <h2><?= number_format($expiringMedicines) ?></h2>
            </div>
        </div>

        <div class="card red">
            <i class="fa-solid fa-ban"></i>
            <div>
                <h4>Expired Medicines</h4>
                <h2><?= number_format($expiredMedicines) ?></h2>
            </div>
        </div>

        <div class="card teal">
            <i class="fa-solid fa-truck-fast"></i>
            <div>
                <h4>Orders Received</h4>
                <h2><?= number_format($ordersReceived) ?></h2>
            </div>
        </div>

    </div>
</div>

<?php include 'partials/footer.php'; ?>
