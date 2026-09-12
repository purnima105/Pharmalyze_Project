<?php
session_start();
require_once __DIR__ . "/../../config/conn.php";

/*
|--------------------------------------------------------------------------
| LOGIN CHECK
|--------------------------------------------------------------------------
*/
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| GET LOGGED-IN USER
|--------------------------------------------------------------------------
*/
$user = null;

$userStmt = $conn->prepare("
    SELECT
        u.id,
        u.name,
        u.email,
        u.role_id,
        r.role_name
    FROM users u
    INNER JOIN roles r ON r.id = u.role_id
    WHERE u.id = ?
      AND u.status = 'active'
    LIMIT 1
");

$userStmt->bind_param("i", $user_id);
$userStmt->execute();

$userResult = $userStmt->get_result();
$user = $userResult->fetch_assoc();

if (!$user) {
    session_destroy();
    header("Location: login.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| GET PHARMACY
|--------------------------------------------------------------------------
*/
$pharmacy = null;

$pharmacyStmt = $conn->prepare("
    SELECT
        id,
        name,
        logo
    FROM pharmacies
    WHERE user_id = ?
      AND status = 'active'
    LIMIT 1
");

$pharmacyStmt->bind_param("i", $user_id);
$pharmacyStmt->execute();

$pharmacyResult = $pharmacyStmt->get_result();
$pharmacy = $pharmacyResult->fetch_assoc();

if (!$pharmacy) {
    die("No active pharmacy is associated with this account.");
}

$pharmacy_id = (int) $pharmacy['id'];

/*
|--------------------------------------------------------------------------
| CART
|--------------------------------------------------------------------------
| For now cart is stored in session.
| Later this can be moved into a cart/cart_items database table.
|--------------------------------------------------------------------------
*/
if (!isset($_SESSION['purchase_cart'])) {
    $_SESSION['purchase_cart'] = [];
}

/*
|--------------------------------------------------------------------------
| REMOVE CART ITEM
|--------------------------------------------------------------------------
*/
if (isset($_GET['remove_cart'])) {

    $cartKey = $_GET['remove_cart'];

    if (isset($_SESSION['purchase_cart'][$cartKey])) {
        unset($_SESSION['purchase_cart'][$cartKey]);
    }

    header("Location: purchase.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| ADD TO CART
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_to_cart'])) {

    $supplier_id = filter_input(INPUT_POST, 'supplier_id', FILTER_VALIDATE_INT);
    $batch_id = filter_input(INPUT_POST, 'batch_id', FILTER_VALIDATE_INT);
    $quantity = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT);

    if (!$supplier_id || !$batch_id || !$quantity || $quantity <= 0) {
        $_SESSION['purchase_error'] = "Please enter a valid purchase quantity.";
        header("Location: purchase.php");
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | Get supplier + batch information
    |--------------------------------------------------------------------------
    */
    $cartStmt = $conn->prepare("
        SELECT
            sm.s_id AS supplier_id,
            sm.batch_id,
            sm.price,
            sm.available_quantity,
            sm.min_order_quantity,
            sm.delivery_days,
            sm.discount_percent,

            sc.name AS supplier_name,

            b.batch_number,
            b.mfg_date,
            b.expiry_date,

            m.id AS medicine_id,
            m.brand_name,
            m.generic_name,
            m.strength,
            m.pack_size_per_strip

        FROM supplier_medicine sm

        INNER JOIN supply_companies sc
            ON sc.id = sm.s_id

        INNER JOIN batches b
            ON b.id = sm.batch_id

        INNER JOIN medicines m
            ON m.id = b.medicine_id

        WHERE sm.s_id = ?
          AND sm.batch_id = ?
          AND sc.status = 'active'
          AND b.status = 'active'
          AND m.status = 'active'

        LIMIT 1
    ");

    $cartStmt->bind_param(
        "ii",
        $supplier_id,
        $batch_id
    );

    $cartStmt->execute();

    $cartResult = $cartStmt->get_result();
    $cartData = $cartResult->fetch_assoc();

    if (!$cartData) {
        $_SESSION['purchase_error'] = "Supplier or batch is no longer available.";
        header("Location: purchase.php");
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate quantity
    |--------------------------------------------------------------------------
    */
    if ($quantity < (int) $cartData['min_order_quantity']) {

        $_SESSION['purchase_error'] =
            "Minimum order quantity is " .
            $cartData['min_order_quantity'] . ".";

        header("Location: purchase.php");
        exit;
    }

    if ($quantity > (int) $cartData['available_quantity']) {

        $_SESSION['purchase_error'] =
            "Only " .
            $cartData['available_quantity'] .
            " units are available.";

        header("Location: purchase.php");
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | Calculate discount
    |--------------------------------------------------------------------------
    */
    $price = (float) $cartData['price'];
    $discountPercent = (float) $cartData['discount_percent'];

    $discountAmountPerUnit =
        $price * ($discountPercent / 100);

    $finalUnitPrice =
        $price - $discountAmountPerUnit;

    /*
    |--------------------------------------------------------------------------
    | Cart key
    |--------------------------------------------------------------------------
    | Same batch from same supplier = same cart item.
    |--------------------------------------------------------------------------
    */
    $cartKey = $supplier_id . '_' . $batch_id;

    /*
    |--------------------------------------------------------------------------
    | If item already exists, increase quantity
    |--------------------------------------------------------------------------
    */
    if (isset($_SESSION['purchase_cart'][$cartKey])) {

        $newQuantity =
            $_SESSION['purchase_cart'][$cartKey]['quantity']
            + $quantity;

        if ($newQuantity > (int) $cartData['available_quantity']) {

            $_SESSION['purchase_error'] =
                "You cannot add more than " .
                $cartData['available_quantity'] .
                " units.";

            header("Location: purchase.php");
            exit;
        }

        $_SESSION['purchase_cart'][$cartKey]['quantity'] =
            $newQuantity;

    } else {

        $_SESSION['purchase_cart'][$cartKey] = [

            'supplier_id' => (int) $cartData['supplier_id'],

            'supplier_name' =>
                $cartData['supplier_name'],

            'batch_id' =>
                (int) $cartData['batch_id'],

            'batch_number' =>
                $cartData['batch_number'],

            'medicine_id' =>
                (int) $cartData['medicine_id'],

            'brand_name' =>
                $cartData['brand_name'],

            'generic_name' =>
                $cartData['generic_name'],

            'strength' =>
                $cartData['strength'],

            'quantity' =>
                $quantity,

            'price' =>
                $price,

            'discount_percent' =>
                $discountPercent,

            'final_unit_price' =>
                $finalUnitPrice,

            'delivery_days' =>
                (int) $cartData['delivery_days']
        ];
    }

    $_SESSION['purchase_success'] =
        "Medicine added to purchase cart.";

    header("Location: purchase.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| SEARCH
|--------------------------------------------------------------------------
*/
$search = trim($_GET['search'] ?? '');

$filter = $_GET['filter'] ?? 'all';

$sort = $_GET['sort'] ?? 'price-asc';

/*
|--------------------------------------------------------------------------
| GET SELECTED MEDICINE
|--------------------------------------------------------------------------
*/
$medicine = null;
$suppliers = [];

if ($search !== '') {

    /*
    |--------------------------------------------------------------------------
    | Find medicine
    |--------------------------------------------------------------------------
    */
    $medicineStmt = $conn->prepare("
        SELECT
            m.id,
            m.brand_name,
            m.generic_name,
            m.description,
            m.strength,
            m.pack_size_per_strip,
            m.image,
            m.min_stock_level,

            c.name AS category_name,
            df.name AS dosage_form,
            mf.name AS manufacturer_name

        FROM medicines m

        INNER JOIN categories c
            ON c.id = m.category_id

        INNER JOIN dosage_forms df
            ON df.id = m.dosage_form_id

        INNER JOIN manufacturers mf
            ON mf.id = m.manufacturer_id

        WHERE m.status = 'active'
          AND (
                m.brand_name LIKE ?
                OR m.generic_name LIKE ?
                OR m.strength LIKE ?
                OR EXISTS (
                    SELECT 1
                    FROM batches bx
                    WHERE bx.medicine_id = m.id
                      AND bx.batch_number LIKE ?
                )
          )

        ORDER BY m.brand_name ASC

        LIMIT 1
    ");

    $searchTerm = "%" . $search . "%";

    $medicineStmt->bind_param(
        "ssss",
        $searchTerm,
        $searchTerm,
        $searchTerm,
        $searchTerm
    );

    $medicineStmt->execute();

    $medicineResult =
        $medicineStmt->get_result();

    $medicine =
        $medicineResult->fetch_assoc();

    /*
    |--------------------------------------------------------------------------
    | Supplier comparison
    |--------------------------------------------------------------------------
    */
    if ($medicine) {

        $medicine_id =
            (int) $medicine['id'];

        /*
        |--------------------------------------------------------------------------
        | Build sorting
        |--------------------------------------------------------------------------
        */
        switch ($sort) {

            case 'price-desc':
                $orderBy = "sm.price DESC";
                break;

            case 'expiry-desc':
                $orderBy = "b.expiry_date DESC";
                break;

            case 'rating-desc':
                /*
                | Current database does not contain supplier rating.
                | Therefore use supplier name as fallback.
                */
                $orderBy = "sc.name ASC";
                break;

            case 'delivery-asc':
                $orderBy = "sm.delivery_days ASC";
                break;

            default:
                $orderBy = "sm.price ASC";
                break;
        }

        /*
        |--------------------------------------------------------------------------
        | Filter
        |--------------------------------------------------------------------------
        */
        $filterCondition = "";

        if ($filter === 'verified') {

            /*
            | There is currently no supplier verification column
            | in supply_companies.
            |
            | For now only active suppliers are shown.
            */
            $filterCondition = "
                AND sc.status = 'active'
            ";

        } elseif ($filter === 'fast') {

            $filterCondition = "
                AND sm.delivery_days <= 2
            ";
        }

        /*
        |--------------------------------------------------------------------------
        | Get suppliers
        |--------------------------------------------------------------------------
        */
        $supplierSql = "
            SELECT
                sm.sm_id,
                sm.s_id AS supplier_id,
                sm.batch_id,
                sm.price,
                sm.available_quantity,
                sm.min_order_quantity,
                sm.delivery_days,
                sm.discount_percent,

                sc.name AS supplier_name,
                sc.logo AS supplier_logo,
                sc.status AS supplier_status,

                b.batch_number,
                b.mfg_date,
                b.expiry_date,

                DATEDIFF(
                    b.expiry_date,
                    CURDATE()
                ) AS days_until_expiry

            FROM supplier_medicine sm

            INNER JOIN supply_companies sc
                ON sc.id = sm.s_id

            INNER JOIN batches b
                ON b.id = sm.batch_id

            WHERE b.medicine_id = ?
              AND b.status = 'active'
              AND sc.status = 'active'

              $filterCondition

            ORDER BY $orderBy
        ";

        $supplierStmt =
            $conn->prepare($supplierSql);

        $supplierStmt->bind_param(
            "i",
            $medicine_id
        );

        $supplierStmt->execute();

        $supplierResult =
            $supplierStmt->get_result();

        while (
            $row =
            $supplierResult->fetch_assoc()
        ) {

            $suppliers[] = $row;
        }
    }
}

/*
|--------------------------------------------------------------------------
| GET CURRENT PHARMACY STOCK
|--------------------------------------------------------------------------
|
| Current schema does not have quantity inside pharmacies_medicine.
| Therefore this uses batches associated with the pharmacy.
|--------------------------------------------------------------------------
*/
$currentStock = 0;

if ($medicine) {

    $stockStmt = $conn->prepare("
        SELECT COALESCE(SUM(b.quantity), 0) AS total_stock

        FROM pharmacies_medicine pm

        INNER JOIN batches b
            ON b.id = pm.batch_id

        WHERE pm.p_id = ?
          AND b.medicine_id = ?
          AND b.status = 'active'
    ");

    $medicine_id =
        (int) $medicine['id'];

    $stockStmt->bind_param(
        "ii",
        $pharmacy_id,
        $medicine_id
    );

    $stockStmt->execute();

    $stockResult =
        $stockStmt->get_result();

    $stockRow =
        $stockResult->fetch_assoc();

    $currentStock =
        (int) $stockRow['total_stock'];
}

/*
|--------------------------------------------------------------------------
| CART CALCULATIONS
|--------------------------------------------------------------------------
*/
$cartItems =
    $_SESSION['purchase_cart'];

$cartQuantity = 0;
$cartTotal = 0;
$cartSuppliers = [];

foreach ($cartItems as $item) {

    $cartQuantity +=
        $item['quantity'];

    $cartTotal +=
        $item['quantity']
        * $item['final_unit_price'];

    $cartSuppliers[
        $item['supplier_id']
    ] = true;
}

$supplierCount =
    count($cartSuppliers);

/*
|--------------------------------------------------------------------------
| Success / Error messages
|--------------------------------------------------------------------------
*/
$successMessage =
    $_SESSION['purchase_success'] ?? '';

$errorMessage =
    $_SESSION['purchase_error'] ?? '';

unset($_SESSION['purchase_success']);
unset($_SESSION['purchase_error']);



$title = "Purchase";
include 'partials/header.php';
?>

<link rel="preconnect" href="https://fonts.googleapis.com">

<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<style>
    :root {
        --primary: #00b894;
        --primary-hover: #00a383;
        --secondary: #0984e3;
        --secondary-hover: #0773c5;

        --bg-main: #f8fafc;
        --bg-card: #ffffff;

        --border-color: #e2e8f0;

        --text-dark: #1e293b;
        --text-muted: #64748b;
        --text-light: #94a3b8;

        --danger: #d63031;
        --warning-dark: #d68910;

        --sidebar-width: 245px;
        --radius: 8px;

        --shadow-sm:
            0 1px 3px rgba(0, 0, 0, .05);

        --shadow-md:
            0 4px 6px -1px rgba(0, 0, 0, .07);
    }

    * {
        box-sizing: border-box;
        margin: 0;
        padding: 0;
        font-family: 'Inter', sans-serif;
    }

    body {
        background: var(--bg-main);
        color: var(--text-dark);
        min-height: 100vh;
    }

    .main-wrapper {
        margin-left: var(--sidebar-width);
    }

    .content-area {
        padding: 28px 32px;
        max-width: 1400px;
    }

    .page-header {
        margin-bottom: 24px;
    }

    .page-header h1 {
        font-size: 24px;
        font-weight: 700;
    }

    .page-header p {
        font-size: 14px;
        color: var(--text-muted);
        margin-top: 4px;
    }

    .message {
        padding: 12px 16px;
        border-radius: 8px;
        margin-bottom: 16px;
        font-size: 13px;
    }

    .message-success {
        background: #e8f8f3;
        color: #087f5b;
        border: 1px solid #b7eadb;
    }

    .message-error {
        background: #fff0f0;
        color: var(--danger);
        border: 1px solid #ffc9c9;
    }

    .search-card,
    .medicine-summary-card,
    .filter-bar,
    .supplier-card,
    .cart-summary-card,
    .empty-state {
        background: var(--bg-card);
        border: 1px solid var(--border-color);
        border-radius: var(--radius);
        box-shadow: var(--shadow-sm);
    }

    .search-card {
        padding: 20px;
        margin-bottom: 24px;
    }

    .search-form {
        display: flex;
        gap: 10px;
    }

    .search-box {
        position: relative;
        flex: 1;
    }

    .search-icon {
        position: absolute;
        left: 16px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--text-light);
    }

    .search-input {
        width: 100%;
        padding: 12px 16px 12px 46px;
        border: 1px solid var(--border-color);
        border-radius: var(--radius);
        font-size: 14px;
        outline: none;
    }

    .search-input:focus {
        border-color: var(--secondary);
        box-shadow:
            0 0 0 3px rgba(9, 132, 227, .1);
    }

    .search-btn {
        background: var(--secondary);
        color: #fff;
        border: 0;
        border-radius: var(--radius);
        padding: 0 20px;
        font-weight: 600;
        cursor: pointer;
    }

    .medicine-summary-card {
        padding: 20px;
        margin-bottom: 24px;
        display: grid;
        grid-template-columns: 90px 1fr auto;
        gap: 24px;
        align-items: center;
    }

    .medicine-img-wrapper {
        width: 90px;
        height: 90px;
        background: #f8fafc;
        border: 1px solid var(--border-color);
        border-radius: var(--radius);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--secondary);
        font-size: 32px;
        overflow: hidden;
    }

    .medicine-img-wrapper img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .medicine-header {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }

    .medicine-title {
        font-size: 18px;
        font-weight: 700;
    }

    .medicine-meta-grid {
        display: grid;
        grid-template-columns:
            repeat(4, minmax(100px, auto));
        gap: 20px;
        margin-top: 12px;
    }

    .meta-item {
        display: flex;
        flex-direction: column;
    }

    .meta-label,
    .label {
        color: var(--text-muted);
        font-size: 11px;
    }

    .meta-val {
        font-size: 13px;
        font-weight: 600;
        margin-top: 3px;
    }

    .badge-status-low {
        background: #fff3bf;
        color: var(--warning-dark);
        font-size: 11px;
        font-weight: 600;
        padding: 4px 9px;
        border-radius: 12px;
    }

    .badge-status-ok {
        background: #e8f8f3;
        color: var(--primary);
        font-size: 11px;
        font-weight: 600;
        padding: 4px 9px;
        border-radius: 12px;
    }

    .stock-visual {
        text-align: right;
        border-left: 1px solid var(--border-color);
        padding-left: 24px;
    }

    .stock-count {
        font-size: 22px;
        font-weight: 700;
    }

    .stock-low {
        color: var(--danger);
    }

    .stock-normal {
        color: var(--primary);
    }

    .stock-subtext {
        color: var(--text-muted);
        font-size: 12px;
    }

    .purchase-layout {
        display: grid;
        grid-template-columns: 1fr 300px;
        gap: 24px;
        align-items: start;
    }

    .filter-bar {
        padding: 12px 16px;
        margin-bottom: 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    .filter-options {
        display: flex;
        gap: 8px;
    }

    .filter-btn {
        background: #f1f5f9;
        border: 1px solid var(--border-color);
        padding: 7px 12px;
        border-radius: 6px;
        font-size: 12px;
        color: var(--text-dark);
        text-decoration: none;
    }

    .filter-btn.active {
        background: rgba(9, 132, 227, .1);
        color: var(--secondary);
        border-color: var(--secondary);
    }

    .sort-dropdown {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 12px;
        color: var(--text-muted);
    }

    .sort-dropdown select {
        padding: 7px 10px;
        border: 1px solid var(--border-color);
        border-radius: 6px;
        background: #fff;
    }

    .suppliers-container {
        display: flex;
        flex-direction: column;
        gap: 16px;
    }

    .supplier-card {
        padding: 18px;
        display: grid;
        grid-template-columns:
            2fr 1.4fr 1.2fr 1.3fr 100px;
        gap: 16px;
        align-items: center;
    }

    .supplier-card:hover {
        border-color: #cbd5e1;
        box-shadow: var(--shadow-md);
    }

    .supplier-info h4 {
        font-size: 15px;
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .verified-icon {
        color: var(--primary);
        font-size: 13px;
    }

    .supplier-rating {
        color: #f39c12;
        font-size: 12px;
        margin-top: 5px;
    }

    .supplier-rating span {
        color: var(--text-muted);
    }

    .batch-info,
    .price-info,
    .delivery-info {
        font-size: 13px;
    }

    .batch-number {
        font-weight: 600;
        margin-top: 3px;
    }

    .expiry-warning {
        color: var(--danger);
        font-size: 11px;
        margin-top: 3px;
    }

    .price-amount {
        font-size: 18px;
        font-weight: 700;
    }

    .discount-tag {
        color: var(--primary);
        font-size: 11px;
        font-weight: 600;
        margin-top: 2px;
    }

    .action-col {
        text-align: right;
    }

    .select-btn,
    .add-cart-btn,
    .checkout-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        border: 0;
        border-radius: var(--radius);
        color: #fff;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
    }

    .select-btn {
        background: var(--secondary);
        padding: 9px 14px;
        font-size: 12px;
    }

    .select-btn:hover {
        background: var(--secondary-hover);
    }

    .supplier-select-panel {
        grid-column: 1 / -1;
        border-top: 1px dashed var(--border-color);
        padding-top: 14px;
        display: grid;
        grid-template-columns: 1fr 1fr auto;
        gap: 16px;
        align-items: end;
    }

    .qty-group {
        display: flex;
        flex-direction: column;
        gap: 5px;
    }

    .qty-group label {
        color: var(--text-muted);
        font-size: 11px;
    }

    .qty-field {
        width: 120px;
        padding: 8px 10px;
        border: 1px solid var(--border-color);
        border-radius: 6px;
    }

    .add-cart-btn {
        background: var(--primary);
        padding: 9px 14px;
        font-size: 12px;
    }

    .cart-summary-card {
        padding: 20px;
        position: sticky;
        top: 84px;
    }

    .cart-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding-bottom: 12px;
        margin-bottom: 14px;
        border-bottom: 1px solid var(--border-color);
    }

    .cart-title {
        font-size: 16px;
        font-weight: 700;
    }

    .cart-badge {
        background: var(--secondary);
        color: #fff;
        padding: 3px 8px;
        border-radius: 10px;
        font-size: 10px;
    }

    .cart-items-list {
        display: flex;
        flex-direction: column;
        gap: 12px;
        max-height: 300px;
        overflow-y: auto;
    }

    .cart-item {
        border-bottom: 1px solid #f1f5f9;
        padding-bottom: 10px;
    }

    .cart-item-title {
        font-weight: 600;
        font-size: 13px;
    }

    .cart-item-supplier {
        color: var(--text-muted);
        font-size: 11px;
        margin-top: 3px;
    }

    .cart-item-meta {
        display: flex;
        justify-content: space-between;
        margin-top: 5px;
        font-size: 11px;
    }

    .remove-cart {
        color: var(--danger);
        text-decoration: none;
        font-size: 11px;
    }

    .cart-totals {
        border-top: 1px solid var(--border-color);
        margin-top: 14px;
        padding-top: 12px;
    }

    .total-row {
        display: flex;
        justify-content: space-between;
        font-size: 13px;
        margin-bottom: 8px;
    }

    .grand-total {
        font-size: 16px;
        font-weight: 700;
    }

    .checkout-btn {
        width: 100%;
        background: var(--primary);
        padding: 12px;
        margin-top: 8px;
    }

    .empty-state {
        padding: 60px 20px;
        text-align: center;
    }

    .empty-state-icon {
        font-size: 42px;
        color: var(--text-light);
        margin-bottom: 14px;
    }

    .empty-state h3 {
        font-size: 17px;
        margin-bottom: 7px;
    }

    .empty-state p {
        color: var(--text-muted);
        font-size: 13px;
    }

    @media (max-width: 1100px) {

        .purchase-layout {
            grid-template-columns: 1fr;
        }

        .cart-summary-card {
            position: static;
        }

        .supplier-card {
            grid-template-columns:
                1.5fr 1fr 1fr 1fr;
        }

        .action-col {
            grid-column: 1 / -1;
            text-align: left;
        }
    }
</style>


<div class="main-wrapper">

    <!-- CONTENT -->

    <main class="content-area">

        <div class="page-header">

            <h1>Purchase Medicine</h1>

            <p>
                Search medicines and compare available suppliers before placing an order.
            </p>

        </div>


        <?php if ($successMessage): ?>

            <div class="message message-success">
                <i class="fa-solid fa-circle-check"></i>
                <?= htmlspecialchars($successMessage) ?>
            </div>

        <?php endif; ?>


        <?php if ($errorMessage): ?>

            <div class="message message-error">
                <i class="fa-solid fa-circle-exclamation"></i>
                <?= htmlspecialchars($errorMessage) ?>
            </div>

        <?php endif; ?>


        <!-- SEARCH -->

        <div class="search-card">

            <form method="GET" action="purchase.php" class="search-form">

                <div class="search-box">

                    <i class="fa-solid fa-magnifying-glass search-icon"></i>

                    <input type="text" name="search" class="search-input"
                        placeholder="Search medicine by brand name, generic name, strength or batch number..."
                        value="<?= htmlspecialchars($search) ?>">

                </div>

                <button type="submit" class="search-btn">
                    Search
                </button>

            </form>

        </div>


        <?php if ($search === ''): ?>

            <div class="empty-state">

                <div class="empty-state-icon">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </div>

                <h3>
                    Search for a medicine
                </h3>

                <p>
                    Search by medicine name, generic name, strength or batch number to compare suppliers.
                </p>

            </div>


        <?php elseif (!$medicine): ?>

            <div class="empty-state">

                <div class="empty-state-icon">
                    <i class="fa-solid fa-box-open"></i>
                </div>

                <h3>
                    Medicine not found
                </h3>

                <p>
                    No active medicine matches your search.
                </p>

            </div>


        <?php else: ?>


            <!-- MEDICINE SUMMARY -->

            <div class="medicine-summary-card">

                <div class="medicine-img-wrapper">

                    <?php if (!empty($medicine['image'])): ?>

                        <img src="<?= htmlspecialchars($medicine['image']) ?>"
                            alt="<?= htmlspecialchars($medicine['brand_name']) ?>">

                    <?php else: ?>

                        <i class="fa-solid fa-pills"></i>

                    <?php endif; ?>

                </div>


                <div>

                    <div class="medicine-header">

                        <span class="medicine-title">

                            <?= htmlspecialchars(
                                $medicine['brand_name']
                            ) ?>

                            <?php if (!empty($medicine['strength'])): ?>

                                <?= htmlspecialchars(
                                    $medicine['strength']
                                ) ?>

                            <?php endif; ?>

                        </span>


                        <?php if (
                            $currentStock <
                            (int) $medicine['min_stock_level']
                        ): ?>

                            <span class="badge-status-low">
                                <i class="fa-solid fa-triangle-exclamation"></i>
                                Low Stock
                            </span>

                        <?php else: ?>

                            <span class="badge-status-ok">
                                <i class="fa-solid fa-circle-check"></i>
                                Stock Available
                            </span>

                        <?php endif; ?>

                    </div>


                    <div class="medicine-meta-grid">

                        <div class="meta-item">

                            <span class="meta-label">
                                Generic Name
                            </span>

                            <span class="meta-val">
                                <?= htmlspecialchars(
                                    $medicine['generic_name']
                                ) ?>
                            </span>

                        </div>


                        <div class="meta-item">

                            <span class="meta-label">
                                Dosage Form
                            </span>

                            <span class="meta-val">
                                <?= htmlspecialchars(
                                    $medicine['dosage_form']
                                ) ?>
                            </span>

                        </div>


                        <div class="meta-item">

                            <span class="meta-label">
                                Manufacturer
                            </span>

                            <span class="meta-val">
                                <?= htmlspecialchars(
                                    $medicine['manufacturer_name']
                                ) ?>
                            </span>

                        </div>


                        <div class="meta-item">

                            <span class="meta-label">
                                Minimum Stock
                            </span>

                            <span class="meta-val">
                                <?= (int) $medicine['min_stock_level'] ?>
                            </span>

                        </div>

                    </div>

                </div>


                <div class="stock-visual">

                    <div class="stock-subtext">
                        Current Stock
                    </div>

                    <div class="
                        stock-count
                        <?= $currentStock < $medicine['min_stock_level']
                            ? 'stock-low'
                            : 'stock-normal'
                            ?>
                    ">

                        <?= $currentStock ?>

                    </div>

                    <?php if (
                        $currentStock <
                        (int) $medicine['min_stock_level']
                    ): ?>

                        <div class="stock-subtext" style="color:var(--danger);">

                            Below minimum by
                            <?= (
                                (int) $medicine['min_stock_level']
                                - $currentStock
                            ) ?>

                        </div>

                    <?php endif; ?>

                </div>

            </div>


            <!-- PURCHASE LAYOUT -->

            <div class="purchase-layout">


                <!-- SUPPLIERS -->

                <div>

                    <div class="filter-bar">

                        <div class="filter-options">

                            <a href="?search=<?= urlencode($search) ?>&sort=<?= urlencode($sort) ?>&filter=all"
                                class="filter-btn <?= $filter === 'all' ? 'active' : '' ?>">
                                All Suppliers
                            </a>


                            <a href="?search=<?= urlencode($search) ?>&sort=<?= urlencode($sort) ?>&filter=verified"
                                class="filter-btn <?= $filter === 'verified' ? 'active' : '' ?>">
                                <i class="fa-solid fa-circle-check"></i>
                                Verified
                            </a>


                            <a href="?search=<?= urlencode($search) ?>&sort=<?= urlencode($sort) ?>&filter=fast"
                                class="filter-btn <?= $filter === 'fast' ? 'active' : '' ?>">
                                <i class="fa-solid fa-bolt"></i>
                                Fast Delivery
                            </a>

                        </div>


                        <form method="GET">

                            <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">

                            <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">

                            <div class="sort-dropdown">

                                <label>
                                    Sort:
                                </label>

                                <select name="sort" onchange="this.form.submit()">

                                    <option value="price-asc" <?= $sort === 'price-asc' ? 'selected' : '' ?>>
                                        Price: Low to High
                                    </option>

                                    <option value="price-desc" <?= $sort === 'price-desc' ? 'selected' : '' ?>>
                                        Price: High to Low
                                    </option>

                                    <option value="expiry-desc" <?= $sort === 'expiry-desc' ? 'selected' : '' ?>>
                                        Expiry: Longest
                                    </option>

                                    <option value="delivery-asc" <?= $sort === 'delivery-asc' ? 'selected' : '' ?>>
                                        Delivery Time
                                    </option>

                                </select>

                            </div>

                        </form>

                    </div>


                    <?php if (empty($suppliers)): ?>

                        <div class="empty-state">

                            <div class="empty-state-icon">
                                <i class="fa-solid fa-truck"></i>
                            </div>

                            <h3>
                                No suppliers available
                            </h3>

                            <p>
                                No active supplier currently provides this medicine.
                            </p>

                        </div>

                    <?php else: ?>


                        <div class="suppliers-container">

                            <?php foreach ($suppliers as $supplier): ?>

                                <?php

                                $daysToExpiry =
                                    (int) $supplier['days_until_expiry'];

                                $isExpiringSoon =
                                    $daysToExpiry <= 365;

                                $discount =
                                    (float) $supplier['discount_percent'];

                                $finalPrice =
                                    (float) $supplier['price']
                                    -
                                    (
                                        (float) $supplier['price']
                                        * $discount
                                        / 100
                                    );

                                ?>

                                <div class="supplier-card">


                                    <!-- SUPPLIER -->

                                    <div class="supplier-info">

                                        <h4>

                                            <?= htmlspecialchars(
                                                $supplier['supplier_name']
                                            ) ?>

                                            <i class="fa-solid fa-circle-check verified-icon" title="Active Supplier"></i>

                                        </h4>

                                        <div class="supplier-rating">

                                            <i class="fa-solid fa-circle-check"></i>

                                            Active Supplier

                                        </div>

                                    </div>


                                    <!-- BATCH -->

                                    <div class="batch-info">

                                        <div class="label">
                                            Batch & Expiry
                                        </div>

                                        <div class="batch-number">

                                            <?= htmlspecialchars(
                                                $supplier['batch_number']
                                            ) ?>

                                        </div>

                                        <div>

                                            Exp:
                                            <?= date(
                                                'M Y',
                                                strtotime(
                                                    $supplier['expiry_date']
                                                )
                                            ) ?>

                                        </div>

                                        <?php if ($isExpiringSoon): ?>

                                            <div class="expiry-warning">

                                                <i class="fa-solid fa-clock"></i>

                                                Expiring within 12 months

                                            </div>

                                        <?php endif; ?>

                                    </div>


                                    <!-- PRICE -->

                                    <div class="price-info">

                                        <div class="label">
                                            Price per Unit
                                        </div>

                                        <div class="price-amount">

                                            Rs.
                                            <?= number_format(
                                                $finalPrice,
                                                2
                                            ) ?>

                                        </div>

                                        <?php if ($discount > 0): ?>

                                            <div class="discount-tag">

                                                <?= number_format(
                                                    $discount,
                                                    2
                                                ) ?>%
                                                discount

                                            </div>

                                        <?php endif; ?>

                                        <div class="label">

                                            Min Order:
                                            <?= (int) $supplier['min_order_quantity'] ?>

                                        </div>

                                    </div>


                                    <!-- DELIVERY -->

                                    <div class="delivery-info">

                                        <div style="font-weight:600;">

                                            <i class="fa-regular fa-clock"></i>

                                            <?= (int) $supplier['delivery_days'] ?>

                                            day(s)

                                        </div>

                                        <div class="label">

                                            Available:
                                            <strong>
                                                <?= number_format(
                                                    $supplier['available_quantity']
                                                ) ?>
                                            </strong>

                                        </div>

                                    </div>


                                    <!-- SELECT / ADD -->

                                    <div class="action-col">

                                        <form method="POST" action="purchase.php?search=<?= urlencode($search) ?>">

                                            <input type="hidden" name="supplier_id" value="<?= (int) $supplier['supplier_id'] ?>">

                                            <input type="hidden" name="batch_id" value="<?= (int) $supplier['batch_id'] ?>">

                                            <div style="
                                                    display:flex;
                                                    flex-direction:column;
                                                    gap:7px;
                                                    align-items:flex-end;
                                                ">

                                                <input type="number" name="quantity" class="qty-field" value="<?= max(
                                                    1,
                                                    (int) $supplier['min_order_quantity']
                                                ) ?>" min="<?= (int) $supplier['min_order_quantity'] ?>"
                                                    max="<?= (int) $supplier['available_quantity'] ?>" required>

                                                <button type="submit" name="add_to_cart" class="add-cart-btn">

                                                    <i class="fa-solid fa-cart-plus"></i>

                                                    Add to Cart

                                                </button>

                                            </div>

                                        </form>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                </div>


                <!-- CART -->

                <aside class="cart-summary-card">

                    <div class="cart-header">

                        <div class="cart-title">

                            <i class="fa-solid fa-cart-shopping"></i>

                            Purchase Cart

                        </div>

                        <span class="cart-badge">

                            <?= $supplierCount ?>
                            Supplier<?= $supplierCount != 1 ? 's' : '' ?>

                        </span>

                    </div>


                    <?php if (empty($cartItems)): ?>

                        <div style="
                                text-align:center;
                                padding:25px 5px;
                                color:var(--text-muted);
                            ">

                            <i class="fa-solid fa-cart-shopping" style="
                                    font-size:30px;
                                    margin-bottom:10px;
                                "></i>

                            <p style="font-size:12px;">
                                Your purchase cart is empty.
                            </p>

                        </div>

                    <?php else: ?>

                        <div class="cart-items-list">

                            <?php foreach (
                                $cartItems as $key => $item
                            ): ?>

                                <?php

                                $itemTotal =
                                    $item['quantity']
                                    * $item['final_unit_price'];

                                ?>

                                <div class="cart-item">

                                    <div class="cart-item-title">

                                        <?= htmlspecialchars(
                                            $item['brand_name']
                                        ) ?>

                                    </div>

                                    <div class="cart-item-supplier">

                                        <?= htmlspecialchars(
                                            $item['supplier_name']
                                        ) ?>

                                        ·

                                        Batch
                                        <?= htmlspecialchars(
                                            $item['batch_number']
                                        ) ?>

                                    </div>

                                    <div class="cart-item-meta">

                                        <span>

                                            <?= (int) $item['quantity'] ?>

                                            ×

                                            Rs.
                                            <?= number_format(
                                                $item['final_unit_price'],
                                                2
                                            ) ?>

                                        </span>

                                        <strong>

                                            Rs.
                                            <?= number_format(
                                                $itemTotal,
                                                2
                                            ) ?>

                                        </strong>

                                    </div>

                                    <div style="margin-top:5px;">

                                        <a href="?search=<?= urlencode($search) ?>&remove_cart=<?= urlencode($key) ?>"
                                            class="remove-cart">

                                            Remove

                                        </a>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>


                        <div class="cart-totals">

                            <div class="total-row">

                                <span>
                                    Total Quantity
                                </span>

                                <strong>
                                    <?= $cartQuantity ?>
                                </strong>

                            </div>


                            <div class="total-row">

                                <span>
                                    Suppliers
                                </span>

                                <strong>
                                    <?= $supplierCount ?>
                                </strong>

                            </div>


                            <div class="total-row grand-total">

                                <span>
                                    Estimated Total
                                </span>

                                <strong>
                                    Rs.
                                    <?= number_format(
                                        $cartTotal,
                                        2
                                    ) ?>
                                </strong>

                            </div>

                        </div>


                        <a href="checkout.php" class="checkout-btn">

                            <i class="fa-solid fa-arrow-right"></i>

                            Continue to Checkout

                        </a>

                    <?php endif; ?>

                </aside>

            </div>

        <?php endif; ?>

    </main>

</div>