<?php
session_start();

require_once __DIR__ . "/../../config/conn.php";
require_once __DIR__ . '/../common/notification_helper.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Allow only pharmacists
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== "Pharmacist") {
    header("Location: ../../auth/sign_in");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

$error = "";

// Check if pharmacy already exists
$check = $conn->prepare("
    SELECT id
    FROM pharmacies
    WHERE user_id = ?
    LIMIT 1
");

$check->bind_param("i", $user_id);
$check->execute();

if ($check->get_result()->num_rows > 0) {
    header("Location: index.php");
    exit();
}

$check->close();

// Upload configuration
$projectRoot = dirname(__DIR__, 2);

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

// File upload function
function uploadFile($file, $folder, $allowedTypes, $projectRoot, $maxSize = 5242880)
{
    if (!isset($file) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception("Please upload a valid file.");
    }

    if ($file['size'] > $maxSize) {
        throw new Exception("File size must not exceed 5 MB.");
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    if (!isset($allowedTypes[$mime])) {
        throw new Exception("Invalid file type. Allowed formats: PDF, JPG and PNG.");
    }

    $extension = $allowedTypes[$mime];

    $directory = $projectRoot . '/' . $folder;

    if (!is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extension;

    if (!move_uploaded_file($file['tmp_name'], $directory . $filename)) {
        throw new Exception("Unable to upload file. Please try again.");
    }

    return $folder . $filename;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $name = trim($_POST['pharmacy_name'] ?? '');
    $registration_no = trim($_POST['registration_number'] ?? '');
    $pan_no = trim($_POST['pan_no'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');

    $province = trim($_POST['province'] ?? '');
    $district = trim($_POST['district'] ?? '');
    $municipality = trim($_POST['municipality'] ?? '');
    $ward = (int) ($_POST['ward'] ?? 0);
    $street = trim($_POST['address'] ?? '');

    $uploadedFiles = [];
    $transactionStarted = false;

    try {

        // Validate required fields
        if (
            empty($name) ||
            empty($registration_no) ||
            empty($pan_no) ||
            empty($phone) ||
            empty($email) ||
            empty($province) ||
            empty($district) ||
            empty($municipality) ||
            $ward < 1 || $ward > 255
        ) {
            throw new Exception("Please fill in all required fields.");
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Please enter a valid email address.");
        }

        if (!preg_match('/^[0-9+\-\s]{7,15}$/', $phone)) {
            throw new Exception("Please enter a valid phone number.");
        }

        // Upload required documents
        $registrationPath = uploadFile(
            $_FILES['registration_certificate'] ?? null,
            $uploadFolders['registration'],
            $allowedDocuments,
            $projectRoot
        );

        $uploadedFiles[] = $projectRoot . '/' . $registrationPath;

        $panPath = uploadFile(
            $_FILES['pan_certificate'] ?? null,
            $uploadFolders['pan'],
            $allowedDocuments,
            $projectRoot
        );

        $uploadedFiles[] = $projectRoot . '/' . $panPath;

        $licensePath = uploadFile(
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
            $logoPath = uploadFile(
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

        // Start database transaction
        $conn->begin_transaction();
        $transactionStarted = true;

        // Insert pharmacy information
        $stmt = $conn->prepare("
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

        $stmt->bind_param(
            "ssssssssissii",
            $name,
            $registration_no,
            $email,
            $phone,
            $pan_no,
            $province,
            $district,
            $municipality,
            $ward,
            $street,
            $logoPath,
            $user_id,
            $user_id
        );

        $stmt->execute();

        $pharmacy_id = $conn->insert_id;
        $stmt->close();

        // Insert pharmacy documents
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
            $pharmacy_id,
            $registrationPath,
            $panPath,
            $licensePath
        );

        $docStmt->execute();
        $docStmt->close();

        // Commit transaction
        $conn->commit();
        $transactionStarted = false;

        $_SESSION['success'] =
            "Pharmacy registration submitted successfully.";

        header("Location: index.php");
        exit();

    } catch (Throwable $e) {

        if ($transactionStarted) {
            $conn->rollback();
        }

        // Remove uploaded files if database insertion fails
        foreach ($uploadedFiles as $filePath) {
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }

        if ($e instanceof mysqli_sql_exception) {

            if ($e->getCode() == 1062) {
                $error = "Pharmacy registration number, email, phone or PAN number already exists.";
            } else {
                $error = "Database error. Please try again.";
            }

        } else {
            $error = $e->getMessage();
        }
    }
}
notifyAdmin(
    $conn,
    'new_pharmacy',
    'New Pharmacy & User Registered',
    'A new user account and pharmacy have been registered on Pharmalyze. Please review the user details, pharmacy information, and uploaded documents for verification.'
);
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

        /* Form Container */
        .container {
            width: 100%;
            max-width: 750px;
            margin: 0 auto;
            padding: 30px;
            background: #ffffff;
            border-radius: 10px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
        }

        /* Heading */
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

        /* Section Titles */
        .section-title {
            margin-top: 25px;
            margin-bottom: 18px;
            font-size: 17px;
            font-weight: 600;
            color: #00B894;
        }

        /* Two Column Layout */
        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 18px;
        }

        .input-group {
            display: flex;
            flex-direction: column;
            min-width: 0;
        }

        .input-group.full {
            grid-column: 1 / -1;
        }

        /* Labels */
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

        /* Inputs and Select */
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
            transition: 0.2s ease;
        }

        input:focus,
        select:focus {
            border-color: #00B894;
            box-shadow: 0 0 0 3px rgba(0, 184, 148, 0.12);
        }

        /* File Inputs */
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

        input[type="file"]::file-selector-button:hover {
            background: #d0f1e8;
        }

        .file-note {
            display: block;
            font-size: 12px;
            color: #888;
            margin-top: 7px;
            line-height: 1.5;
        }

        /* Divider */
        .section-divider {
            border: none;
            border-top: 1px solid #eee;
            margin: 25px 0;
        }

        /* Error */
        .error {
            padding: 11px 13px;
            margin-bottom: 18px;
            color: #d63031;
            background: #fff0f0;
            border-radius: 5px;
            font-size: 13px;
            line-height: 1.5;
        }

        /* Submit Button */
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
            transition: 0.2s ease;
        }

        button:hover {
            background: #009B7D;
        }

        button:active {
            transform: scale(0.99);
        }

        /* Responsive */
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

            .section-title {
                font-size: 16px;
            }
        }
    </style>

</head>

<body>

    <div class="container">

        <h2>Add Pharmacy Information</h2>

        <p class="description">
            Complete your pharmacy information and upload the required
            documents for admin verification.
        </p>

        <?php if (!empty($error)): ?>
            <div class="error">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">

            <!-- Pharmacy Information -->
            <div class="section-title">Pharmacy Information</div>

            <div class="grid">

                <div class="input-group">
                    <label>
                        Pharmacy Name <span class="required">*</span>
                    </label>

                    <input type="text" name="pharmacy_name" required
                        value="<?= htmlspecialchars($_POST['pharmacy_name'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>
                        Registration Number <span class="required">*</span>
                    </label>

                    <input type="text" name="registration_number" required
                        value="<?= htmlspecialchars($_POST['registration_number'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>
                        Company Email <span class="required">*</span>
                    </label>

                    <input type="email" name="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>
                        Phone Number <span class="required">*</span>
                    </label>

                    <input type="tel" name="phone" maxlength="15" required
                        value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>
                        PAN / VAT Number <span class="required">*</span>
                    </label>

                    <input type="text" name="pan_no" id="pan_no" maxlength="9" minlength="9" pattern="[0-9]{9}"
                        inputmode="numeric" placeholder="Enter PAN number" required>
                </div>

                <div class="input-group">
                    <label>Pharmacy Logo (Optional)</label>

                    <input type="file" name="logo" accept=".jpg,.jpeg,.png">

                    <small class="file-note">
                        JPG or PNG. Maximum 2 MB.
                    </small>
                </div>

            </div>

            <hr class="section-divider">

            <!-- Address Information -->
            <div class="section-title">Pharmacy Address</div>

            <div class="grid">

                <div class="input-group">
                    <label>
                        Province <span class="required">*</span>
                    </label>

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
                    <label>
                        District <span class="required">*</span>
                    </label>

                    <input type="text" name="district" required
                        value="<?= htmlspecialchars($_POST['district'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>
                        Municipality <span class="required">*</span>
                    </label>

                    <input type="text" name="municipality" required
                        value="<?= htmlspecialchars($_POST['municipality'] ?? '') ?>">
                </div>

                <div class="input-group">
                    <label>
                        Ward Number <span class="required">*</span>
                    </label>

                    <input type="number" name="ward" min="1" max="255" required
                        value="<?= htmlspecialchars($_POST['ward'] ?? '') ?>">
                </div>

                <div class="input-group full">
                    <label>Street / Tole</label>

                    <input type="text" name="address" value="<?= htmlspecialchars($_POST['address'] ?? '') ?>">
                </div>

            </div>

            <hr class="section-divider">

            <!-- Required Documents -->
            <div class="section-title">Required Documents</div>

            <div class="grid">

                <div class="input-group">
                    <label>
                        Pharmacy Registration Certificate
                        <span class="required">*</span>
                    </label>

                    <input type="file" name="registration_certificate" accept=".pdf,.jpg,.jpeg,.png" required>

                    <small class="file-note">
                        PDF, JPG or PNG. Maximum 5 MB.
                    </small>
                </div>

                <div class="input-group">
                    <label>
                        PAN Certificate
                        <span class="required">*</span>
                    </label>

                    <input type="file" name="pan_certificate" accept=".pdf,.jpg,.jpeg,.png" required>

                    <small class="file-note">
                        PDF, JPG or PNG. Maximum 5 MB.
                    </small>
                </div>

                <div class="input-group full">
                    <label>
                        Pharmacy Operating License
                        <span class="required">*</span>
                    </label>

                    <input type="file" name="pharmacy_license" accept=".pdf,.jpg,.jpeg,.png" required>

                    <small class="file-note">
                        PDF, JPG or PNG. Maximum 5 MB.
                    </small>
                </div>

            </div>

            <button type="submit">
                Submit for Verification
            </button>

        </form>

    </div>

</body>

</html>