<!-- MAIN -->
<?php

require_once __DIR__ . '/../../../config/conn.php';   // Database connection


// Get unread notification count and latest notifications
$unread_notifications = 0;
$latest_notifications = [];

$notification_user_id = (int) $_SESSION['user_id'];

$notification_count_sql = "
    SELECT COUNT(*) AS unread_count
    FROM notifications
    WHERE user_id = ? AND is_read = 0
";

$notification_stmt = mysqli_prepare($conn, $notification_count_sql);
mysqli_stmt_bind_param(
    $notification_stmt,
    "i",
    $notification_user_id
);
mysqli_stmt_execute($notification_stmt);

$notification_result = mysqli_stmt_get_result($notification_stmt);
$notification_row = mysqli_fetch_assoc($notification_result);

$unread_notifications = (int) $notification_row['unread_count'];

mysqli_stmt_close($notification_stmt);


// Fetch the latest 5 notifications
$latest_sql = "
    SELECT id, type, title, message, is_read, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 5
";

$latest_stmt = mysqli_prepare($conn, $latest_sql);
mysqli_stmt_bind_param($latest_stmt, "i", $notification_user_id);
mysqli_stmt_execute($latest_stmt);

$latest_result = mysqli_stmt_get_result($latest_stmt);

while ($notification = mysqli_fetch_assoc($latest_result)) {
    $latest_notifications[] = $notification;
}

mysqli_stmt_close($latest_stmt);

// user profile

$user_id = $_SESSION['user_id'];

$sql = "
SELECT
    u.id,
    u.name,
    u.email,
    u.phone,
    u.status,
    r.role_name
FROM users u
INNER JOIN roles r
    ON u.role_id = r.id
WHERE u.id = ?
LIMIT 1
";

$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$user = mysqli_fetch_assoc($result);

if (!$user || $user['status'] !== 'active') {
    session_destroy();
    header("Location: ../../auth/sign_in.php");
    exit();
}
mysqli_stmt_close($stmt);

// User information
$name = $user['name'];
$role = $user['role_name']; // Admin, Pharmacist, Supplier
?>

<main class="main">

    <!-- NAVBAR -->
    <nav class="navbar">

        <!-- Left Side -->
        <div class="nav-left">
            <h3>Welcome, <?= htmlspecialchars($name) ?></h3>
        </div>

        <!-- Right Side -->
        <div class="nav-right">

            
<!-- Notifications -->
<div class="notification-wrapper">

    <button
        type="button"
        class="notification-btn"
        id="notificationBtn"
        aria-label="Notifications"
    >
        <i class="fa-solid fa-bell fa-2xl"></i>

        <?php if ($unread_notifications > 0): ?>
            <span class="badge">
                <?= $unread_notifications > 99
                    ? '99+'
                    : $unread_notifications ?>
            </span>
        <?php endif; ?>
    </button>

    <div class="notification-popup" id="notificationPopup">

        <h4>Notifications</h4>

        <?php if (empty($latest_notifications)): ?>

            <div class="notification-item">
                You're all caught up! No notifications yet.
            </div>

        <?php else: ?>

            <?php foreach ($latest_notifications as $notification): ?>

                <a
                    href="notifications.php"
                    class="notification-item <?= $notification['is_read'] ? '' : 'unread' ?>"
                >
                    <strong>
                        <?= htmlspecialchars($notification['title']) ?>
                    </strong>

                    <p>
                        <?= htmlspecialchars($notification['message']) ?>
                    </p>

                    <small>
                        <?= date(
                            'M d, Y h:i A',
                            strtotime($notification['created_at'])
                        ) ?>
                    </small>
                </a>

            <?php endforeach; ?>

        <?php endif; ?>

        <a href="../common/notifications" class="view-more">
            View More
        </a>

    </div>

</div>


            <!-- Profile -->
            <div class="profile-wrapper">

                <div class="profile" id="profileBtn">

                    <img src="https://ui-avatars.com/api/?name=<?= urlencode($name) ?>&background=00B894&color=fff">

                    <div>
                        <h5><?= htmlspecialchars($name) ?></h5>
                        <small><?= htmlspecialchars($role) ?></small>
                    </div>

                    <i class="fa-solid fa-chevron-down"></i>

                </div>

                <div class="profile-popup" id="profilePopup">

                    <a href="profile">
                        <i class="fa-solid fa-user"></i>
                        My Profile
                    </a>

                    <!-- <a href="setting">
                        <i class="fa-solid fa-gear"></i>
                        Settings
                    </a> -->

                    <a href="../../auth/logout.php" class="logout">
                        <i class="fa-solid fa-right-from-bracket"></i>
                        Logout
                    </a>

                </div>

            </div>

        </div>

    </nav>

    <!-- CONTENT STARTS HERE -->