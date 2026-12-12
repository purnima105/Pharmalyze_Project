<?php
session_start();

require_once __DIR__ . "/../../config/conn.php";

// Check login
if (!isset($_SESSION['user_id'])) {
    header("Location: sign_in.php");
    exit();
}

$user_id = $_SESSION['user_id'];

$success = "";
$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $name = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $status = $_POST['status'] ?? 'active';

    // Validation
    if ($name === '') {
        $error = "Manufacturer name is required.";
    } elseif (!in_array($status, ['active', 'inactive'])) {
        $error = "Invalid status selected.";
    } else {

        // Check duplicate manufacturer
        $check = mysqli_prepare(
            $conn,
            "SELECT id FROM manufacturers WHERE name = ? LIMIT 1"
        );

        mysqli_stmt_bind_param($check, "s", $name);
        mysqli_stmt_execute($check);
        mysqli_stmt_store_result($check);

        if (mysqli_stmt_num_rows($check) > 0) {

            $error = "This manufacturer already exists.";

        } else {

            // Insert manufacturer
            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO manufacturers
                (name, description, address, status, created_by)
                VALUES (?, ?, ?, ?, ?)"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "ssssi",
                $name,
                $description,
                $address,
                $status,
                $user_id
            );

            if (mysqli_stmt_execute($stmt)) {

                $success = "Manufacturer added successfully.";

                // Clear form values
                $name = "";
                $description = "";
                $address = "";
                $status = "active";

            } else {
                $error = "Failed to add manufacturer. Please try again.";
            }

            mysqli_stmt_close($stmt);
        }

        mysqli_stmt_close($check);
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Add Manufacturer | Pharmalyze</title>
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        :root {
            --primary: #00b894;
            --primary-dark: #009f80;
            --secondary: #0984e3;
            --bg: #f5f8fa;
            --white: #ffffff;
            --dark: #1f2937;
            --gray: #6b7280;
            --border: #e5e7eb;
            --danger: #e74c3c;
            --success: #00a884;
            --shadow: 0 15px 40px rgba(0, 0, 0, 0.08);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: "Segoe UI", Arial, sans-serif;
            background: var(--bg);
            color: var(--dark);
            min-height: 100vh;
        }


        /* =========================
   PAGE
========================= */

        .page-container {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px 20px;
        }


        /* =========================
   FORM CARD
========================= */

        .form-card {
            width: 100%;
            max-width: 760px;
            background: var(--white);
            border-radius: 16px;
            padding: 35px 40px;
            box-shadow: var(--shadow);
        }


        /* =========================
   HEADER
========================= */

        .form-header {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-bottom: 30px;
            padding-bottom: 24px;
            border-bottom: 1px solid var(--border);
        }

        .header-icon {
            width: 55px;
            height: 55px;
            border-radius: 12px;
            background: rgba(0, 184, 148, 0.1);
            color: var(--primary);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 23px;
        }

        .form-header h1 {
            font-size: 25px;
            font-weight: 650;
            margin-bottom: 5px;
        }

        .form-header p {
            font-size: 14px;
            color: var(--gray);
        }


        /* =========================
   ALERTS
========================= */

        .alert {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 13px 15px;
            border-radius: 9px;
            margin-bottom: 22px;
            font-size: 14px;
        }

        .alert.success {
            background: #eafaf5;
            color: #087f5b;
            border: 1px solid #b8eadb;
        }

        .alert.error {
            background: #fff1f0;
            color: #c0392b;
            border: 1px solid #f5c6c2;
        }


        /* =========================
   FORM
========================= */

        .form-group {
            margin-bottom: 22px;
        }

        .form-group label {
            display: block;
            font-size: 14px;
            font-weight: 600;
            margin-bottom: 8px;
        }

        .form-group label span {
            color: var(--danger);
        }


        /* =========================
   INPUT
========================= */

        .input-wrapper {
            position: relative;
        }

        .input-wrapper>i {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            font-size: 15px;
        }

        .input-wrapper input {
            width: 100%;
            height: 48px;
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 0 15px 0 43px;
            outline: none;
            font-size: 14px;
            color: var(--dark);
            background: #fff;
            transition: 0.2s ease;
        }

        .input-wrapper input::placeholder,
        textarea::placeholder {
            color: #9ca3af;
        }

        .input-wrapper input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(0, 184, 148, 0.1);
        }


        /* =========================
   TEXTAREA
========================= */

        textarea {
            width: 100%;
            resize: vertical;
            min-height: 100px;
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 13px 15px;
            outline: none;
            font-family: inherit;
            font-size: 14px;
            line-height: 1.5;
            color: var(--dark);
            transition: 0.2s ease;
        }

        textarea:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(0, 184, 148, 0.1);
        }


        /* =========================
   SELECT
========================= */

        .select-wrapper {
            position: relative;
        }

        .select-wrapper>i:first-child {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            font-size: 15px;
            pointer-events: none;
        }

        .select-wrapper select {
            width: 100%;
            height: 48px;
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 0 45px 0 43px;
            outline: none;
            appearance: none;
            background: #fff;
            font-size: 14px;
            color: var(--dark);
            cursor: pointer;
        }

        .select-wrapper select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(0, 184, 148, 0.1);
        }

        .select-wrapper .arrow {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            pointer-events: none;
            font-size: 12px;
        }


        /* =========================
   BUTTONS
========================= */

        .form-actions {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 10px;
            margin-top: 30px;
            padding-top: 25px;
            border-top: 1px solid var(--border);
        }

        .btn {
            height: 45px;
            padding: 0 18px;
            border-radius: 8px;
            border: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: 0.2s ease;
        }

        .btn-primary {
            background: var(--primary);
            color: white;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
            transform: translateY(-1px);
        }

        .btn-secondary {
            background: #f3f4f6;
            color: #4b5563;
        }

        .btn-secondary:hover {
            background: #e5e7eb;
        }

        .btn-reset {
            background: #fff;
            color: #6b7280;
            border: 1px solid var(--border);
        }

        .btn-reset:hover {
            background: #f9fafb;
        }


        /* =========================
   RESPONSIVE
========================= */

        @media (max-width: 600px) {

            .page-container {
                padding: 20px 12px;
            }

            .form-card {
                padding: 25px 20px;
                border-radius: 12px;
            }

            .form-header h1 {
                font-size: 21px;
            }

            .form-header p {
                font-size: 13px;
            }

            .form-actions {
                flex-direction: column-reverse;
                align-items: stretch;
            }

            .btn {
                width: 100%;
            }
        }
    </style>
</head>

<body>

    <div class="page-container">

        <div class="form-card">

            <!-- Header -->
            <div class="form-header">

                <div class="header-icon">
                    <i class="fa-solid fa-industry"></i>
                </div>

                <div>
                    <h1>Add Manufacturer</h1>
                    <p>Add a new medicine manufacturer to Pharmalyze.</p>
                </div>

            </div>


            <!-- Messages -->

            <?php if ($success): ?>
                <div class="alert success">
                    <i class="fa-solid fa-circle-check"></i>
                    <span><?= htmlspecialchars($success) ?></span>
                </div>
            <?php endif; ?>


            <?php if ($error): ?>
                <div class="alert error">
                    <i class="fa-solid fa-circle-exclamation"></i>
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>


            <!-- Form -->

            <form method="POST" action="">

                <!-- Manufacturer Name -->
                <div class="form-group">

                    <label for="name">
                        Manufacturer Name
                        <span>*</span>
                    </label>

                    <div class="input-wrapper">
                        <i class="fa-solid fa-building"></i>

                        <input type="text" id="name" name="name" placeholder="Enter manufacturer name"
                            value="<?= htmlspecialchars($name ?? '') ?>" maxlength="150" required>
                    </div>

                </div>


                <!-- Description -->
                <div class="form-group">

                    <label for="description">
                        Description
                    </label>

                    <textarea id="description" name="description" rows="4"
                        placeholder="Enter manufacturer description"><?= htmlspecialchars($description ?? '') ?></textarea>

                </div>


                <!-- Address -->
                <div class="form-group">

                    <label for="address">
                        Address
                    </label>

                    <textarea id="address" name="address" rows="3"
                        placeholder="Enter manufacturer address"><?= htmlspecialchars($address ?? '') ?></textarea>

                </div>


                <!-- Status -->
                <div class="form-group">

                    <label for="status">
                        Status
                    </label>

                    <div class="select-wrapper">

                        <i class="fa-solid fa-toggle-on"></i>

                        <select id="status" name="status">

                            <option value="active" <?= (($status ?? 'active') === 'active') ? 'selected' : '' ?>>
                                Active
                            </option>

                            <option value="inactive" <?= (($status ?? '') === 'inactive') ? 'selected' : '' ?>>
                                Inactive
                            </option>

                        </select>

                        <i class="fa-solid fa-chevron-down arrow"></i>

                    </div>

                </div>


                <!-- Buttons -->

                <div class="form-actions">

                    <a href="add_medicine.php" class="btn btn-secondary">
                        <i class="fa-solid fa-arrow-left"></i>
                        Back
                    </a>

                    <button type="reset" class="btn btn-reset">
                        <i class="fa-solid fa-rotate-left"></i>
                        Reset
                    </button>

                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-plus"></i>
                        Add Manufacturer
                    </button>

                </div>

            </form>

        </div>

    </div>

</body>

</html>
```