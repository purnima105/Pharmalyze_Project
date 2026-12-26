<?php
session_start();

require_once __DIR__ . '/../../config/conn.php';
require_once __DIR__ . '/../common/notification_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'Supplier') {
    header("Location: ../../auth/sign_in");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

$error = "";
$success = "";

// Check whether supplier has already registered
$check = $conn->prepare("
    SELECT id, status
    FROM supply_companies
    WHERE user_id = ?
");
$check->bind_param("i", $user_id);
$check->execute();

$existing = $check->get_result()->fetch_assoc();
$check->close();

if ($existing) {
    if ($existing['status'] === 'active') {
        header("Location: dashboard");
    } else {
        header("Location: ../common/pending");
    }
    exit();
}

// Upload configuration
$projectRoot = dirname(__DIR__, 2);

$uploadFolders = [
    'registration' => 'uploads/documents/suppliers/registration/',
    'pan' => 'uploads/documents/suppliers/pan/',
    'logo' => 'uploads/supplier_logos/'
];

$allowedDocuments = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png'
];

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $name = trim($_POST['name'] ?? '');
    $registration_no = trim($_POST['registration_no'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $pan_no = trim($_POST['pan_no'] ?? '');

    $province = trim($_POST['province'] ?? '');
    $district = trim($_POST['district'] ?? '');
    $municipality = trim($_POST['municipality'] ?? '');
    $ward = (int) ($_POST['ward'] ?? 0);
    $street = trim($_POST['street'] ?? '');

    $uploadedFiles = [];

    try {

        // Validate required fields
        if (
            empty($name) ||
            empty($registration_no) ||
            empty($email) ||
            empty($phone) ||
            empty($pan_no) ||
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

        if (
            !isset($_FILES['registration_certificate']) ||
            !isset($_FILES['pan_certificate'])
        ) {
            throw new Exception("Both required documents must be uploaded.");
        }

        // Upload required documents
        $registrationPath = uploadFile(
            $_FILES['registration_certificate'],
            $uploadFolders['registration'],
            $allowedDocuments,
            $projectRoot
        );

        $uploadedFiles[] = $projectRoot . '/' . $registrationPath;

        $panPath = uploadFile(
            $_FILES['pan_certificate'],
            $uploadFolders['pan'],
            $allowedDocuments,
            $projectRoot
        );

        $uploadedFiles[] = $projectRoot . '/' . $panPath;

        // Upload optional logo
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

        $conn->begin_transaction();

        // Insert supplier company
        $stmt = $conn->prepare("
            INSERT INTO supply_companies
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

        $supplier_id = $conn->insert_id;
        $stmt->close();

        // Insert supplier documents
        $docStmt = $conn->prepare("
            INSERT INTO business_documents
            (
                supplier_id,
                registration_certificate_path,
                pan_certificate_path,
                verification_status
            )
            VALUES (?, ?, ?, 'pending')
        ");

        $docStmt->bind_param(
            "iss",
            $supplier_id,
            $registrationPath,
            $panPath
        );

        $docStmt->execute();
        $docStmt->close();

        $conn->commit();

        $_SESSION['success'] =
            "Supplier registration submitted successfully. Please wait for admin verification.";

        header("Location: ../common/pending");
        exit();

    } catch (Throwable $e) {

        if ($conn->errno || $conn->in_transaction) {
            $conn->rollback();
        }

        // Remove uploaded files if registration fails
        foreach ($uploadedFiles as $filePath) {
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }

        if ($e instanceof mysqli_sql_exception) {
            if ($e->getCode() == 1062) {
                $error = "Company registration number, email, phone or PAN number already exists.";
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
    'new_supplier',
    'New Supplier & User Registered',
    'A new user account and supplier have been registered on Pharmalyze. Please review the user details, supplier information, and uploaded documents for verification.'
);
?>


<style>
    /* ==============================
   GENERAL RESET
============================== */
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

    /* ==============================
   FORM CONTAINER
============================== */
    form {
        width: 100%;
        max-width: 750px;
        margin: 0 auto;
        padding: 30px;
        background: #ffffff;
        border-radius: 10px;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
    }

    /* ==============================
   HEADINGS
============================== */
    h1 {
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
        margin-top: 25px;
        margin-bottom: 18px;
        font-size: 17px;
        font-weight: 600;
        color: #00B894;
    }

    /* ==============================
   TWO COLUMN FORM LAYOUT
============================== */
    form .form-row {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 18px;
        margin-bottom: 18px;
    }

    form .form-group {
        display: flex;
        flex-direction: column;
        min-width: 0;
    }

    /* ==============================
   LABELS
============================== */
    form .form-group label {
        display: block;
        font-size: 14px;
        font-weight: 500;
        color: #333;
        margin-bottom: 8px;
    }

    .required {
        color: #e74c3c;
    }

    /* ==============================
   INPUTS AND SELECT
============================== */
    form .form-group input,
    form .form-group select {
        width: 100%;
        height: 43px;
        padding: 10px 12px;
        margin: 0;
        font-size: 14px;
        color: #333;
        background: #fff;
        border: 1px solid #dcdfe3;
        border-radius: 6px;
        outline: none;
        transition: 0.2s ease;
    }

    form .form-group input:focus,
    form .form-group select:focus {
        border-color: #00B894;
        box-shadow: 0 0 0 3px rgba(0, 184, 148, 0.12);
    }

    /* Placeholder */
    form .form-group input::placeholder {
        color: #aaa;
    }

    /* ==============================
   FILE INPUTS
============================== */
    form .form-group input[type="file"] {
        height: auto;
        min-height: 43px;
        padding: 9px;
        cursor: pointer;
        background: #fafafa;
        font-size: 12px;
    }

    form .form-group input[type="file"]::file-selector-button {
        background: #e6f8f3;
        color: #009b7d;
        border: none;
        border-radius: 4px;
        padding: 7px 10px;
        margin-right: 8px;
        cursor: pointer;
    }

    form .form-group input[type="file"]::file-selector-button:hover {
        background: #d0f1e8;
    }

    .file-note {
        display: block;
        font-size: 12px;
        color: #888;
        margin-top: 7px;
        line-height: 1.5;
    }

    /* ==============================
   SECTION DIVIDER
============================== */
    .section-divider {
        border: none;
        border-top: 1px solid #eee;
        margin: 25px 0;
    }

    /* ==============================
   ERROR MESSAGE
============================== */
    .message {
        display: block;
        padding: 11px 13px;
        margin: 12px 0 18px;
        color: #d63031;
        background: #fff0f0;
        border-radius: 5px;
        font-size: 13px;
        line-height: 1.5;
    }

    /* ==============================
   SUBMIT BUTTON
============================== */
    form button {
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

    form button:hover {
        background: #009B7D;
    }

    form button:active {
        transform: scale(0.99);
    }

    /* ==============================
   RESPONSIVE DESIGN
============================== */
    @media screen and (max-width: 600px) {

        body {
            padding: 15px 10px;
        }

        form {
            padding: 20px 16px;
        }

        h1 {
            font-size: 22px;
        }

        form .form-row {
            grid-template-columns: 1fr;
            gap: 16px;
            margin-bottom: 16px;
        }

        .section-title {
            font-size: 16px;
        }
    }

    @media screen and (max-width: 350px) {

        form {
            padding: 16px 12px;
        }

        h1 {
            font-size: 20px;
        }
    }
</style>
</head>

<body>

    <form method="POST" enctype="multipart/form-data">

        <h1>Supplier Registration</h1>

        <p class="description">
            Complete your company information and upload the required documents
            for admin verification.
        </p>

        <?php if (!empty($error)): ?>
            <small class="message">
                <?= htmlspecialchars($error) ?>
            </small>
        <?php endif; ?>

        <!-- Company Information -->
        <div class="section-title">Company Information</div>

        <div class="form-row">
            <div class="form-group">
                <label>Company Name <span class="required">*</span></label>
                <input type="text" name="name" required value="<?= htmlspecialchars($_POST['name'] ?? '') ?>">
            </div>

            <div class="form-group">
                <label>Registration Number <span class="required">*</span></label>
                <input type="text" name="registration_no" required
                    value="<?= htmlspecialchars($_POST['registration_no'] ?? '') ?>">
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label>Company Email <span class="required">*</span></label>
                <input type="email" name="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
            </div>

            <div class="form-group">
                <label>Phone Number <span class="required">*</span></label>
                <input type="tel" name="phone" maxlength="15" required
                    value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>">
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label>PAN Number <span class="required">*</span></label>
                <input type="text" name="pan_no" id="pan_no" maxlength="9" minlength="9" pattern="[0-9]{9}"
                    inputmode="numeric" placeholder="Enter PAN number" required>
            </div>

            <div class="form-group">
                <label>Company Logo (Optional)</label>
                <input type="file" name="logo" accept=".jpg,.jpeg,.png">
                <small class="file-note">JPG or PNG. Maximum 2 MB.</small>
            </div>
        </div>

        <hr class="section-divider">

        <!-- Address Information -->
        <div class="section-title">Company Address</div>

        <div class="form-row">
            <div class="form-group">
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
                        <option value="<?= $p ?>" <?= (($_POST['province'] ?? '') === $p) ? 'selected' : '' ?>>
                            <?= $p ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>District <span class="required">*</span></label>
                <input type="text" name="district" required value="<?= htmlspecialchars($_POST['district'] ?? '') ?>">
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label>Municipality <span class="required">*</span></label>
                <input type="text" name="municipality" required
                    value="<?= htmlspecialchars($_POST['municipality'] ?? '') ?>">
            </div>

            <div class="form-group">
                <label>Ward Number <span class="required">*</span></label>
                <input type="number" name="ward" min="1" max="255" required
                    value="<?= htmlspecialchars($_POST['ward'] ?? '') ?>">
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label>Street / Tole</label>
                <input type="text" name="street" value="<?= htmlspecialchars($_POST['street'] ?? '') ?>">
            </div>
        </div>

        <hr class="section-divider">

        <!-- Documents -->
        <div class="section-title">Required Documents</div>

        <div class="form-row">
            <div class="form-group">
                <label>
                    Business Registration Certificate
                    <span class="required">*</span>
                </label>
                <input type="file" name="registration_certificate" accept=".pdf,.jpg,.jpeg,.png" required>
                <small class="file-note">PDF, JPG or PNG. Maximum 5 MB.</small>
            </div>

            <div class="form-group">
                <label>
                    PAN Certificate
                    <span class="required">*</span>
                </label>
                <input type="file" name="pan_certificate" accept=".pdf,.jpg,.jpeg,.png" required>
                <small class="file-note">PDF, JPG or PNG. Maximum 5 MB.</small>
            </div>
        </div>

        <button type="submit">Submit for Verification</button>

    </form>

</body>

</html>