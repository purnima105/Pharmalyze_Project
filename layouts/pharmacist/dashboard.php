
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$title = "Pharmacist Dashboard";

require_once __DIR__ . '/../../config/conn.php';

// Get logged-in pharmacist's pharmacy
$user_id = (int) ($_SESSION['user_id'] ?? 0);

$stmt = $conn->prepare(
    "SELECT id FROM pharmacies WHERE user_id = ? LIMIT 1"
);
$stmt->bind_param("i", $user_id);
$stmt->execute();

$pharmacy = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pharmacy) {
    die("Pharmacy record not found. Please log in again.");
}

$pharmacy_id = (int) $pharmacy['id'];

// Helper function for card counts
function getDashboardCount($conn, $sql, $pharmacy_id)
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $pharmacy_id);
    $stmt->execute();

    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int) ($result['total'] ?? 0);
}

//  Total distinct medicines
$totalMedicines = getDashboardCount(
    $conn,
    "SELECT COUNT(DISTINCT b.medicine_id) AS total
     FROM pharmacies_medicine pm
     JOIN batches b ON b.id = pm.batch_id
     WHERE pm.p_id = ?",
    $pharmacy_id
);

//  Total available stock quantity
$totalStock = getDashboardCount(
    $conn,
    "SELECT COALESCE(SUM(b.quantity), 0) AS total
     FROM pharmacies_medicine pm
     JOIN batches b ON b.id = pm.batch_id
     WHERE pm.p_id = ?
       AND b.expiry_date >= CURDATE()
       AND b.status = 'active'
       AND b.quantity > 0",
    $pharmacy_id
);

//  Low-stock medicines
$lowStock = getDashboardCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM (
         SELECT m.id
         FROM pharmacies_medicine pm
         JOIN batches b ON b.id = pm.batch_id
         JOIN medicines m ON m.id = b.medicine_id
         WHERE pm.p_id = ?
           AND b.expiry_date >= CURDATE()
           AND b.status = 'active'
           AND m.status = 'active'
         GROUP BY m.id, m.min_stock_level
         HAVING SUM(b.quantity) <= m.min_stock_level
     ) AS low_medicines",
    $pharmacy_id
);

//  Medicines expiring within 30 days
$expiringMedicines = getDashboardCount(
    $conn,
    "SELECT COUNT(DISTINCT b.medicine_id) AS total
     FROM pharmacies_medicine pm
     JOIN batches b ON b.id = pm.batch_id
     WHERE pm.p_id = ?
       AND b.expiry_date BETWEEN CURDATE()
           AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
       AND b.status = 'active'
       AND b.quantity > 0",
    $pharmacy_id
);

//  Medicines with expired stock
$expiredMedicines = getDashboardCount(
    $conn,
    "SELECT COUNT(DISTINCT b.medicine_id) AS total
     FROM pharmacies_medicine pm
     JOIN batches b ON b.id = pm.batch_id
     WHERE pm.p_id = ?
       AND b.expiry_date < CURDATE()
       AND b.status = 'active'
       AND b.quantity > 0",
    $pharmacy_id
);

include 'partials/header.php';
?>

<link rel="stylesheet" href="../../config/dashboard.css">

<div class="main-dashboard">

    <h2>Pharmacist Dashboard</h2>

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

    </div>

</div>

<?php include 'partials/footer.php'; ?>
