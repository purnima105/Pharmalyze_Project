<?php
session_start();

require_once __DIR__ . '/../../config/conn.php';
require_once '../common/notification_helper.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: /Pharmalyze/auth/sign_in");
    exit;
}

$title = "Admin Notification ";

$userId = (int) $_SESSION['user_id'];

// Verify admin role
$authSql = "
    SELECT r.role_name, u.status
    FROM users u
    INNER JOIN roles r ON u.role_id = r.id
    WHERE u.id = ?
    LIMIT 1
";

$authStmt = mysqli_prepare($conn, $authSql);
mysqli_stmt_bind_param($authStmt, "i", $userId);
mysqli_stmt_execute($authStmt);

$authResult = mysqli_stmt_get_result($authStmt);
$auth = mysqli_fetch_assoc($authResult);

mysqli_stmt_close($authStmt);

if (!$auth || $auth['role_name'] !== 'Admin' || $auth['status'] !== 'active') {
    header("Location: /Pharmalyze/auth/sign_in");
    exit;
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Mark all notifications as read
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['mark_all_read'])
) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Invalid request.");
    }

    $updateSql = "
        UPDATE notifications
        SET is_read = 1
        WHERE user_id = ? AND is_read = 0
    ";

    $updateStmt = mysqli_prepare($conn, $updateSql);
    mysqli_stmt_bind_param($updateStmt, "i", $userId);
    mysqli_stmt_execute($updateStmt);
    mysqli_stmt_close($updateStmt);

    header("Location: notifications");
    exit;
}

// Fetch all notifications
$notifications = [];

$sql = "
    SELECT id, type, title, message, is_read, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
";

$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param($stmt, "i", $userId);
mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

while ($row = mysqli_fetch_assoc($result)) {
    $notifications[] = $row;
}

mysqli_stmt_close($stmt);

// Count unread notifications
$unreadCount = 0;

foreach ($notifications as $notification) {
    if (!$notification['is_read']) {
        $unreadCount++;
    }
}

function notificationIcon($type)
{
    switch ($type) {
        case 'new_user':
            return 'fa-user-plus';

        case 'new_pharmacy':
            return 'fa-hospital';

        case 'new_supplier':
            return 'fa-truck-medical';

        default:
            return 'fa-bell';
    }
}

include 'partials/header.php';
?>

<style>
    .notification-page {
        padding: 30px;
        margin-left: 245px;
    }

    .page-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 15px;
        margin-bottom: 25px;
    }

    .page-header h2 {
        margin: 0 0 7px;
        font-size: 25px;
    }

    .page-header p {
        margin: 0;
        color: #64748b;
        font-size: 14px;
    }

    .unread-count {
        color: #00a982;
        font-weight: 600;
    }

    .mark-read-btn {
        background: #00B894;
        color: white;
        border: none;
        padding: 11px 17px;
        border-radius: 7px;
        cursor: pointer;
        font-size: 13px;
        font-weight: 600;
    }

    .mark-read-btn:hover {
        background: #009e7d;
    }

    .notification-list {
        display: flex;
        flex-direction: column;
        gap: 13px;
    }

    .notification-card {
        display: flex;
        align-items: flex-start;
        gap: 16px;
        padding: 20px;
        background: white;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        transition: 0.2s;
    }

    .notification-card:hover {
        border-color: #00B894;
    }

    .notification-card.unread {
        background: #f0fdf9;
        border-left: 4px solid #00B894;
    }

    .notification-icon {
        width: 45px;
        height: 45px;
        min-width: 45px;
        display: flex;
        justify-content: center;
        align-items: center;
        border-radius: 50%;
        background: #d1fae5;
        color: #00a982;
        font-size: 18px;
    }

    .notification-content {
        flex: 1;
    }

    .notification-content h4 {
        margin: 0 0 8px;
        font-size: 15px;
    }

    .notification-content p {
        margin: 0 0 10px;
        font-size: 14px;
        line-height: 1.6;
        color: #64748b;
    }

    .notification-content small {
        color: #94a3b8;
        font-size: 12px;
    }

    .notification-status {
        width: 9px;
        height: 9px;
        min-width: 9px;
        background: #00B894;
        border-radius: 50%;
        margin-top: 6px;
    }

    .empty-state {
        background: white;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 60px 20px;
        text-align: center;
    }

    .empty-state i {
        font-size: 40px;
        color: #00B894;
        margin-bottom: 15px;
    }

    .empty-state h3 {
        margin-bottom: 8px;
    }

    .empty-state p {
        color: #64748b;
        font-size: 14px;
    }

    @media(max-width: 600px) {
        .notification-page {
            padding: 18px;
        }

        .notification-card {
            padding: 15px;
        }
    }
</style>

<div class="notification-page">
    <div class="page-header">
        <div>
            <h2>Notifications</h2>
            <p>
                Stay updated with new registrations and verification requests.
                <?php if ($unreadCount > 0): ?>
                    <span class="unread-count">
                        <?= $unreadCount ?> unread
                    </span>
                <?php endif; ?>
            </p>
        </div>

        <?php if ($unreadCount > 0): ?>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

                <button type="submit" name="mark_all_read" class="mark-read-btn">
                    <i class="fa-solid fa-check-double"></i>
                    Mark All as Read
                </button>
            </form>
        <?php endif; ?>
    </div>

    <div class="notification-list">
        <?php if (empty($notifications)): ?>
            <div class="empty-state">
                <i class="fa-regular fa-bell-slash"></i>
                <h3>No Notifications Yet</h3>
                <p>
                    You will receive notifications when new users,
                    pharmacies, or suppliers register.
                </p>
            </div>
        <?php else: ?>

            <?php foreach ($notifications as $notification): ?>
                <div class="notification-card
                    <?= !$notification['is_read'] ? 'unread' : '' ?>">

                    <div class="notification-icon">
                        <i class="fa-solid
                            <?= notificationIcon($notification['type']) ?>">
                        </i>
                    </div>

                    <div class="notification-content">
                        <h4>
                            <?= htmlspecialchars($notification['title']) ?>
                        </h4>
                        <p>
                            <?= htmlspecialchars($notification['message']) ?>
                        </p>
                        <small>
                            <i class="fa-regular fa-clock"></i>
                            <?= date(
                                'M d, Y h:i A',
                                strtotime($notification['created_at'])
                            ) ?>
                        </small>
                    </div>
                    <?php if (!$notification['is_read']): ?>
                        <span class="notification-status" title="Unread"></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php
include 'partials/footer.php';
?>