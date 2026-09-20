<?php

$title = "Purchase";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../../config/conn.php";

/* ---------------------------------------------------------
   LOGIN CHECK
--------------------------------------------------------- */
if (!isset($_SESSION['user_id'])) {
    header("Location: ../../login.php");
    exit;
}

$user_id = (int) $_SESSION['user_id'];

/* ---------------------------------------------------------
   GET LOGGED-IN USER + ROLE
--------------------------------------------------------- */
$userStmt = $conn->prepare("
    SELECT
        u.id,
        u.name,
        u.email,
        u.role_id,
        r.role_name
    FROM users u
    INNER JOIN roles r
        ON r.id = u.role_id
    WHERE u.id = ?
      AND u.status = 'active'
    LIMIT 1
");

if (!$userStmt) {
    die("User query preparation failed: " . $conn->error);
}

$userStmt->bind_param("i", $user_id);
$userStmt->execute();

$userResult = $userStmt->get_result();
$user = $userResult->fetch_assoc();

$userStmt->close();

if (!$user) {
    session_destroy();
    header("Location: ../../login.php");
    exit;
}

$userRole = strtolower(trim($user['role_name']));

/*
|--------------------------------------------------------------------------
| PURCHASE PAGE IS FOR PHARMACISTS
|--------------------------------------------------------------------------
*/
if ($userRole !== 'pharmacist') {
    die("Access denied. Only pharmacists can access the purchase page.");
}

/* ---------------------------------------------------------
   GET PHARMACY OF LOGGED-IN USER
--------------------------------------------------------- */
$pharmacyStmt = $conn->prepare("
    SELECT
        id,
        name,
        status
    FROM pharmacies
    WHERE user_id = ?
      AND status = 'active'
    LIMIT 1
");

if (!$pharmacyStmt) {
    die("Pharmacy query preparation failed: " . $conn->error);
}

$pharmacyStmt->bind_param("i", $user_id);
$pharmacyStmt->execute();

$pharmacyResult = $pharmacyStmt->get_result();
$pharmacy = $pharmacyResult->fetch_assoc();

$pharmacyStmt->close();

if (!$pharmacy) {
    die("No active pharmacy is associated with this account.");
}

$pharmacy_id = (int) $pharmacy['id'];

/* ---------------------------------------------------------
   SEARCH
--------------------------------------------------------- */
$search = isset($_GET['search'])
    ? trim($_GET['search'])
    : '';

/* ---------------------------------------------------------
   SORT
--------------------------------------------------------- */
$sort = isset($_GET['sort'])
    ? $_GET['sort']
    : 'price-asc';

switch ($sort) {

    case 'price-desc':
        $orderBy = "b.cost_price DESC";
        break;

    case 'expiry-asc':
        $orderBy = "b.expiry_date ASC";
        break;

    case 'expiry-desc':
        $orderBy = "b.expiry_date DESC";
        break;

    case 'price-asc':
    default:
        $orderBy = "b.cost_price ASC";
        break;
}

/* ---------------------------------------------------------
   MEDICINE SEARCH RESULT
--------------------------------------------------------- */
$medicine = null;
$suppliers = [];
$currentStock = 0;

if ($search !== '') {

    /*
    |--------------------------------------------------------------------------
    | FIND MEDICINE
    |--------------------------------------------------------------------------
    */
    $medicineStmt = $conn->prepare("
        SELECT
            m.id,
            m.generic_name,
            m.brand_name,
            m.strength,
            m.pack_size_per_strip,
            c.name AS category_name,
            df.name AS dosage_form_name
        FROM medicines m
        LEFT JOIN categories c
            ON c.id = m.category_id
        LEFT JOIN dosage_forms df
            ON df.id = m.dosage_form_id
        WHERE
            m.brand_name LIKE ?
            OR m.generic_name LIKE ?
            OR m.strength LIKE ?
        ORDER BY m.id DESC
        LIMIT 1
    ");

    if (!$medicineStmt) {
        die("Medicine query preparation failed: " . $conn->error);
    }

    $searchTerm = "%" . $search . "%";

    $medicineStmt->bind_param(
        "sss",
        $searchTerm,
        $searchTerm,
        $searchTerm
    );

    $medicineStmt->execute();

    $medicineResult = $medicineStmt->get_result();
    $medicine = $medicineResult->fetch_assoc();

    $medicineStmt->close();

    /* ---------------------------------------------------------
       GET SUPPLIERS FOR MEDICINE
    --------------------------------------------------------- */
    if ($medicine) {

        $medicine_id = (int) $medicine['id'];

        $supplierStmt = $conn->prepare("
            SELECT
                sm.sm_id,
                sm.s_id AS supplier_id,
                sm.batch_id,

                sc.name AS supplier_name,
                sc.logo AS supplier_logo,
                sc.status AS supplier_status,

                b.batch_number,
                b.mfg_date,
                b.expiry_date,
                b.cost_price,
                b.selling_price,
                b.quantity,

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

            ORDER BY $orderBy
        ");

        if (!$supplierStmt) {
            die("Supplier query preparation failed: " . $conn->error);
        }

        $supplierStmt->bind_param(
            "i",
            $medicine_id
        );

        $supplierStmt->execute();

        $supplierResult = $supplierStmt->get_result();

        while ($row = $supplierResult->fetch_assoc()) {
            $suppliers[] = $row;
        }

        $supplierStmt->close();

        /* ---------------------------------------------------------
           GET CURRENT PHARMACY STOCK
        --------------------------------------------------------- */
        $stockStmt = $conn->prepare("
            SELECT
                COALESCE(SUM(b.quantity), 0) AS total_quantity
            FROM pharmacies_medicine pm

            INNER JOIN batches b
                ON b.id = pm.batch_id

            WHERE pm.p_id = ?
              AND b.medicine_id = ?
              AND b.status = 'active'
        ");

        if (!$stockStmt) {
            die("Stock query preparation failed: " . $conn->error);
        }

        $stockStmt->bind_param(
            "ii",
            $pharmacy_id,
            $medicine_id
        );

        $stockStmt->execute();

        $stockResult = $stockStmt->get_result();
        $stockData = $stockResult->fetch_assoc();

        $currentStock = (int) ($stockData['total_quantity'] ?? 0);

        $stockStmt->close();
    }
}

/* ---------------------------------------------------------
   HEADER
--------------------------------------------------------- */
include __DIR__ . "/partials/header.php";

?>

<style>
    .purchase-page {
        padding: 25px;
        margin-left: 245px;
        background: #f8fafc;
        min-height: calc(100vh - 70px);
    }

    .page-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 20px;
        margin-bottom: 25px;
    }

    .page-title h1 {
        margin: 0;
        font-size: 26px;
        color: #1e293b;
    }

    .page-title p {
        margin: 6px 0 0;
        color: #64748b;
        font-size: 14px;
    }

    .cart-button {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 11px 18px;
        background: #0984e3;
        color: white;
        text-decoration: none;
        border-radius: 8px;
        font-size: 14px;
        font-weight: 600;
        transition: 0.2s;
    }

    .cart-button:hover {
        background: #0876c9;
    }

    .search-box {
        background: white;
        padding: 20px;
        border-radius: 12px;
        border: 1px solid #e2e8f0;
        margin-bottom: 20px;
    }

    .search-form {
        display: flex;
        gap: 10px;
    }

    .search-input {
        flex: 1;
        height: 45px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        padding: 0 14px;
        font-size: 14px;
        outline: none;
    }

    .search-input:focus {
        border-color: #0984e3;
        box-shadow: 0 0 0 3px rgba(9, 132, 227, 0.08);
    }

    .search-btn {
        height: 45px;
        padding: 0 22px;
        border: none;
        border-radius: 8px;
        background: #0984e3;
        color: white;
        font-weight: 600;
        cursor: pointer;
    }

    .search-btn:hover {
        background: #0876c9;
    }

    .medicine-summary {
        background: white;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 20px;
        margin-bottom: 20px;
    }

    .medicine-summary-top {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 20px;
    }

    .medicine-name {
        margin: 0;
        font-size: 20px;
        color: #1e293b;
    }

    .medicine-generic {
        color: #64748b;
        margin-top: 5px;
        font-size: 14px;
    }

    .medicine-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 12px;
    }

    .meta-badge {
        background: #f1f5f9;
        color: #475569;
        padding: 5px 9px;
        border-radius: 6px;
        font-size: 12px;
    }

    .stock-box {
        min-width: 150px;
        text-align: center;
        background: #f0fdf4;
        border: 1px solid #bbf7d0;
        border-radius: 10px;
        padding: 12px 18px;
    }

    .stock-label {
        font-size: 12px;
        color: #64748b;
    }

    .stock-value {
        font-size: 22px;
        font-weight: 700;
        color: #16a34a;
        margin-top: 3px;
    }

    .supplier-section {
        background: white;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        overflow: hidden;
    }

    .supplier-section-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 18px 20px;
        border-bottom: 1px solid #e2e8f0;
        gap: 15px;
    }

    .supplier-section-header h2 {
        margin: 0;
        font-size: 18px;
        color: #1e293b;
    }

    .sort-select {
        height: 38px;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        padding: 0 10px;
        color: #475569;
        background: white;
    }

    .supplier-list {
        padding: 15px;
    }

    .supplier-card {
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 18px;
        margin-bottom: 12px;
        transition: 0.2s;
    }

    .supplier-card:last-child {
        margin-bottom: 0;
    }

    .supplier-card:hover {
        border-color: #bae6fd;
        box-shadow: 0 4px 12px rgba(15, 23, 42, 0.05);
    }

    .supplier-grid {
        display: grid;
        grid-template-columns: 1.5fr 1.3fr 1fr 1fr 170px;
        gap: 20px;
        align-items: center;
    }

    .supplier-name {
        font-weight: 700;
        color: #1e293b;
        margin-bottom: 5px;
    }

    .supplier-status {
        display: inline-block;
        font-size: 11px;
        padding: 3px 7px;
        border-radius: 5px;
        background: #dcfce7;
        color: #15803d;
    }

    .info-label {
        font-size: 11px;
        color: #94a3b8;
        margin-bottom: 4px;
        text-transform: uppercase;
        letter-spacing: 0.3px;
    }

    .info-value {
        font-size: 14px;
        color: #334155;
        font-weight: 600;
    }

    .expiry-warning {
        color: #d97706;
    }

    .expiry-danger {
        color: #dc2626;
    }

    .price {
        font-size: 17px;
        font-weight: 700;
        color: #00a884;
    }

    .available {
        font-weight: 600;
        color: #334155;
    }

    .quantity-form {
        display: flex;
        gap: 7px;
    }

    .quantity-input {
        width: 70px;
        height: 38px;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        padding: 0 8px;
        text-align: center;
        outline: none;
    }

    .quantity-input:focus {
        border-color: #0984e3;
    }

    .add-cart-btn {
        height: 38px;
        padding: 0 12px;
        border: none;
        border-radius: 7px;
        background: #00b894;
        color: white;
        font-weight: 600;
        cursor: pointer;
        white-space: nowrap;
    }

    .add-cart-btn:hover {
        background: #00a383;
    }

    .empty-state {
        text-align: center;
        padding: 50px 20px;
        color: #64748b;
    }

    .empty-state i {
        font-size: 35px;
        margin-bottom: 12px;
        color: #94a3b8;
    }

    .empty-state h3 {
        margin: 0 0 6px;
        color: #475569;
    }

    .empty-state p {
        margin: 0;
        font-size: 14px;
    }

    @media (max-width: 1100px) {
        .supplier-grid {
            grid-template-columns: repeat(2, 1fr);
        }

        .quantity-form {
            width: fit-content;
        }
    }

    @media (max-width: 700px) {
        .purchase-page {
            padding: 15px;
        }

        .page-header {
            flex-direction: column;
            align-items: flex-start;
        }

        .search-form {
            flex-direction: column;
        }

        .medicine-summary-top {
            flex-direction: column;
        }

        .stock-box {
            width: 100%;
        }

        .supplier-grid {
            grid-template-columns: 1fr;
        }

        .supplier-section-header {
            flex-direction: column;
            align-items: flex-start;
        }
    }
</style>

<div class="purchase-page">

    <!-- PAGE HEADER -->
    <div class="page-header">

        <div class="page-title">
            <h1>Purchase Medicine</h1>
            <p>Search medicines and compare available suppliers.</p>
        </div>

        <a href="purchase_cart.php" class="cart-button">
            <i class="fa-solid fa-cart-shopping"></i>
            Purchase Cart
        </a>

    </div>

    <!-- SEARCH -->
    <div class="search-box">

        <form method="GET" class="search-form">

            <input
                type="text"
                name="search"
                class="search-input"
                placeholder="Search medicine by brand name, generic name or strength..."
                value="<?= htmlspecialchars($search) ?>"
                required
            >

            <input
                type="hidden"
                name="sort"
                value="<?= htmlspecialchars($sort) ?>"
            >

            <button type="submit" class="search-btn">
                <i class="fa-solid fa-magnifying-glass"></i>
                Search
            </button>

        </form>

    </div>

    <?php if ($search === ''): ?>

        <div class="supplier-section">

            <div class="empty-state">

                <i class="fa-solid fa-pills"></i>

                <h3>Search for a medicine</h3>

                <p>
                    Enter a medicine name, generic name or strength
                    to compare suppliers.
                </p>

            </div>

        </div>

    <?php elseif (!$medicine): ?>

        <div class="supplier-section">

            <div class="empty-state">

                <i class="fa-solid fa-magnifying-glass"></i>

                <h3>No medicine found</h3>

                <p>
                    No medicine matched
                    "<strong><?= htmlspecialchars($search) ?></strong>".
                </p>

            </div>

        </div>

    <?php else: ?>

        <!-- MEDICINE SUMMARY -->
        <div class="medicine-summary">

            <div class="medicine-summary-top">

                <div>

                    <h2 class="medicine-name">

                        <?= htmlspecialchars(
                            $medicine['brand_name'] ?: $medicine['generic_name']
                        ) ?>

                    </h2>

                    <?php if (!empty($medicine['generic_name'])): ?>

                        <div class="medicine-generic">
                            Generic:
                            <?= htmlspecialchars($medicine['generic_name']) ?>
                        </div>

                    <?php endif; ?>

                    <div class="medicine-meta">

                        <?php if (!empty($medicine['strength'])): ?>

                            <span class="meta-badge">
                                <?= htmlspecialchars($medicine['strength']) ?>
                            </span>

                        <?php endif; ?>

                        <?php if (!empty($medicine['category_name'])): ?>

                            <span class="meta-badge">
                                <?= htmlspecialchars($medicine['category_name']) ?>
                            </span>

                        <?php endif; ?>

                        <?php if (!empty($medicine['dosage_form_name'])): ?>

                            <span class="meta-badge">
                                <?= htmlspecialchars($medicine['dosage_form_name']) ?>
                            </span>

                        <?php endif; ?>

                    </div>

                </div>

                <div class="stock-box">

                    <div class="stock-label">
                        Current Pharmacy Stock
                    </div>

                    <div class="stock-value">
                        <?= number_format($currentStock) ?>
                    </div>

                </div>

            </div>

        </div>

        <!-- SUPPLIERS -->
        <div class="supplier-section">

            <div class="supplier-section-header">

                <h2>
                    Available Suppliers
                    <span style="font-size:13px;color:#94a3b8;">
                        (<?= count($suppliers) ?>)
                    </span>
                </h2>

                <form method="GET">

                    <input
                        type="hidden"
                        name="search"
                        value="<?= htmlspecialchars($search) ?>"
                    >

                    <select
                        name="sort"
                        class="sort-select"
                        onchange="this.form.submit()"
                    >

                        <option
                            value="price-asc"
                            <?= $sort === 'price-asc' ? 'selected' : '' ?>
                        >
                            Price: Low to High
                        </option>

                        <option
                            value="price-desc"
                            <?= $sort === 'price-desc' ? 'selected' : '' ?>
                        >
                            Price: High to Low
                        </option>

                        <option
                            value="expiry-asc"
                            <?= $sort === 'expiry-asc' ? 'selected' : '' ?>
                        >
                            Expiry: Soonest
                        </option>

                        <option
                            value="expiry-desc"
                            <?= $sort === 'expiry-desc' ? 'selected' : '' ?>
                        >
                            Expiry: Latest
                        </option>

                    </select>

                </form>

            </div>

            <div class="supplier-list">

                <?php if (empty($suppliers)): ?>

                    <div class="empty-state">

                        <i class="fa-solid fa-building-circle-xmark"></i>

                        <h3>No suppliers found</h3>

                        <p>
                            There are currently no suppliers offering this
                            medicine.
                        </p>

                    </div>

                <?php else: ?>

                    <?php foreach ($suppliers as $supplier): ?>

                        <?php

                        $daysToExpiry = (int) $supplier['days_until_expiry'];

                        $expiryClass = '';

                        if ($daysToExpiry < 0) {
                            $expiryClass = 'expiry-danger';
                        } elseif ($daysToExpiry <= 180) {
                            $expiryClass = 'expiry-warning';
                        }

                        ?>

                        <div class="supplier-card">

                            <div class="supplier-grid">

                                <!-- SUPPLIER -->
                                <div>

                                    <div class="info-label">
                                        Supplier
                                    </div>

                                    <div class="supplier-name">
                                        <?= htmlspecialchars(
                                            $supplier['supplier_name']
                                        ) ?>
                                    </div>

                                    <span class="supplier-status">
                                        Available
                                    </span>

                                </div>

                                <!-- BATCH -->
                                <div>

                                    <div class="info-label">
                                        Batch / Expiry
                                    </div>

                                    <div class="info-value">
                                        <?= htmlspecialchars(
                                            $supplier['batch_number']
                                        ) ?>
                                    </div>

                                    <div
                                        class="<?= $expiryClass ?>"
                                        style="font-size:12px;margin-top:4px;"
                                    >
                                        Exp:
                                        <?= htmlspecialchars(
                                            date(
                                                'd M Y',
                                                strtotime(
                                                    $supplier['expiry_date']
                                                )
                                            )
                                        ) ?>
                                    </div>

                                </div>

                                <!-- PRICE -->
                                <div>

                                    <div class="info-label">
                                        Purchase Price
                                    </div>

                                    <div class="price">
                                        NPR
                                        <?= number_format(
                                            (float) $supplier['cost_price'],
                                            2
                                        ) ?>
                                    </div>

                                </div>

                                <!-- AVAILABLE -->
                                <div>

                                    <div class="info-label">
                                        Available
                                    </div>

                                    <div class="available">
                                        <?= number_format(
                                            (int) $supplier['quantity']
                                        ) ?>
                                    </div>

                                </div>

                                <!-- ADD TO CART -->
                                <div>

                                    <?php if ((int) $supplier['quantity'] > 0): ?>

                                        <form
                                            method="POST"
                                            action="purchase_cart.php"
                                            class="quantity-form"
                                        >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="add"
                                            >

                                            <input
                                                type="hidden"
                                                name="supplier_id"
                                                value="<?= (int) $supplier['supplier_id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="batch_id"
                                                value="<?= (int) $supplier['batch_id'] ?>"
                                            >

                                            <input
                                                type="number"
                                                name="quantity"
                                                class="quantity-input"
                                                value="1"
                                                min="1"
                                                max="<?= (int) $supplier['quantity'] ?>"
                                                required
                                            >

                                            <button
                                                type="submit"
                                                class="add-cart-btn"
                                            >
                                                <i class="fa-solid fa-cart-plus"></i>
                                                Add
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <span
                                            style="
                                                color:#dc2626;
                                                font-size:13px;
                                                font-weight:600;
                                            "
                                        >
                                            Out of stock
                                        </span>

                                    <?php endif; ?>

                                </div>

                            </div>

                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

        </div>

    <?php endif; ?>

</div>

<?php
include __DIR__ . "/partials/footer.php";
?>