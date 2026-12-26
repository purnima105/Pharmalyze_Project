<?php
session_start();
require_once __DIR__ . '/../../config/conn.php';
$basePath = '/Pharmalyze/layouts/admin/';
if (!isset($_SESSION['user_id'])) {
    header("Location: /Pharmalyze/auth/sign_in.php");
    exit;
}
$title='Pharmacies ';
$adminId = (int) $_SESSION['user_id'];
$authStmt = $conn->prepare("SELECT r.role_name FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ? AND u.status = 'active'");
$authStmt->bind_param("i", $adminId);
$authStmt->execute();
$admin = $authStmt->get_result()->fetch_assoc();
if (!$admin || strtolower($admin['role_name']) !== 'admin') {
    header("Location: /Pharmalyze/auth/login.php");
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$message = '';
$messageType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        die("Invalid request. Please refresh the page.");
    }
    $pharmacyId = (int) ($_POST['pharmacy_id'] ?? 0);
    $newStatus = $_POST['status'] ?? '';
    $allowedStatuses = ['pending', 'active', 'inactive', 'suspended'];
    if ($pharmacyId > 0 && in_array($newStatus, $allowedStatuses, true)) {
        $updateStmt = $conn->prepare("UPDATE pharmacies SET status = ? WHERE id = ?");
        $updateStmt->bind_param("si", $newStatus, $pharmacyId);
        if ($updateStmt->execute()) {
            $message = "Pharmacy status updated successfully.";
            $messageType = "success";
        } else {
            $message = "Unable to update pharmacy status.";
            $messageType = "error";
        }
        $updateStmt->close();
    } else {
        $message = "Invalid pharmacy information.";
        $messageType = "error";
    }
}
$search = trim($_GET['search'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$allowedFilters = ['', 'pending', 'active', 'inactive', 'suspended'];
if (!in_array($statusFilter, $allowedFilters, true)) {
    $statusFilter = '';
}
$like = "%{$search}%";
$sql = "SELECT p.id, p.name, p.registration_no, p.email, p.phone, p.pan_no, p.province, p.district, p.municipality, p.ward, p.street, p.logo, p.status, p.created_at, u.name AS account_name, u.status AS account_status FROM pharmacies p INNER JOIN users u ON p.user_id = u.id WHERE (p.name LIKE ? OR p.email LIKE ? OR p.phone LIKE ? OR p.pan_no LIKE ? OR p.registration_no LIKE ?) AND (? = '' OR p.status = ?) ORDER BY p.created_at DESC";
$stmt = $conn->prepare($sql);
$stmt->bind_param("sssssss", $like, $like, $like, $like, $like, $statusFilter, $statusFilter);
$stmt->execute();
$pharmacies = $stmt->get_result();
$statsQuery = "SELECT COUNT(*) AS total, SUM(status = 'pending') AS pending, SUM(status = 'active') AS active, SUM(status = 'inactive') AS inactive, SUM(status = 'suspended') AS suspended FROM pharmacies";
$stats = $conn->query($statsQuery)->fetch_assoc();
function e($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

include 'partials/header.php';
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box
    }

    body {
        font-family: 'Inter', Arial, sans-serif;
        background: #f8fafc;
        color: #1e293b
    }

    .main-content {
        margin-left: 245px;
        padding: 30px;
        min-height: 100vh
    }

    .page-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 25px;
        flex-wrap: wrap;
        gap: 15px
    }

    .page-header h1 {
        font-size: 25px;
        color: #0f172a;
        margin-bottom: 7px
    }

    .page-header p {
        color: #64748b;
        font-size: 14px
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(5, 1fr);
        gap: 16px;
        margin-bottom: 25px
    }

    .stat-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 14px;
        display: flex;
        align-items: center;
        gap: 14px
    }

    .stat-icon {
        width: 44px;
        height: 44px;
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
        color: #64748b
    }

    .blue {
        background: #e0f2fe;
        color: #0284c7
    }

    .orange {
        background: #fff7ed;
        color: #ea580c
    }

    .green {
        background: #dcfce7;
        color: #16a34a
    }

    .gray {
        background: #f1f5f9;
        color: #64748b
    }

    .red {
        background: #fee2e2;
        color: #dc2626
    }

    .pharmacy-panel {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        overflow: hidden
    }

    .panel-header {
        padding: 20px;
        border-bottom: 1px solid #e2e8f0;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 15px
    }

    .panel-header h2 {
        font-size: 17px
    }

    .filters {
        display: flex;
        gap: 10px;
        flex-wrap: wrap
    }

    .search-box {
        position: relative
    }

    .search-box i {
        position: absolute;
        left: 12px;
        top: 12px;
        color: #94a3b8
    }

    .search-box input {
        padding: 10px 12px 10px 35px;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        width: 230px;
        outline: none
    }

    .filters select {
        padding: 10px;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        background: #fff;
        outline: none
    }

    .table-wrapper {
        overflow-x: auto
    }

    table {
        width: 100%;
        border-collapse: collapse;
        min-width: 950px
    }

    th,
    td {
        padding: 15px 18px;
        text-align: left;
        border-bottom: 1px solid #f1f5f9;
        font-size: 13px
    }

    th {
        background: #f8fafc;
        color: #64748b;
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: .5px
    }

    td {
        color: #334155
    }

    tbody tr:hover {
        background: #f8fafc
    }

    .pharmacy-info {
        display: flex;
        align-items: center;
        gap: 11px
    }

    .pharmacy-logo {
        width: 38px;
        height: 38px;
        border-radius: 9px;
        object-fit: cover;
        background: #e0f2fe
    }

    .pharmacy-avatar {
        width: 38px;
        height: 38px;
        border-radius: 9px;
        display: flex;
        justify-content: center;
        align-items: center;
        background: #e0f2fe;
        color: #0284c7;
        font-weight: 700
    }

    .pharmacy-name {
        font-weight: 600;
        color: #0f172a;
        margin-bottom: 4px
    }

    .pharmacy-email {
        font-size: 11px;
        color: #94a3b8
    }

    .status {
        padding: 5px 10px;
        border-radius: 20px;
        font-size: 11px;
        font-weight: 600;
        text-transform: capitalize
    }

    .status-pending {
        background: #fff7ed;
        color: #c2410c
    }

    .status-active {
        background: #dcfce7;
        color: #15803d
    }

    .status-inactive {
        background: #f1f5f9;
        color: #64748b
    }

    .status-suspended {
        background: #fee2e2;
        color: #b91c1c
    }

    .action-buttons {
        display: flex;
        align-items: center;
        gap: 8px
    }

    .btn-view {
        padding: 7px 10px;
        background: #eff6ff;
        color: #2563eb;
        border: none;
        border-radius: 6px;
        cursor: pointer
    }

    .btn-view:hover {
        background: #dbeafe
    }

    .status-form {
        display: flex;
        gap: 5px
    }

    .status-form select {
        padding: 6px;
        border: 1px solid #cbd5e1;
        border-radius: 5px;
        font-size: 11px
    }

    .btn-update {
        background: #00b894;
        color: white;
        border: none;
        border-radius: 5px;
        padding: 6px 9px;
        cursor: pointer
    }

    .btn-update:hover {
        background: #009b7c
    }

    .alert {
        padding: 12px 16px;
        margin-bottom: 20px;
        border-radius: 7px;
        font-size: 13px
    }

    .alert.success {
        background: #dcfce7;
        color: #166534
    }

    .alert.error {
        background: #fee2e2;
        color: #991b1b
    }

    .empty-state {
        padding: 50px 20px;
        text-align: center;
        color: #94a3b8
    }

    .empty-state i {
        font-size: 35px;
        margin-bottom: 12px
    }

    .empty-state h3 {
        color: #475569;
        margin-bottom: 7px
    }

    .modal {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, .55);
        z-index: 1000;
        justify-content: center;
        align-items: center;
        padding: 20px
    }

    .modal.show {
        display: flex
    }

    .modal-content {
        background: #fff;
        width: 100%;
        max-width: 550px;
        border-radius: 13px;
        overflow: hidden;
        max-height: 90vh;
        overflow-y: auto
    }

    .modal-header {
        padding: 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 1px solid #e2e8f0
    }

    .modal-header h2 {
        font-size: 18px
    }

    .close-modal {
        border: none;
        background: none;
        font-size: 23px;
        cursor: pointer;
        color: #64748b
    }

    .modal-body {
        padding: 22px
    }

    .detail-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 20px
    }

    .detail-item {
        margin-bottom: 18px
    }

    .detail-item label {
        display: block;
        font-size: 11px;
        color: #94a3b8;
        margin-bottom: 6px;
        text-transform: uppercase
    }

    .detail-item p {
        font-size: 13px;
        color: #1e293b;
        font-weight: 500;
        overflow-wrap: anywhere
    }

    @media(max-width:1100px) {
        .stats-grid {
            grid-template-columns: repeat(3, 1fr)
        }
    }

    @media(max-width:768px) {
        .main-content {
            margin-left: 0;
            padding: 18px
        }

        .stats-grid {
            grid-template-columns: repeat(2, 1fr)
        }

        .search-box input {
            width: 100%
        }

        .filters {
            width: 100%
        }

        .filters select {
            flex: 1
        }
    }

    @media(max-width:480px) {
        .stats-grid {
            grid-template-columns: 1fr 1fr
        }

        .stat-card {
            padding: 13px
        }

        .detail-grid {
            grid-template-columns: 1fr;
            gap: 0
        }
    }
</style>


<main class="main-content">
    <div class="page-header">
        <div>
            <h1>Pharmacies Management</h1>
            <p>View and manage registered pharmacies.</p>
        </div>
    </div>
    <?php if ($message): ?>
        <div class="alert <?= e($messageType) ?>"><?= e($message) ?></div>
    <?php endif; ?>
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-icon blue"><i class="fas fa-clinic-medical"></i></div>
            <div>
                <h3><?= (int) $stats['total'] ?></h3>
                <p>Total Pharmacies</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon orange"><i class="fas fa-clock"></i></div>
            <div>
                <h3><?= (int) $stats['pending'] ?></h3>
                <p>Pending</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon green"><i class="fas fa-check-circle"></i></div>
            <div>
                <h3><?= (int) $stats['active'] ?></h3>
                <p>Active</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon gray"><i class="fas fa-pause-circle"></i></div>
            <div>
                <h3><?= (int) $stats['inactive'] ?></h3>
                <p>Inactive</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon red"><i class="fas fa-ban"></i></div>
            <div>
                <h3><?= (int) $stats['suspended'] ?></h3>
                <p>Suspended</p>
            </div>
        </div>
    </div>
    <section class="pharmacy-panel">
        <div class="panel-header">
            <h2>Registered Pharmacies</h2>
            <form method="GET" class="filters">
                <div class="search-box"><i class="fas fa-search"></i><input type="text" name="search"
                        placeholder="Search pharmacy..." value="<?= e($search) ?>"></div>
                <select name="status" onchange="this.form.submit()">
                    <option value="">All Status</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    <option value="suspended" <?= $statusFilter === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                </select>
            </form>
        </div>
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Pharmacy</th>
                        <th>Phone</th>
                        <th>Registration No.</th>
                        <th>PAN Number</th>
                        <th>Registered Date</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($pharmacies->num_rows > 0): ?>
                        <?php while ($row = $pharmacies->fetch_assoc()): ?>
                            <tr>
                                <td>
                                    <div class="pharmacy-info">

    <?php
    $logo = trim($row['logo'] ?? '');

    // Normalize logo path
    $logo = str_replace('\\', '/', $logo);

    if (!empty($logo)) {

        // Keep absolute URLs and existing project paths
        if (preg_match('/^https?:\/\//i', $logo) || str_starts_with($logo, '/')) {
            $logoUrl = $logo;
        } else {
            $logoUrl = '/Pharmalyze/' . ltrim($logo, '/');
        }
    }
    ?>

    <?php if (!empty($logo)): ?>

        <img
            src="<?= e($logoUrl) ?>"
            class="pharmacy-logo"
            alt="<?= e($row['name']) ?>"
            onerror="this.style.display='none';
                     this.nextElementSibling.style.display='flex';"
        >

        <div class="pharmacy-avatar" style="display:none;">
            <?= e(strtoupper(substr($row['name'], 0, 1))) ?>
        </div>

    <?php else: ?>

        <div class="pharmacy-avatar">
            <?= e(strtoupper(substr($row['name'], 0, 1))) ?>
        </div>

    <?php endif; ?>

    <div>
        <div class="pharmacy-name"><?= e($row['name']) ?></div>
        <div class="pharmacy-email"><?= e($row['email']) ?></div>
    </div>

</div>
                                </td>
                                <td><?= e($row['phone']) ?></td>
                                <td><?= e($row['registration_no']) ?></td>
                                <td><?= e($row['pan_no']) ?></td>
                                <td><?= date('d M Y', strtotime($row['created_at'])) ?></td>
                                <td><span class="status status-<?= e($row['status']) ?>"><?= e($row['status']) ?></span>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <button type="button" class="btn-view" title="View pharmacy details"
                                            data-name="<?= e($row['name']) ?>" data-email="<?= e($row['email']) ?>"
                                            data-phone="<?= e($row['phone']) ?>"
                                            data-registration="<?= e($row['registration_no']) ?>"
                                            data-pan="<?= e($row['pan_no']) ?>" data-province="<?= e($row['province']) ?>"
                                            data-district="<?= e($row['district']) ?>"
                                            data-municipality="<?= e($row['municipality']) ?>"
                                            data-ward="<?= e($row['ward']) ?>" data-street="<?= e($row['street']) ?>"
                                            data-status="<?= e($row['status']) ?>"
                                            data-date="<?= e(date('d M Y', strtotime($row['created_at']))) ?>"
                                            onclick="showPharmacy(this)"><i class="fas fa-eye"></i></button>
                                        <form method="POST" class="status-form">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="pharmacy_id" value="<?= (int) $row['id'] ?>">
                                            <select name="status">
                                                <option value="pending" <?= $row['status'] === 'pending' ? 'selected' : '' ?>>
                                                    Pending</option>
                                                <option value="active" <?= $row['status'] === 'active' ? 'selected' : '' ?>>
                                                    Active</option>
                                                <option value="inactive" <?= $row['status'] === 'inactive' ? 'selected' : '' ?>>
                                                    Inactive</option>
                                                <option value="suspended" <?= $row['status'] === 'suspended' ? 'selected' : '' ?>>
                                                    Suspended</option>
                                            </select>
                                            <button type="submit" name="update_status" class="btn-update"
                                                title="Update status"><i class="fas fa-check"></i></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7">
                                <div class="empty-state"><i class="fas fa-clinic-medical"></i>
                                    <h3>No Pharmacies Found</h3>
                                    <p>No pharmacy records match your search.</p>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<div class="modal" id="pharmacyModal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Pharmacy Details</h2><button class="close-modal" onclick="closePharmacy()">&times;</button>
        </div>
        <div class="modal-body">
            <div class="detail-grid">
                <div class="detail-item"><label>Pharmacy Name</label>
                    <p id="d-name"></p>
                </div>
                <div class="detail-item"><label>Registration Number</label>
                    <p id="d-registration"></p>
                </div>
                <div class="detail-item"><label>Email Address</label>
                    <p id="d-email"></p>
                </div>
                <div class="detail-item"><label>Phone Number</label>
                    <p id="d-phone"></p>
                </div>
                <div class="detail-item"><label>PAN Number</label>
                    <p id="d-pan"></p>
                </div>
                <div class="detail-item"><label>Province</label>
                    <p id="d-province"></p>
                </div>
                <div class="detail-item"><label>District</label>
                    <p id="d-district"></p>
                </div>
                <div class="detail-item"><label>Municipality</label>
                    <p id="d-municipality"></p>
                </div>
                <div class="detail-item"><label>Ward</label>
                    <p id="d-ward"></p>
                </div>
                <div class="detail-item"><label>Street</label>
                    <p id="d-street"></p>
                </div>
                <div class="detail-item"><label>Registration Date</label>
                    <p id="d-date"></p>
                </div>
                <div class="detail-item"><label>Pharmacy Status</label>
                    <p id="d-status"></p>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    function showPharmacy(button) {
        const fields = ['name', 'registration', 'email', 'phone', 'pan', 'province', 'district', 'municipality', 'ward', 'street', 'date', 'status'];
        fields.forEach(field => {
            document.getElementById('d-' + field).textContent = button.dataset[field] || 'Not provided';
        });
        document.getElementById('pharmacyModal').classList.add('show');
    }
    function closePharmacy() {
        document.getElementById('pharmacyModal').classList.remove('show');
    }
    document.getElementById('pharmacyModal').addEventListener('click', function (event) {
        if (event.target === this) closePharmacy();
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closePharmacy();
    });
</script>

<!-- footer link -->
<?php include 'partials/footer.php'; ?>

<?php
$authStmt->close();
?>