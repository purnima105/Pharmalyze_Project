
<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../sign_in");
    exit;
}

require_once __DIR__ . '/../../config/conn.php';

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? '';

$title = "Notifications";

// CSRF token
if (empty($_SESSION['notification_csrf'])) {
    $_SESSION['notification_csrf'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['notification_csrf'];

// Escape output
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Mark notifications as read
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) ||
        !hash_equals($csrf_token, $token)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'mark_read') {

        $notification_id = filter_input(
            INPUT_POST,
            'notification_id',
            FILTER_VALIDATE_INT
        );

        if ($notification_id && $notification_id > 0) {

            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_read = 1, read_at = NOW()
                WHERE id = ? AND user_id = ? AND is_read = 0
            ");

            $stmt->bind_param("ii", $notification_id, $user_id);
            $stmt->execute();
            $stmt->close();
        }

    } elseif ($action === 'mark_all_read') {

        $stmt = $conn->prepare("
            UPDATE notifications
            SET is_read = 1, read_at = NOW()
            WHERE user_id = ? AND is_read = 0
        ");

        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->close();
    }

    header("Location: notifications.php");
    exit;
}

// Search and filter
$search = trim($_GET['search'] ?? '');
$filter = $_GET['filter'] ?? 'all';

$allowed_filters = [
    'all',
    'unread',
    'inventory',
    'expiry',
    'orders',
    'payment',
    'verification'
];

if (!in_array($filter, $allowed_filters, true)) {
    $filter = 'all';
}

// Filter conditions
$conditions = "";

switch ($filter) {

    case 'unread':
        $conditions = " AND is_read = 0";
        break;

    case 'inventory':
        $conditions = " AND type = 'low_stock'";
        break;

    case 'expiry':
        $conditions = " AND type IN ('expiring_soon', 'expired')";
        break;

    case 'orders':
        $conditions = " AND type IN ('new_order', 'order_update')";
        break;

    case 'payment':
        $conditions = " AND type = 'payment_update'";
        break;

    case 'verification':
        $conditions = " AND type IN (
            'pharmacy_registration',
            'supplier_registration',
            'verification_update'
        )";
        break;
}

// Search condition
if ($search !== '') {
    $conditions .= " AND (title LIKE ? OR message LIKE ?)";
}

// Get unread count
$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM notifications
    WHERE user_id = ? AND is_read = 0
");

$stmt->bind_param("i", $user_id);
$stmt->execute();

$unread_count = (int)$stmt->get_result()
    ->fetch_assoc()['total'];

$stmt->close();

// Get total matching notifications
$count_sql = "
    SELECT COUNT(*) AS total
    FROM notifications
    WHERE user_id = ?
    $conditions
";

$stmt = $conn->prepare($count_sql);

if ($search !== '') {
    $term = '%' . $search . '%';
    $stmt->bind_param("iss", $user_id, $term, $term);
} else {
    $stmt->bind_param("i", $user_id);
}

$stmt->execute();

$total_count = (int)$stmt->get_result()
    ->fetch_assoc()['total'];

$stmt->close();

// Get notifications
$sql = "
    SELECT id, type, title, message,
           reference_type, reference_id,
           is_read, created_at
    FROM notifications
    WHERE user_id = ?
    $conditions
    ORDER BY created_at DESC, id DESC
    LIMIT 100
";

$stmt = $conn->prepare($sql);

if ($search !== '') {
    $term = '%' . $search . '%';
    $stmt->bind_param("iss", $user_id, $term, $term);
} else {
    $stmt->bind_param("i", $user_id);
}

$stmt->execute();

$result = $stmt->get_result();
$notifications = [];

while ($row = $result->fetch_assoc()) {
    $notifications[] = $row;
}

$stmt->close();

// Filter labels
$filter_labels = [
    'all' => 'All notifications',
    'unread' => 'Unread',
    'inventory' => 'Low stock',
    'expiry' => 'Expiry alerts',
    'orders' => 'Orders',
    'payment' => 'Payments',
    'verification' => 'Verification'
];

// Notification types
$type_details = [

    'low_stock' => [
        'label' => 'Low stock',
        'icon' => 'fa-boxes-stacked',
        'class' => 'stock'
    ],

    'expiring_soon' => [
        'label' => 'Expiring soon',
        'icon' => 'fa-calendar-clock',
        'class' => 'expiry'
    ],

    'expired' => [
        'label' => 'Expired',
        'icon' => 'fa-triangle-exclamation',
        'class' => 'expired'
    ],

    'new_order' => [
        'label' => 'New order',
        'icon' => 'fa-cart-shopping',
        'class' => 'order'
    ],

    'order_update' => [
        'label' => 'Order update',
        'icon' => 'fa-truck-fast',
        'class' => 'order'
    ],

    'payment_update' => [
        'label' => 'Payment',
        'icon' => 'fa-money-bill',
        'class' => 'payment'
    ],

    'pharmacy_registration' => [
        'label' => 'New pharmacy',
        'icon' => 'fa-prescription-bottle-medical',
        'class' => 'verification'
    ],

    'supplier_registration' => [
        'label' => 'New supplier',
        'icon' => 'fa-truck',
        'class' => 'verification'
    ],

    'verification_update' => [
        'label' => 'Verification',
        'icon' => 'fa-shield-check',
        'class' => 'verification'
    ]
];

// Use the appropriate header for each role.
if ($user_role === 'Admin') {
    include '../admin/partials/header.php';
} elseif ($user_role === 'Supplier') {
    include '../supplier/partials/header.php';
} else {
    include '../pharmacist/partials/header.php';
}
?>

<style>
.notifications-page {
    margin-left: 245px;
    padding: 24px;
    padding-top: 0;
    color: #1f2937;
}

.notifications-page * {
    box-sizing: border-box;
}

.notifications-page .page-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    margin-bottom: 24px;
}

.notifications-page h1 {
    font-size: 26px;
    margin: 0 0 7px;
    font-weight: 700;
}

.notifications-page .subtitle {
    color: #64748b;
    font-size: 14px;
    margin: 0;
}

.notifications-page .summary {
    display: flex;
    gap: 16px;
    margin-bottom: 24px;
}

.notifications-page .summary-card {
    flex: 1;
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 20px;
}

.notifications-page .summary-label {
    display: block;
    color: #64748b;
    font-size: 13px;
    margin-bottom: 10px;
}

.notifications-page .summary-value {
    font-size: 27px;
    font-weight: 700;
}

.notifications-page .summary-icon {
    float: right;
    background: #e6f7f2;
    color: #00a884;
    width: 40px;
    height: 40px;
    border-radius: 10px;
    display: grid;
    place-items: center;
}

.notifications-page .panel {
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    overflow: hidden;
}

.notifications-page .toolbar {
    padding: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
    border-bottom: 1px solid #e5e7eb;
}

.notifications-page .toolbar h2 {
    margin: 0;
    font-size: 17px;
}

.notifications-page .search-form {
    display: flex;
    gap: 8px;
}

.notifications-page input[type="search"] {
    width: 220px;
    max-width: 100%;
    padding: 10px 12px;
    border: 1px solid #dbe1e8;
    border-radius: 8px;
    outline: none;
}

.notifications-page input:focus {
    border-color: #00b894;
}

.notifications-page .btn {
    border: 0;
    border-radius: 8px;
    padding: 10px 13px;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    text-decoration: none;
}

.notifications-page .btn-primary {
    background: #00b894;
    color: #fff;
}

.notifications-page .btn-light {
    background: #f1f5f9;
    color: #334155;
}

.notifications-page .btn:disabled {
    opacity: .5;
    cursor: not-allowed;
}

.notifications-page .filter-tabs {
    display: flex;
    gap: 6px;
    padding: 14px 20px 0;
    overflow-x: auto;
}

.notifications-page .filter-tab {
    flex-shrink: 0;
    padding: 10px 13px;
    border-radius: 8px 8px 0 0;
    text-decoration: none;
    color: #64748b;
    font-size: 13px;
    font-weight: 600;
    border-bottom: 2px solid transparent;
}

.notifications-page .filter-tab.active {
    color: #008f76;
    background: #e9f8f4;
    border-bottom-color: #00b894;
}

.notifications-page .notification-list {
    padding: 0 20px;
}

.notifications-page .notification-item {
    display: flex;
    align-items: flex-start;
    gap: 15px;
    padding: 20px 0;
    border-bottom: 1px solid #edf0f3;
}

.notifications-page .notification-item:last-child {
    border-bottom: 0;
}

.notifications-page .notification-item.unread {
    background: #f8fcfb;
}

.notifications-page .notification-icon {
    flex-shrink: 0;
    width: 44px;
    height: 44px;
    border-radius: 12px;
    display: grid;
    place-items: center;
    font-size: 17px;
}

.notifications-page .stock {
    background: #fff4df;
    color: #b7791f;
}

.notifications-page .expiry {
    background: #e8f2ff;
    color: #2563eb;
}

.notifications-page .expired {
    background: #feecec;
    color: #dc2626;
}

.notifications-page .order {
    background: #e4f8ef;
    color: #087f5b;
}

.notifications-page .payment {
    background: #f0eaff;
    color: #7c3aed;
}

.notifications-page .verification {
    background: #e8f2ff;
    color: #2563eb;
}

.notifications-page .notification-content {
    flex: 1;
    min-width: 0;
}

.notifications-page .title-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 9px;
    margin-bottom: 6px;
}

.notifications-page .notification-title {
    font-size: 14px;
    font-weight: 700;
}

.notifications-page .message {
    color: #64748b;
    font-size: 13px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.notifications-page .meta {
    color: #94a3b8;
    font-size: 12px;
    margin-top: 8px;
}

.notifications-page .type-badge {
    padding: 4px 8px;
    border-radius: 20px;
    background: #f1f5f9;
    color: #475569;
    font-size: 11px;
    font-weight: 600;
}

.notifications-page .unread-dot {
    width: 8px;
    height: 8px;
    margin-top: 7px;
    border-radius: 50%;
    background: #00b894;
    flex-shrink: 0;
}

.notifications-page .empty-state {
    padding: 65px 20px;
    text-align: center;
}

.notifications-page .empty-state i {
    font-size: 35px;
    color: #94a3b8;
    margin-bottom: 16px;
}

.notifications-page .empty-state h3 {
    margin: 0 0 8px;
    font-size: 17px;
}

.notifications-page .empty-state p {
    color: #64748b;
    font-size: 13px;
}

.notifications-page .footer {
    padding: 14px 20px;
    border-top: 1px solid #e5e7eb;
    color: #64748b;
    font-size: 12px;
}

@media(max-width:768px) {
    .notifications-page {
        margin-left: 0;
        padding: 16px;
    }

    .notifications-page .summary {
        flex-wrap: wrap;
    }

    .notifications-page .summary-card {
        flex-basis: calc(50% - 8px);
    }

    .notifications-page .page-heading {
        flex-direction: column;
    }

    .notifications-page .toolbar {
        align-items: stretch;
    }

    .notifications-page .search-form {
        width: 100%;
    }

    .notifications-page input[type="search"] {
        width: 100%;
        min-width: 0;
    }

    .notifications-page .notification-list {
        padding: 0 14px;
    }
}
</style>

<div class="notifications-page">

    <div class="page-heading">
        <div>
            <h1>Notifications</h1>
            <p class="subtitle">
                Stay updated on your inventory and account activities.
            </p>
        </div>

        <form method="POST">
            <input type="hidden" name="csrf_token"
                   value="<?= e($csrf_token) ?>">
            <input type="hidden" name="action"
                   value="mark_all_read">

            <button type="submit" class="btn btn-primary"
                <?= $unread_count === 0 ? 'disabled' : '' ?>>
                <i class="fa-regular fa-circle-check"></i>
                Mark all as read
            </button>
        </form>
    </div>

    <div class="summary">

        <div class="summary-card">
            <span class="summary-icon">
                <i class="fa-regular fa-bell"></i>
            </span>

            <span class="summary-label">
                Total notifications
            </span>

            <div class="summary-value">
                <?= $total_count ?>
            </div>
        </div>

        <div class="summary-card">
            <span class="summary-icon">
                <i class="fa-regular fa-envelope"></i>
            </span>

            <span class="summary-label">
                Unread notifications
            </span>

            <div class="summary-value">
                <?= $unread_count ?>
            </div>
        </div>

    </div>

    <div class="panel">

        <div class="toolbar">

            <h2>
                <?= e($filter_labels[$filter]) ?>
            </h2>

            <form method="GET" class="search-form">

                <input type="hidden" name="filter"
                       value="<?= e($filter) ?>">

                <input type="search"
                       name="search"
                       placeholder="Search notifications..."
                       value="<?= e($search) ?>">

                <button class="btn btn-light" type="submit">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    Search
                </button>

            </form>

        </div>

        <div class="filter-tabs">

            <?php foreach ($filter_labels as $key => $label): ?>

                <a class="filter-tab <?= $filter === $key ? 'active' : '' ?>"
                   href="?<?= e(http_build_query([
                       'filter' => $key,
                       'search' => $search
                   ])) ?>">

                    <?= e($label) ?>

                </a>

            <?php endforeach; ?>

        </div>

        <?php if (empty($notifications)): ?>

            <div class="empty-state">

                <i class="fa-regular fa-bell-slash"></i>

                <h3>No notifications found</h3>

                <p>
                    <?php if ($search !== ''): ?>
                        Try another search term.
                    <?php else: ?>
                        You're all caught up. New notifications will
                        appear here when available.
                    <?php endif; ?>
                </p>

            </div>

        <?php else: ?>

            <div class="notification-list">

                <?php foreach ($notifications as $notification): ?>

                    <?php
                    $type = $notification['type'];

                    $details = $type_details[$type] ?? [
                        'label' => 'Notification',
                        'icon' => 'fa-bell',
                        'class' => 'order'
                    ];

                    $is_read = (int)$notification['is_read'] === 1;

                    $timestamp = strtotime($notification['created_at']);

                    $time_label = $timestamp
                        ? date('M j, Y · g:i A', $timestamp)
                        : $notification['created_at'];
                    ?>

                    <div class="notification-item <?= !$is_read ? 'unread' : '' ?>">

                        <div class="notification-icon <?= e($details['class']) ?>">
                            <i class="fa-solid <?= e($details['icon']) ?>"></i>
                        </div>

                        <div class="notification-content">

                            <div class="title-row">

                                <span class="notification-title">
                                    <?= e($notification['title']) ?>
                                </span>

                                <span class="type-badge">
                                    <?= e($details['label']) ?>
                                </span>

                            </div>

                            <div class="message">
                                <?= nl2br(e($notification['message'])) ?>
                            </div>

                            <div class="meta">

                                <i class="fa-regular fa-clock"></i>

                                <?= e($time_label) ?>

                                <?= $is_read ? ' · Read' : ' · Unread' ?>

                            </div>

                        </div>

                        <?php if (!$is_read): ?>

                            <form method="POST">

                                <input type="hidden" name="csrf_token"
                                       value="<?= e($csrf_token) ?>">

                                <input type="hidden" name="action"
                                       value="mark_read">

                                <input type="hidden" name="notification_id"
                                       value="<?= (int)$notification['id'] ?>">

                                <button type="submit"
                                        class="btn btn-light"
                                        title="Mark as read"
                                        aria-label="Mark notification as read">

                                    <i class="fa-regular fa-envelope-open"></i>

                                </button>

                            </form>

                            <span class="unread-dot"></span>

                        <?php endif; ?>

                    </div>

                <?php endforeach; ?>

            </div>

            <div class="footer">

                Showing <?= count($notifications) ?>
                of <?= $total_count ?> matching notifications

                <?php if ($total_count > 100): ?>
                    · Showing latest 100 results
                <?php endif; ?>

            </div>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
