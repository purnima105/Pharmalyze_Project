
<?php
session_start();
require_once __DIR__ . '/../../config/conn.php';

// Allow only Pharmacist and Supplier
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['user_role']) ||
    !in_array($_SESSION['user_role'], ['Pharmacist', 'Supplier'], true)
) {
    header("Location: ../../auth/sign_in");
    exit();
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['user_role'];

// Select business table according to role
if ($user_role === 'Pharmacist') {
    $business_table = 'pharmacies';
    $document_column = 'pharmacy_id';
    $dashboard = '../pharmacist/dashboard';
} else {
    $business_table = 'supply_companies';
    $document_column = 'supplier_id';
    $dashboard = '../supplier/dashboard';
}

// Fetch business and document verification details
$sql = "
    SELECT
        b.id AS business_id,
        b.name AS business_name,
        b.status AS business_status,
        bd.verification_status,
        bd.rejection_reason
    FROM {$business_table} b
    LEFT JOIN business_documents bd
        ON bd.{$document_column} = b.id
    WHERE b.user_id = ?
    LIMIT 1
";

$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$business = mysqli_fetch_assoc($result);

mysqli_stmt_close($stmt);

// Business record not found
if (!$business) {
    session_unset();
    session_destroy();

    header("Location: ../../auth/sign_in");
    exit();
}

// Get current statuses
$verification_status = $business['verification_status'] ?? 'pending';
$business_status = $business['business_status'];

// Allow dashboard access ONLY when both conditions are satisfied
if (
    $verification_status === 'verified' &&
    $business_status === 'active'
) {
    header("Location: " . $dashboard);
    exit();
}

// Logout
if (isset($_GET['logout'])) {
    session_unset();
    session_destroy();

    header("Location: ../../auth/sign_in");
    exit();
}

// Display appropriate status
if ($verification_status === 'rejected') {

    $heading = "Verification Rejected";
    $message = "Your submitted business documents have been rejected. Please review the reason below and contact the administrator for further assistance.";
    $status_text = "Verification Rejected";
    $status_class = "rejected";

} elseif ($verification_status === 'verified' && $business_status !== 'active') {

    $heading = "Account Not Active";
    $message = "Your business documents have been verified, but your account is not currently active. Please contact the administrator.";
    $status_text = ucfirst($business_status);
    $status_class = "inactive";

} elseif ($verification_status === 'pending') {

    $heading = "Account Verification Pending";
    $message = "Thank you for registering with Pharmalyze! Your business account has been successfully submitted and is waiting for administrator verification.";
    $status_text = "Awaiting Admin Approval";
    $status_class = "pending";

} else {

    $heading = "Account Verification Required";
    $message = "Your business account is not eligible for dashboard access. Please contact the administrator for assistance.";
    $status_text = "Access Restricted";
    $status_class = "inactive";
}
?>


<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Account Verification | Pharmalyze</title>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: #f8fafc;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .container {
            background: #fff;
            width: 100%;
            max-width: 490px;
            padding: 45px 35px;
            border-radius: 16px;
            text-align: center;
            box-shadow: 0 5px 25px rgba(0, 0, 0, 0.06);
        }

        .brand {
            color: #00b894;
            font-weight: 700;
            margin-bottom: 25px;
            font-size: 32px;
        }

        .icon {
            width: 85px;
            height: 85px;
            background: #fff7e6;
            color: #e6a23c;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 25px;
            font-size: 36px;
            font-weight: 600;
        }

        h2 {
            color: #1e293b;
            font-size: 22px;
            margin-bottom: 14px;
        }

        .description {
            color: #64748b;
            font-size: 14px;
            line-height: 1.8;
            margin-bottom: 25px;
        }

        .status {
            padding: 13px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 22px;
        }

        .pending {
            background: #fff7e6;
            color: #b7791f;
        }

        .rejected {
            background: #fef2f2;
            color: #dc2626;
        }

        .inactive {
            background: #f1f5f9;
            color: #475569;
        }

        .reason {
            background: #fef2f2;
            border: 1px solid #fecaca;
            padding: 15px;
            border-radius: 8px;
            text-align: left;
            margin-bottom: 22px;
        }

        .reason h4 {
            color: #b91c1c;
            font-size: 13px;
            margin-bottom: 7px;
        }

        .reason p {
            color: #7f1d1d;
            font-size: 13px;
            line-height: 1.6;
        }

        .note {
            color: #94a3b8;
            font-size: 12px;
            line-height: 1.7;
            margin-bottom: 25px;
        }

        .logout {
            display: inline-block;
            text-decoration: none;
            background: #00b894;
            color: white;
            padding: 12px 30px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            transition: 0.2s;
        }

        .logout:hover {
            background: #02a282;
        }
    </style>
</head>

<body>

    <div class="container">

        <div class="brand">Pharmalyze</div>

        <!-- <div class="icon">
            <?php 
            // echo htmlspecialchars($icon);
             ?>
        </div> -->

        <h2>
            <?php echo htmlspecialchars($heading); ?>
        </h2>

        <p class="description">
            Hello,
            <strong>
                <?php echo htmlspecialchars($business['business_name']); ?>
            </strong>.

            <?php echo htmlspecialchars($message); ?>
        </p>

        <div class="status <?php echo $status_class; ?>">
            <?php echo htmlspecialchars($status_text); ?>
        </div>

        <?php if (
            $verification_status === 'rejected' &&
            !empty($business['rejection_reason'])
        ): ?>

            <div class="reason">
                <h4>Reason for Rejection</h4>

                <p>
                    <?php
                    echo nl2br(
                        htmlspecialchars($business['rejection_reason'])
                    );
                    ?>
                </p>
            </div>

        <?php endif; ?>

        <p class="note">

            <?php if ($verification_status === 'rejected'): ?>

                Please contact the administrator regarding your rejected documents.

            <?php elseif ($verification_status === 'verified'): ?>

                Your documents are verified, but your account needs to be activated by the administrator.

            <?php else: ?>

                Our admin team will review your submitted business information and documents.
                You will be able to access your dashboard once your account is verified and activated.
                Please check again later.

            <?php endif; ?>

        </p>

        <a href="?logout=1" class="logout">Logout</a>

    </div>

</body>
</html>
