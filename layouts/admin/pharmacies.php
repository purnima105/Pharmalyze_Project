<?php
session_start();
require_once __DIR__ . '/../../config/conn.php';

/* -----------------------------------------
   ADMIN AUTHENTICATION
----------------------------------------- */

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../sign_in.php");
    exit;
}

$title = "Manage Pharmacies";

$admin_id = (int) $_SESSION['user_id'];

$auth_sql = "
    SELECT u.id
    FROM users u
    JOIN roles r ON r.id = u.role_id
    WHERE u.id = ?
      AND u.status = 'active'
      AND r.status = 'active'
      AND LOWER(r.role_name) = 'admin'
    LIMIT 1
";

$auth_stmt = mysqli_prepare($conn, $auth_sql);
mysqli_stmt_bind_param($auth_stmt, "i", $admin_id);
mysqli_stmt_execute($auth_stmt);

$auth_result = mysqli_stmt_get_result($auth_stmt);

if (mysqli_num_rows($auth_result) === 0) {
    session_destroy();
    header("Location: ../../sign_in.php");
    exit;
}

/* -----------------------------------------
   HELPER FUNCTIONS
----------------------------------------- */

function clean($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function bindDynamicParams($stmt, $types, &$params) {
    if (empty($params)) {
        return;
    }

    $bind_values = [$types];

    foreach ($params as $key => &$value) {
        $bind_values[] = &$value;
    }

    call_user_func_array(
        'mysqli_stmt_bind_param',
        array_merge([$stmt], $bind_values)
    );
}

/*
   Only allow paths saved under the project's
   uploads directory.
*/
function documentUrl($path) {
    $path = str_replace('\\', '/', trim((string) $path));

    if (
        $path === '' ||
        strpos($path, 'uploads/') !== 0 ||
        strpos($path, '..') !== false ||
        strpos($path, '://') !== false
    ) {
        return '';
    }

    return '../../' . $path;
}

/* -----------------------------------------
   CSRF TOKEN
----------------------------------------- */

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* -----------------------------------------
   UPDATE PHARMACY ACCOUNT STATUS
----------------------------------------- */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['update_status'])
) {
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $_SESSION['error'] = "Invalid request. Please try again.";
        header("Location: pharmacies.php");
        exit;
    }

    $pharmacy_id = filter_var(
        $_POST['pharmacy_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $new_status = $_POST['new_status'] ?? '';

    if (
        !$pharmacy_id ||
        !in_array($new_status, ['active', 'suspended'], true)
    ) {
        $_SESSION['error'] = "Invalid pharmacy or status.";
        header("Location: pharmacies.php");
        exit;
    }

    if ($new_status === 'suspended') {

        // Only active accounts can be suspended.
        $update_sql = "
            UPDATE pharmacies
            SET status = 'suspended'
            WHERE id = ?
              AND status = 'active'
        ";

        $update_stmt = mysqli_prepare($conn, $update_sql);
        mysqli_stmt_bind_param($update_stmt, "i", $pharmacy_id);

    } else {

        /*
           Reactivation is allowed only if the
           pharmacy's documents have been approved.
        */

        $update_sql = "
            UPDATE pharmacies p
            SET p.status = 'active'
            WHERE p.id = ?
              AND p.status IN ('inactive', 'suspended')
              AND EXISTS (
                  SELECT 1
                  FROM business_documents bd
                  WHERE bd.pharmacy_id = p.id
                    AND bd.verification_status = 'approved'
              )
        ";

        $update_stmt = mysqli_prepare($conn, $update_sql);
        mysqli_stmt_bind_param($update_stmt, "i", $pharmacy_id);
    }

    if (mysqli_stmt_execute($update_stmt)) {

        if (mysqli_stmt_affected_rows($update_stmt) > 0) {
            $_SESSION['success'] = "Pharmacy account status updated successfully.";
        } else {
            $_SESSION['error'] = "Unable to update account. Check its current status and verification.";
        }

    } else {
        $_SESSION['error'] = "Something went wrong. Please try again.";
    }

    header("Location: pharmacies.php");
    exit;
}

/* -----------------------------------------
   FILTERS
----------------------------------------- */

$search = trim($_GET['search'] ?? '');
$account_status = $_GET['account_status'] ?? '';
$verification_status = $_GET['verification_status'] ?? '';

$allowed_account_statuses = [
    'pending',
    'active',
    'inactive',
    'suspended'
];

$allowed_verification_statuses = [
    'pending',
    'approved',
    'rejected',
    'not_submitted'
];

if (!in_array($account_status, $allowed_account_statuses, true)) {
    $account_status = '';
}

if (!in_array($verification_status, $allowed_verification_statuses, true)) {
    $verification_status = '';
}

/* -----------------------------------------
   PAGINATION
----------------------------------------- */

$limit = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));

/* -----------------------------------------
   BUILD FILTER QUERY
----------------------------------------- */

$where = [];
$params = [];
$types = '';

if ($search !== '') {
    $where[] = "(
        p.name LIKE ?
        OR p.email LIKE ?
        OR p.phone LIKE ?
        OR p.registration_no LIKE ?
        OR bd.registration_no LIKE ?
        OR bd.pan_no LIKE ?
        OR CAST(p.id AS CHAR) LIKE ?
    )";

    $search_value = '%' . $search . '%';

    for ($i = 0; $i < 7; $i++) {
        $params[] = $search_value;
    }

    $types .= "sssssss";
}

if ($account_status !== '') {
    $where[] = "p.status = ?";
    $params[] = $account_status;
    $types .= "s";
}

if ($verification_status === 'not_submitted') {
    $where[] = "bd.id IS NULL";

} elseif ($verification_status !== '') {
    $where[] = "bd.verification_status = ?";
    $params[] = $verification_status;
    $types .= "s";
}

$where_sql = !empty($where)
    ? "WHERE " . implode(" AND ", $where)
    : "";

/* -----------------------------------------
   TOTAL FILTERED PHARMACIES
----------------------------------------- */

$count_sql = "
    SELECT COUNT(*) AS total
    FROM pharmacies p
    LEFT JOIN business_documents bd
        ON bd.pharmacy_id = p.id
    $where_sql
";

$count_stmt = mysqli_prepare($conn, $count_sql);

$count_params = $params;
bindDynamicParams($count_stmt, $types, $count_params);

mysqli_stmt_execute($count_stmt);

$count_result = mysqli_stmt_get_result($count_stmt);
$total_pharmacies = (int) mysqli_fetch_assoc($count_result)['total'];

$total_pages = max(1, (int) ceil($total_pharmacies / $limit));

if ($page > $total_pages) {
    $page = $total_pages;
}

$offset = ($page - 1) * $limit;

/* -----------------------------------------
   FETCH PHARMACIES
----------------------------------------- */

$pharmacy_sql = "
    SELECT
        p.id,
        p.name,
        p.email,
        p.phone,
        p.province,
        p.district,
        p.municipality,
        p.ward,
        p.street,
        p.status AS account_status,
        p.created_at,

        bd.id AS document_id,
        bd.registration_no,
        bd.pan_no,
        bd.registration_certificate_path,
        bd.pan_certificate_path,
        bd.pharmacy_license_path,
        bd.verification_status,
        bd.rejection_reason

    FROM pharmacies p

    LEFT JOIN business_documents bd
        ON bd.pharmacy_id = p.id

    $where_sql

    ORDER BY p.created_at DESC
    LIMIT ? OFFSET ?
";

$pharmacy_stmt = mysqli_prepare($conn, $pharmacy_sql);

$pharmacy_params = $params;
$pharmacy_params[] = $limit;
$pharmacy_params[] = $offset;

$pharmacy_types = $types . "ii";

bindDynamicParams(
    $pharmacy_stmt,
    $pharmacy_types,
    $pharmacy_params
);

mysqli_stmt_execute($pharmacy_stmt);

$pharmacies_result = mysqli_stmt_get_result($pharmacy_stmt);

/* -----------------------------------------
   SUMMARY STATISTICS
----------------------------------------- */

$summary_sql = "
    SELECT
        COUNT(*) AS total_pharmacies,

        SUM(p.status = 'active') AS active_pharmacies,

        SUM(p.status = 'pending') AS pending_pharmacies,

        SUM(p.status = 'suspended') AS suspended_pharmacies,

        COUNT(bd.id) AS submitted_documents,

        SUM(bd.verification_status = 'pending') AS pending_verifications

    FROM pharmacies p

    LEFT JOIN business_documents bd
        ON bd.pharmacy_id = p.id
";

$summary_result = mysqli_query($conn, $summary_sql);
$summary = mysqli_fetch_assoc($summary_result);

/* -----------------------------------------
   ALERT MESSAGES
----------------------------------------- */

$success_message = $_SESSION['success'] ?? '';
$error_message = $_SESSION['error'] ?? '';

unset($_SESSION['success'], $_SESSION['error']);

?>

<style>
    .pharmacies-page {
        padding: 25px;
        color: #263238;
        font-family: 'Inter', sans-serif;
        margin-left: 245px;
    }

    .pharmacies-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 15px;
        margin-bottom: 25px;
    }

    .pharmacies-header h2 {
        font-size: 24px;
        font-weight: 700;
        margin: 0 0 6px;
    }

    .pharmacies-header p {
        color: #7b8794;
        font-size: 14px;
        margin: 0;
    }

    .verification-link {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 10px 15px;
        background: #e5f8f2;
        color: #009b78;
        text-decoration: none;
        border-radius: 7px;
        font-size: 13px;
        font-weight: 600;
    }

    .pharmacy-stats {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 18px;
        margin-bottom: 25px;
    }

    .pharmacy-stat-card {
        background: #fff;
        border: 1px solid #edf0f2;
        border-radius: 10px;
        padding: 20px;
    }

    .stat-icon {
        width: 38px;
        height: 38px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 9px;
        margin-bottom: 13px;
        font-size: 17px;
    }

    .stat-blue {
        background: #e8f1ff;
        color: #0984e3;
    }

    .stat-green {
        background: #e5f8f2;
        color: #00a884;
    }

    .stat-orange {
        background: #fff2df;
        color: #e69a24;
    }

    .stat-purple {
        background: #f0eaff;
        color: #7954c5;
    }

    .stat-label {
        color: #7b8794;
        font-size: 13px;
        margin-bottom: 9px;
    }

    .pharmacy-stat-card h3 {
        font-size: 25px;
        font-weight: 700;
        margin: 0;
    }

    .pharmacy-table-card {
        background: #fff;
        border: 1px solid #edf0f2;
        border-radius: 10px;
        overflow: hidden;
    }

    .pharmacy-table-top {
        padding: 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 15px;
    }

    .pharmacy-table-top h3 {
        font-size: 17px;
        font-weight: 650;
        margin: 0;
    }

    .pharmacy-filters {
        display: flex;
        flex-wrap: wrap;
        gap: 9px;
    }

    .pharmacy-filters input,
    .pharmacy-filters select {
        height: 39px;
        border: 1px solid #dfe5e9;
        border-radius: 7px;
        padding: 0 11px;
        outline: none;
        font-size: 13px;
        color: #37474f;
        background: #fff;
    }

    .pharmacy-filters input {
        width: 210px;
    }

    .pharmacy-filters input:focus,
    .pharmacy-filters select:focus {
        border-color: #00b894;
    }

    .filter-btn {
        height: 39px;
        padding: 0 16px;
        border: none;
        border-radius: 7px;
        background: #00b894;
        color: #fff;
        cursor: pointer;
        font-size: 13px;
        font-weight: 600;
    }

    .reset-btn {
        height: 39px;
        padding: 0 13px;
        display: inline-flex;
        align-items: center;
        text-decoration: none;
        border: 1px solid #dfe5e9;
        border-radius: 7px;
        color: #53636d;
        font-size: 13px;
    }

    .pharmacy-table-wrapper {
        overflow-x: auto;
    }

    .pharmacy-table {
        width: 100%;
        border-collapse: collapse;
        min-width: 1100px;
    }

    .pharmacy-table thead {
        background: #f8fafc;
    }

    .pharmacy-table th {
        color: #74818a;
        font-size: 12px;
        font-weight: 600;
        text-align: left;
        padding: 14px 17px;
        white-space: nowrap;
        border-top: 1px solid #edf0f2;
        border-bottom: 1px solid #edf0f2;
    }

    .pharmacy-table td {
        padding: 15px 17px;
        font-size: 13px;
        color: #44515a;
        border-bottom: 1px solid #f0f2f4;
        vertical-align: middle;
    }

    .pharmacy-table tbody tr:hover {
        background: #fbfdfd;
    }

    .pharmacy-name {
        font-weight: 600;
        color: #263238;
        margin-bottom: 4px;
    }

    .pharmacy-subtext {
        color: #82909a;
        font-size: 12px;
    }

    .account-badge,
    .verification-badge {
        display: inline-block;
        padding: 5px 9px;
        border-radius: 20px;
        font-size: 11px;
        font-weight: 600;
        white-space: nowrap;
    }

    .account-pending {
        background: #fff4df;
        color: #bb801c;
    }

    .account-active,
    .verify-approved {
        background: #e5f8f0;
        color: #07966f;
    }

    .account-inactive,
    .verify-rejected {
        background: #fff0ed;
        color: #d65d4b;
    }

    .account-suspended {
        background: #f0eaff;
        color: #7954c5;
    }

    .verify-pending {
        background: #fff4df;
        color: #bb801c;
    }

    .verify-missing {
        background: #edf0f2;
        color: #71808a;
    }

    .document-links {
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .document-links a {
        color: #0984e3;
        text-decoration: none;
        font-size: 12px;
        font-weight: 600;
    }

    .document-links a:hover {
        text-decoration: underline;
    }

    .document-missing {
        color: #9aa4aa;
        font-size: 12px;
    }

    .action-btn {
        border: none;
        border-radius: 6px;
        padding: 7px 11px;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        white-space: nowrap;
    }

    .suspend-btn {
        background: #fff0ed;
        color: #d65d4b;
    }

    .activate-btn {
        background: #e5f8f0;
        color: #07966f;
    }

    .no-action {
        color: #929da4;
        font-size: 12px;
    }

    .alert-message {
        padding: 12px 16px;
        margin-bottom: 18px;
        border-radius: 7px;
        font-size: 13px;
    }

    .alert-success {
        color: #087b5c;
        background: #e5f8f0;
        border: 1px solid #c5efdf;
    }

    .alert-error {
        color: #b44438;
        background: #fff0ed;
        border: 1px solid #f7d4ce;
    }

    .empty-pharmacies {
        text-align: center;
        padding: 45px 15px !important;
        color: #87939b !important;
    }

    .pharmacy-pagination {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        padding: 17px 20px;
    }

    .pagination-info {
        font-size: 12px;
        color: #7b8794;
    }

    .pagination-links {
        display: flex;
        gap: 6px;
    }

    .pagination-links a,
    .pagination-links span {
        min-width: 32px;
        height: 32px;
        display: flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #e1e7eb;
        border-radius: 6px;
        text-decoration: none;
        font-size: 12px;
        color: #52616b;
    }

    .pagination-links .current {
        background: #00b894;
        border-color: #00b894;
        color: #fff;
    }

    .pagination-links .disabled {
        opacity: .4;
        pointer-events: none;
    }

    @media (max-width: 1000px) {
        .pharmacy-stats {
            grid-template-columns: repeat(2, 1fr);
        }
    }

    @media (max-width: 600px) {
        .pharmacies-page {
            padding: 15px;
        }

        .pharmacy-stats {
            gap: 10px;
        }

        .pharmacy-stat-card {
            padding: 14px;
        }

        .pharmacy-stat-card h3 {
            font-size: 21px;
        }

        .pharmacy-filters {
            width: 100%;
        }

        .pharmacy-filters input,
        .pharmacy-filters select {
            width: 100%;
        }
    }
</style>

<?php include __DIR__ . '/../../layouts/admin/header.php'; ?>

<main class="main-content">

    <div class="pharmacies-page">

        <!-- PAGE HEADER -->
        <div class="pharmacies-header">
            <div>
                <h2>Pharmacy Management</h2>
                <p>View and manage registered pharmacies.</p>
            </div>

            <a href="verifications.php?type=pharmacy" class="verification-link">
                <i class="fas fa-file-circle-check"></i>
                Review Documents
            </a>
        </div>

        <!-- ALERT MESSAGES -->
        <?php if ($success_message): ?>
            <div class="alert-message alert-success">
                <i class="fas fa-check-circle"></i>
                <?= clean($success_message) ?>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="alert-message alert-error">
                <i class="fas fa-exclamation-circle"></i>
                <?= clean($error_message) ?>
            </div>
        <?php endif; ?>

        <!-- SUMMARY CARDS -->
        <div class="pharmacy-stats">

            <div class="pharmacy-stat-card">
                <div class="stat-icon stat-blue">
                    <i class="fas fa-clinic-medical"></i>
                </div>
                <div class="stat-label">Total Pharmacies</div>
                <h3><?= number_format($summary['total_pharmacies'] ?? 0) ?></h3>
            </div>

            <div class="pharmacy-stat-card">
                <div class="stat-icon stat-green">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="stat-label">Active Pharmacies</div>
                <h3><?= number_format($summary['active_pharmacies'] ?? 0) ?></h3>
            </div>

            <div class="pharmacy-stat-card">
                <div class="stat-icon stat-orange">
                    <i class="fas fa-clock"></i>
                </div>
                <div class="stat-label">Pending Accounts</div>
                <h3><?= number_format($summary['pending_pharmacies'] ?? 0) ?></h3>
            </div>

            <div class="pharmacy-stat-card">
                <div class="stat-icon stat-purple">
                    <i class="fas fa-file-alt"></i>
                </div>
                <div class="stat-label">Pending Verifications</div>
                <h3><?= number_format($summary['pending_verifications'] ?? 0) ?></h3>
            </div>

        </div>

        <!-- PHARMACY TABLE -->
        <div class="pharmacy-table-card">

            <div class="pharmacy-table-top">

                <h3>Registered Pharmacies</h3>

                <form method="GET" action="pharmacies.php" class="pharmacy-filters">

                    <input
                        type="text"
                        name="search"
                        placeholder="Search pharmacy..."
                        value="<?= clean($search) ?>"
                    >

                    <select name="account_status">
                        <option value="">All Account Status</option>

                        <?php foreach ($allowed_account_statuses as $status): ?>
                            <option
                                value="<?= clean($status) ?>"
                                <?= $account_status === $status ? 'selected' : '' ?>
                            >
                                <?= ucfirst($status) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>

                    <select name="verification_status">
                        <option value="">All Verification Status</option>
                        <option value="pending" <?= $verification_status === 'pending' ? 'selected' : '' ?>>
                            Pending
                        </option>
                        <option value="approved" <?= $verification_status === 'approved' ? 'selected' : '' ?>>
                            Approved
                        </option>
                        <option value="rejected" <?= $verification_status === 'rejected' ? 'selected' : '' ?>>
                            Rejected
                        </option>
                        <option value="not_submitted" <?= $verification_status === 'not_submitted' ? 'selected' : '' ?>>
                            Not Submitted
                        </option>
                    </select>

                    <button type="submit" class="filter-btn">
                        <i class="fas fa-search"></i> Filter
                    </button>

                    <a href="pharmacies.php" class="reset-btn">
                        Reset
                    </a>

                </form>

            </div>

            <div class="pharmacy-table-wrapper">

                <table class="pharmacy-table">

                    <thead>
                        <tr>
                            <th>Pharmacy</th>
                            <th>Contact</th>
                            <th>Location</th>
                            <th>Registration No.</th>
                            <th>PAN No.</th>
                            <th>Documents</th>
                            <th>Verification</th>
                            <th>Account Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (mysqli_num_rows($pharmacies_result) > 0): ?>

                        <?php while ($pharmacy = mysqli_fetch_assoc($pharmacies_result)): ?>

                            <?php
                                $account_class = match ($pharmacy['account_status']) {
                                    'active' => 'account-active',
                                    'pending' => 'account-pending',
                                    'inactive' => 'account-inactive',
                                    'suspended' => 'account-suspended',
                                    default => ''
                                };

                                $verification = $pharmacy['verification_status'] ?? 'not_submitted';

                                $verification_class = match ($verification) {
                                    'approved' => 'verify-approved',
                                    'pending' => 'verify-pending',
                                    'rejected' => 'verify-rejected',
                                    default => 'verify-missing'
                                };

                                $registration_url = documentUrl(
                                    $pharmacy['registration_certificate_path']
                                );

                                $pan_url = documentUrl(
                                    $pharmacy['pan_certificate_path']
                                );

                                $license_url = documentUrl(
                                    $pharmacy['pharmacy_license_path']
                                );

                                $location = array_filter([
                                    $pharmacy['municipality'],
                                    $pharmacy['district'],
                                    $pharmacy['province']
                                ]);

                                $location_text = implode(', ', $location);
                            ?>

                            <tr>

                                <td>
                                    <div class="pharmacy-name">
                                        <?= clean($pharmacy['name']) ?>
                                    </div>

                                    <div class="pharmacy-subtext">
                                        ID: #<?= (int) $pharmacy['id'] ?>
                                    </div>
                                </td>

                                <td>
                                    <div><?= clean($pharmacy['email']) ?></div>
                                    <div class="pharmacy-subtext">
                                        <?= clean($pharmacy['phone']) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= clean($location_text ?: 'N/A') ?>

                                    <?php if ($pharmacy['ward']): ?>
                                        <div class="pharmacy-subtext">
                                            Ward <?= (int) $pharmacy['ward'] ?>
                                            <?= $pharmacy['street']
                                                ? ', ' . clean($pharmacy['street'])
                                                : '' ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?= clean(
                                        $pharmacy['registration_no']
                                        ?: 'N/A'
                                    ) ?>
                                </td>

                                <td>
                                    <?= clean(
                                        $pharmacy['pan_no']
                                        ?: 'N/A'
                                    ) ?>
                                </td>

                                <td>
                                    <div class="document-links">

                                        <?php if ($registration_url): ?>
                                            <a href="<?= clean($registration_url) ?>" target="_blank" rel="noopener">
                                                <i class="fas fa-file-pdf"></i>
                                                Registration
                                            </a>
                                        <?php endif; ?>

                                        <?php if ($pan_url): ?>
                                            <a href="<?= clean($pan_url) ?>" target="_blank" rel="noopener">
                                                <i class="fas fa-file-pdf"></i>
                                                PAN Certificate
                                            </a>
                                        <?php endif; ?>

                                        <?php if ($license_url): ?>
                                            <a href="<?= clean($license_url) ?>" target="_blank" rel="noopener">
                                                <i class="fas fa-file-pdf"></i>
                                                Pharmacy License
                                            </a>
                                        <?php endif; ?>

                                        <?php if (!$registration_url && !$pan_url && !$license_url): ?>
                                            <span class="document-missing">
                                                No documents
                                            </span>
                                        <?php endif; ?>

                                    </div>
                                </td>

                                <td>
                                    <span class="verification-badge <?= $verification_class ?>">
                                        <?= $verification === 'not_submitted'
                                            ? 'Not Submitted'
                                            : ucfirst(clean($verification)) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="account-badge <?= $account_class ?>">
                                        <?= ucfirst(clean($pharmacy['account_status'])) ?>
                                    </span>
                                </td>

                                <td>

                                    <?php if ($pharmacy['account_status'] === 'active'): ?>

                                        <form
                                            method="POST"
                                            action="pharmacies.php"
                                            onsubmit="return confirm('Are you sure you want to suspend this pharmacy account?');"
                                        >
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= clean($_SESSION['csrf_token']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="pharmacy_id"
                                                value="<?= (int) $pharmacy['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="suspended"
                                            >

                                            <button
                                                type="submit"
                                                name="update_status"
                                                class="action-btn suspend-btn"
                                            >
                                                Suspend
                                            </button>
                                        </form>

                                    <?php elseif (
                                        in_array(
                                            $pharmacy['account_status'],
                                            ['inactive', 'suspended'],
                                            true
                                        ) &&
                                        $verification === 'approved'
                                    ): ?>

                                        <form
                                            method="POST"
                                            action="pharmacies.php"
                                            onsubmit="return confirm('Reactivate this pharmacy account?');"
                                        >
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= clean($_SESSION['csrf_token']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="pharmacy_id"
                                                value="<?= (int) $pharmacy['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="active"
                                            >

                                            <button
                                                type="submit"
                                                name="update_status"
                                                class="action-btn activate-btn"
                                            >
                                                Activate
                                            </button>
                                        </form>

                                    <?php else: ?>

                                        <span class="no-action">
                                            No action
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="9" class="empty-pharmacies">
                                <i class="fas fa-clinic-medical"
                                   style="font-size: 26px; margin-bottom: 10px;"></i>
                                <br>
                                No pharmacies found.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <div class="pharmacy-pagination">

                <div class="pagination-info">
                    Showing
                    <?= $total_pharmacies > 0 ? $offset + 1 : 0 ?>
                    -
                    <?= min($offset + $limit, $total_pharmacies) ?>
                    of <?= $total_pharmacies ?> pharmacies
                </div>

                <?php
                    $query_params = [
                        'search' => $search,
                        'account_status' => $account_status,
                        'verification_status' => $verification_status
                    ];

                    $query_params = array_filter(
                        $query_params,
                        fn($value) => $value !== ''
                    );
                ?>

                <div class="pagination-links">

                    <a
                        href="?<?= http_build_query(array_merge(
                            $query_params,
                            ['page' => max(1, $page - 1)]
                        )) ?>"
                        class="<?= $page <= 1 ? 'disabled' : '' ?>"
                    >
                        <i class="fas fa-chevron-left"></i>
                    </a>

                    <span class="current">
                        <?= $page ?>
                    </span>

                    <a
                        href="?<?= http_build_query(array_merge(
                            $query_params,
                            ['page' => min($total_pages, $page + 1)]
                        )) ?>"
                        class="<?= $page >= $total_pages ? 'disabled' : '' ?>"
                    >
                        <i class="fas fa-chevron-right"></i>
                    </a>

                </div>

            </div>

        </div>

    </div>

</main>
