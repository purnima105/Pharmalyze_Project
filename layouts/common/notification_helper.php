
<?php

function notifyAdmin($conn, $type, $title, $message, $referenceType = null, $referenceId = null)
{
    // Get the active admin's ID
    $adminSql = "
        SELECT u.id
        FROM users u
        INNER JOIN roles r ON u.role_id = r.id
        WHERE r.role_name = 'Admin'
        AND u.status = 'active'
        LIMIT 1
    ";

    $adminResult = mysqli_query($conn, $adminSql);

    if (!$adminResult || mysqli_num_rows($adminResult) === 0) {
        return false;
    }

    $admin = mysqli_fetch_assoc($adminResult);
    $adminId = (int) $admin['id'];

    // Generate unique event key
    $eventKey = null;

    if ($referenceType !== null && $referenceId !== null) {
        $eventKey = $type . ':' . $referenceId . ':admin:' . $adminId;
    }

    // Insert notification
    $sql = "
        INSERT INTO notifications
        (user_id, type, title, message, reference_type, reference_id, event_key)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ";

    $stmt = mysqli_prepare($conn, $sql);

    if (!$stmt) {
        return false;
    }

    mysqli_stmt_bind_param(
        $stmt,
        "issssis",
        $adminId,
        $type,
        $title,
        $message,
        $referenceType,
        $referenceId,
        $eventKey
    );

    $success = mysqli_stmt_execute($stmt);

    mysqli_stmt_close($stmt);

    return $success;
}

