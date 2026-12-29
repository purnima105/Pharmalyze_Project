
<?php
session_start();

// If already logged in, redirect to the appropriate dashboard
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['user_role'] === 'Admin') {
        header("Location: ../layouts/admin/dashboard");
        exit();
    } elseif ($_SESSION['user_role'] === 'Pharmacist') {
        header("Location: ../layouts/pharmacists/dashboard");
        exit();
    } elseif ($_SESSION['user_role'] === 'Supplier') {
        header("Location: ../layouts/supplier/dashboard");
        exit();
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Business | Pharmalyze</title>

    <link rel="icon" type="image/png" href="../assets/logo.png">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <link rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Inter', sans-serif;
        }

        body {
            min-height: 100vh;
            background: #f8fafc;
            display: flex;
            flex-direction: column;
        }

        header {
            background: #fff;
            padding: 18px 7%;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.04);
        }

        nav {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .logo {
            font-size: 25px;
            font-weight: 800;
            color: #00B894;
            text-decoration: none;
        }

        .back-link {
            text-decoration: none;
            color: #475569;
            font-size: 14px;
            font-weight: 500;
            transition: 0.3s;
        }

        .back-link:hover {
            color: #00B894;
        }

        main {
            flex: 1;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 12px 20px;
        }

        .container {
            width: 100%;
            max-width: 950px;
            text-align: center;
        }

        .heading {
            margin-bottom: 45px;
        }

        .heading .tagline {
            display: inline-block;
            background: #e6faf5;
            color: #00a982;
            padding: 8px 16px;
            border-radius: 30px;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.5px;
            margin-bottom: 18px;
        }

        .heading h1 {
            font-size: 34px;
            font-weight: 800;
            color: #1e293b;
            margin-bottom: 12px;
        }

        .heading p {
            font-size: 15px;
            color: #64748b;
            line-height: 1.7;
        }

        .business-options {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 25px;
            text-align: left;
        }

        .business-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 15px;
            padding: 20px 20px;
            transition: 0.3s ease;
            display: flex;
            flex-direction: column;
            align-items: flex-start;
        }

        .business-card:hover {
            border-color: #00B894;
            transform: translateY(-5px);
            box-shadow: 0 12px 30px rgba(0, 184, 148, 0.10);
        }

        .icon-box {
            width: 65px;
            height: 65px;
            background: #e6faf5;
            color: #00B894;
            border-radius: 13px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 27px;
            margin-bottom: 25px;
        }

        .business-card h2 {
            font-size: 21px;
            color: #1e293b;
            margin-bottom: 12px;
        }

        .business-card p {
            color: #64748b;
            font-size: 14px;
            line-height: 1.8;
            margin-bottom: 25px;
            min-height: 75px;
        }

        .business-btn {
            width: 100%;
            padding: 13px 18px;
            background: linear-gradient(135deg, #00b894, #0984e3);
            color: #fff;
            border: none;
            border-radius: 7px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            text-align: center;
            transition: 0.3s;
        }

        .business-btn:hover {
            background: linear-gradient(135deg, #009e7e, #0568b4);
        }

        .signin-text {
            margin-top: 35px;
            font-size: 14px;
            color: #64748b;
        }

        .signin-text a {
            color: #00B894;
            font-weight: 600;
            text-decoration: none;
        }

        footer {
            text-align: center;
            padding: 20px;
            color: #94a3b8;
            font-size: 12px;
        }

        @media (max-width: 650px) {
            .business-options {
                grid-template-columns: 1fr;
            }

            .heading h1 {
                font-size: 27px;
            }

            .business-card {
                padding: 28px 23px;
            }

            header {
                padding: 17px 5%;
            }
        }
    </style>
</head>

<body>

    <header>
        <nav>
            <a href="../" class="logo">Pharmalyze</a>

            <a href="../" class="back-link">
                <i class="fa-solid fa-arrow-left"></i> Back to Home
            </a>
        </nav>
    </header>

    <main>
        <div class="container">

            <div class="heading">
                <span class="tagline">JOIN PHARMALYZE</span>

                <h1>Register Your Business</h1>

                <p>
                    Choose your business type to get started.
                    Join Pharmalyze and connect with the pharmaceutical network.
                </p>
            </div>

            <div class="business-options">

                <!-- Pharmacy Registration -->
                <div class="business-card">

                    <div class="icon-box">
                        <i class="fa-solid fa-prescription-bottle-medical"></i>
                    </div>

                    <h2>Register as Pharmacy</h2>

                    <p>
                        Register your pharmacy, manage medicine requirements,
                        explore available medicines, and order directly from verified suppliers.
                    </p>

                    <a href="add_pharmacy" class="business-btn">
                        Continue as Pharmacy
                        <i class="fa-solid fa-arrow-right"></i>
                    </a>

                </div>

                <!-- Supplier Registration -->
                <div class="business-card">

                    <div class="icon-box">
                        <i class="fa-solid fa-truck-medical"></i>
                    </div>

                    <h2>Register as Supplier</h2>

                    <p>
                        Register your pharmaceutical supply business,
                        manage medicine inventory, and connect with pharmacies
                        looking for medicine suppliers.
                    </p>

                    <a href="add_supplier" class="business-btn">
                        Continue as Supplier
                        <i class="fa-solid fa-arrow-right"></i>
                    </a>

                </div>

            </div>

            <div class="signin-text">
                Already have an account?
                <a href="sign_in">Sign In</a>
            </div>

        </div>
    </main>

    <footer>
        &copy; <?php echo date('Y'); ?> Pharmalyze. All rights reserved.
    </footer>

</body>
</html>
