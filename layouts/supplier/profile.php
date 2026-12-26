
<?php
session_start();
require_once __DIR__ . "/../../config/conn.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../sign_in");
    exit();
}

$user_id = $_SESSION['user_id'];

// Get User Information and Role
$stmt = mysqli_prepare(
    $conn,
    "SELECT
        u.id,
        u.name,
        u.email,
        u.phone,
        u.status,
        r.role_name AS role
     FROM users u
     INNER JOIN roles r ON r.id = u.role_id
     WHERE u.id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$user = mysqli_fetch_assoc($result);

mysqli_stmt_close($stmt);

if (!$user) {
    session_destroy();
    header("Location: ../../sign_in");
    exit();
}

// Get Supplier Company Information
$supplier = null;

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        s.id,
        s.name,
        s.registration_no,
        s.email,
        s.phone,
        s.pan_no,
        s.province,
        s.district,
        s.municipality,
        s.ward,
        s.street,
        s.logo,
        s.status
     FROM supply_companies s
     WHERE s.user_id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);

$supplierResult = mysqli_stmt_get_result($stmt);

if ($supplierResult) {
    $supplier = mysqli_fetch_assoc($supplierResult);
}

mysqli_stmt_close($stmt);

$title = "My Profile";
include 'partials/header.php';
?>

<link rel="stylesheet" href="../../auth/profile.css">

<div class="profile-container">

    <div class="profile-hero">

        <div class="profile-avatar">
            <img
                src="https://ui-avatars.com/api/?name=<?= urlencode($user['name'] ?? 'User') ?>&background=00B894&color=fff&size=160"
                alt="Profile"
            >
        </div>

        <div class="profile-main-info">

            <h1>
                <?= htmlspecialchars($user['name'] ?? 'User') ?>
            </h1>

            <p class="profile-role">
                <i class="fa-solid fa-user-shield"></i>
                <?= htmlspecialchars(ucfirst($user['role'] ?? 'Supplier')) ?>
            </p>

            <div class="profile-meta">

                <span>
                    <i class="fa-solid fa-envelope"></i>
                    <?= htmlspecialchars($user['email'] ?? 'No email') ?>
                </span>

                <span>
                    <i class="fa-solid fa-phone"></i>
                    <?= htmlspecialchars($user['phone'] ?? 'No phone') ?>
                </span>

            </div>

        </div>

        <div class="profile-actions">

            <span class="status-badge">
                <span></span>
                <?= htmlspecialchars(ucfirst($user['status'] ?? 'Active')) ?>
            </span>

            <a href="update_profile" class="edit-profile-btn">
                <i class="fa-solid fa-pen"></i>
                Update Profile
            </a>

        </div>

    </div>

    <!-- PERSONAL INFORMATION -->

    <section class="profile-section">

        <div class="section-heading">

            <div class="section-icon">
                <i class="fa-solid fa-user"></i>
            </div>

            <div>
                <h2>Personal Information</h2>
                <p>Your personal account information</p>
            </div>

        </div>

        <div class="info-grid">

            <div class="info-item">
                <span class="info-label">Full Name</span>
                <strong>
                    <?= htmlspecialchars($user['name'] ?? 'Not provided') ?>
                </strong>
            </div>

            <div class="info-item">
                <span class="info-label">Email Address</span>
                <strong>
                    <?= htmlspecialchars($user['email'] ?? 'Not provided') ?>
                </strong>
            </div>

            <div class="info-item">
                <span class="info-label">Phone Number</span>
                <strong>
                    <?= htmlspecialchars($user['phone'] ?? 'Not provided') ?>
                </strong>
            </div>

            <div class="info-item">
                <span class="info-label">Account Role</span>
                <strong>
                    <?= htmlspecialchars(ucfirst($user['role'] ?? 'Supplier')) ?>
                </strong>
            </div>

            <div class="info-item full-width">
                <span class="info-label">Account Status</span>
                <strong>
                    <?= htmlspecialchars(ucfirst($user['status'] ?? 'Active')) ?>
                </strong>
            </div>

        </div>

    </section>

    <!-- SUPPLIER COMPANY INFORMATION -->

    <section class="profile-section pharmacy-section">

        <div class="section-heading">

            <div class="section-icon pharmacy-icon">
                <i class="fa-solid fa-building"></i>
            </div>

            <div>
                <h2>Supplier Company Information</h2>
                <p>Registered supplier company details</p>
            </div>

        </div>

        <?php if ($supplier): ?>

            <div class="pharmacy-card">

                <div class="pharmacy-header">

                    <div class="pharmacy-logo">

                        <?php if (!empty($supplier['logo'])): ?>

                            <img
                                src="../../uploads/supplier/<?= htmlspecialchars($supplier['logo']) ?>"
                                alt="Supplier Company Logo"
                            >

                        <?php else: ?>

                            <i class="fa-solid fa-building"></i>

                        <?php endif; ?>

                    </div>

                    <div>

                        <h3>
                            <?= htmlspecialchars($supplier['name'] ?? 'Supplier Company') ?>
                        </h3>

                        <p>
                            <i class="fa-solid fa-location-dot"></i>

                            <?= htmlspecialchars($supplier['district'] ?? '') ?>,
                            <?= htmlspecialchars($supplier['province'] ?? '') ?>
                        </p>

                    </div>

                </div>

                <div class="pharmacy-details">

                    <div class="pharmacy-detail">
                        <span>Registration Number</span>
                        <strong>
                            <?= htmlspecialchars($supplier['registration_no'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail">
                        <span>PAN Number</span>
                        <strong>
                            <?= htmlspecialchars($supplier['pan_no'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail">
                        <span>Company Email</span>
                        <strong>
                            <?= htmlspecialchars($supplier['email'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail">
                        <span>Company Phone</span>
                        <strong>
                            <?= htmlspecialchars($supplier['phone'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail">
                        <span>Municipality</span>
                        <strong>
                            <?= htmlspecialchars($supplier['municipality'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail">
                        <span>Ward</span>
                        <strong>
                            <?= htmlspecialchars($supplier['ward'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail full-width">
                        <span>Street Address</span>
                        <strong>
                            <?= htmlspecialchars($supplier['street'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail">
                        <span>Province</span>
                        <strong>
                            <?= htmlspecialchars($supplier['province'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail">
                        <span>District</span>
                        <strong>
                            <?= htmlspecialchars($supplier['district'] ?? 'Not provided') ?>
                        </strong>
                    </div>

                    <div class="pharmacy-detail full-width">
                        <span>Company Verification Status</span>
                        <strong>
                            <?= htmlspecialchars(ucfirst($supplier['status'] ?? 'Pending')) ?>
                        </strong>
                    </div>

                </div>

            </div>

        <?php else: ?>

            <div class="no-pharmacy">

                <i class="fa-solid fa-building-circle-exclamation"></i>

                <h3>No Supplier Information</h3>

                <p>
                    Supplier company details have not been registered
                    with this account yet.
                </p>

            </div>

        <?php endif; ?>

    </section>

</div>

<?php
include 'partials/footer.php';
?>
