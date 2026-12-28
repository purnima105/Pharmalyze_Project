
<?php
session_start();
require_once __DIR__ . "/../config/conn.php";

$error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($email) || empty($password)) {

        $error = "All fields are required";

    } else {

        // Get user and role information
        $stmt = $conn->prepare("
            SELECT
                u.id,
                u.email,
                u.password,
                u.status,
                r.role_name
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE u.email = ?
        ");

        $stmt->bind_param("s", $email);
        $stmt->execute();

        $result = $stmt->get_result();

        if ($user = $result->fetch_assoc()) {

            // Verify password
            if (password_verify($password, $user['password'])) {

                // Check user account status
                if ($user['status'] !== 'active') {

                    $error = "Your account is inactive. Please contact the administrator.";

                } else {

                    // Store session data
                    session_regenerate_id(true);

                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['user_email'] = $user['email'];
                    $_SESSION['user_role'] = $user['role_name'];

                    $user_id = $user['id'];

                    // Role-based redirect
                    if ($user['role_name'] === 'Admin') {

                        header("Location: ../layouts/admin");
                        exit();

                    } elseif ($user['role_name'] === 'Pharmacist') {

                        // Check pharmacy and document verification
                        $check = $conn->prepare("
                            SELECT
                                p.id AS pharmacy_id,
                                p.status AS pharmacy_status,
                                bd.verification_status
                            FROM pharmacies p
                            LEFT JOIN business_documents bd
                                ON bd.pharmacy_id = p.id
                            WHERE p.user_id = ?
                            LIMIT 1
                        ");

                        $check->bind_param("i", $user_id);
                        $check->execute();

                        $pharmacy_result = $check->get_result();

                        if ($pharmacy_result->num_rows === 0) {

                            header("Location: ../layouts/pharmacist/add_pharmacy");
                            exit();

                        } else {

                            $pharmacy = $pharmacy_result->fetch_assoc();

                            if (
                                $pharmacy['pharmacy_status'] === 'active' &&
                                $pharmacy['verification_status'] === 'verified'
                            ) {

                                $_SESSION['success'] = "Login successfully!";
                                header("Location: ../layouts/pharmacist/dashboard");
                                exit();

                            } else {

                                header("Location: ../layouts/common/pending");
                                exit();
                            }
                        }

                        $check->close();

                    } elseif ($user['role_name'] === 'Supplier') {

                        // Check supplier and document verification
                        $check = $conn->prepare("
                            SELECT
                                sc.id AS supplier_id,
                                sc.status AS supplier_status,
                                bd.verification_status
                            FROM supply_companies sc
                            LEFT JOIN business_documents bd
                                ON bd.supplier_id = sc.id
                            WHERE sc.user_id = ?
                            LIMIT 1
                        ");

                        $check->bind_param("i", $user_id);
                        $check->execute();

                        $supplier_result = $check->get_result();

                        if ($supplier_result->num_rows === 0) {

                            header("Location: ../layouts/supplier/add_supplier");
                            exit();

                        } else {

                            $supplier = $supplier_result->fetch_assoc();

                            if (
                                $supplier['supplier_status'] === 'active' &&
                                $supplier['verification_status'] === 'verified'
                            ) {

                                $_SESSION['success'] = "Login successfully!";
                                header("Location: ../layouts/supplier/dashboard");
                                exit();

                            } else {

                                header("Location: ../layouts/common/pending");
                                exit();
                            }
                        }

                        $check->close();

                    } else {

                        $error = "Unauthorized role";
                    }
                }

            } else {

                $error = "Invalid email or password";
            }

        } else {

            $error = "Invalid email or password";
        }

        $stmt->close();
    }
}
?>




<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Sign In | Pharmalyze</title>
  <link rel="icon" type="image/png" href="../assets/logo.png">

  <link rel="stylesheet" href="../auth.css">
</head>

<body>
  <form method="post" action="">
    <h1>Sign In</h1>
    <label for="email">Email <span>*</span></label>
    <input type="email" name="email" id="email" />

    <label for="password">Password <span>*</span></label>
    <input type="password" name="password" id="password" />
    <small><?php echo $error; ?></small>

    <div class="forgot-link">
      <a href="forgot_password.php">Forgot Password?</a>
    </div>

    <input id="button" type="submit" value="Sign In" />

    <div class="link-text">
      <p>Don't have an account? </p>
      <a href="add_business"> Create one</a>
    </div>
  </form>
</body>

</html>