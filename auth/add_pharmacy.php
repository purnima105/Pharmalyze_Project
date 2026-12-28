<?php
session_start();

require_once __DIR__ . "/../config/conn.php";
require_once __DIR__ . "/../layouts/common/notification_helper.php";

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$error = "";

$projectRoot = dirname(__DIR__);

$uploadFolders = [
    'registration' => 'uploads/documents/pharmacies/registration/',
    'pan' => 'uploads/documents/pharmacies/pan/',
    'license' => 'uploads/documents/pharmacies/license/',
    'logo' => 'uploads/pharmacy_logos/'
];

$allowedDocuments = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png'
];

function uploadPharmacyFile($file, $folder, $allowedTypes, $projectRoot, $maxSize = 5242880)
{
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception("Please upload a valid file.");
    }

    if ($file['size'] > $maxSize) {
        throw new Exception("File size must not exceed " .
            ($maxSize === 2097152 ? "2 MB." : "5 MB."));
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    if (!isset($allowedTypes[$mime])) {
        throw new Exception("Invalid file type. Allowed formats: PDF, JPG and PNG.");
    }

    $directory = $projectRoot . '/' . $folder;

    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
        throw new Exception("Unable to create upload directory.");
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mime];

    if (!move_uploaded_file($file['tmp_name'], $directory . $filename)) {
        throw new Exception("Unable to upload file. Please try again.");
    }

    return $folder . $filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $name = trim($_POST['pharmacy_name'] ?? '');
    $registrationNo = trim($_POST['registration_number'] ?? '');
    $panNo = trim($_POST['pan_no'] ?? '');
    $phone = trim($_POST['phone'] ?? '');

    $province = trim($_POST['province'] ?? '');
    $district = trim($_POST['district'] ?? '');
    $municipality = trim($_POST['municipality'] ?? '');
    $ward = (int) ($_POST['ward'] ?? 0);
    $street = trim($_POST['address'] ?? '');

    $uploadedFiles = [];
    $transactionStarted = false;

    try {

        // Validate account details
        if (
            $username === '' ||
            $email === '' ||
            $password === '' ||
            $confirmPassword === ''
        ) {
            throw new Exception("Please complete all account details.");
        }

        if (strlen($username) > 100) {
            throw new Exception("Username cannot exceed 100 characters.");
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Please enter a valid email address.");
        }

        if (strlen($password) < 8) {
            throw new Exception("Password must contain at least 8 characters.");
        }

        if ($password !== $confirmPassword) {
            throw new Exception("Passwords do not match.");
        }

        // Validate pharmacy details
        if (
            $name === '' ||
            $registrationNo === '' ||
            $panNo === '' ||
            $phone === '' ||
            $province === '' ||
            $district === '' ||
            $municipality === '' ||
            $ward < 1 ||
            $ward > 255
        ) {
            throw new Exception("Please fill in all required pharmacy fields.");
        }

        if (!preg_match('/^[0-9]{9}$/', $panNo)) {
            throw new Exception("PAN number must contain exactly 9 digits.");
        }

        if (!preg_match('/^[0-9+\-\s]{7,15}$/', $phone)) {
            throw new Exception("Please enter a valid phone number.");
        }

        // Get Pharmacist role
        $roleStmt = $conn->prepare("
            SELECT id
            FROM roles
            WHERE role_name = 'Pharmacist'
              AND status = 'active'
            LIMIT 1
        ");
        $roleStmt->execute();
        $role = $roleStmt->get_result()->fetch_assoc();
        $roleStmt->close();

        if (!$role) {
            throw new Exception("Pharmacist role is not available.");
        }

        $roleId = (int) $role['id'];

        // Upload required documents
        $registrationPath = uploadPharmacyFile(
            $_FILES['registration_certificate'] ?? null,
            $uploadFolders['registration'],
            $allowedDocuments,
            $projectRoot
        );
        $uploadedFiles[] = $projectRoot . '/' . $registrationPath;

        $panPath = uploadPharmacyFile(
            $_FILES['pan_certificate'] ?? null,
            $uploadFolders['pan'],
            $allowedDocuments,
            $projectRoot
        );
        $uploadedFiles[] = $projectRoot . '/' . $panPath;

        $licensePath = uploadPharmacyFile(
            $_FILES['pharmacy_license'] ?? null,
            $uploadFolders['license'],
            $allowedDocuments,
            $projectRoot
        );
        $uploadedFiles[] = $projectRoot . '/' . $licensePath;

        // Optional pharmacy logo
        $logoPath = null;

        if (
            isset($_FILES['logo']) &&
            $_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE
        ) {
            $logoPath = uploadPharmacyFile(
                $_FILES['logo'],
                $uploadFolders['logo'],
                [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png'
                ],
                $projectRoot,
                2097152
            );

            $uploadedFiles[] = $projectRoot . '/' . $logoPath;
        }

        // Hash password for sign_in.php password_verify()
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        // Start transaction
        $conn->begin_transaction();
        $transactionStarted = true;

        // Create user account
        $userStmt = $conn->prepare("
            INSERT INTO users
                (name, phone, email, password, status, role_id)
            VALUES (?, ?, ?, ?, 'active', ?)
        ");

        $userStmt->bind_param(
            "ssssi",
            $username,
            $phone,
            $email,
            $hashedPassword,
            $roleId
        );

        $userStmt->execute();
        $userId = $conn->insert_id;
        $userStmt->close();

        // Create pharmacy record
        $pharmacyStmt = $conn->prepare("
            INSERT INTO pharmacies
            (
                name,
                registration_no,
                email,
                phone,
                pan_no,
                province,
                district,
                municipality,
                ward,
                street,
                logo,
                status,
                created_by,
                user_id
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)
        ");

        $pharmacyStmt->bind_param(
            "ssssssssissii",
            $name,
            $registrationNo,
            $email,
            $phone,
            $panNo,
            $province,
            $district,
            $municipality,
            $ward,
            $street,
            $logoPath,
            $userId,
            $userId
        );

        $pharmacyStmt->execute();
        $pharmacyId = $conn->insert_id;
        $pharmacyStmt->close();

        // Save pharmacy documents as pending
        $docStmt = $conn->prepare("
            INSERT INTO business_documents
            (
                pharmacy_id,
                registration_certificate_path,
                pan_certificate_path,
                pharmacy_license_path,
                verification_status
            )
            VALUES (?, ?, ?, ?, 'pending')
        ");

        $docStmt->bind_param(
            "isss",
            $pharmacyId,
            $registrationPath,
            $panPath,
            $licensePath
        );

        $docStmt->execute();
        $docStmt->close();

        // Commit all database records
        $conn->commit();
        $transactionStarted = false;

        // Notify admin only after successful registration
        try {
            notifyAdmin(
                $conn,
                'new_pharmacy',
                'New Pharmacy Registered',
                'A new pharmacy has registered. Please review its details and documents.',
                'pharmacy',
                $pharmacyId
            );
        } catch (Throwable $notificationError) {
            error_log($notificationError->getMessage());
        }

        // Log in the newly registered user so pending page can identify them
        $_SESSION['user_id'] = $userId;
        $_SESSION['user_email'] = $email;
        $_SESSION['user_role'] = 'Pharmacist';
        $_SESSION['success'] = "Pharmacy registration submitted successfully. Please wait for admin verification.";

        header("Location: ../layouts/common/pending");
        exit();

    } catch (Throwable $e) {

        if ($transactionStarted) {
            $conn->rollback();
        }

        // Delete uploaded files if database registration fails
        foreach ($uploadedFiles as $filePath) {
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }

        if ($e instanceof mysqli_sql_exception) {

            if ($e->getCode() == 1062) {
                $error = "Username, email, phone, registration number or PAN number already exists.";
            } else {
                error_log($e->getMessage());
                $error = "Database error. Please try again.";
            }

        } else {
            $error = $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Pharmacy | Pharmalyze</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            padding: 30px 15px;
            background: #f8fafc;
            font-family: Arial, sans-serif;
        }

        .container {
            width: 100%;
            max-width: 950px;
            margin: 0 auto;
            padding: 30px;
            background: #fff;
            border-radius: 10px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, .06);
        }

        h2 {
            font-size: 25px;
            color: #222;
            margin-bottom: 8px;
        }

        .description {
            color: #666;
            font-size: 14px;
            line-height: 1.6;
            margin-bottom: 25px;
        }

        .section-title {
            margin: 25px 0 18px;
            font-size: 17px;
            font-weight: 600;
            color: #00B894;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 18px;
        }

        .input-group {
            display: flex;
            flex-direction: column;
            min-width: 218px;
        }

        .input-group.full {
            grid-column: 1 / -4;
        }

        label {
            display: block;
            font-size: 14px;
            font-weight: 500;
            color: #333;
            margin-bottom: 8px;
        }

        .required {
            color: #e74c3c;
        }

        input,
        select {
            width: 100%;
            height: 43px;
            padding: 10px 12px;
            font-size: 14px;
            color: #333;
            background: #fff;
            border: 1px solid #dcdfe3;
            border-radius: 6px;
            outline: none;
        }

        input:focus,
        select:focus {
            border-color: #00B894;
            box-shadow: 0 0 0 3px rgba(0, 184, 148, .12);
        }

        input[type="file"] {
            height: auto;
            min-height: 43px;
            padding: 9px;
            cursor: pointer;
            background: #fafafa;
            font-size: 12px;
        }

        input[type="file"]::file-selector-button {
            background: #e6f8f3;
            color: #009b7d;
            border: none;
            border-radius: 4px;
            padding: 7px 10px;
            margin-right: 8px;
            cursor: pointer;
        }

        .file-note {
            display: block;
            font-size: 12px;
            color: #888;
            margin-top: 7px;
            line-height: 1.5;
        }

        .section-divider {
            border: none;
            border-top: 1px solid #eee;
            margin: 25px 0;
        }

        .error {
            padding: 11px 13px;
            margin-bottom: 18px;
            color: #d63031;
            background: #fff0f0;
            border-radius: 5px;
            font-size: 13px;
            line-height: 1.5;
        }

        button {
            width: 100%;
            padding: 13px;
            margin-top: 15px;
            background: #00B894;
            color: #fff;
            border: none;
            border-radius: 6px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
        }

        button:hover {
            background: #009B7D;
        }

        @media screen and (max-width: 600px) {
            body {
                padding: 15px 10px;
            }

            .container {
                padding: 20px 16px;
            }

            h2 {
                font-size: 22px;
            }

            .grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }

            .input-group.full {
                grid-column: auto;
            }
        }
    </style>
</head>

<body>
    <div class="container">

        <h2>Pharmacy Registration</h2>

        <p class="description">
            Create your account, complete your pharmacy information and upload the required
            documents for admin verification.
        </p>

        <?php if ($error !== ''): ?>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">

            <div class="section-title">Account Information</div>

            <div class="grid">
                <div class="input-group">
                    <label>Username <span class="required">*</span></label>
                    <input type="text" name="username" maxlength="100" required
                        value="<?= htmlspecialchars($_POST['username'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>Email Address <span class="required">*</span></label>
                    <input type="email" name="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>Password <span class="required">*</span></label>
                    <input type="password" name="password" minlength="8" required>
                </div>

                <div class="input-group">
                    <label>Confirm Password <span class="required">*</span></label>
                    <input type="password" name="confirm_password" minlength="8" required>
                </div>
            </div>

            <hr class="section-divider">

            <div class="section-title">Pharmacy Information</div>

            <div class="grid">
                <div class="input-group">
                    <label>Pharmacy Name <span class="required">*</span></label>
                    <input type="text" name="pharmacy_name" required
                        value="<?= htmlspecialchars($_POST['pharmacy_name'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>Registration Number <span class="required">*</span></label>
                    <input type="text" name="registration_number" required
                        value="<?= htmlspecialchars($_POST['registration_number'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>Phone Number <span class="required">*</span></label>
                    <input type="tel" name="phone" maxlength="15" required
                        value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>PAN Number <span class="required">*</span></label>
                    <input type="text" name="pan_no" maxlength="9" minlength="9" pattern="[0-9]{9}" inputmode="numeric"
                        placeholder="Enter 9-digit PAN number" required
                        value="<?= htmlspecialchars($_POST['pan_no'] ?? '') ?>">
                </div>

                <div class="input-group full">
                    <label>Pharmacy Logo (Optional)</label>
                    <input type="file" name="logo" accept=".jpg,.jpeg,.png">
                    <small class="file-note">JPG or PNG. Maximum 2 MB.</small>
                </div>
            </div>

            <hr class="section-divider">

            <div class="section-title">Pharmacy Address</div>

            <div class="grid">
                <div class="input-group">
                    <label>Province <span class="required">*</span></label>
                    <select name="province" required>
                        <option value="">Select Province</option>
                        <?php
                        $provinces = [
                            "Koshi Province",
                            "Madhesh Province",
                            "Bagmati Province",
                            "Gandaki Province",
                            "Lumbini Province",
                            "Karnali Province",
                            "Sudurpashchim Province"
                        ];
                        foreach ($provinces as $p):
                            ?>
                            <option value="<?= htmlspecialchars($p) ?>" <?= (($_POST['province'] ?? '') === $p) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="input-group">
                    <label>District <span class="required">*</span></label>
                    <input type="text" name="district" required
                        value="<?= htmlspecialchars($_POST['district'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>Municipality <span class="required">*</span></label>
                    <input type="text" name="municipality" required
                        value="<?= htmlspecialchars($_POST['municipality'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>Ward Number <span class="required">*</span></label>
                    <input type="number" name="ward" min="1" max="255" required
                        value="<?= htmlspecialchars($_POST['ward'] ?? '') ?>">
                </div>

                <div class="input-group full">
                    <label>Street / Tole</label>
                    <input type="text" name="address" value="<?= htmlspecialchars($_POST['address'] ?? '') ?>">
                </div>
            </div>

            <hr class="section-divider">

            <div class="section-title">Required Documents</div>

            <div class="grid">
                <div class="input-group">
                    <label>Pharmacy Registration Certificate <span class="required">*</span></label>
                    <input type="file" name="registration_certificate" accept=".pdf,.jpg,.jpeg,.png" required>
                    <small class="file-note">PDF, JPG or PNG. Maximum 5 MB.</small>
                </div>

                <div class="input-group">
                    <label>PAN Certificate <span class="required">*</span></label>
                    <input type="file" name="pan_certificate" accept=".pdf,.jpg,.jpeg,.png" required>
                    <small class="file-note">PDF, JPG or PNG. Maximum 5 MB.</small>
                </div>

                <div class="input-group">
                    <label>Pharmacy Operating License <span class="required">*</span></label>
                    <input type="file" name="pharmacy_license" accept=".pdf,.jpg,.jpeg,.png" required>
                    <small class="file-note">PDF, JPG or PNG. Maximum 5 MB.</small>
                </div>
            </div>

            <button type="submit">Submit for Verification</button>

        </form>
    </div>
</body>

</html>