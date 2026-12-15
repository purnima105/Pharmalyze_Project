
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$title = "Admin Dashboard";

require_once __DIR__ . '/../../config/conn.php';

$basePath = '/Pharmalyze/layouts/admin/';

// Admin authentication
if (!isset($_SESSION['user_id'])) {
    header("Location: /Pharmalyze/auth/login.php");
    exit;
}

$adminId = (int) $_SESSION['user_id'];

$authStmt = $conn->prepare("
    SELECT r.role_name
    FROM users u
    JOIN roles r ON u.role_id = r.id
    WHERE u.id = ? AND u.status = 'active'
");
$authStmt->bind_param("i", $adminId);
$authStmt->execute();
$admin = $authStmt->get_result()->fetch_assoc();

if (!$admin || strtolower($admin['role_name']) !== 'admin') {
    header("Location: /Pharmalyze/auth/sign_in.php");
    exit;
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = '';

// Update supplier status
if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['update_status'])) {

    if (!hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        die("Invalid request. Please refresh the page.");
    }

    $supplierId = (int) ($_POST['supplier_id'] ?? 0);
    $newStatus = $_POST['status'] ?? '';

    $allowedStatuses = [
        'pending',
        'active',
        'inactive',
        'suspended'
    ];

    if ($supplierId > 0 && in_array($newStatus, $allowedStatuses, true)) {

        $updateStmt = $conn->prepare("
            UPDATE supply_companies
            SET status = ?
            WHERE id = ?
        ");

        $updateStmt->bind_param("si", $newStatus, $supplierId);

        if ($updateStmt->execute() && $updateStmt->affected_rows >= 0) {
            $message = "Supplier status updated successfully.";
            $messageType = "success";
        } else {
            $message = "Unable to update supplier status.";
            $messageType = "error";
        }

        $updateStmt->close();

    } else {
        $message = "Invalid supplier information.";
        $messageType = "error";
    }
}

// Search and filter
$search = trim($_GET['search'] ?? '');
$statusFilter = $_GET['status'] ?? '';

$allowedFilters = [
    '',
    'pending',
    'active',
    'inactive',
    'suspended'
];

if (!in_array($statusFilter, $allowedFilters, true)) {
    $statusFilter = '';
}

$like = "%{$search}%";

$sql = "
    SELECT
        sc.id,
        sc.name,
        sc.registration_no,
        sc.email,
        sc.phone,
        sc.pan_no,
        sc.province,
        sc.district,
        sc.municipality,
        sc.ward,
        sc.street,
        sc.logo,
        sc.status,
        sc.created_at,
        u.name AS account_name,
        u.status AS account_status
    FROM supply_companies sc
    INNER JOIN users u ON sc.user_id = u.id
    WHERE (
        sc.name LIKE ?
        OR sc.email LIKE ?
        OR sc.phone LIKE ?
        OR sc.pan_no LIKE ?
        OR sc.registration_no LIKE ?
    )
    AND (? = '' OR sc.status = ?)
    ORDER BY sc.created_at DESC
";

$stmt = $conn->prepare($sql);

$stmt->bind_param(
    "sssssss",
    $like,
    $like,
    $like,
    $like,
    $like,
    $statusFilter,
    $statusFilter
);

$stmt->execute();
$suppliers = $stmt->get_result();

// Supplier statistics
$statsQuery = "
    SELECT
        COUNT(*) AS total,
        SUM(status = 'pending') AS pending,
        SUM(status = 'active') AS active,
        SUM(status = 'inactive') AS inactive,
        SUM(status = 'suspended') AS suspended
    FROM supply_companies
";

$stats = $conn->query($statsQuery)->fetch_assoc();

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

include 'partials/header.php';
?>

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', Arial, sans-serif;
            background: #f8fafc;
            color: #1e293b;
        }

        .main-content {
            margin-left: 245px;
            padding: 30px;
            min-height: 100vh;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            flex-wrap: wrap;
            gap: 15px;
        }

        .page-header h1 {
            font-size: 25px;
            color: #0f172a;
            margin-bottom: 7px;
        }

        .page-header p {
            color: #64748b;
            font-size: 14px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 16px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fff;
            padding: 20px;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .stat-icon {
            width: 45px;
            height: 45px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
        }

        .stat-card h3 {
            font-size: 22px;
            margin-bottom: 4px;
        }

        .stat-card p {
            font-size: 12px;
            color: #64748b;
        }

        .blue { background: #e0f2fe; color: #0284c7; }
        .orange { background: #fff7ed; color: #ea580c; }
        .green { background: #dcfce7; color: #16a34a; }
        .gray { background: #f1f5f9; color: #64748b; }
        .red { background: #fee2e2; color: #dc2626; }

        .supplier-panel {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow: hidden;
        }

        .panel-header {
            padding: 20px;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 15px;
        }

        .panel-header h2 {
            font-size: 17px;
        }

        .filters {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .search-box {
            position: relative;
        }

        .search-box i {
            position: absolute;
            left: 12px;
            top: 12px;
            color: #94a3b8;
        }

        .search-box input {
            padding: 10px 12px 10px 35px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            width: 230px;
            outline: none;
        }

        .filters select {
            padding: 10px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            background: #fff;
            outline: none;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        th, td {
            padding: 15px 18px;
            text-align: left;
            border-bottom: 1px solid #f1f5f9;
            font-size: 13px;
        }

        th {
            background: #f8fafc;
            color: #64748b;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        td {
            color: #334155;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        .supplier-info {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .supplier-logo {
            width: 38px;
            height: 38px;
            border-radius: 9px;
            object-fit: cover;
            background: #e0f2fe;
        }

        .supplier-avatar {
            width: 38px;
            height: 38px;
            border-radius: 9px;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #e0f2fe;
            color: #0284c7;
            font-weight: 700;
        }

        .supplier-name {
            font-weight: 600;
            color: #0f172a;
            margin-bottom: 4px;
        }

        .supplier-email {
            font-size: 11px;
            color: #94a3b8;
        }

        .status {
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            text-transform: capitalize;
        }

        .status-pending {
            background: #fff7ed;
            color: #c2410c;
        }

        .status-active {
            background: #dcfce7;
            color: #15803d;
        }

        .status-inactive {
            background: #f1f5f9;
            color: #64748b;
        }

        .status-suspended {
            background: #fee2e2;
            color: #b91c1c;
        }

        .action-buttons {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-view {
            padding: 7px 10px;
            background: #eff6ff;
            color: #2563eb;
            border: none;
            border-radius: 6px;
            cursor: pointer;
        }

        .btn-view:hover {
            background: #dbeafe;
        }

        .status-form {
            display: flex;
            gap: 5px;
        }

        .status-form select {
            padding: 6px;
            border: 1px solid #cbd5e1;
            border-radius: 5px;
            font-size: 11px;
        }

        .btn-update {
            background: #00b894;
            color: white;
            border: none;
            border-radius: 5px;
            padding: 6px 9px;
            cursor: pointer;
        }

        .btn-update:hover {
            background: #009b7c;
        }

        .alert {
            padding: 12px 16px;
            margin-bottom: 20px;
            border-radius: 7px;
            font-size: 13px;
        }

        .alert.success {
            background: #dcfce7;
            color: #166534;
        }

        .alert.error {
            background: #fee2e2;
            color: #991b1b;
        }

        .empty-state {
            padding: 50px 20px;
            text-align: center;
            color: #94a3b8;
        }

        .empty-state i {
            font-size: 35px;
            margin-bottom: 12px;
        }

        .empty-state h3 {
            color: #475569;
            margin-bottom: 7px;
        }

        /* Supplier details modal */

        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, .55);
            z-index: 1000;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .modal.show {
            display: flex;
        }

        .modal-content {
            background: #fff;
            width: 100%;
            max-width: 550px;
            border-radius: 13px;
            overflow: hidden;
            max-height: 90vh;
            overflow-y: auto;
        }

        .modal-header {
            padding: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e2e8f0;
        }

        .modal-header h2 {
            font-size: 18px;
        }

        .close-modal {
            border: none;
            background: none;
            font-size: 23px;
            cursor: pointer;
            color: #64748b;
        }

        .modal-body {
            padding: 22px;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        .detail-item {
            margin-bottom: 18px;
        }

        .detail-item label {
            display: block;
            font-size: 11px;
            color: #94a3b8;
            margin-bottom: 6px;
            text-transform: uppercase;
        }

        .detail-item p {
            font-size: 13px;
            color: #1e293b;
            font-weight: 500;
            overflow-wrap: anywhere;
        }

        @media(max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(3, 1fr);
            }
        }

        @media(max-width: 768px) {
            .main-content {
                margin-left: 0;
                padding: 18px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .search-box input {
                width: 100%;
            }

            .filters {
                width: 100%;
            }

            .filters select {
                flex: 1;
            }
        }

        @media(max-width: 480px) {
            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }

            .stat-card {
                padding: 13px;
            }

            .detail-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }
        }
    </style>

<main class="main-content">

    <div class="page-header">
        <div>
            <h1>Suppliers Management</h1>
            <p>View and manage registered medicine suppliers.</p>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <!-- Statistics -->

    <div class="stats-grid">

        <div class="stat-card">
            <div class="stat-icon blue">
                <i class="fas fa-truck"></i>
            </div>
            <div>
                <h3><?= (int)$stats['total'] ?></h3>
                <p>Total Suppliers</p>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon orange">
                <i class="fas fa-clock"></i>
            </div>
            <div>
                <h3><?= (int)$stats['pending'] ?></h3>
                <p>Pending</p>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon green">
                <i class="fas fa-check-circle"></i>
            </div>
            <div>
                <h3><?= (int)$stats['active'] ?></h3>
                <p>Active</p>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon gray">
                <i class="fas fa-pause-circle"></i>
            </div>
            <div>
                <h3><?= (int)$stats['inactive'] ?></h3>
                <p>Inactive</p>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon red">
                <i class="fas fa-ban"></i>
            </div>
            <div>
                <h3><?= (int)$stats['suspended'] ?></h3>
                <p>Suspended</p>
            </div>
        </div>

    </div>

    <!-- Supplier table -->

    <section class="supplier-panel">

        <div class="panel-header">
            <h2>Registered Suppliers</h2>

            <form method="GET" class="filters">

                <div class="search-box">
                    <i class="fas fa-search"></i>
                    <input
                        type="text"
                        name="search"
                        placeholder="Search supplier..."
                        value="<?= e($search) ?>"
                    >
                </div>

                <select name="status" onchange="this.form.submit()">
                    <option value="">All Status</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>
                        Pending
                    </option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>
                        Active
                    </option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>
                        Inactive
                    </option>
                    <option value="suspended" <?= $statusFilter === 'suspended' ? 'selected' : '' ?>>
                        Suspended
                    </option>
                </select>

            </form>
        </div>

        <div class="table-wrapper">

            <table>
                <thead>
                    <tr>
                        <th>Supplier</th>
                        <th>Phone</th>
                        <th>Registration No.</th>
                        <th>PAN Number</th>
                        <th>Registered Date</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($suppliers->num_rows > 0): ?>

                    <?php while ($row = $suppliers->fetch_assoc()): ?>

                        <tr>

                            <td>
                                <div class="supplier-info">

                                    <?php if (!empty($row['logo'])): ?>
                                        <img
                                            src="<?= e($row['logo']) ?>"
                                            class="supplier-logo"
                                            alt="Supplier logo"
                                        >
                                    <?php else: ?>
                                        <div class="supplier-avatar">
                                            <?= e(strtoupper(substr($row['name'], 0, 1))) ?>
                                        </div>
                                    <?php endif; ?>

                                    <div>
                                        <div class="supplier-name">
                                            <?= e($row['name']) ?>
                                        </div>
                                        <div class="supplier-email">
                                            <?= e($row['email']) ?>
                                        </div>
                                    </div>

                                </div>
                            </td>

                            <td><?= e($row['phone']) ?></td>

                            <td><?= e($row['registration_no']) ?></td>

                            <td><?= e($row['pan_no']) ?></td>

                            <td>
                                <?= date('d M Y', strtotime($row['created_at'])) ?>
                            </td>

                            <td>
                                <span class="status status-<?= e($row['status']) ?>">
                                    <?= e($row['status']) ?>
                                </span>
                            </td>

                            <td>
                                <div class="action-buttons">

                                    <button
                                        type="button"
                                        class="btn-view"
                                        title="View supplier details"

                                        data-name="<?= e($row['name']) ?>"
                                        data-email="<?= e($row['email']) ?>"
                                        data-phone="<?= e($row['phone']) ?>"
                                        data-registration="<?= e($row['registration_no']) ?>"
                                        data-pan="<?= e($row['pan_no']) ?>"
                                        data-province="<?= e($row['province']) ?>"
                                        data-district="<?= e($row['district']) ?>"
                                        data-municipality="<?= e($row['municipality']) ?>"
                                        data-ward="<?= e($row['ward']) ?>"
                                        data-street="<?= e($row['street']) ?>"
                                        data-status="<?= e($row['status']) ?>"
                                        data-date="<?= e(date('d M Y', strtotime($row['created_at']))) ?>"
                                        onclick="showSupplier(this)"
                                    >
                                        <i class="fas fa-eye"></i>
                                    </button>

                                    <form method="POST" class="status-form">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?= e($_SESSION['csrf_token']) ?>">

                                        <input type="hidden"
                                               name="supplier_id"
                                               value="<?= (int)$row['id'] ?>">

                                        <select name="status">
                                            <option value="pending" <?= $row['status'] === 'pending' ? 'selected' : '' ?>>
                                                Pending
                                            </option>
                                            <option value="active" <?= $row['status'] === 'active' ? 'selected' : '' ?>>
                                                Active
                                            </option>
                                            <option value="inactive" <?= $row['status'] === 'inactive' ? 'selected' : '' ?>>
                                                Inactive
                                            </option>
                                            <option value="suspended" <?= $row['status'] === 'suspended' ? 'selected' : '' ?>>
                                                Suspended
                                            </option>
                                        </select>

                                        <button
                                            type="submit"
                                            name="update_status"
                                            class="btn-update"
                                            title="Update status"
                                        >
                                            <i class="fas fa-check"></i>
                                        </button>

                                    </form>

                                </div>
                            </td>

                        </tr>

                    <?php endwhile; ?>
                <?php else: ?>

                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <i class="fas fa-truck"></i>
                                <h3>No Suppliers Found</h3>
                                <p>No supplier records match your search.</p>
                            </div>
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>

        </div>

    </section>

</main>

<!-- Supplier details modal -->

<div class="modal" id="supplierModal">

    <div class="modal-content">

        <div class="modal-header">
            <h2>Supplier Details</h2>
            <button class="close-modal" onclick="closeSupplier()">
                &times;
            </button>
        </div>

        <div class="modal-body">

            <div class="detail-grid">

                <div class="detail-item">
                    <label>Company Name</label>
                    <p id="d-name"></p>
                </div>

                <div class="detail-item">
                    <label>Registration Number</label>
                    <p id="d-registration"></p>
                </div>

                <div class="detail-item">
                    <label>Email Address</label>
                    <p id="d-email"></p>
                </div>

                <div class="detail-item">
                    <label>Phone Number</label>
                    <p id="d-phone"></p>
                </div>

                <div class="detail-item">
                    <label>PAN Number</label>
                    <p id="d-pan"></p>
                </div>

                <div class="detail-item">
                    <label>Province</label>
                    <p id="d-province"></p>
                </div>

                <div class="detail-item">
                    <label>District</label>
                    <p id="d-district"></p>
                </div>

                <div class="detail-item">
                    <label>Municipality</label>
                    <p id="d-municipality"></p>
                </div>

                <div class="detail-item">
                    <label>Ward</label>
                    <p id="d-ward"></p>
                </div>

                <div class="detail-item">
                    <label>Street</label>
                    <p id="d-street"></p>
                </div>

                <div class="detail-item">
                    <label>Registration Date</label>
                    <p id="d-date"></p>
                </div>

                <div class="detail-item">
                    <label>Supplier Status</label>
                    <p id="d-status"></p>
                </div>

            </div>

        </div>

    </div>

</div>

<?php include 'partials/footer.php'; ?>

<script>

function showSupplier(button) {

    const fields = [
        'name',
        'registration',
        'email',
        'phone',
        'pan',
        'province',
        'district',
        'municipality',
        'ward',
        'street',
        'date',
        'status'
    ];

    fields.forEach(field => {
        document.getElementById('d-' + field).textContent =
            button.dataset[field] || 'Not provided';
    });

    document.getElementById('supplierModal').classList.add('show');
}

function closeSupplier() {
    document.getElementById('supplierModal').classList.remove('show');
}

document.getElementById('supplierModal').addEventListener('click', function(event) {
    if (event.target === this) {
        closeSupplier();
    }
});

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        closeSupplier();
    }
});

</script>


<?php
$stmt->close();
$authStmt->close();
?>


