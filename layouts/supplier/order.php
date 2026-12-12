<?php

$title = "Orders";

include 'partials/header.php';

require_once __DIR__ . '/../../config/conn.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$user_id = $_SESSION['user_id'] ?? 0;

$supplier_stmt = mysqli_prepare(
    $conn,
    "SELECT id FROM supply_companies WHERE user_id = ? LIMIT 1"
);

mysqli_stmt_bind_param($supplier_stmt, "i", $user_id);
mysqli_stmt_execute($supplier_stmt);

$supplier_result = mysqli_stmt_get_result($supplier_stmt);
$supplier_data = mysqli_fetch_assoc($supplier_result);

$supplier_id = (int) ($supplier_data['id'] ?? 0);

/*
|--------------------------------------------------------------------------
| SEARCH / FILTER
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');
$status = trim($_GET['status'] ?? '');
$date_filter = trim($_GET['date'] ?? '');

/*
|--------------------------------------------------------------------------
| ALLOWED STATUSES
|--------------------------------------------------------------------------
*/

$allowed_statuses = [
    'pending',
    'processing',
    'delivered',
    'cancelled'
];

if (!in_array($status, $allowed_statuses)) {
    $status = '';
}

/*
|--------------------------------------------------------------------------
| STATUS COUNTS
|--------------------------------------------------------------------------
*/

$count_sql = "
    SELECT
        COUNT(*) AS total_orders,
        COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_orders,
        COALESCE(SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END), 0) AS processing_orders,
        COALESCE(SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END), 0) AS delivered_orders,
        COALESCE(SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END), 0) AS cancelled_orders
    FROM supplier_orders
    WHERE supplier_id = ?
";

$count_stmt = mysqli_prepare($conn, $count_sql);
mysqli_stmt_bind_param($count_stmt, "i", $supplier_id);
mysqli_stmt_execute($count_stmt);

$count_result = mysqli_stmt_get_result($count_stmt);

$count_data = mysqli_fetch_assoc($count_result);

/*
|--------------------------------------------------------------------------
| BUILD ORDER QUERY
|--------------------------------------------------------------------------
*/

$where = [];
$params = [];
$types = "";

/*
|--------------------------------------------------------------------------
| SEARCH
|--------------------------------------------------------------------------
*/

if ($search !== '') {

    $where[] = "
        (
            CAST(o.id AS CHAR) LIKE ?
            OR p.name LIKE ?
        )
    ";

    $search_value = "%" . $search . "%";

    $params[] = $search_value;
    $params[] = $search_value;

    $types .= "ss";
}

/*
|--------------------------------------------------------------------------
| STATUS FILTER
|--------------------------------------------------------------------------
*/

if ($status !== '') {
    $where[] = "LOWER(so.status) = ?";
    $params[] = strtolower($status);
    $types .= "s";
}

/*
|--------------------------------------------------------------------------
| DATE FILTER
|--------------------------------------------------------------------------
*/

if ($date_filter === 'today') {

    $where[] = "DATE(o.created_at) = CURDATE()";

} elseif ($date_filter === 'week') {

    $where[] = "o.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";

} elseif ($date_filter === 'month') {

    $where[] = "o.created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)";
}

/*
|--------------------------------------------------------------------------
| WHERE CLAUSE
|--------------------------------------------------------------------------
*/

$where_sql = "";
if (!empty($where)) {
    $where_sql = "WHERE " . implode(" AND ", $where);
}

/*
|--------------------------------------------------------------------------
| PAGINATION
|--------------------------------------------------------------------------
*/

$limit = 10;
$page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
if ($page < 1) {
    $page = 1;
}

/*
|--------------------------------------------------------------------------
| COUNT FILTERED ORDERS
|--------------------------------------------------------------------------
*/

$count_filtered_sql = "
    SELECT COUNT(DISTINCT so.id) AS total
    FROM supplier_orders so
    INNER JOIN orders o
        ON o.id = so.order_id
    INNER JOIN users u
        ON u.id = o.p_id
    LEFT JOIN pharmacies p
        ON p.user_id = u.id
    $where_sql
";

$count_stmt = mysqli_prepare($conn, $count_filtered_sql);

if ($count_stmt && !empty($params)) {
    mysqli_stmt_bind_param($count_stmt, $types, ...$params);
}

if ($count_stmt) {
    mysqli_stmt_execute($count_stmt);

    $count_result = mysqli_stmt_get_result($count_stmt);

    $filtered_data = mysqli_fetch_assoc($count_result);

    $total_orders = (int) ($filtered_data['total'] ?? 0);

} else {
    $total_orders = 0;
}

$total_pages = max(1, ceil($total_orders / $limit));

if ($page > $total_pages) {
    $page = $total_pages;
}

$offset = ($page - 1) * $limit;

/*
|--------------------------------------------------------------------------
| ORDER LIST
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        so.id AS supplier_order_id,
        so.order_id,
        so.status,
        so.created_at AS supplier_order_date,
        o.order_date,
        p.name AS pharmacy_name,
        COUNT(DISTINCT oi.id) AS item_count,
        COALESCE(
            SUM(oi.quantity * oi.unit_price),
            0
        ) AS total_amount
    FROM supplier_orders so
    INNER JOIN orders o
        ON o.id = so.order_id
    INNER JOIN users u
        ON u.id = o.p_id
    LEFT JOIN pharmacies p
        ON p.user_id = u.id
    LEFT JOIN orders_items oi
        ON oi.supplier_order_id = so.id
    $where_sql
    GROUP BY
        so.id,
        so.order_id,
        so.status,
        so.created_at,
        o.order_date,
        p.name
    ORDER BY
        o.order_date DESC,
        so.id DESC
    LIMIT ? OFFSET ?
";
/*
|--------------------------------------------------------------------------
| PREPARE
|--------------------------------------------------------------------------
*/

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    die("Order query failed: " . mysqli_error($conn));
}

/*
|--------------------------------------------------------------------------
| BIND PARAMETERS
|--------------------------------------------------------------------------
*/

$final_types = $types . "ii";

$final_params = $params;
$final_params[] = $limit;
$final_params[] = $offset;

mysqli_stmt_bind_param(
    $stmt,
    $final_types,
    ...$final_params
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function statusClass($status)
{
    switch (strtolower($status)) {

        case 'pending':
            return 'status-pending';

        case 'processing':
            return 'status-processing';

        case 'delivered':
            return 'status-delivered';

        case 'cancelled':
            return 'status-cancelled';

        default:
            return 'status-default';
    }
}

function statusLabel($status)
{
    return ucfirst(strtolower($status));
}

/*
|--------------------------------------------------------------------------
| PAGINATION URL
|--------------------------------------------------------------------------
*/

function pageUrl($page)
{
    $query = $_GET;

    $query['page'] = $page;

    return '?' . http_build_query($query);
}

?>

<style>
    /* =========================================================
   ORDERS PAGE
========================================================= */

    .orders-page {
        padding: 25px 30px;
        padding-top: 0px;
        margin-left: 245px;
        background: #f8fafc;
        min-height: calc(100vh - 70px);
    }

    /* =========================================================
   HEADER
========================================================= */

    .orders-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 25px;
    }

    .orders-header h1 {
        margin: 0;
        font-size: 25px;
        font-weight: 700;
        color: #1e293b;
    }

    .orders-header p {
        margin: 6px 0 0;
        color: #64748b;
        font-size: 14px;
    }

    /* =========================================================
   STATUS CARDS
========================================================= */

    .order-status-cards {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 18px;
        margin-bottom: 25px;
    }

    .status-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 20px;
        text-decoration: none;
        display: flex;
        align-items: center;
        justify-content: space-between;
        transition: 0.2s ease;
        cursor: pointer;
    }

    .status-card:hover {
        transform: translateY(-2px);
        border-color: #cbd5e1;
        box-shadow: 0 5px 18px rgba(15, 23, 42, 0.06);
    }

    .status-card.active {
        border: 2px solid #00b894;
        padding: 19px;
    }

    .status-card-left {
        display: flex;
        flex-direction: column;
        gap: 7px;
    }

    .status-card-title {
        font-size: 14px;
        color: #64748b;
        font-weight: 500;
    }

    .status-card-number {
        font-size: 27px;
        font-weight: 700;
        color: #1e293b;
    }

    .status-card-icon {
        width: 45px;
        height: 45px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
    }

    .pending-icon {
        background: #fff7ed;
        color: #f97316;
    }

    .processing-icon {
        background: #eff6ff;
        color: #2563eb;
    }

    .delivered-icon {
        background: #ecfdf5;
        color: #059669;
    }

    .cancelled-icon {
        background: #fef2f2;
        color: #dc2626;
    }

    /* =========================================================
   FILTER AREA
========================================================= */

    .orders-toolbar {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 18px;
        margin-bottom: 20px;

        display: flex;
        align-items: center;
        gap: 12px;
    }

    .search-box {
        flex: 1;
        position: relative;
    }

    .search-box i {
        position: absolute;
        left: 13px;
        top: 50%;
        transform: translateY(-50%);
        color: #94a3b8;
        font-size: 14px;
    }

    .search-box input {
        width: 100%;
        height: 42px;
        padding: 0 15px 0 38px;
        border: 1px solid #dbe2ea;
        border-radius: 8px;
        outline: none;
        font-size: 14px;
        box-sizing: border-box;
    }

    .search-box input:focus {
        border-color: #00b894;
    }

    .filter-select {
        height: 42px;
        min-width: 150px;
        border: 1px solid #dbe2ea;
        border-radius: 8px;
        padding: 0 12px;
        background: #ffffff;
        color: #334155;
        outline: none;
        font-size: 14px;
    }

    .filter-select:focus {
        border-color: #00b894;
    }

    .filter-btn {
        height: 42px;
        padding: 0 18px;
        border: none;
        border-radius: 8px;
        background: #00b894;
        color: white;
        font-size: 14px;
        font-weight: 600;
        cursor: pointer;
    }

    .filter-btn:hover {
        background: #00a383;
    }

    .clear-btn {
        height: 42px;
        padding: 0 15px;
        border: 1px solid #dbe2ea;
        border-radius: 8px;
        background: #ffffff;
        color: #475569;
        text-decoration: none;
        display: flex;
        align-items: center;
        font-size: 14px;
    }

    /* =========================================================
   TABLE SECTION
========================================================= */

    .orders-table-container {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        overflow: hidden;
    }

    .orders-table-header {
        padding: 20px;
        border-bottom: 1px solid #e2e8f0;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .orders-table-header h2 {
        margin: 0;
        font-size: 17px;
        color: #1e293b;
    }

    .orders-table-header span {
        color: #64748b;
        font-size: 13px;
    }

    .table-wrapper {
        width: 100%;
        overflow-x: auto;
    }

    .orders-table {
        width: 100%;
        border-collapse: collapse;
    }

    .orders-table th {
        background: #f8fafc;
        color: #64748b;
        font-size: 12px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.3px;
        padding: 14px 18px;
        text-align: left;
        white-space: nowrap;
    }

    .orders-table td {
        padding: 16px 18px;
        border-top: 1px solid #eef2f6;
        color: #334155;
        font-size: 14px;
        white-space: nowrap;
    }

    .orders-table tbody tr:hover {
        background: #fafafa;
    }

    .order-id {
        color: #0984e3;
        font-weight: 600;
    }

    .pharmacy-name {
        font-weight: 600;
        color: #1e293b;
    }

    .order-date {
        color: #64748b;
    }

    .items-count {
        color: #475569;
    }

    .total-amount {
        font-weight: 600;
        color: #1e293b;
    }

    /* =========================================================
   STATUS BADGES
========================================================= */

    .status-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 10px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: 600;
    }

    .status-badge::before {
        content: "";
        width: 6px;
        height: 6px;
        border-radius: 50%;
    }

    .status-pending {
        background: #fff7ed;
        color: #c2410c;
    }

    .status-pending::before {
        background: #f97316;
    }

    .status-processing {
        background: #eff6ff;
        color: #1d4ed8;
    }

    .status-processing::before {
        background: #2563eb;
    }

    .status-delivered {
        background: #ecfdf5;
        color: #047857;
    }

    .status-delivered::before {
        background: #10b981;
    }

    .status-cancelled {
        background: #fef2f2;
        color: #b91c1c;
    }

    .status-cancelled::before {
        background: #ef4444;
    }

    .status-default {
        background: #f1f5f9;
        color: #475569;
    }

    /* =========================================================
   VIEW BUTTON
========================================================= */

    .view-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;

        padding: 7px 12px;

        border: 1px solid #dbe2ea;
        border-radius: 7px;

        background: #ffffff;
        color: #334155;

        text-decoration: none;

        font-size: 13px;
        font-weight: 500;

        transition: 0.2s;
    }

    .view-btn:hover {
        border-color: #00b894;
        color: #00a383;
        background: #f0fdf9;
    }

    /* =========================================================
   EMPTY STATE
========================================================= */

    .empty-orders {
        text-align: center;
        padding: 55px 20px;
    }

    .empty-orders i {
        font-size: 38px;
        color: #cbd5e1;
        margin-bottom: 12px;
    }

    .empty-orders h3 {
        margin: 0 0 6px;
        color: #334155;
        font-size: 16px;
    }

    .empty-orders p {
        margin: 0;
        color: #94a3b8;
        font-size: 13px;
    }

    /* =========================================================
   PAGINATION
========================================================= */

    .pagination {
        padding: 18px 20px;
        border-top: 1px solid #e2e8f0;

        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 6px;
    }

    .pagination a,
    .pagination span {
        min-width: 34px;
        height: 34px;

        padding: 0 10px;

        display: flex;
        align-items: center;
        justify-content: center;

        border: 1px solid #dbe2ea;
        border-radius: 7px;

        text-decoration: none;

        color: #475569;
        font-size: 13px;

        box-sizing: border-box;
    }

    .pagination a:hover {
        border-color: #00b894;
        color: #00a383;
    }

    .pagination .active-page {
        background: #00b894;
        color: #ffffff;
        border-color: #00b894;
    }

    .pagination .disabled {
        opacity: 0.45;
        pointer-events: none;
    }

    /* =========================================================
   RESPONSIVE
========================================================= */

    @media (max-width: 1000px) {

        .order-status-cards {
            grid-template-columns: repeat(2, 1fr);
        }

        .orders-toolbar {
            flex-wrap: wrap;
        }

        .search-box {
            flex-basis: 100%;
        }
    }

    @media (max-width: 650px) {

        .orders-page {
            padding: 18px 15px;
        }

        .order-status-cards {
            grid-template-columns: 1fr;
        }

        .orders-toolbar {
            flex-direction: column;
            align-items: stretch;
        }

        .search-box {
            width: 100%;
        }

        .filter-select,
        .filter-btn,
        .clear-btn {
            width: 100%;
        }

        .orders-header h1 {
            font-size: 21px;
        }
    }
</style>


<div class="orders-page">

    <!-- =====================================================
         PAGE HEADER
    ====================================================== -->

    <div class="orders-header">

        <div>
            <h1>Orders</h1>

            <p>
                Manage and track pharmacy orders
            </p>
        </div>

    </div>


    <!-- =====================================================
         STATUS CARDS
    ====================================================== -->

    <div class="order-status-cards">

        <!-- PENDING -->

        <a href="?status=pending" class="status-card <?= $status === 'pending' ? 'active' : '' ?>">

            <div class="status-card-left">

                <span class="status-card-title">
                    Pending
                </span>

                <span class="status-card-number">
                    <?= (int) $count_data['pending_orders'] ?>
                </span>

            </div>

            <div class="status-card-icon pending-icon">

                <i class="fa-solid fa-clock"></i>

            </div>

        </a>


        <!-- PROCESSING -->

        <a href="?status=processing" class="status-card <?= $status === 'processing' ? 'active' : '' ?>">

            <div class="status-card-left">

                <span class="status-card-title">
                    Processing
                </span>

                <span class="status-card-number">
                    <?= (int) $count_data['processing_orders'] ?>
                </span>

            </div>

            <div class="status-card-icon processing-icon">

                <i class="fa-solid fa-spinner"></i>

            </div>

        </a>


        <!-- DELIVERED -->

        <a href="?status=delivered" class="status-card <?= $status === 'delivered' ? 'active' : '' ?>">

            <div class="status-card-left">

                <span class="status-card-title">
                    Delivered
                </span>

                <span class="status-card-number">
                    <?= (int) $count_data['delivered_orders'] ?>
                </span>

            </div>

            <div class="status-card-icon delivered-icon">

                <i class="fa-solid fa-circle-check"></i>

            </div>

        </a>


        <!-- CANCELLED -->

        <a href="?status=cancelled" class="status-card <?= $status === 'cancelled' ? 'active' : '' ?>">

            <div class="status-card-left">

                <span class="status-card-title">
                    Cancelled
                </span>

                <span class="status-card-number">
                    <?= (int) $count_data['cancelled_orders'] ?>
                </span>

            </div>

            <div class="status-card-icon cancelled-icon">

                <i class="fa-solid fa-circle-xmark"></i>

            </div>

        </a>

    </div>


    <!-- =====================================================
         SEARCH + FILTER
    ====================================================== -->

    <form method="GET" class="orders-toolbar">

        <div class="search-box">

            <i class="fa-solid fa-magnifying-glass"></i>

            <input type="text" name="search" placeholder="Search by order ID or pharmacy..."
                value="<?= htmlspecialchars($search) ?>">

        </div>


        <select name="status" class="filter-select">

            <option value="">
                All Status
            </option>

            <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>
                Pending
            </option>

            <option value="processing" <?= $status === 'processing' ? 'selected' : '' ?>>
                Processing
            </option>

            <option value="delivered" <?= $status === 'delivered' ? 'selected' : '' ?>>
                Delivered
            </option>

            <option value="cancelled" <?= $status === 'cancelled' ? 'selected' : '' ?>>
                Cancelled
            </option>

        </select>


        <select name="date" class="filter-select">

            <option value="">
                All Dates
            </option>

            <option value="today" <?= $date_filter === 'today' ? 'selected' : '' ?>>
                Today
            </option>

            <option value="week" <?= $date_filter === 'week' ? 'selected' : '' ?>>
                Last 7 Days
            </option>

            <option value="month" <?= $date_filter === 'month' ? 'selected' : '' ?>>
                Last 30 Days
            </option>

        </select>


        <button type="submit" class="filter-btn">
            <i class="fa-solid fa-filter"></i>
            Filter
        </button>


        <a href="order" class="clear-btn">
            Clear
        </a>

    </form>


    <!-- =====================================================
         ORDER TABLE
    ====================================================== -->

    <div class="orders-table-container">

        <div class="orders-table-header">

            <h2>
                Latest Orders
            </h2>

            <span>
                <?= $total_orders ?> order<?= $total_orders == 1 ? '' : 's' ?>
            </span>

        </div>


        <div class="table-wrapper">

            <table class="orders-table">

                <thead>

                    <tr>

                        <th>
                            Order ID
                        </th>

                        <th>
                            Pharmacy
                        </th>

                        <th>
                            Order Date
                        </th>

                        <th>
                            Items
                        </th>

                        <th>
                            Total
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                            Action
                        </th>

                    </tr>

                </thead>


                <tbody>

                    <?php if ($result && mysqli_num_rows($result) > 0): ?>

                        <?php while ($order = mysqli_fetch_assoc($result)): ?>

                            <tr>

                                <!-- ORDER ID -->

                                <td>

                                    <span class="order-id">

                                        #ORD-<?= str_pad(
                                            (string) $order['order_id'],
                                            4,
                                            '0',
                                            STR_PAD_LEFT
                                        ) ?>

                                    </span>

                                </td>


                                <!-- PHARMACY -->

                                <td>

                                    <span class="pharmacy-name">

                                        <?= htmlspecialchars(
                                            $order['pharmacy_name'] ?? 'Unknown Pharmacy'
                                        ) ?>

                                    </span>

                                </td>


                                <!-- DATE -->

                                <td>

                                    <span class="order-date">

                                        <?= date(
                                            'M d, Y',
                                            strtotime($order['supplier_order_date'])
                                        ) ?>

                                    </span>

                                    <br>

                                    <small style="color:#94a3b8;">

                                        <?= date(
                                            'h:i A',
                                            strtotime($order['supplier_order_date'])
                                        ) ?>

                                    </small>

                                </td>


                                <!-- ITEMS -->

                                <td>

                                    <span class="items-count">

                                        <?= (int) $order['item_count'] ?>

                                        <?= $order['item_count'] == 1
                                            ? 'item'
                                            : 'items'
                                            ?>

                                    </span>

                                </td>


                                <!-- TOTAL -->

                                <td>

                                    <span class="total-amount">

                                        NPR
                                        <?= number_format(
                                            (float) $order['total_amount'],
                                            2
                                        ) ?>

                                    </span>

                                </td>


                                <!-- STATUS -->

                                <td>

                                    <span class="status-badge <?= statusClass($order['status']) ?>">

                                        <?= statusLabel($order['status']) ?>

                                    </span>

                                </td>


                                <!-- ACTION -->

                                <td>

                                    <a href="order_details.php?id=<?= (int) $order['supplier_order_id'] ?>" class="view-btn">

                                        <i class="fa-regular fa-eye"></i>

                                        View

                                    </a>

                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="7">

                                <div class="empty-orders">

                                    <i class="fa-solid fa-box-open"></i>

                                    <h3>
                                        No orders found
                                    </h3>

                                    <p>
                                        There are no orders matching your search or filter.
                                    </p>

                                </div>

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>


        <!-- =================================================
             PAGINATION
        ================================================== -->

        <?php if ($total_pages > 1): ?>

            <div class="pagination">

                <!-- PREVIOUS -->

                <?php if ($page > 1): ?>

                    <a href="<?= pageUrl($page - 1) ?>">

                        <i class="fa-solid fa-chevron-left"></i>

                    </a>

                <?php else: ?>

                    <span class="disabled">

                        <i class="fa-solid fa-chevron-left"></i>

                    </span>

                <?php endif; ?>


                <!-- PAGE NUMBERS -->

                <?php

                $start_page = max(1, $page - 2);
                $end_page = min($total_pages, $page + 2);

                for ($i = $start_page; $i <= $end_page; $i++):

                    ?>

                    <?php if ($i == $page): ?>

                        <span class="active-page">
                            <?= $i ?>
                        </span>

                    <?php else: ?>

                        <a href="<?= pageUrl($i) ?>">
                            <?= $i ?>
                        </a>

                    <?php endif; ?>

                <?php endfor; ?>


                <!-- NEXT -->

                <?php if ($page < $total_pages): ?>

                    <a href="<?= pageUrl($page + 1) ?>">

                        <i class="fa-solid fa-chevron-right"></i>

                    </a>

                <?php else: ?>

                    <span class="disabled">

                        <i class="fa-solid fa-chevron-right"></i>

                    </span>

                <?php endif; ?>

            </div>

        <?php endif; ?>

    </div>

</div>

<?php include 'partials/footer.php'; ?>