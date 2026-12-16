<?php
session_start();

$title = "Verification";
require_once __DIR__ . '/../../config/conn.php';
if (!isset($_SESSION['user_id'])) {
    header("Location: /Pharmalyze/auth/login.php");
    exit;
}
$adminId = (int) $_SESSION['user_id'];
$auth = $conn->prepare("SELECT r.role_name FROM users u JOIN roles r ON u.role_id=r.id WHERE u.id=? AND u.status='active'");
$auth->bind_param("i", $adminId);
$auth->execute();
$admin = $auth->get_result()->fetch_assoc();
if (!$admin || strtolower($admin['role_name']) !== 'admin') {
    header("Location: /Pharmalyze/auth/login.php");
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$message = '';
$messageType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_business'])) {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        die("Invalid request.");
    }
    $type = $_POST['business_type'] ?? '';
    $businessId = (int) ($_POST['business_id'] ?? 0);
    $decision = $_POST['decision'] ?? '';
    $reason = trim($_POST['rejection_reason'] ?? '');
    if (!in_array($type, ['pharmacy', 'supplier'], true) || $businessId <= 0 || !in_array($decision, ['approved', 'rejected'], true)) {
        $message = "Invalid verification request.";
        $messageType = "error";
    } else {
        $column = $type === 'pharmacy' ? 'pharmacy_id' : 'supplier_id';
        $table = $type === 'pharmacy' ? 'pharmacies' : 'supply_companies';
        $required = $type === 'pharmacy'
            ? "registration_certificate_path IS NOT NULL AND pan_certificate_path IS NOT NULL AND pharmacy_license_path IS NOT NULL"
            : "registration_certificate_path IS NOT NULL AND pan_certificate_path IS NOT NULL";
        $check = $conn->prepare("SELECT id FROM business_documents WHERE $column=? AND $required AND verification_status='pending'");
        $check->bind_param("i", $businessId);
        $check->execute();
        $document = $check->get_result()->fetch_assoc();
        $check->close();
        if (!$document && $decision === 'approved') {
            $message = "Cannot approve. Required documents are missing or this request has already been reviewed.";
            $messageType = "error";
        } else {
            if ($decision === 'rejected' && $reason === '') {
                $message = "Please provide a rejection reason.";
                $messageType = "error";
            } else {
                $conn->begin_transaction();
                try {
                    $verification = $conn->prepare("UPDATE business_documents SET verification_status=?, rejection_reason=?, verified_by=?, verified_at=NOW() WHERE $column=? AND verification_status='pending'");
                    $verification->bind_param("ssii", $decision, $reason, $adminId, $businessId);
                    $verification->execute();
                    if ($verification->affected_rows !== 1) {
                        throw new Exception("Verification record not found or already reviewed.");
                    }
                    $verification->close();
                    $businessStatus = $decision === 'approved' ? 'active' : 'inactive';
                    $update = $conn->prepare("UPDATE $table SET status=? WHERE id=?");
                    $update->bind_param("si", $businessStatus, $businessId);
                    $update->execute();
                    if ($update->affected_rows < 0) {
                        throw new Exception("Unable to update business status.");
                    }
                    $update->close();
                    $conn->commit();
                    $message = ucfirst($type) . " verification " . $decision . " successfully.";
                    $messageType = "success";
                } catch (Throwable $e) {
                    $conn->rollback();
                    $message = $e->getMessage();
                    $messageType = "error";
                }
            }
        }
    }
}
$sql = "
SELECT * FROM (
    SELECT
        'pharmacy' AS business_type,
        p.id AS business_id,
        p.name,
        p.email,
        p.phone,
        p.registration_no,
        p.pan_no,
        p.province,
        p.district,
        p.municipality,
        p.ward,
        p.street,
        p.logo,
        p.status AS business_status,
        p.created_at,
        bd.id AS document_id,
        bd.registration_certificate_path,
        bd.pan_certificate_path,
        bd.pharmacy_license_path,
        bd.verification_status,
        bd.rejection_reason
    FROM pharmacies p
    LEFT JOIN business_documents bd ON bd.pharmacy_id=p.id
    UNION ALL
    SELECT
        'supplier' AS business_type,
        s.id AS business_id,
        s.name,
        s.email,
        s.phone,
        s.registration_no,
        s.pan_no,
        s.province,
        s.district,
        s.municipality,
        s.ward,
        s.street,
        s.logo,
        s.status AS business_status,
        s.created_at,
        bd.id AS document_id,
        bd.registration_certificate_path,
        bd.pan_certificate_path,
        bd.pharmacy_license_path,
        bd.verification_status,
        bd.rejection_reason
    FROM supply_companies s
    LEFT JOIN business_documents bd ON bd.supplier_id=s.id
) AS verification_list
ORDER BY created_at DESC
";
$result = $conn->query($sql);
$records = [];
$stats = ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];
while ($row = $result->fetch_assoc()) {
    $records[] = $row;
    $status = $row['verification_status'] ?? 'pending';
    $stats['total']++;
    if (isset($stats[$status])) {
        $stats[$status]++;
    }
}
$filter = $_GET['status'] ?? '';
$typeFilter = $_GET['type'] ?? '';
$allowedStatuses = ['', 'pending', 'approved', 'rejected'];
$allowedTypes = ['', 'pharmacy', 'supplier'];
if (!in_array($filter, $allowedStatuses, true))
    $filter = '';
if (!in_array($typeFilter, $allowedTypes, true))
    $typeFilter = '';
function e($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function documentLink($path, $label)
{
    if (!$path)
        return '<span class="missing">Not uploaded</span>';
    $safe = htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
    return '<a href="' . $safe . '" target="_blank" rel="noopener">' . $label . ' <i class="fas fa-external-link-alt"></i></a>';
}
?>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box
    }

    body {
        font-family: Inter, Arial, sans-serif;
        background: #f8fafc;
        color: #1e293b
    }

    .main-content {
        margin-left: 245px;
        padding: 30px;
        min-height: 100vh
    }

    .page-header {
        margin-bottom: 25px
    }

    .page-header h1 {
        font-size: 25px;
        margin-bottom: 7px;
        color: #0f172a
    }

    .page-header p {
        font-size: 14px;
        color: #64748b
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 16px;
        margin-bottom: 25px
    }

    .stat-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 20px;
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
        font-size: 19px
    }

    .stat-card h3 {
        font-size: 22px;
        margin-bottom: 4px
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

    .red {
        background: #fee2e2;
        color: #dc2626
    }

    .panel {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        overflow: hidden
    }

    .panel-header {
        padding: 20px;
        border-bottom: 1px solid #e2e8f0;
        display: flex;
        justify-content: space-between;
        align-items: center;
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
        min-width: 850px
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
        text-transform: uppercase
    }

    td {
        color: #334155
    }

    .business-name {
        font-weight: 600;
        color: #0f172a;
        margin-bottom: 5px
    }

    .business-email {
        font-size: 11px;
        color: #94a3b8
    }

    .type-badge {
        font-size: 11px;
        padding: 5px 9px;
        border-radius: 20px;
        background: #eff6ff;
        color: #2563eb;
        text-transform: capitalize
    }

    .status {
        font-size: 11px;
        font-weight: 600;
        padding: 5px 10px;
        border-radius: 20px;
        text-transform: capitalize
    }

    .status-pending {
        background: #fff7ed;
        color: #c2410c
    }

    .status-approved {
        background: #dcfce7;
        color: #15803d
    }

    .status-rejected {
        background: #fee2e2;
        color: #b91c1c
    }

    .btn-view {
        background: #eff6ff;
        color: #2563eb;
        border: 0;
        border-radius: 6px;
        padding: 8px 11px;
        cursor: pointer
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

    .empty {
        text-align: center;
        padding: 45px;
        color: #94a3b8
    }

    .empty i {
        font-size: 32px;
        margin-bottom: 12px
    }

    .missing {
        color: #94a3b8;
        font-size: 12px
    }

    .doc-link {
        display: block;
        margin-top: 10px;
        color: #2563eb;
        text-decoration: none;
        font-size: 13px
    }

    .doc-link:hover {
        text-decoration: underline
    }

    .modal {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, .6);
        z-index: 1000;
        justify-content: center;
        align-items: center;
        padding: 20px
    }

    .modal.show {
        display: flex
    }

    .modal-content {
        background: white;
        width: 100%;
        max-width: 650px;
        max-height: 90vh;
        overflow-y: auto;
        border-radius: 12px
    }

    .modal-header {
        padding: 20px;
        border-bottom: 1px solid #e2e8f0;
        display: flex;
        justify-content: space-between;
        align-items: center
    }

    .modal-header h2 {
        font-size: 18px
    }

    .close {
        border: 0;
        background: none;
        font-size: 24px;
        cursor: pointer;
        color: #64748b
    }

    .modal-body {
        padding: 22px
    }

    .detail-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 18px
    }

    .detail-item {
        margin-bottom: 12px
    }

    .detail-item label {
        display: block;
        font-size: 11px;
        color: #94a3b8;
        text-transform: uppercase;
        margin-bottom: 6px
    }

    .detail-item p {
        font-size: 13px;
        overflow-wrap: anywhere;
        font-weight: 500
    }

    .section-title {
        font-size: 14px;
        margin: 22px 0 12px
    }

    .documents {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        padding: 15px
    }

    .decision-form {
        margin-top: 20px;
        border-top: 1px solid #e2e8f0;
        padding-top: 18px
    }

    .decision-form label {
        display: block;
        font-size: 12px;
        font-weight: 600;
        margin-bottom: 7px
    }

    .decision-form textarea {
        width: 100%;
        padding: 10px;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        resize: vertical;
        min-height: 70px;
        margin-bottom: 12px;
        font-family: inherit
    }

    .decision-buttons {
        display: flex;
        gap: 10px
    }

    .btn-approve,
    .btn-reject {
        padding: 10px 16px;
        border: 0;
        border-radius: 7px;
        color: white;
        cursor: pointer;
        font-weight: 600
    }

    .btn-approve {
        background: #00b894
    }

    .btn-reject {
        background: #dc2626
    }

    .btn-approve:hover {
        background: #009b7c
    }

    .btn-reject:hover {
        background: #b91c1c
    }

    @media(max-width:1000px) {
        .stats-grid {
            grid-template-columns: repeat(2, 1fr)
        }
    }

    @media(max-width:768px) {
        .main-content {
            margin-left: 0;
            padding: 18px
        }

        .panel-header {
            align-items: flex-start
        }

        .filters {
            width: 100%
        }

        .filters select {
            flex: 1
        }
    }

    @media(max-width:480px) {
        .detail-grid {
            grid-template-columns: 1fr;
            gap: 5px
        }
    }
</style>
</head>

<body>
    <?php
    include 'partials/header.php';
    ?>
    <main class="main-content">
        <div class="page-header">
            <h1>Verification Management</h1>
            <p>Review and verify pharmacy and supplier registration documents.</p>
        </div>
        <?php if ($message): ?>
            <div class="alert <?= e($messageType) ?>"><?= e($message) ?></div>
        <?php endif; ?>
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon blue"><i class="fas fa-building"></i></div>
                <div>
                    <h3><?= $stats['total'] ?></h3>
                    <p>Total Requests</p>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon orange"><i class="fas fa-clock"></i></div>
                <div>
                    <h3><?= $stats['pending'] ?></h3>
                    <p>Pending</p>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon green"><i class="fas fa-check-circle"></i></div>
                <div>
                    <h3><?= $stats['approved'] ?></h3>
                    <p>Approved</p>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon red"><i class="fas fa-times-circle"></i></div>
                <div>
                    <h3><?= $stats['rejected'] ?></h3>
                    <p>Rejected</p>
                </div>
            </div>
        </div>
        <section class="panel">
            <div class="panel-header">
                <h2>Verification Requests</h2>
                <form method="GET" class="filters">
                    <select name="type" onchange="this.form.submit()">
                        <option value="">All Business Types</option>
                        <option value="pharmacy" <?= $typeFilter === 'pharmacy' ? 'selected' : '' ?>>Pharmacies</option>
                        <option value="supplier" <?= $typeFilter === 'supplier' ? 'selected' : '' ?>>Suppliers</option>
                    </select>
                    <select name="status" onchange="this.form.submit()">
                        <option value="">All Verification Status</option>
                        <option value="pending" <?= $filter === 'pending' ? 'selected' : '' ?>>Pending</option>
                        <option value="approved" <?= $filter === 'approved' ? 'selected' : '' ?>>Approved</option>
                        <option value="rejected" <?= $filter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    </select>
                </form>
            </div>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Business Name</th>
                            <th>Type</th>
                            <th>Contact</th>
                            <th>Registration Date</th>
                            <th>Verification</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $visible = 0;
                        foreach ($records as $row):
                            $currentStatus = $row['verification_status'] ?? 'pending';
                            if ($filter !== '' && $filter !== $currentStatus)
                                continue;
                            if ($typeFilter !== '' && $typeFilter !== $row['business_type'])
                                continue;
                            $visible++;
                            ?>
                            <tr>
                                <td>
                                    <div class="business-name"><?= e($row['name']) ?></div>
                                    <div class="business-email"><?= e($row['email']) ?></div>
                                </td>
                                <td><span class="type-badge"><?= e($row['business_type']) ?></span></td>
                                <td><?= e($row['phone']) ?></td>
                                <td><?= date('d M Y', strtotime($row['created_at'])) ?></td>
                                <td><span class="status status-<?= e($currentStatus) ?>"><?= e($currentStatus) ?></span>
                                </td>
                                <td><button type="button" class="btn-view" onclick="openDetails(this)"
                                        data-business="<?= e(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>"><i
                                            class="fas fa-eye"></i> View</button></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($visible === 0): ?>
                            <tr>
                                <td colspan="6">
                                    <div class="empty"><i class="fas fa-folder-open"></i>
                                        <h3>No verification requests</h3>
                                        <p>No records match the selected filters.</p>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <div class="modal" id="detailsModal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Business Verification Details</h2><button class="close" onclick="closeDetails()">&times;</button>
            </div>
            <div class="modal-body">
                <div class="detail-grid" id="businessDetails"></div>
                <h3 class="section-title">Uploaded Documents</h3>
                <div class="documents" id="documentDetails"></div>
                <div id="decisionArea"></div>
            </div>
        </div>
    </div>
    <script>
        const csrfToken = <?= json_encode($_SESSION['csrf_token']) ?>;
        function escapeHtml(value) {
            return String(value ?? 'Not provided').replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]; });
        }
        function docLink(path, label) {
            if (!path) return '<p class="missing">' + escapeHtml(label) + ': Not uploaded</p>';
            return '<a class="doc-link" href="' + escapeHtml(path) + '" target="_blank" rel="noopener"><i class="fas fa-file-pdf"></i> View ' + escapeHtml(label) + '</a>';
        }
        function openDetails(button) {
            const b = JSON.parse(button.dataset.business);
            const fields = [
                ['Business Name', b.name],
                ['Business Type', b.business_type],
                ['Email', b.email],
                ['Phone', b.phone],
                ['Registration Number', b.registration_no],
                ['PAN Number', b.pan_no],
                ['Province', b.province],
                ['District', b.district],
                ['Municipality', b.municipality],
                ['Ward', b.ward],
                ['Street', b.street],
                ['Business Status', b.business_status],
                ['Verification Status', b.verification_status || 'pending'],
                ['Registered Date', b.created_at]
            ];
            document.getElementById('businessDetails').innerHTML = fields.map(f => '<div class="detail-item"><label>' + escapeHtml(f[0]) + '</label><p>' + escapeHtml(f[1]) + '</p></div>').join('');
            let docs = docLink(b.registration_certificate_path, 'Registration Certificate') + docLink(b.pan_certificate_path, 'PAN Certificate');
            if (b.business_type === 'pharmacy') docs += docLink(b.pharmacy_license_path, 'Pharmacy License');
            document.getElementById('documentDetails').innerHTML = docs;
            const area = document.getElementById('decisionArea');
            if (b.verification_status === 'pending' || !b.verification_status) {
                area.innerHTML = '<form class="decision-form" method="POST" onsubmit="return validateDecision(this)"><input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '"><input type="hidden" name="verify_business" value="1"><input type="hidden" name="business_type" value="' + escapeHtml(b.business_type) + '"><input type="hidden" name="business_id" value="' + Number(b.business_id) + '"><label>Rejection Reason (required when rejecting)</label><textarea name="rejection_reason" placeholder="Enter reason if rejecting..."></textarea><div class="decision-buttons"><button class="btn-approve" type="submit" name="decision" value="approved"><i class="fas fa-check"></i> Approve</button><button class="btn-reject" type="submit" name="decision" value="rejected"><i class="fas fa-times"></i> Reject</button></div></form>';
            } else {
                area.innerHTML = '<div class="decision-form"><p><strong>Review result:</strong> ' + escapeHtml(b.verification_status) + '</p><p>' + escapeHtml(b.rejection_reason || 'No rejection reason.') + '</p></div>';
            }
            document.getElementById('detailsModal').classList.add('show');
        }
        function validateDecision(form) {
            const submitter = document.activeElement;
            if (submitter.value === 'rejected' && !form.rejection_reason.value.trim()) {
                alert('Please enter a reason for rejection.');
                return false;
            }
            if (!confirm('Are you sure you want to ' + submitter.value + ' this request?')) return false;
            return true;
        }
        function closeDetails() {
            document.getElementById('detailsModal').classList.remove('show');
        }
        document.getElementById('detailsModal').addEventListener('click', function (event) {
            if (event.target === this) closeDetails();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') closeDetails();
        });
    </script>
</body>

</html>
<?php
$auth->close();
?>