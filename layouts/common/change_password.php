<?php
session_start();
require_once __DIR__ . "/../../config/conn.php";

// Check whether user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: sign_in");
    exit();
}
$title='Change Password ';

$userId = (int) $_SESSION['user_id'];

$error = "";
$success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    // Validate empty fields
    if (empty($newPassword) || empty($confirmPassword)) {
        $error = "Please fill in both password fields.";
    }

    // Check password length
    elseif (strlen($newPassword) < 8) {
        $error = "Password must be at least 8 characters long.";
    }

    // Check whether passwords match
    elseif ($newPassword !== $confirmPassword) {
        $error = "Passwords do not match.";
    } else {

        // Check the logged-in user
        $checkStmt = $conn->prepare(
            "SELECT id FROM users WHERE id = ? LIMIT 1"
        );

        $checkStmt->bind_param("i", $userId);
        $checkStmt->execute();

        $result = $checkStmt->get_result();

        if ($result->num_rows === 0) {
            $error = "User account not found.";
        } else {

            // Hash the new password
            $hashedPassword = password_hash(
                $newPassword,
                PASSWORD_DEFAULT
            );

            // Update only the logged-in user's password
            $updateStmt = $conn->prepare(
                "UPDATE users SET password = ? WHERE id = ?"
            );

            $updateStmt->bind_param(
                "si",
                $hashedPassword,
                $userId
            );

            if ($updateStmt->execute()) {
                $success = "Password changed successfully!";
            } else {
                $error = "Unable to change password. Please try again.";
            }

            $updateStmt->close();
        }

        $checkStmt->close();
    }
}
include '../admin/partials/header.php';
?>


<style> 

    .password-container {
        width: 100%;
        max-width: 420px;
        background: #fff;
        padding: 30px;
        margin: 38px;
        margin-left: 265px;
        border-radius: 12px;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
    }

    h2 {
        text-align: center;
        color: #00B894;
        margin-bottom: 25px;
    }

    label {
        display: block;
        margin-bottom: 8px;
        font-weight: 600;
        color: #333;
    }

    input {
        width: 100%;
        padding: 12px;
        border: 1px solid #ddd;
        border-radius: 6px;
        margin-bottom: 18px;
        outline: none;
    }

    input:focus {
        border-color: #00B894;
    }

    button {
        width: 100%;
        padding: 12px;
        background: #00B894;
        color: white;
        border: none;
        border-radius: 6px;
        font-size: 16px;
        cursor: pointer;
    }

    button:hover {
        background: #009b7c;
    }

    .message {
        padding: 12px;
        border-radius: 6px;
        margin-bottom: 18px;
        font-size: 14px;
    }

    .error {
        background: #fee2e2;
        color: #b91c1c;
    }

    .success {
        background: #d1fae5;
        color: #047857;
    }
</style>


<div class="password-container">

    <h2>Change Password</h2>

    <?php if ($error): ?>
        <div class="message error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="message success">
            <?= htmlspecialchars($success) ?>
        </div>
    <?php endif; ?>

    <form method="POST">

        <label for="new_password">New Password</label>
        <input type="password" id="new_password" name="new_password" placeholder="Enter new password" minlength="8"
            required>

        <label for="confirm_password">Confirm Password</label>
        <input type="password" id="confirm_password" name="confirm_password" placeholder="Confirm new password"
            minlength="8" required>

        <button type="submit">Change Password</button>

    </form>

</div>

<?php
include '../admin/partials/footer.php';
?>