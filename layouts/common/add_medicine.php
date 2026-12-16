<?php
$title = "Add Medicine";
require_once __DIR__ . '/../../config/conn.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'], $_SESSION['user_role'])) {
    header("Location: ../../sign_in");
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$user_role = trim($_SESSION['user_role']);

if ($user_role !== 'Pharmacist' && $user_role !== 'Supplier') {
    die("You are not authorized to add medicine.");
}

$errors = [];
$error = "";

function old($field, $default = '')
{
    return htmlspecialchars(
        $_POST[$field] ?? $default,
        ENT_QUOTES,
        'UTF-8'
    );
}

/*
|----------------------------------------------------------------------
| FIND PHARMACY / SUPPLIER
|----------------------------------------------------------------------
*/

$owner_id = null;

if ($user_role === 'Pharmacist') {
    $stmt = $conn->prepare("
        SELECT id
        FROM pharmacies
        WHERE user_id = ? AND status = 'active'
        LIMIT 1
    ");
} else {
    $stmt = $conn->prepare("
        SELECT id
        FROM supply_companies
        WHERE user_id = ? AND status = 'active'
        LIMIT 1
    ");
}

$stmt->bind_param("i", $user_id);
$stmt->execute();
$owner = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$owner) {
    die(
        $user_role === 'Pharmacist'
        ? "No active pharmacy is associated with this account."
        : "No active supply company is associated with this account."
    );
}

$owner_id = (int) $owner['id'];

/*
|----------------------------------------------------------------------
| FETCH DROPDOWN DATA
|----------------------------------------------------------------------
*/

$categories = $conn->query("
    SELECT id, name
    FROM categories
    WHERE status = 'active'
    ORDER BY name ASC
")->fetch_all(MYSQLI_ASSOC);

$dosage_forms = $conn->query("
    SELECT id, name
    FROM dosage_forms
    WHERE status = 'active'
    ORDER BY name ASC
")->fetch_all(MYSQLI_ASSOC);

$manufacturers = $conn->query("
    SELECT id, name
    FROM manufacturers
    WHERE status = 'active'
    ORDER BY name ASC
")->fetch_all(MYSQLI_ASSOC);

$generic_names = $conn->query("
    SELECT id, name
    FROM generic_names
    WHERE status = 'active'
    ORDER BY name ASC
")->fetch_all(MYSQLI_ASSOC);

$brand_names = $conn->query("
    SELECT id, name
    FROM brand_names
    WHERE status = 'active'
    ORDER BY name ASC
")->fetch_all(MYSQLI_ASSOC);

/*
|----------------------------------------------------------------------
| FORM SUBMISSION
|----------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
    |----------------------------------------------------------------------
    | MEDICINE DATA
    |----------------------------------------------------------------------
    */

    $generic_id = (int) ($_POST['generic_id'] ?? 0);
    $brand_id = (int) ($_POST['brand_id'] ?? 0);
    $category_id = (int) ($_POST['category_id'] ?? 0);
    $dosage_form_id = (int) ($_POST['dosage_form_id'] ?? 0);
    $manufacturer_id = (int) ($_POST['manufacturer_id'] ?? 0);

    $description = trim($_POST['description'] ?? '');
    $strength = trim($_POST['strength'] ?? '');

    $pack_size_per_strip = filter_var(
        $_POST['pack_size_per_strip'] ?? null,
        FILTER_VALIDATE_INT
    );

    $min_stock_level = filter_var(
        $_POST['min_stock_level'] ?? null,
        FILTER_VALIDATE_INT
    );

    $medicine_status = 'active';

    /*
    |----------------------------------------------------------------------
    | BATCH DATA
    |----------------------------------------------------------------------
    */

    $batch_number = trim($_POST['batch_number'] ?? '');

    $quantity = filter_var(
        $_POST['quantity'] ?? null,
        FILTER_VALIDATE_INT
    );

    $mfg_date = trim($_POST['mfg_date'] ?? '');
    $expiry_date = trim($_POST['expiry_date'] ?? '');

    $cost_price_input = trim($_POST['cost_price'] ?? '');
    $selling_price_input = trim($_POST['selling_price'] ?? '');

    $cost_price = is_numeric($cost_price_input)
        ? (float) $cost_price_input
        : -1;

    $selling_price = is_numeric($selling_price_input)
        ? (float) $selling_price_input
        : -1;

    $batch_status = 'active';

    /*
    |----------------------------------------------------------------------
    | VALIDATION
    |----------------------------------------------------------------------
    */

    if ($generic_id <= 0) {
        $errors[] = "Please select a generic name.";
    }

    if ($brand_id <= 0) {
        $errors[] = "Please select a brand name.";
    }

    if ($category_id <= 0) {
        $errors[] = "Please select a category.";
    }

    if ($dosage_form_id <= 0) {
        $errors[] = "Please select a dosage form.";
    }

    if ($manufacturer_id <= 0) {
        $errors[] = "Please select a manufacturer.";
    }

    if ($batch_number === '') {
        $errors[] = "Batch number is required.";
    }

    if ($strength === '') {
        $errors[] = "Strength is required.";
    }

    if ($pack_size_per_strip === false || $pack_size_per_strip < 1) {
        $errors[] = "Pack size per strip must be at least 1.";
    }

    if ($quantity === false || $quantity < 0) {
        $errors[] = "Enter a valid quantity.";
    }

    if ($min_stock_level === false || $min_stock_level < 0) {
        $errors[] = "Enter a valid minimum stock level.";
    }

    if ($cost_price_input === '' || !is_numeric($cost_price_input) || $cost_price < 0) {
        $errors[] = "Enter a valid cost price.";
    }

    if ($selling_price_input === '' || !is_numeric($selling_price_input) || $selling_price < 0) {
        $errors[] = "Enter a valid selling price.";
    }

    if (
        $cost_price >= 0 &&
        $selling_price >= 0 &&
        $selling_price < $cost_price
    ) {
        $errors[] = "Selling price cannot be less than cost price.";
    }

    if ($mfg_date === '') {
        $errors[] = "Manufacturing date is required.";
    }

    if ($expiry_date === '') {
        $errors[] = "Expiry date is required.";
    }

    if (
        $mfg_date !== '' &&
        $expiry_date !== '' &&
        $expiry_date <= $mfg_date
    ) {
        $errors[] = "Expiry date must be after manufacturing date.";
    }

    /*
    |----------------------------------------------------------------------
    | CHECK SELECTED LOOKUP VALUES
    |----------------------------------------------------------------------
    */

    $lookup_checks = [
        ['generic_names', $generic_id, 'Generic name'],
        ['brand_names', $brand_id, 'Brand name'],
        ['categories', $category_id, 'Category'],
        ['dosage_forms', $dosage_form_id, 'Dosage form'],
        ['manufacturers', $manufacturer_id, 'Manufacturer']
    ];

    foreach ($lookup_checks as $lookup) {
        [$table, $id, $label] = $lookup;

        if ($id <= 0) {
            continue;
        }

        $stmt = $conn->prepare("
            SELECT id
            FROM `$table`
            WHERE id = ? AND status = 'active'
            LIMIT 1
        ");

        $stmt->bind_param("i", $id);
        $stmt->execute();

        if (!$stmt->get_result()->fetch_assoc()) {
            $errors[] = "Selected $label is invalid or inactive.";
        }

        $stmt->close();
    }

    /*
    |----------------------------------------------------------------------
    | IMAGE UPLOAD VALIDATION
    |----------------------------------------------------------------------
    */

    $image_name = null;

    if (
        isset($_FILES['image']) &&
        $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = "There was an error uploading the image.";
        } else {

            $allowed_types = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp'
            ];

            $file_type = mime_content_type($_FILES['image']['tmp_name']);

            if (!isset($allowed_types[$file_type])) {
                $errors[] = "Only JPG, PNG and WEBP images are allowed.";
            } else {
                $image_name = bin2hex(random_bytes(16))
                    . '.'
                    . $allowed_types[$file_type];
            }
        }
    }

    /*INSERT DATA*/

    if (empty($errors)) {

        $conn->begin_transaction();

        try {

            /* CHECK DUPLICATE BATCH NUMBER*/

            $stmt = $conn->prepare("
                SELECT id
                FROM batches
                WHERE batch_number = ?
                LIMIT 1
            ");

            $stmt->bind_param("s", $batch_number);
            $stmt->execute();

            if ($stmt->get_result()->num_rows > 0) {
                throw new Exception("This batch number already exists.");
            }

            $stmt->close();

            /*
            | INSERT MEDICINE
            */

            $stmt = $conn->prepare("
                INSERT INTO medicines
                (
                    category_id,
                    dosage_form_id,
                    manufacturer_id,
                    generic_id,
                    brand_id,
                    description,
                    strength,
                    pack_size_per_strip,
                    image,
                    min_stock_level,
                    status,
                    created_by
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                "iiiiissisisi",
                $category_id,
                $dosage_form_id,
                $manufacturer_id,
                $generic_id,
                $brand_id,
                $description,
                $strength,
                $pack_size_per_strip,
                $image_name,
                $min_stock_level,
                $medicine_status,
                $user_id
            );

            if (!$stmt->execute()) {
                throw new Exception(
                    "Failed to add medicine: " . $stmt->error
                );
            }

            $medicine_id = $stmt->insert_id;
            $stmt->close();

            /*
            | INSERT BATCH
            */

            $stmt = $conn->prepare("
                INSERT INTO batches
                (
                    medicine_id,
                    batch_number,
                    mfg_date,
                    expiry_date,
                    cost_price,
                    selling_price,
                    quantity,
                    status,
                    created_by
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                "isssddisi",
                $medicine_id,
                $batch_number,
                $mfg_date,
                $expiry_date,
                $cost_price,
                $selling_price,
                $quantity,
                $batch_status,
                $user_id
            );

            if (!$stmt->execute()) {
                throw new Exception(
                    "Failed to add batch: " . $stmt->error
                );
            }

            $batch_id = $stmt->insert_id;
            $stmt->close();

            /*
            | LINK BATCH TO PHARMACY OR SUPPLIER
            */

            if ($user_role === 'Pharmacist') {

                $stmt = $conn->prepare("
                    INSERT INTO pharmacies_medicine
                    (p_id, batch_id)
                    VALUES (?, ?)
                ");

            } else {

                $stmt = $conn->prepare("
                    INSERT INTO supplier_medicine
                    (s_id, batch_id)
                    VALUES (?, ?)
                ");
            }

            $stmt->bind_param("ii", $owner_id, $batch_id);

            if (!$stmt->execute()) {
                throw new Exception(
                    "Failed to link medicine: " . $stmt->error
                );
            }

            $stmt->close();

            if ($image_name !== null) {

                $upload_directory = __DIR__ . '/../../uploads/medicines/';

                if (
                    !is_dir($upload_directory) &&
                    !mkdir($upload_directory, 0775, true)
                ) {
                    throw new Exception("Unable to create image directory.");
                }

                $image_path = $upload_directory . $image_name;

                if (
                    !move_uploaded_file(
                        $_FILES['image']['tmp_name'],
                        $image_path
                    )
                ) {
                    throw new Exception("Failed to save medicine image.");
                }
            }

            $conn->commit();

            $_SESSION['success_message'] = "Medicine added successfully.";

            if ($user_role === 'Pharmacist') {
                header("Location: ../pharmacist/inventory");
                exit;
            }

            header("Location: ../supplier/inventory");
            exit;

        } catch (Exception $e) {

            $conn->rollback();

            if (
                $image_name !== null &&
                isset($image_path) &&
                file_exists($image_path)
            ) {
                unlink($image_path);
            }

            $error = $e->getMessage();
        }
    }
}
?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">

<style>
    :root {
        --primary: #00a884;
        --primary-dark: #008f70;
        --text: #17202a;
        --border: #e2e8f0;
        --background: #f6f8fa;
        --danger: #dc2626;
    }

    * {
        box-sizing: border-box;
    }

    body {
        margin: 0;
        background: var(--background);
        color: var(--text);
        font-family: Arial, Helvetica, sans-serif;
    }

    .container {
        width: calc(100% - 245px);
        margin: 0 10rem;
        padding: 35px 40px 50px;
        min-height: 100vh;
        background: var(--background);
    }

    .container>.title,
    .container>form {
        width: 100%;
        max-width: 1000px;
        margin-left: auto;
        margin-right: auto;
    }

    .title {
        margin-top: 0;
        margin-bottom: 24px;
        padding-bottom: 18px;
        color: var(--text);
        font-size: 22px;
        font-weight: 700;
        border-bottom: 1px solid var(--border);
    }

    .title::after {
        content: "";
        display: block;
        width: 38px;
        height: 3px;
        margin-top: 12px;
        background: var(--primary);
        border-radius: 2px;
    }

    .container>form {
        padding: 32px 36px 36px;
        background: #fff;
        border: 1px solid var(--border);
        border-radius: 10px;
        box-shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
    }

    .grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        column-gap: 22px;
        row-gap: 19px;
    }

    .input-group {
        display: flex;
        flex-direction: column;
        min-width: 0;
    }

    .input-group.full {
        grid-column: 1 / -1;
    }

    .input-group label {
        margin-bottom: 7px;
        color: #374151;
        font-size: 12px;
        font-weight: 600;
        line-height: 1.4;
    }

    .required-star {
        color: var(--danger);
        font-size: 14px;
        font-weight: 700;
        margin-left: 2px;
    }

    .input-group input,
    .input-group select,
    .input-group textarea {
        width: 100%;
        border: 1px solid var(--border);
        border-radius: 6px;
        background: #fff;
        color: #1f2937;
        font-family: inherit;
        font-size: 13px;
        outline: none;
        transition: border-color 0.18s ease, box-shadow 0.18s ease;
    }

    .input-group input,
    .input-group select {
        height: 42px;
        padding: 0 12px;
    }

    .input-group textarea {
        min-height: 105px;
        padding: 11px 12px;
        line-height: 1.55;
        resize: vertical;
    }

    .input-group input::placeholder,
    .input-group textarea::placeholder {
        color: #a1aab5;
    }

    .input-group input:hover,
    .input-group select:hover,
    .input-group textarea:hover {
        border-color: #cbd5e1;
    }

    .input-group input:focus,
    .input-group select:focus,
    .input-group textarea:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(0, 168, 132, 0.09);
    }

    .input-group input[type="date"] {
        color: #374151;
        cursor: pointer;
    }

    .input-group input[type="file"] {
        height: 42px;
        padding: 5px 8px;
        color: #64748b;
        cursor: pointer;
        background: #fafbfc;
    }

    .input-group input[type="file"]::file-selector-button {
        height: 30px;
        margin-right: 10px;
        padding: 0 11px;
        border: 1px solid #d7dee5;
        border-radius: 5px;
        background: #fff;
        color: #475569;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
    }

    .select-with-add {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .select-with-add select {
        flex: 1;
        min-width: 0;
    }

    .add-option {
        width: 42px;
        height: 42px;
        flex-shrink: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        border: 1px solid var(--primary);
        border-radius: 6px;
        background: var(--primary);
        color: #fff;
        text-decoration: none;
        font-size: 24px;
        font-weight: 400;
        line-height: 1;
        transition: 0.18s ease;
    }

    .add-option:hover {
        background: var(--primary-dark);
        border-color: var(--primary-dark);
        transform: translateY(-1px);
    }

    .form-message {
        max-width: 1000px;
        margin: 0 auto 18px;
        padding: 12px 14px;
        border-radius: 6px;
        font-size: 13px;
    }

    .form-message.error {
        color: #b91c1c;
        background: #fef2f2;
        border: 1px solid #fecaca;
    }

    .add_medicine {
        width: 100%;
        height: 44px;
        margin-top: 27px;
        padding: 0 18px;
        border: 1px solid var(--primary);
        border-radius: 6px;
        background: var(--primary);
        color: #fff;
        font-family: inherit;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: 0.18s ease;
    }

    .add_medicine:hover {
        background: var(--primary-dark);
        border-color: var(--primary-dark);
        box-shadow: 0 4px 12px rgba(0, 168, 132, 0.16);
        transform: translateY(-1px);
    }

    @media (max-width: 1100px) {
        .container {
            padding: 28px 25px;
        }

        .grid {
            column-gap: 18px;
        }
    }

    @media (max-width: 850px) {
        .grid {
            grid-template-columns: 1fr;
        }

        .input-group.full {
            grid-column: auto;
        }
    }

    @media (max-width: 650px) {
        .container {
            width: 100%;
            margin-left: 0;
            padding: 22px 15px 30px;
        }

        .container>form {
            padding: 25px 20px 30px;
        }

        .grid {
            grid-template-columns: 1fr;
            row-gap: 16px;
        }

        .title {
            font-size: 20px;
        }
    }

    /* for editable input for generic, brand and manufacturer name */
    .select2-container {
        width: 100% !important;
        font-size: 13px;
    }

    .select2-container .select2-selection--single {
        height: 42px !important;
        border: 1px solid var(--border) !important;
        border-radius: 6px !important;
        display: flex;
        align-items: center;
    }

    .select2-container--default .select2-selection--single .select2-selection__rendered {
        padding-left: 12px;
        color: #1f2937;
        line-height: 40px;
    }

    .select2-container--default .select2-selection--single .select2-selection__arrow {
        height: 40px;
        right: 7px;
    }

    .select2-container--default.select2-container--focus .select2-selection--single {
        border-color: var(--primary) !important;
        box-shadow: 0 0 0 3px rgba(0, 168, 132, 0.09);
    }

    .select2-dropdown {
        border: 1px solid var(--border);
        border-radius: 6px;
        font-size: 13px;
    }

    .select2-search--dropdown .select2-search__field {
        padding: 9px;
        border: 1px solid var(--border);
        border-radius: 5px;
        outline: none;
    }

    .select2-container--default .select2-results__option--highlighted[aria-selected] {
        background: var(--primary);
    }

    .select2-container--default .select2-selection--single .select2-selection__clear {
        margin-right: 22px;
        color: var(--danger);
        font-size: 17px;
    }
</style>

<div class="container">

    <h2 class="title">Add Medicine</h2>

    <?php if (!empty($errors)): ?>
        <div class="form-message error">
            <?php foreach ($errors as $validation_error): ?>
                <div>
                    <?= htmlspecialchars($validation_error) ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="form-message error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <form action="" method="POST" enctype="multipart/form-data">

        <div class="grid">

            <!-- Generic Name -->
            <div class="input-group">
                <label>
                    Generic Name<span class="required-star">*</span>
                </label>

                <div class="select-with-add">
                    <select name="generic_id" class="searchable-select" data-placeholder="Search generic name" required>
                        <option value="">Select Generic Name</option>
                        <?php foreach ($generic_names as $row): ?>
                            <option value="<?= (int) $row['id'] ?>" <?= old('generic_id') == $row['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($row['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <a href="add_generic" class="add-option" title="Add Generic Name"
                        aria-label="Add Generic Name">+</a>
                </div>
            </div>

            <!-- Brand Name -->
            <div class="input-group">
                <label>
                    Brand Name<span class="required-star">*</span>
                </label>

                <div class="select-with-add">
                    <select name="brand_id" class="searchable-select" data-placeholder="Search brand name" required>
                        <option value="">Select Brand Name</option>
                        <?php foreach ($brand_names as $row): ?>
                            <option value="<?= (int) $row['id'] ?>" <?= old('brand_id') == $row['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($row['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <a href="add_brand" class="add-option" title="Add Brand Name" aria-label="Add Brand Name">+</a>
                </div>
            </div>

            <!-- Category -->
            <div class="input-group">
                <label>
                    Category<span class="required-star">*</span>
                </label>

                <select name="category_id" class="searchable-select" data-placeholder="Search category" required>
                    <option value="">Select Category</option>
                    <?php foreach ($categories as $row): ?>
                        <option value="<?= (int) $row['id'] ?>" <?= old('category_id') == $row['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($row['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Dosage Form -->
            <div class="input-group">
                <label>
                    Dosage Form<span class="required-star">*</span>
                </label>

                <select name="dosage_form_id" class="searchable-select" data-placeholder="Search dosage form" required>
                    <option value="">Select Dosage Form</option>
                    <?php foreach ($dosage_forms as $row): ?>
                        <option value="<?= (int) $row['id'] ?>" <?= old('dosage_form_id') == $row['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($row['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Manufacturer -->
            <div class="input-group">
                <label>
                    Manufacturer<span class="required-star">*</span>
                </label>

                <div class="select-with-add">
                    <select name="manufacturer_id" class="searchable-select" data-placeholder="Search manufacturer"
                        required>
                        <option value="">Select Manufacturer</option>
                        <?php foreach ($manufacturers as $row): ?>
                            <option value="<?= (int) $row['id'] ?>" <?= old('manufacturer_id') == $row['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($row['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <a href="add_manufacture" class="add-option" title="Add Manufacturer"
                        aria-label="Add Manufacturer">+</a>
                </div>
            </div>

            <!-- Batch Number -->
            <div class="input-group">
                <label>
                    Batch Number<span class="required-star">*</span>
                </label>

                <input type="text" name="batch_number" value="<?= old('batch_number') ?>" placeholder="e.g. PCM2026001"
                    required>
            </div>

            <!-- Strength -->
            <div class="input-group">
                <label>
                    Strength<span class="required-star">*</span>
                </label>

                <input type="text" name="strength" value="<?= old('strength') ?>" placeholder="e.g. 500 mg" required>
            </div>

            <!-- Pack Size -->
            <div class="input-group">
                <label>
                    Pack Size Per Strip<span class="required-star">*</span>
                </label>

                <input type="number" name="pack_size_per_strip" min="1" value="<?= old('pack_size_per_strip') ?>"
                    placeholder="e.g. 10" required>
            </div>

            <!-- Quantity -->
            <div class="input-group">
                <label>
                    Quantity<span class="required-star">*</span>
                </label>

                <input type="number" name="quantity" min="0" value="<?= old('quantity') ?>" placeholder="Enter quantity"
                    required>
            </div>

            <!-- Minimum Stock Level -->
            <div class="input-group">
                <label>
                    Minimum Stock Level<span class="required-star">*</span>
                </label>

                <input type="number" name="min_stock_level" min="0" value="<?= old('min_stock_level', '10') ?>"
                    placeholder="Enter minimum stock level" required>
            </div>

            <!-- Manufacturing Date -->
            <div class="input-group">
                <label>
                    Manufacturing Date<span class="required-star">*</span>
                </label>

                <input type="date" name="mfg_date" value="<?= old('mfg_date') ?>" required>
            </div>

            <!-- Expiry Date -->
            <div class="input-group">
                <label>
                    Expiry Date<span class="required-star">*</span>
                </label>

                <input type="date" name="expiry_date" value="<?= old('expiry_date') ?>" required>
            </div>

            <!-- Cost Price -->
            <div class="input-group">
                <label>
                    Cost Price<span class="required-star">*</span>
                </label>

                <input type="number" step="0.01" min="0" name="cost_price" value="<?= old('cost_price') ?>"
                    placeholder="Enter cost price" required>
            </div>

            <!-- Selling Price -->
            <div class="input-group">
                <label>
                    Selling Price<span class="required-star">*</span>
                </label>

                <input type="number" step="0.01" min="0" name="selling_price" value="<?= old('selling_price') ?>"
                    placeholder="Enter selling price" required>
            </div>

            <!-- Medicine Image -->
            <div class="input-group">
                <label>Medicine Image</label>

                <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp">
            </div>

            <!-- Description -->
            <div class="input-group full">
                <label>Description</label>

                <textarea name="description"
                    placeholder="Enter medicine description"><?= old('description') ?></textarea>
            </div>

        </div>

        <button class="add_medicine" type="submit">
            Add Medicine
        </button>

    </form>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
    $(document).ready(function () {
        $('.searchable-select').select2({
            width: '100%',
            placeholder: function () {
                return $(this).data('placeholder');
            },
            allowClear: true
        });
    });
</script>

<!-- include 'partials/footer.php'; -->