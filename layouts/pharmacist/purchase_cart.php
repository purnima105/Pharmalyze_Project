<?php

$title = "Purchase Cart";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../../config/conn.php";

/* =========================================================
   LOGIN CHECK
========================================================= */

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../login.php");
    exit;
}

$user_id = (int) $_SESSION['user_id'];


/* =========================================================
   GET USER + ROLE
========================================================= */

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

if ($userRole !== 'pharmacist') {
    die("Access denied. Only pharmacists can access the purchase cart.");
}


/* =========================================================
   GET PHARMACY
   orders.p_id references pharmacies.id
========================================================= */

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


/* =========================================================
   HELPER FUNCTION
   GET CURRENT IN-CART ORDER
========================================================= */

function getCartOrderId(mysqli $conn, int $pharmacy_id): int
{
    $stmt = $conn->prepare("
        SELECT id
        FROM orders
        WHERE p_id = ?
          AND status = 'in_cart'
        ORDER BY id DESC
        LIMIT 1
    ");

    if (!$stmt) {
        die("Cart order query preparation failed: " . $conn->error);
    }

    $stmt->bind_param("i", $pharmacy_id);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result->fetch_assoc();

    $stmt->close();

    return $row ? (int) $row['id'] : 0;
}


/* =========================================================
   REMOVE ITEM
========================================================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['action']) &&
    $_POST['action'] === 'remove'
) {

    $item_id = isset($_POST['item_id'])
        ? (int) $_POST['item_id']
        : 0;

    if ($item_id > 0) {

        /*
         * Make sure this item belongs to the current
         * pharmacy's in-cart order.
         */
        $deleteStmt = $conn->prepare("
            DELETE oi
            FROM orders_items oi

            INNER JOIN supplier_orders so
                ON so.id = oi.supplier_order_id

            INNER JOIN orders o
                ON o.id = so.order_id

            WHERE oi.id = ?
              AND o.p_id = ?
              AND o.status = 'in_cart'
              AND so.status = 'in_cart'
        ");

        if (!$deleteStmt) {
            die("Remove item query preparation failed: " . $conn->error);
        }

        $deleteStmt->bind_param(
            "ii",
            $item_id,
            $pharmacy_id
        );

        $deleteStmt->execute();
        $deleteStmt->close();


        /*
         * Remove empty supplier_orders.
         */
        $cleanupSupplierStmt = $conn->prepare("
            DELETE so
            FROM supplier_orders so

            INNER JOIN orders o
                ON o.id = so.order_id

            LEFT JOIN orders_items oi
                ON oi.supplier_order_id = so.id

            WHERE o.p_id = ?
              AND o.status = 'in_cart'
              AND so.status = 'in_cart'
              AND oi.id IS NULL
        ");

        if (!$cleanupSupplierStmt) {
            die(
                "Supplier cart cleanup preparation failed: "
                . $conn->error
            );
        }

        $cleanupSupplierStmt->bind_param(
            "i",
            $pharmacy_id
        );

        $cleanupSupplierStmt->execute();
        $cleanupSupplierStmt->close();


        /*
         * If the order has no supplier orders/items left,
         * remove the empty in-cart order.
         */
        $cleanupOrderStmt = $conn->prepare("
            DELETE o
            FROM orders o

            LEFT JOIN supplier_orders so
                ON so.order_id = o.id

            WHERE o.p_id = ?
              AND o.status = 'in_cart'
              AND so.id IS NULL
        ");

        if (!$cleanupOrderStmt) {
            die(
                "Order cart cleanup preparation failed: "
                . $conn->error
            );
        }

        $cleanupOrderStmt->bind_param(
            "i",
            $pharmacy_id
        );

        $cleanupOrderStmt->execute();
        $cleanupOrderStmt->close();
    }

    header("Location: purchase_cart.php");
    exit;
}


/* =========================================================
   CLEAR CART
========================================================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['action']) &&
    $_POST['action'] === 'clear'
) {

    /*
     * Since supplier_orders and orders_items have
     * ON DELETE CASCADE, deleting the in-cart order
     * automatically removes its supplier_orders and
     * orders_items.
     *
     * But we restrict this to status = in_cart.
     */
    $clearStmt = $conn->prepare("
        DELETE FROM orders
        WHERE p_id = ?
          AND status = 'in_cart'
    ");

    if (!$clearStmt) {
        die("Clear cart preparation failed: " . $conn->error);
    }

    $clearStmt->bind_param(
        "i",
        $pharmacy_id
    );

    $clearStmt->execute();
    $clearStmt->close();

    header("Location: purchase_cart.php");
    exit;
}


/* =========================================================
   ADD ITEM TO CART
========================================================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['action']) &&
    $_POST['action'] === 'add'
) {

    $supplier_id = isset($_POST['supplier_id'])
        ? (int) $_POST['supplier_id']
        : 0;

    $batch_id = isset($_POST['batch_id'])
        ? (int) $_POST['batch_id']
        : 0;

    $quantity = isset($_POST['quantity'])
        ? (int) $_POST['quantity']
        : 0;


    if (
        $supplier_id <= 0 ||
        $batch_id <= 0 ||
        $quantity <= 0
    ) {
        header("Location: purchase.php");
        exit;
    }


    /* =====================================================
       VERIFY SUPPLIER + BATCH
    ===================================================== */

    $itemStmt = $conn->prepare("
        SELECT
            sm.sm_id,
            sm.s_id AS supplier_id,
            sm.batch_id,

            sc.name AS supplier_name,
            sc.status AS supplier_status,

            b.batch_number,
            b.mfg_date,
            b.expiry_date,
            b.cost_price,
            b.selling_price,
            b.quantity AS available_quantity,

            m.id AS medicine_id,
            m.generic_name,
            m.brand_name,
            m.strength,
            m.pack_size_per_strip,
            m.status AS medicine_status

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

    if (!$itemStmt) {
        die(
            "Cart item query preparation failed: "
            . $conn->error
        );
    }

    $itemStmt->bind_param(
        "ii",
        $supplier_id,
        $batch_id
    );

    $itemStmt->execute();

    $itemResult = $itemStmt->get_result();
    $item = $itemResult->fetch_assoc();

    $itemStmt->close();


    if (!$item) {
        header("Location: purchase.php");
        exit;
    }


    $sm_id = (int) $item['sm_id'];
    $availableQuantity = (int) $item['available_quantity'];


    /* =====================================================
       CHECK STOCK
    ===================================================== */

    if ($availableQuantity <= 0) {
        header("Location: purchase.php");
        exit;
    }

    if ($quantity > $availableQuantity) {
        $quantity = $availableQuantity;
    }


    /* =====================================================
       START TRANSACTION
    ===================================================== */

    $conn->begin_transaction();

    try {

        /* =================================================
           FIND EXISTING IN-CART ORDER
        ================================================= */

        $order_id = getCartOrderId(
            $conn,
            $pharmacy_id
        );


        /* =================================================
           CREATE IN-CART ORDER IF NOT EXISTS
        ================================================= */

        if ($order_id <= 0) {

            $createOrderStmt = $conn->prepare("
                INSERT INTO orders (
                    p_id,
                    order_date,
                    status,
                    created_by
                )
                VALUES (
                    ?,
                    NOW(),
                    'in_cart',
                    ?
                )
            ");

            if (!$createOrderStmt) {
                throw new Exception(
                    "Create order preparation failed: "
                    . $conn->error
                );
            }

            $createOrderStmt->bind_param(
                "ii",
                $pharmacy_id,
                $user_id
            );

            if (!$createOrderStmt->execute()) {
                throw new Exception(
                    "Failed to create cart order: "
                    . $createOrderStmt->error
                );
            }

            $order_id = (int) $conn->insert_id;

            $createOrderStmt->close();
        }


        /* =================================================
           FIND SUPPLIER ORDER
           One supplier_order per supplier in this cart
        ================================================= */

        $supplierOrderStmt = $conn->prepare("
            SELECT id
            FROM supplier_orders
            WHERE order_id = ?
              AND supplier_id = ?
              AND status = 'in_cart'
            LIMIT 1
        ");

        if (!$supplierOrderStmt) {
            throw new Exception(
                "Supplier order query preparation failed: "
                . $conn->error
            );
        }

        $supplierOrderStmt->bind_param(
            "ii",
            $order_id,
            $supplier_id
        );

        $supplierOrderStmt->execute();

        $supplierOrderResult =
            $supplierOrderStmt->get_result();

        $supplierOrder = $supplierOrderResult->fetch_assoc();

        $supplierOrderStmt->close();


        /* =================================================
           CREATE SUPPLIER ORDER IF NOT EXISTS
        ================================================= */

        if ($supplierOrder) {

            $supplier_order_id =
                (int) $supplierOrder['id'];

        } else {

            $createSupplierOrderStmt = $conn->prepare("
                INSERT INTO supplier_orders (
                    order_id,
                    supplier_id,
                    status,
                    created_by
                )
                VALUES (
                    ?,
                    ?,
                    'in_cart',
                    ?
                )
            ");

            if (!$createSupplierOrderStmt) {
                throw new Exception(
                    "Create supplier order preparation failed: "
                    . $conn->error
                );
            }

            $createSupplierOrderStmt->bind_param(
                "iii",
                $order_id,
                $supplier_id,
                $user_id
            );

            if (!$createSupplierOrderStmt->execute()) {
                throw new Exception(
                    "Failed to create supplier cart: "
                    . $createSupplierOrderStmt->error
                );
            }

            $supplier_order_id =
                (int) $conn->insert_id;

            $createSupplierOrderStmt->close();
        }


        /* =================================================
           CHECK IF THIS MEDICINE IS ALREADY IN CART
        ================================================= */

        $existingItemStmt = $conn->prepare("
            SELECT
                id,
                quantity
            FROM orders_items
            WHERE supplier_order_id = ?
              AND sm_id = ?
            LIMIT 1
        ");

        if (!$existingItemStmt) {
            throw new Exception(
                "Existing item query preparation failed: "
                . $conn->error
            );
        }

        $existingItemStmt->bind_param(
            "ii",
            $supplier_order_id,
            $sm_id
        );

        $existingItemStmt->execute();

        $existingItemResult =
            $existingItemStmt->get_result();

        $existingItem =
            $existingItemResult->fetch_assoc();

        $existingItemStmt->close();


        /* =================================================
           UPDATE EXISTING ITEM
        ================================================= */

        if ($existingItem) {

            $existing_quantity =
                (int) $existingItem['quantity'];

            $new_quantity =
                $existing_quantity + $quantity;

            if ($new_quantity > $availableQuantity) {
                $new_quantity = $availableQuantity;
            }

            $updateItemStmt = $conn->prepare("
                UPDATE orders_items
                SET
                    quantity = ?,
                    unit_price = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
                  AND supplier_order_id = ?
            ");

            if (!$updateItemStmt) {
                throw new Exception(
                    "Update cart item preparation failed: "
                    . $conn->error
                );
            }

            $unit_price =
                (float) $item['cost_price'];

            $item_id =
                (int) $existingItem['id'];

            $updateItemStmt->bind_param(
                "idii",
                $new_quantity,
                $unit_price,
                $item_id,
                $supplier_order_id
            );

            if (!$updateItemStmt->execute()) {
                throw new Exception(
                    "Failed to update cart item: "
                    . $updateItemStmt->error
                );
            }

            $updateItemStmt->close();


        } else {

            /* =============================================
               INSERT NEW ITEM
            ============================================= */

            $insertItemStmt = $conn->prepare("
                INSERT INTO orders_items (
                    supplier_order_id,
                    sm_id,
                    quantity,
                    unit_price,
                    created_by
                )
                VALUES (
                    ?,
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");

            if (!$insertItemStmt) {
                throw new Exception(
                    "Insert cart item preparation failed: "
                    . $conn->error
                );
            }

            $unit_price =
                (float) $item['cost_price'];

            $insertItemStmt->bind_param(
                "iiidi",
                $supplier_order_id,
                $sm_id,
                $quantity,
                $unit_price,
                $user_id
            );

            if (!$insertItemStmt->execute()) {
                throw new Exception(
                    "Failed to add item to cart: "
                    . $insertItemStmt->error
                );
            }

            $insertItemStmt->close();
        }


        $conn->commit();

    } catch (Exception $e) {

        $conn->rollback();

        die(
            "Unable to add item to cart: "
            . htmlspecialchars($e->getMessage())
        );
    }


    header("Location: purchase_cart.php");
    exit;
}


/* =========================================================
   UPDATE QUANTITY
========================================================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['action']) &&
    $_POST['action'] === 'update'
) {

    $item_id = isset($_POST['item_id'])
        ? (int) $_POST['item_id']
        : 0;

    $quantity = isset($_POST['quantity'])
        ? (int) $_POST['quantity']
        : 0;


    if ($item_id <= 0) {
        header("Location: purchase_cart.php");
        exit;
    }


    /* =====================================================
       IF QUANTITY <= 0, REMOVE ITEM
    ===================================================== */

    if ($quantity <= 0) {

        $deleteStmt = $conn->prepare("
            DELETE oi
            FROM orders_items oi

            INNER JOIN supplier_orders so
                ON so.id = oi.supplier_order_id

            INNER JOIN orders o
                ON o.id = so.order_id

            WHERE oi.id = ?
              AND o.p_id = ?
              AND o.status = 'in_cart'
              AND so.status = 'in_cart'
        ");

        if (!$deleteStmt) {
            die(
                "Delete item preparation failed: "
                . $conn->error
            );
        }

        $deleteStmt->bind_param(
            "ii",
            $item_id,
            $pharmacy_id
        );

        $deleteStmt->execute();
        $deleteStmt->close();

        header("Location: purchase_cart.php");
        exit;
    }


    /* =====================================================
       GET LATEST STOCK
    ===================================================== */

    $stockStmt = $conn->prepare("
        SELECT
            oi.id,
            oi.sm_id,
            sm.s_id AS supplier_id,
            sm.batch_id,
            b.quantity AS available_quantity,
            b.cost_price
        FROM orders_items oi

        INNER JOIN supplier_orders so
            ON so.id = oi.supplier_order_id

        INNER JOIN orders o
            ON o.id = so.order_id

        INNER JOIN supplier_medicine sm
            ON sm.sm_id = oi.sm_id

        INNER JOIN batches b
            ON b.id = sm.batch_id

        INNER JOIN supply_companies sc
            ON sc.id = sm.s_id

        WHERE oi.id = ?
          AND o.p_id = ?
          AND o.status = 'in_cart'
          AND so.status = 'in_cart'
          AND sc.status = 'active'
          AND b.status = 'active'

        LIMIT 1
    ");

    if (!$stockStmt) {
        die(
            "Stock query preparation failed: "
            . $conn->error
        );
    }

    $stockStmt->bind_param(
        "ii",
        $item_id,
        $pharmacy_id
    );

    $stockStmt->execute();

    $stockResult = $stockStmt->get_result();
    $stockData = $stockResult->fetch_assoc();

    $stockStmt->close();


    if (!$stockData) {
        header("Location: purchase_cart.php");
        exit;
    }


    $latestStock =
        (int) $stockData['available_quantity'];


    if ($latestStock <= 0) {

        $deleteStmt = $conn->prepare("
            DELETE oi
            FROM orders_items oi

            INNER JOIN supplier_orders so
                ON so.id = oi.supplier_order_id

            INNER JOIN orders o
                ON o.id = so.order_id

            WHERE oi.id = ?
              AND o.p_id = ?
              AND o.status = 'in_cart'
        ");

        if ($deleteStmt) {

            $deleteStmt->bind_param(
                "ii",
                $item_id,
                $pharmacy_id
            );

            $deleteStmt->execute();
            $deleteStmt->close();
        }

        header("Location: purchase_cart.php");
        exit;
    }


    if ($quantity > $latestStock) {
        $quantity = $latestStock;
    }


    /* =====================================================
       UPDATE DATABASE
    ===================================================== */

    $updateStmt = $conn->prepare("
        UPDATE orders_items oi

        INNER JOIN supplier_orders so
            ON so.id = oi.supplier_order_id

        INNER JOIN orders o
            ON o.id = so.order_id

        SET
            oi.quantity = ?,
            oi.unit_price = ?,
            oi.updated_at = CURRENT_TIMESTAMP

        WHERE oi.id = ?
          AND o.p_id = ?
          AND o.status = 'in_cart'
          AND so.status = 'in_cart'
    ");

    if (!$updateStmt) {
        die(
            "Update quantity preparation failed: "
            . $conn->error
        );
    }

    $unit_price =
        (float) $stockData['cost_price'];

    $updateStmt->bind_param(
        "idii",
        $quantity,
        $unit_price,
        $item_id,
        $pharmacy_id
    );

    $updateStmt->execute();
    $updateStmt->close();


    header("Location: purchase_cart.php");
    exit;
}


/* =========================================================
   GET CURRENT DATABASE CART
========================================================= */

$order_id = getCartOrderId(
    $conn,
    $pharmacy_id
);


/* =========================================================
   CART ITEMS
========================================================= */

$cartItems = [];

if ($order_id > 0) {

    $cartStmt = $conn->prepare("
        SELECT
            oi.id AS item_id,
            oi.quantity,
            oi.unit_price,

            so.id AS supplier_order_id,
            so.supplier_id,

            sm.sm_id,
            sm.batch_id,

            sc.name AS supplier_name,

            b.batch_number,
            b.mfg_date,
            b.expiry_date,
            b.cost_price,
            b.selling_price,
            b.quantity AS available_quantity,

            m.id AS medicine_id,
            m.generic_name,
            m.brand_name,
            m.strength,
            m.pack_size_per_strip

        FROM orders_items oi

        INNER JOIN supplier_orders so
            ON so.id = oi.supplier_order_id

        INNER JOIN supplier_medicine sm
            ON sm.sm_id = oi.sm_id

        INNER JOIN supply_companies sc
            ON sc.id = sm.s_id

        INNER JOIN batches b
            ON b.id = sm.batch_id

        INNER JOIN medicines m
            ON m.id = b.medicine_id

        WHERE so.order_id = ?
          AND so.status = 'in_cart'

        ORDER BY oi.id DESC
    ");

    if (!$cartStmt) {
        die(
            "Cart display query preparation failed: "
            . $conn->error
        );
    }

    $cartStmt->bind_param(
        "i",
        $order_id
    );

    $cartStmt->execute();

    $cartResult = $cartStmt->get_result();

    while ($row = $cartResult->fetch_assoc()) {
        $cartItems[] = $row;
    }

    $cartStmt->close();
}


/* =========================================================
   REFRESH CART DATA / VALIDATE STOCK
========================================================= */

/*
 * We don't store medicine information in session anymore.
 * Every page load gets the latest information directly
 * from the database.
 *
 * If stock has fallen below the cart quantity, the displayed
 * quantity is temporarily limited to available stock.
 */

foreach ($cartItems as &$cartItem) {

    $availableQuantity =
        (int) $cartItem['available_quantity'];

    $quantity =
        (int) $cartItem['quantity'];

    if ($availableQuantity <= 0) {
        $cartItem['quantity'] = 0;
        continue;
    }

    if ($quantity > $availableQuantity) {
        $cartItem['quantity'] =
            $availableQuantity;
    }
}

unset($cartItem);


/* =========================================================
   REMOVE ITEMS THAT NO LONGER EXIST / ARE INVALID
========================================================= */

$cartItems = array_values(
    array_filter(
        $cartItems,
        function ($item) {
            return (int) $item['quantity'] > 0;
        }
    )
);


/* =========================================================
   CALCULATE TOTALS
========================================================= */

$subtotal = 0;
$totalItems = 0;

foreach ($cartItems as $cartItem) {

    $quantity =
        (int) $cartItem['quantity'];

    $price =
        (float) $cartItem['unit_price'];

    $subtotal +=
        $quantity * $price;

    $totalItems +=
        $quantity;
}

$totalAmount = $subtotal;


/* =========================================================
   HEADER
========================================================= */

include __DIR__ . "/partials/header.php";

?>

<style>

.cart-page {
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

.back-button {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 16px;
    background: white;
    color: #334155;
    text-decoration: none;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    font-size: 14px;
    font-weight: 600;
}

.back-button:hover {
    background: #f8fafc;
}

.cart-layout {
    display: grid;
    /* grid-template-columns: minmax(0, 1fr) 320px; */
    gap: 20px;
    align-items: start;
}

.cart-container {
    background: white;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    overflow: hidden;
}

.cart-header {
    padding: 18px 20px;
    border-bottom: 1px solid #e2e8f0;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.cart-header h2 {
    margin: 0;
    font-size: 18px;
    color: #1e293b;
}

.item-count {
    font-size: 13px;
    color: #64748b;
}

.cart-item {
    padding: 20px;
    border-bottom: 1px solid #e2e8f0;
}

.cart-item:last-child {
    border-bottom: none;
}

.item-grid {
    display: grid;
    grid-template-columns: minmax(220px, 2fr) 1.3fr 1fr 1.1fr 120px;
    gap: 20px;
    align-items: center;
}

.medicine-name {
    font-size: 16px;
    font-weight: 700;
    color: #1e293b;
    margin-bottom: 5px;
}

.medicine-generic {
    font-size: 13px;
    color: #64748b;
}

.supplier-name {
    margin-top: 8px;
    font-size: 13px;
    color: #0984e3;
    font-weight: 600;
}

.info-label {
    font-size: 11px;
    color: #94a3b8;
    text-transform: uppercase;
    letter-spacing: 0.3px;
    margin-bottom: 5px;
}

.info-value {
    font-size: 13px;
    color: #334155;
    font-weight: 600;
}

.price {
    color: #00a884;
    font-size: 15px;
    font-weight: 700;
}

.quantity-form {
    display: flex;
    align-items: center;
    gap: 6px;
}

.quantity-input {
    width: 65px;
    height: 36px;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    text-align: center;
    outline: none;
}

.update-btn {
    height: 36px;
    width: 36px;
    border: none;
    border-radius: 7px;
    background: #0984e3;
    color: white;
    cursor: pointer;
}

.update-btn:hover {
    background: #0876c9;
}

.remove-form {
    margin-top: 8px;
}

.remove-btn {
    border: none;
    background: none;
    color: #dc2626;
    padding: 0;
    cursor: pointer;
    font-size: 12px;
}

.remove-btn:hover {
    text-decoration: underline;
}

.item-total {
    font-size: 16px;
    font-weight: 700;
    color: #1e293b;
}

.summary-card {
    background: white;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 20px;
    position: sticky;
    top: 20px;
    margin-left: 28rem;
}

.summary-card h2 {
    margin: 0 0 20px;
    font-size: 18px;
    color: #1e293b;
}

.summary-row {
    display: flex;
    justify-content: space-between;
    gap: 15px;
    padding: 10px 0;
    color: #64748b;
    font-size: 14px;
}

.summary-row strong {
    color: #334155;
}

.summary-total {
    border-top: 1px solid #e2e8f0;
    margin-top: 8px;
    padding-top: 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.summary-total span:first-child {
    font-weight: 700;
    color: #1e293b;
}

.summary-total span:last-child {
    font-size: 20px;
    font-weight: 700;
    color: #00a884;
}

.checkout-btn {
    width: 100%;
    height: 45px;
    margin-top: 20px;
    border: none;
    border-radius: 8px;
    background: #00b894;
    color: white;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
}

.checkout-btn:hover {
    background: #00a383;
}

.clear-btn {
    width: 100%;
    height: 40px;
    margin-top: 10px;
    border: 1px solid #fecaca;
    border-radius: 8px;
    background: #fff;
    color: #dc2626;
    font-weight: 600;
    cursor: pointer;
}

.clear-btn:hover {
    background: #fef2f2;
}

.empty-cart {
    background: white;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 70px 20px;
    text-align: center;
}

.empty-cart i {
    font-size: 45px;
    color: #94a3b8;
    margin-bottom: 15px;
}

.empty-cart h2 {
    margin: 0 0 7px;
    color: #475569;
    font-size: 20px;
}

.empty-cart p {
    color: #64748b;
    font-size: 14px;
    margin-bottom: 20px;
}

.browse-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: #00b894;
    color: white;
    text-decoration: none;
    padding: 10px;
    border-radius: 8px;
    font-weight: 600;
    font-size: 14px;
}

@media (max-width: 1100px) {

    .cart-layout {
        grid-template-columns: 1fr;
    }

    .summary-card {
        position: static;
    }

    .item-grid {
        grid-template-columns: 2fr 1fr 1fr;
    }
}

@media (max-width: 700px) {

    .cart-page {
        padding: 15px;
    }

    .page-header {
        flex-direction: column;
        align-items: flex-start;
    }

    .item-grid {
        grid-template-columns: 1fr;
        gap: 12px;
    }

    .cart-header {
        align-items: flex-start;
        flex-direction: column;
        gap: 5px;
    }
}

</style>


<div class="cart-page">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div class="page-title">

            <h1>Purchase Cart</h1>

            <p>
                Review medicines before placing your purchase order.
            </p>

        </div>

        <a
            href="purchase.php"
            class="back-button"
        >
            <i class="fa-solid fa-arrow-left"></i>
            Continue Shopping
        </a>

    </div>


    <?php if (empty($cartItems)): ?>

        <!-- EMPTY CART -->

        <div class="empty-cart">

            <i class="fa-solid fa-cart-shopping"></i>

            <h2>Your purchase cart is empty</h2>

            <p>
                Search for medicines and add supplier batches
                to your purchase cart.
            </p>

            <a
                href="purchase.php"
                class="browse-btn"
            >
                <!-- <i class="fa-solid fa-pills"></i> -->
                Browse Medicines
            </a>

        </div>


    <?php else: ?>


        <div class="cart-layout">

            <!-- CART ITEMS -->

            <div class="cart-container">

                <div class="cart-header">

                    <h2>
                        Selected Medicines
                    </h2>

                    <span class="item-count">

                        <?= count($cartItems) ?>

                        item(s)

                    </span>

                </div>


                <?php foreach ($cartItems as $cartItem): ?>

                    <?php

                    $item_id =
                        (int) $cartItem['item_id'];

                    $quantity =
                        (int) $cartItem['quantity'];

                    $price =
                        (float) $cartItem['unit_price'];

                    $itemTotal =
                        $quantity * $price;


                    $daysToExpiry = 0;

                    if (!empty($cartItem['expiry_date'])) {

                        $expiryTimestamp =
                            strtotime(
                                $cartItem['expiry_date']
                            );

                        $todayTimestamp =
                            strtotime(
                                date('Y-m-d')
                            );

                        $daysToExpiry =
                            (int) floor(
                                (
                                    $expiryTimestamp -
                                    $todayTimestamp
                                ) / 86400
                            );
                    }

                    ?>


                    <div class="cart-item">

                        <div class="item-grid">


                            <!-- MEDICINE -->

                            <div>

                                <div class="medicine-name">

                                    <?= htmlspecialchars(
                                        $cartItem['brand_name']
                                        ?: $cartItem['generic_name']
                                    ) ?>

                                </div>


                                <?php if (
                                    !empty(
                                        $cartItem['generic_name']
                                    )
                                ): ?>

                                    <div class="medicine-generic">

                                        <?= htmlspecialchars(
                                            $cartItem['generic_name']
                                        ) ?>

                                        <?php if (
                                            !empty(
                                                $cartItem['strength']
                                            )
                                        ): ?>

                                            -
                                            <?= htmlspecialchars(
                                                $cartItem['strength']
                                            ) ?>

                                        <?php endif; ?>

                                    </div>

                                <?php endif; ?>


                                <div class="supplier-name">

                                    <i class="fa-solid fa-building"></i>

                                    <?= htmlspecialchars(
                                        $cartItem['supplier_name']
                                    ) ?>

                                </div>

                            </div>


                            <!-- BATCH -->

                            <div>

                                <div class="info-label">
                                    Batch
                                </div>

                                <div class="info-value">

                                    <?= htmlspecialchars(
                                        $cartItem['batch_number']
                                    ) ?>

                                </div>

                                <div
                                    style="
                                        font-size:12px;
                                        color:#64748b;
                                        margin-top:4px;
                                    "
                                >

                                    Exp:

                                    <?= htmlspecialchars(
                                        date(
                                            'd M Y',
                                            strtotime(
                                                $cartItem['expiry_date']
                                            )
                                        )
                                    ) ?>

                                </div>

                            </div>


                            <!-- PRICE -->

                            <div>

                                <div class="info-label">
                                    Unit Price
                                </div>

                                <div class="price">

                                    NPR

                                    <?= number_format(
                                        $price,
                                        2
                                    ) ?>

                                </div>

                            </div>


                            <!-- QUANTITY -->

                            <div>

                                <div class="info-label">
                                    Quantity
                                </div>


                                <form
                                    method="POST"
                                    class="quantity-form"
                                >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="update"
                                    >

                                    <input
                                        type="hidden"
                                        name="item_id"
                                        value="<?= $item_id ?>"
                                    >

                                    <input
                                        type="number"
                                        name="quantity"
                                        class="quantity-input"
                                        min="1"
                                        max="<?= (int) $cartItem['available_quantity'] ?>"
                                        value="<?= $quantity ?>"
                                        required
                                    >

                                    <button
                                        type="submit"
                                        class="update-btn"
                                        title="Update quantity"
                                    >
                                        <i class="fa-solid fa-check"></i>
                                    </button>

                                </form>


                                <form
                                    method="POST"
                                    class="remove-form"
                                >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="remove"
                                    >

                                    <input
                                        type="hidden"
                                        name="item_id"
                                        value="<?= $item_id ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="remove-btn"
                                    >

                                        <i class="fa-solid fa-trash"></i>

                                        Remove

                                    </button>

                                </form>

                            </div>


                            <!-- TOTAL -->

                            <div>

                                <div class="info-label">
                                    Total
                                </div>

                                <div class="item-total">

                                    NPR

                                    <?= number_format(
                                        $itemTotal,
                                        2
                                    ) ?>

                                </div>

                            </div>


                        </div>

                    </div>


                <?php endforeach; ?>

            </div>


            <!-- ORDER SUMMARY -->

            <div class="summary-card">

                <h2>
                    Purchase Summary
                </h2>


                <div class="summary-row">

                    <span>
                        Total Products
                    </span>

                    <strong>
                        <?= count($cartItems) ?>
                    </strong>

                </div>


                <div class="summary-row">

                    <span>
                        Total Quantity
                    </span>

                    <strong>
                        <?= number_format($totalItems) ?>
                    </strong>

                </div>


                <div class="summary-row">

                    <span>
                        Pharmacy
                    </span>

                    <strong>
                        <?= htmlspecialchars(
                            $pharmacy['name']
                        ) ?>
                    </strong>

                </div>


                <div class="summary-total">

                    <span>
                        Total Amount
                    </span>

                    <span>

                        NPR

                        <?= number_format(
                            $totalAmount,
                            2
                        ) ?>

                    </span>

                </div>


                <!-- PLACE ORDER -->

                <form
                    method="POST"
                    action="place_order.php"
                >

                    <button
                        type="submit"
                        class="checkout-btn"
                    >

                        <i class="fa-solid fa-file-circle-check"></i>

                        Place Purchase Order

                    </button>

                </form>


                <!-- CLEAR CART -->

                <form method="POST">

                    <input
                        type="hidden"
                        name="action"
                        value="clear"
                    >

                    <button
                        type="submit"
                        class="clear-btn"
                        onclick="
                            return confirm(
                                'Are you sure you want to clear the purchase cart?'
                            );
                        "
                    >

                        <i class="fa-solid fa-trash"></i>

                        Clear Cart

                    </button>

                </form>

            </div>

        </div>


    <?php endif; ?>


</div>


<?php

include __DIR__ . "/partials/footer.php";

?>