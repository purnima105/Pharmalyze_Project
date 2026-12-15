<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$title = "Admin Dashboard";

require_once __DIR__ . '/../../config/conn.php';

// Admin authentication
$user_id = (int) ($_SESSION['user_id'] ?? 0);

$authStmt = $conn->prepare(
    "SELECT r.role_name
     FROM users u
     JOIN roles r ON r.id = u.role_id
     WHERE u.id = ?
       AND u.status = 'active'
       AND r.status = 'active'
     LIMIT 1"
);

$authStmt->bind_param("i", $user_id);
$authStmt->execute();

$loggedInUser = $authStmt->get_result()->fetch_assoc();
$authStmt->close();

if (!$loggedInUser || strtolower($loggedInUser['role_name']) !== 'admin') {
    header("Location: /Pharmalyze/auth/sign_in.php");
    exit;
}

// Dashboard count helper
function getAdminCount($conn, $sql)
{
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        return 0;
    }

    $stmt->execute();

    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int) ($result['total'] ?? 0);
}

// Total registered users (Pharmacists + Suppliers)
$totalUsers = getAdminCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM users u
     JOIN roles r ON r.id = u.role_id
     WHERE LOWER(r.role_name) IN ('pharmacist', 'supplier')"
);

// Total pharmacies
$totalPharmacies = getAdminCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM pharmacies"
);

// Total suppliers
$totalSuppliers = getAdminCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM supply_companies"
);

// Pending pharmacy verification
$pendingPharmacies = getAdminCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM pharmacies
     WHERE status = 'pending'"
);

// Pending supplier verification
$pendingSuppliers = getAdminCount(
    $conn,
    "SELECT COUNT(*) AS total
     FROM supply_companies
     WHERE status = 'pending'"
);

include 'partials/header.php';
?>

<link rel="stylesheet" href="../../config/dashboard.css">
<style>
    
/* ================================
   DASHBOARD LOWER SECTION
================================ */

.dashboard-lower {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 22px;
    margin-top: 25px;
    align-items: stretch;
}

/* ================================
   DASHBOARD PANEL
================================ */

.dashboard-panel {
    background: #ffffff;
    border: 1px solid #e2eee9;
    border-radius: 12px;
    padding: 22px;
    min-width: 0;
    transition: box-shadow 0.25s ease;
}

.dashboard-panel:hover {
    box-shadow: 0 5px 18px rgba(0, 184, 148, 0.07);
}

/* ================================
   PANEL HEADER
================================ */

.panel-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 20px;
}

.panel-header h3 {
    font-size: 17px;
    font-weight: 600;
    color: #243b35;
    margin: 0 0 5px;
}

.panel-header p {
    font-size: 13px;
    color: #84958f;
    margin: 0;
}

.panel-header > a {
    color: #00a982;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    transition: color 0.2s ease;
}

.panel-header > a:hover {
    color: #008f6b;
    text-decoration: underline;
}

/* ================================
   ALERT LIST
================================ */

.alert-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.alert-item {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 16px;
    border-radius: 9px;
    background: #f3fbf7;
    border: 1px solid #e4f3eb;
    transition: background 0.2s ease, border-color 0.2s ease;
}

.alert-item:hover {
    background: #eaf8f1;
    border-color: #ccebdd;
}

/* ================================
   ALERT ICON
================================ */

.alert-icon {
    width: 44px;
    height: 44px;
    min-width: 44px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 10px;
    background: #d9f4e7;
    color: #00a982;
    font-size: 18px;
}

/* ================================
   ALERT INFORMATION
================================ */

.alert-info {
    flex: 1;
    min-width: 0;
}

.alert-info strong {
    display: block;
    color: #29443a;
    font-size: 14px;
    font-weight: 600;
    margin-bottom: 5px;
}

.alert-info p {
    color: #82958b;
    font-size: 12px;
    line-height: 1.5;
    margin: 0;
}

/* ================================
   REVIEW LINK
================================ */

.alert-item > a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 8px 15px;
    border-radius: 6px;
    background: #dff5e9;
    color: #009b72;
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    transition: all 0.2s ease;
}

.alert-item > a:hover {
    background: #00b894;
    color: #ffffff;
}

/* ================================
   RESPONSIVE DESIGN
================================ */

@media (max-width: 900px) {
    .dashboard-lower {
        grid-template-columns: 1fr;
        gap: 18px;
    }
}

@media (max-width: 480px) {
    .dashboard-panel {
        padding: 16px;
    }

    .panel-header h3 {
        font-size: 15px;
    }

    .panel-header p {
        font-size: 12px;
    }

    .alert-item {
        gap: 10px;
        padding: 12px;
    }

    .alert-icon {
        width: 38px;
        height: 38px;
        min-width: 38px;
        font-size: 16px;
    }

    .alert-info strong {
        font-size: 12px;
    }

    .alert-info p {
        font-size: 11px;
    }

    .alert-item > a {
        padding: 7px 10px;
        font-size: 11px;
    }
}

</style>

<div class="main-dashboard">

    <h2>Admin Dashboard</h2>

    <!-- DASHBOARD STATISTICS -->
    <div class="dashboard-content">

        <div class="card blue">
            <i class="fa-solid fa-users"></i>
            <div>
                <h4>Total Users</h4>
                <h2><?= number_format($totalUsers) ?></h2>
            </div>
        </div>

        <div class="card purple">
            <i class="fa-solid fa-hospital"></i>
            <div>
                <h4>Total Pharmacies</h4>
                <h2><?= number_format($totalPharmacies) ?></h2>
            </div>
        </div>

        <div class="card teal">
            <i class="fa-solid fa-truck-fast"></i>
            <div>
                <h4>Total Suppliers</h4>
                <h2><?= number_format($totalSuppliers) ?></h2>
            </div>
        </div>

        <div class="card orange">
            <i class="fa-solid fa-hospital-user"></i>
            <div>
                <h4>Pending Pharmacy Verifications</h4>
                <h2><?= number_format($pendingPharmacies) ?></h2>
            </div>
        </div>

        <div class="card red">
            <i class="fa-solid fa-file-circle-exclamation"></i>
            <div>
                <h4>Pending Supplier Verifications</h4>
                <h2><?= number_format($pendingSuppliers) ?></h2>
            </div>
        </div>

    </div>

    <!-- VERIFICATION OVERVIEW -->
    <div class="dashboard-lower">

        <!-- PHARMACY VERIFICATION -->
        <div class="dashboard-panel">

            <div class="panel-header">
                <div>
                    <h3>Pharmacy Verification</h3>
                    <p>Pharmacy registrations awaiting approval</p>
                </div>

                <a href="verifications.php?type=pharmacy">
                    View All
                </a>
            </div>

            <div class="alert-list">

                <div class="alert-item low-stock">

                    <div class="alert-icon">
                        <i class="fa-solid fa-hospital"></i>
                    </div>

                    <div class="alert-info">
                        <strong>Pending Pharmacy Requests</strong>
                        <p>
                            <?= number_format($pendingPharmacies) ?>
                            pharmacy registrations need review.
                        </p>
                    </div>

                    <a href="verifications.php?type=pharmacy">
                        Review
                    </a>

                </div>

            </div>

        </div>

        <!-- SUPPLIER VERIFICATION -->
        <div class="dashboard-panel">

            <div class="panel-header">
                <div>
                    <h3>Supplier Verification</h3>
                    <p>Supplier registrations awaiting approval</p>
                </div>

                <a href="verifications.php?type=supplier">
                    View All
                </a>
            </div>

            <div class="alert-list">

                <div class="alert-item low-stock">

                    <div class="alert-icon">
                        <i class="fa-solid fa-truck-fast"></i>
                    </div>

                    <div class="alert-info">
                        <strong>Pending Supplier Requests</strong>
                        <p>
                            <?= number_format($pendingSuppliers) ?>
                            supplier registrations need review.
                        </p>
                    </div>

                    <a href="verifications.php?type=supplier">
                        Review
                    </a>

                </div>

            </div>

        </div>

    </div>

</div>

<?php include 'partials/footer.php'; ?>