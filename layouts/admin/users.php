
<?php
session_start();

require_once __DIR__ . '/../../config/conn.php';

/* -----------------------------------------
   ADMIN AUTHENTICATION
----------------------------------------- */

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../sign_in");
    exit;
}
$title = "Manage Users";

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
    header("Location: ../../sign_in");
    exit;
}

/* -----------------------------------------
   CSRF TOKEN
----------------------------------------- */

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function clean($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/* -----------------------------------------
   UPDATE USER STATUS
----------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['update_status'])) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $_SESSION['error'] = "Invalid request. Please try again.";
        header("Location: users");
        exit;
    }

    $target_id = filter_var(
        $_POST['user_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $new_status = $_POST['new_status'] ?? '';

    if (!$target_id || $target_id === $admin_id) {
        $_SESSION['error'] = "You cannot change your own account status.";
        header("Location: users");
        exit;
    }

    if (!in_array($new_status, ['active', 'inactive'], true)) {
        $_SESSION['error'] = "Invalid account status.";
        header("Location: users");
        exit;
    }

    $update_sql = "
        UPDATE users
        SET status = ?
        WHERE id = ?
          AND id <> ?
    ";

    $update_stmt = mysqli_prepare($conn, $update_sql);

    mysqli_stmt_bind_param(
        $update_stmt,
        "sii",
        $new_status,
        $target_id,
        $admin_id
    );

    if (mysqli_stmt_execute($update_stmt)
        && mysqli_stmt_affected_rows($update_stmt) > 0) {

        $_SESSION['success'] = "User status updated successfully.";

    } else {
        $_SESSION['error'] = "No changes were made or the user was not found.";
    }

    header("Location: users");
    exit;
}

/* -----------------------------------------
   FILTERS
----------------------------------------- */

$search = trim($_GET['search'] ?? '');
$role_filter = $_GET['role'] ?? '';
$status_filter = $_GET['status'] ?? '';

$allowed_statuses = ['active', 'inactive'];
$allowed_roles = ['Admin', 'Pharmacist', 'Supplier'];

if (!in_array($status_filter, $allowed_statuses, true)) {
    $status_filter = '';
}

if (!in_array($role_filter, $allowed_roles, true)) {
    $role_filter = '';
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
        u.name LIKE ?
        OR u.email LIKE ?
        OR u.phone LIKE ?
        OR CAST(u.id AS CHAR) LIKE ?
    )";

    $search_value = '%' . $search . '%';

    $params[] = $search_value;
    $params[] = $search_value;
    $params[] = $search_value;
    $params[] = $search_value;

    $types .= "ssss";
}

if ($role_filter !== '') {
    $where[] = "r.role_name = ?";
    $params[] = $role_filter;
    $types .= "s";
}

if ($status_filter !== '') {
    $where[] = "u.status = ?";
    $params[] = $status_filter;
    $types .= "s";
}

$where_sql = !empty($where)
    ? "WHERE " . implode(" AND ", $where)
    : "";

/* -----------------------------------------
   BIND PARAMETER HELPER
----------------------------------------- */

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

/* -----------------------------------------
   TOTAL USERS
----------------------------------------- */

$count_sql = "
    SELECT COUNT(*) AS total
    FROM users u
    JOIN roles r ON r.id = u.role_id
    $where_sql
";

$count_stmt = mysqli_prepare($conn, $count_sql);

$count_params = $params;
bindDynamicParams($count_stmt, $types, $count_params);

mysqli_stmt_execute($count_stmt);

$count_result = mysqli_stmt_get_result($count_stmt);
$total_users = (int) mysqli_fetch_assoc($count_result)['total'];

$total_pages = max(1, (int) ceil($total_users / $limit));

if ($page > $total_pages) {
    $page = $total_pages;
}

$offset = ($page - 1) * $limit;

/* -----------------------------------------
   FETCH USERS
----------------------------------------- */

$user_sql = "
    SELECT
        u.id,
        u.name,
        u.email,
        u.phone,
        u.status,
        u.created_at,
        r.role_name
    FROM users u
    JOIN roles r ON r.id = u.role_id
    $where_sql
    ORDER BY u.created_at DESC
    LIMIT ? OFFSET ?
";

$user_stmt = mysqli_prepare($conn, $user_sql);

$user_params = $params;
$user_types = $types . "ii";

$user_params[] = $limit;
$user_params[] = $offset;

bindDynamicParams($user_stmt, $user_types, $user_params);

mysqli_stmt_execute($user_stmt);

$users_result = mysqli_stmt_get_result($user_stmt);

/* -----------------------------------------
   SUMMARY COUNTS
----------------------------------------- */

$summary_sql = "
    SELECT
        COUNT(*) AS total_users,
        SUM(u.status = 'active') AS active_users,
        SUM(u.status = 'inactive') AS inactive_users,
        SUM(LOWER(r.role_name) = 'pharmacist') AS pharmacists,
        SUM(LOWER(r.role_name) = 'supplier') AS suppliers
    FROM users u
    JOIN roles r ON r.id = u.role_id
";

$summary_result = mysqli_query($conn, $summary_sql);
$summary = mysqli_fetch_assoc($summary_result);

/* -----------------------------------------
   ROLE OPTIONS
----------------------------------------- */

$roles_result = mysqli_query(
    $conn,
    "SELECT role_name FROM roles ORDER BY role_name ASC"
);

$success_message = $_SESSION['success'] ?? '';
$error_message = $_SESSION['error'] ?? '';

unset($_SESSION['success'], $_SESSION['error']);

?>

<style>
    .users-page {
        padding: 25px;
        color: #263238;
        font-family: 'Inter', sans-serif;
        margin-left: 245px;
    }

    .users-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 15px;
        margin-bottom: 25px;
    }

    .users-header h2 {
        font-size: 24px;
        font-weight: 700;
        margin: 0 0 6px;
    }

    .users-header p {
        color: #7b8794;
        font-size: 14px;
        margin: 0;
    }

    .user-stats {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 18px;
        margin-bottom: 25px;
    }

    .user-stat-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 16px;
        display: flex;
        align-items: center;
        gap: 14px
    }

    .user-stat-card .stat-label {
        font-size: 12px;
    }

    .user-stat-card h3 {
        font-size: 22px;
        margin-bottom: 4px;
    }

    .user-stat-card .stat-icon {
        width: 44px;
        height: 44px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 19px;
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

    .users-table-card {
        background: #fff;
        border: 1px solid #edf0f2;
        border-radius: 10px;
        overflow: hidden;
    }

    .users-table-top {
        padding: 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 15px;
    }

    .users-table-top h3 {
        font-size: 17px;
        margin: 0;
        font-weight: 650;
    }

    .users-filters {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
    }

    .users-filters input,
    .users-filters select {
        height: 39px;
        border: 1px solid #dfe5e9;
        border-radius: 7px;
        padding: 0 11px;
        outline: none;
        font-size: 13px;
        color: #37474f;
        background: #fff;
    }

    .users-filters input {
        width: 220px;
    }

    .users-filters input:focus,
    .users-filters select:focus {
        border-color: #00b894;
    }

    .filter-btn {
        height: 39px;
        padding: 0 17px;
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
        padding: 0 14px;
        display: inline-flex;
        align-items: center;
        text-decoration: none;
        border: 1px solid #dfe5e9;
        border-radius: 7px;
        color: #53636d;
        font-size: 13px;
    }

    .users-table-wrapper {
        overflow-x: auto;
    }

    .users-table {
        width: 100%;
        border-collapse: collapse;
        min-width: 850px;
    }

    .users-table thead {
        background: #f8fafc;
    }

    .users-table th {
        color: #74818a;
        font-size: 12px;
        font-weight: 600;
        text-align: left;
        padding: 14px 18px;
        white-space: nowrap;
        border-top: 1px solid #edf0f2;
        border-bottom: 1px solid #edf0f2;
    }

    .users-table td {
        padding: 15px 18px;
        font-size: 13px;
        color: #44515a;
        border-bottom: 1px solid #f0f2f4;
        vertical-align: middle;
    }

    .users-table tbody tr:hover {
        background: #fbfdfd;
    }

    .user-name {
        font-weight: 600;
        color: #263238;
    }

    .user-id {
        color: #82909a;
        font-size: 12px;
    }

    .user-role,
    .user-status {
        display: inline-block;
        padding: 5px 10px;
        border-radius: 20px;
        font-size: 11px;
        font-weight: 600;
        white-space: nowrap;
    }

    .role-admin {
        background: #f0eaff;
        color: #7954c5;
    }

    .role-pharmacist {
        background: #e8f1ff;
        color: #2476c9;
    }

    .role-supplier {
        background: #fff2df;
        color: #c18420;
    }

    .status-active {
        background: #e5f8f0;
        color: #07966f;
    }

    .status-inactive {
        background: #fff0ed;
        color: #d65d4b;
    }

    .status-action {
        border: none;
        border-radius: 6px;
        padding: 7px 11px;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
    }

    .deactivate-btn {
        background: #fff0ed;
        color: #d65d4b;
    }

    .activate-btn {
        background: #e5f8f0;
        color: #07966f;
    }

    .self-account {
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

    .empty-users {
        text-align: center;
        padding: 45px 15px !important;
        color: #87939b !important;
    }

    .users-pagination {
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
        .user-stats {
            grid-template-columns: repeat(2, 1fr);
        }
    }

    @media (max-width: 600px) {
        .users-page {
            padding: 15px;
        }

        .user-stats {
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .user-stat-card {
            padding: 14px;
        }

        .user-stat-card h3 {
            font-size: 21px;
        }

        .users-filters {
            width: 100%;
        }

        .users-filters input,
        .users-filters select {
            width: 100%;
        }
    }
</style>

<?php include 'partials/header.php'; ?>

<main class="main-content">

    <div class="users-page">

        <!-- PAGE HEADER -->
        <div class="users-header">
            <div>
                <h2>Users Management</h2>
                <p>View and manage registered users of Pharmalyze.</p>
            </div>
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
        <div class="user-stats">
            <div class="user-stat-card">
                <div class="stat-icon stat-blue">
                    <i class="fas fa-users"></i>
                </div>
                <div class="stat-label">
                <h3><?= number_format($summary['total_users'] ?? 0) ?></h3>
                <p>Total Users</p>
                </div>
            </div>

            <div class="user-stat-card">
                <div class="stat-icon stat-green">
                    <i class="fas fa-user-check"></i>
                </div>
                <div class="stat-label">
                <h3><?= number_format($summary['active_users'] ?? 0) ?></h3>
                <p>Active Users</p>
                </div>
            </div>

            <div class="user-stat-card">
                <div class="stat-icon stat-orange">
                    <i class="fas fa-user-times"></i>
                </div>
                <div class="stat-label">
                <h3><?= number_format($summary['inactive_users'] ?? 0) ?></h3>
                <p>Inactive Users</p>
                </div>
            </div>

            <div class="user-stat-card">
                <div class="stat-icon stat-purple">
                    <i class="fas fa-user-nurse"></i>
                </div>
                <div class="stat-label">
                <h3><?= number_format($summary['pharmacists'] ?? 0) ?></h3>
                <p>Pharmacists</p>
                </div>
            </div>

        </div>

        <!-- USERS TABLE -->
        <div class="users-table-card">

            <div class="users-table-top">

                <h3>Registered Users</h3>

                <form method="GET" action="users" class="users-filters">

                    <input
                        type="text"
                        name="search"
                        placeholder="Search users..."
                        value="<?= clean($search) ?>"
                    >

                    <select name="role">
                        <option value="">All Roles</option>

                        <?php while ($role = mysqli_fetch_assoc($roles_result)): ?>
                            <option
                                value="<?= clean($role['role_name']) ?>"
                                <?= $role_filter === $role['role_name'] ? 'selected' : '' ?>
                            >
                                <?= clean($role['role_name']) ?>
                            </option>
                        <?php endwhile; ?>

                    </select>

                    <select name="status">
                        <option value="">All Status</option>
                        <option value="active" <?= $status_filter === 'active' ? 'selected' : '' ?>>
                            Active
                        </option>
                        <option value="inactive" <?= $status_filter === 'inactive' ? 'selected' : '' ?>>
                            Inactive
                        </option>
                    </select>

                    <button type="submit" class="filter-btn">
                        <i class="fas fa-search"></i> Search
                    </button>

                    <a href="users" class="reset-btn">
                        Reset
                    </a>

                </form>

            </div>

            <div class="users-table-wrapper">

                <table class="users-table">

                    <thead>
                        <tr>
                            <th>User ID</th>
                            <th>User Details</th>
                            <th>Phone</th>
                            <th>Role</th>
                            <th>Joined Date</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (mysqli_num_rows($users_result) > 0): ?>

                        <?php while ($user = mysqli_fetch_assoc($users_result)): ?>

                            <?php
                                $role_class = match (strtolower($user['role_name'])) {
                                    'admin' => 'role-admin',
                                    'pharmacist' => 'role-pharmacist',
                                    'supplier' => 'role-supplier',
                                    default => ''
                                };

                                $status_class = $user['status'] === 'active'
                                    ? 'status-active'
                                    : 'status-inactive';
                            ?>

                            <tr>

                                <td>
                                    <span class="user-id">
                                        #<?= (int) $user['id'] ?>
                                    </span>
                                </td>

                                <td>
                                    <div class="user-name">
                                        <?= clean($user['name']) ?>
                                    </div>
                                    <div class="user-id">
                                        <?= clean($user['email']) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= clean($user['phone'] ?: 'N/A') ?>
                                </td>

                                <td>
                                    <span class="user-role <?= $role_class ?>">
                                        <?= clean($user['role_name']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= date('d M Y', strtotime($user['created_at'])) ?>
                                </td>

                                <td>
                                    <span class="user-status <?= $status_class ?>">
                                        <?= ucfirst(clean($user['status'])) ?>
                                    </span>
                                </td>

                                <td>

                                    <?php if ((int) $user['id'] === $admin_id): ?>

                                        <span class="self-account">
                                            Current account
                                        </span>

                                    <?php else: ?>

                                        <form
                                            method="POST"
                                            action="users"
                                            onsubmit="return confirm('Are you sure you want to <?= $user['status'] === 'active' ? 'deactivate' : 'activate' ?> this user?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= clean($_SESSION['csrf_token']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="user_id"
                                                value="<?= (int) $user['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="<?= $user['status'] === 'active' ? 'inactive' : 'active' ?>"
                                            >

                                            <button
                                                type="submit"
                                                name="update_status"
                                                class="status-action <?= $user['status'] === 'active' ? 'deactivate-btn' : 'activate-btn' ?>"
                                            >
                                                <?= $user['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7" class="empty-users">
                                <i class="fas fa-users" style="font-size: 25px; margin-bottom: 10px;"></i>
                                <br>
                                No users found.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <div class="users-pagination">

                <div class="pagination-info">
                    Showing
                    <?= $total_users > 0 ? $offset + 1 : 0 ?>
                    -
                    <?= min($offset + $limit, $total_users) ?>
                    of <?= $total_users ?> users
                </div>

                <div class="pagination-links">

                    <?php
                        $query_params = [
                            'search' => $search,
                            'role' => $role_filter,
                            'status' => $status_filter
                        ];

                        $query_params = array_filter(
                            $query_params,
                            fn($value) => $value !== ''
                        );
                    ?>

                    <a
                        href="?<?= http_build_query(array_merge($query_params, ['page' => max(1, $page - 1)])) ?>"
                        class="<?= $page <= 1 ? 'disabled' : '' ?>"
                    >
                        <i class="fas fa-chevron-left"></i>
                    </a>

                    <span class="current">
                        <?= $page ?>
                    </span>

                    <a
                        href="?<?= http_build_query(array_merge($query_params, ['page' => min($total_pages, $page + 1)])) ?>"
                        class="<?= $page >= $total_pages ? 'disabled' : '' ?>"
                    >
                        <i class="fas fa-chevron-right"></i>
                    </a>

                </div>

            </div>

        </div>

    </div>
</main>

<?php include 'partials/footer.php'; ?>
