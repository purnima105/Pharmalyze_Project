<?php
session_start();
require_once __DIR__ . "/../config/conn.php";

if (!$conn) {
    die("Database connection failed");
}


// Check OTP verification, otp validity
if (
    !isset($_SESSION['otp_verified']) ||
    !isset($_SESSION['reset_email']) ||
    !isset($_SESSION['otp_verified_time']) ||
    (time() - $_SESSION['otp_verified_time'] > 600)
) {
    session_unset();
    session_destroy();

    header("Location: forgot_password");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $password = $_POST['password'] ?? '';
$confirm_password = $_POST['confirm_password'] ?? '';

    if ($password !== $confirm_password) {
        $error = "Passwords do not match!";
    } elseif (strlen($password) < 8) {
        $error = "Password must be at least 8 characters long.";
    } else {

        $email = $_SESSION['reset_email'];
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
        $stmt->bind_param("ss", $hashed_password, $email);

        if ($stmt->execute() && $stmt->affected_rows > 0) {
            session_unset();
            session_destroy();

            header("Location: sign_in");
            exit();
        } else {
            $error = "Error updating password. Please try again.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password | Pharmalyze</title>
      <link rel="icon" type="image/png" href="../assets/logo.png">
    <link rel="stylesheet" href="../auth.css">
</head>

<body>
    <form method="POST" class="form">
        <h2>Reset Password</h2> 
        <?php 
        if (isset($error)) 
        { ?>
        <div class="error">
            <?php echo $error; ?>
        </div> 
        <?php } ?>
        <div class="form-group"> 
            <label for="password">New Password</label> 
        <input type="password" name="password" id="password" autocomplete="new-password" minlength="8" required> 
    </div>
        <div class="form-group"> 
            <label for="confirm_password">Confirm Password</label> 
        <input type="password" name="confirm_password" id="confirm_password" autocomplete="new-password" minlength="8" required> 
    </div> 
        <input id="button" type="submit" value="Reset Password" />
    </form>
</body>

</html>