<?php

$title = "Inventory";

include '../partials/header.php';
require_once __DIR__ . '/../../config/conn.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*
|--------------------------------------------------------------------------
| Check Login
|--------------------------------------------------------------------------
*/
if (!isset($_SESSION['user_id']) || !isset($_SESSION['user_role'])) {
    header("Location: ../../login.php");
    exit;
}

$userId = (int) $_SESSION['user_id'];
$userRole = $_SESSION['user_role'];

$search = trim($_GET['search'] ?? '');

/*
|--------------------------------------------------------------------------
| Base Query
|--------------------------------------------------------------------------
*/
$sql = "
    SELECT
        m.id,
        m.generic_name,
        m.brand_name,

        c.name AS category_name,

        b.id AS batch_id,
        b.batch_number,
        b.mfg_date,
        b.expiry_date,
        b.cost_price,
        b.selling_price,
        b.quantity,

        m.min_stock_level,

        man.name AS manufacturer_name,

        m.status AS medicine_status,
        b.status AS batch_status

    FROM medicines m

    INNER JOIN batches b
        ON m.id = b.medicine_id

    LEFT JOIN categories c
        ON m.category_id = c.id

    LEFT JOIN manufacturers man
        ON m.manufacturer_id = man.id
";

/*
|--------------------------------------------------------------------------
| Role-Based Inventory
|--------------------------------------------------------------------------
*/

if ($userRole === 'Supplier') {

    /*
    | Supplier sees only batches connected
    | to their supply company.
    */
    $sql .= "
        INNER JOIN supplier_medicine sm
            ON sm.batch_id = b.id

        INNER JOIN supply_companies sc
            ON sc.id = sm.s_id

        WHERE sc.user_id = ?
    ";

} elseif ($userRole === 'Pharmacist') {

    /*
    | Pharmacist sees only batches belonging
    | to their pharmacy.
    */
    $sql .= "
        INNER JOIN pharmacies_medicine pm
            ON pm.batch_id = b.id

        INNER JOIN pharmacies p
            ON p.id = pm.p_id

        WHERE p.user_id = ?
    ";

} elseif ($userRole === 'Admin') {

    /*
    | Admin can see all medicines/batches.
    | No additional WHERE condition needed.
    */

} else {

    /*
    | Unknown role = show nothing.
    */
    $sql .= "
        WHERE 1 = 0
    ";
}

/*
|--------------------------------------------------------------------------
| Search
|--------------------------------------------------------------------------
*/

if (!empty($search)) {

    $searchCondition = "
        AND (
            m.generic_name LIKE ?
            OR m.brand_name LIKE ?
            OR man.name LIKE ?
            OR b.batch_number LIKE ?
        )
    ";

    /*
    | If Admin, there is no existing WHERE clause.
    */
    if ($userRole === 'Admin') {

        $sql .= "
            WHERE (
                m.generic_name LIKE ?
                OR m.brand_name LIKE ?
                OR man.name LIKE ?
                OR b.batch_number LIKE ?
            )
        ";

    } elseif ($userRole === 'Supplier' || $userRole === 'Pharmacist') {

        $sql .= $searchCondition;

    } else {

        $sql .= $searchCondition;
    }
}

/*
|--------------------------------------------------------------------------
| Order
|--------------------------------------------------------------------------
*/

$sql .= "
    ORDER BY m.brand_name ASC, b.expiry_date ASC
";

/*
|--------------------------------------------------------------------------
| Prepare Statement
|--------------------------------------------------------------------------
*/

$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    die("Database query failed: " . mysqli_error($conn));
}

/*
|--------------------------------------------------------------------------
| Bind Parameters
|--------------------------------------------------------------------------
*/

if ($userRole === 'Supplier' || $userRole === 'Pharmacist') {

    if (!empty($search)) {

        $searchTerm = "%{$search}%";

        mysqli_stmt_bind_param(
            $stmt,
            "issss",
            $userId,
            $searchTerm,
            $searchTerm,
            $searchTerm,
            $searchTerm
        );

    } else {

        mysqli_stmt_bind_param(
            $stmt,
            "i",
            $userId
        );
    }

} elseif ($userRole === 'Admin') {

    if (!empty($search)) {

        $searchTerm = "%{$search}%";

        mysqli_stmt_bind_param(
            $stmt,
            "ssss",
            $searchTerm,
            $searchTerm,
            $searchTerm,
            $searchTerm
        );
    }
}

/*
|--------------------------------------------------------------------------
| Execute
|--------------------------------------------------------------------------
*/

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

?>

<!-- Inventory CSS -->
<link rel="stylesheet" href="../../css/inventory.css">

<div class="container">

    <div class="top">

        <h2>Medicine Inventory</h2>

        <!-- Search -->
        <div class="search-box">

            <form method="GET" action="">

                <i class="fa-solid fa-magnifying-glass"></i>

                <input
                    type="text"
                    name="search"
                    placeholder="Search by generic, brand, manufacturer or batch..."
                    value="<?= htmlspecialchars($search); ?>"
                >

            </form>

        </div>

        <!-- Add Medicine -->
        <a href="../common/add_medicine.php" class="btn">

            <i class="fa-solid fa-plus"></i>

            Add Medicine

        </a>

    </div>


    <table>

        <thead>

            <tr>

                <th>Medicine</th>

                <th>Category</th>

                <th>Batch</th>

                <th>Manufacturer</th>

                <th>Purchase</th>

                <th>Selling</th>

                <th>Stock</th>

                <th>Expiry</th>

                <th>Status</th>

                <th>Action</th>

            </tr>

        </thead>


        <tbody>

            <?php if (mysqli_num_rows($result) > 0): ?>

                <?php while ($row = mysqli_fetch_assoc($result)): ?>

                    <tr>

                        <!-- Medicine -->
                        <td>

                            <strong>
                                <?= htmlspecialchars($row['brand_name']); ?>
                            </strong>

                            <br>

                            <small>
                                <?= htmlspecialchars($row['generic_name']); ?>
                            </small>

                        </td>


                        <!-- Category -->
                        <td>

                            <?= htmlspecialchars(
                                $row['category_name'] ?? '-'
                            ); ?>

                        </td>


                        <!-- Batch -->
                        <td>

                            <?= htmlspecialchars(
                                $row['batch_number'] ?? '-'
                            ); ?>

                        </td>


                        <!-- Manufacturer -->
                        <td>

                            <?= htmlspecialchars(
                                $row['manufacturer_name'] ?? '-'
                            ); ?>

                        </td>


                        <!-- Purchase Price -->
                        <td>

                            Rs.
                            <?= number_format(
                                (float) $row['cost_price'],
                                2
                            ); ?>

                        </td>


                        <!-- Selling Price -->
                        <td>

                            Rs.
                            <?= number_format(
                                (float) $row['selling_price'],
                                2
                            ); ?>

                        </td>


                        <!-- Stock -->
                        <td>

                            <?= (int) $row['quantity']; ?>

                        </td>


                        <!-- Expiry -->
                        <td>

                            <?php if (!empty($row['expiry_date'])): ?>

                                <?= date(
                                    "d M Y",
                                    strtotime($row['expiry_date'])
                                ); ?>

                            <?php else: ?>

                                -

                            <?php endif; ?>

                        </td>


                        <!-- Status -->
                        <td>

                            <?php

                            $expiryDate = !empty($row['expiry_date'])
                                ? strtotime($row['expiry_date'])
                                : null;

                            $today = strtotime(date('Y-m-d'));

                            if (
                                $expiryDate !== null &&
                                $expiryDate < $today
                            ) {

                                echo "<span class='expired'>Expired</span>";

                            } elseif (
                                (int) $row['quantity'] <=
                                (int) $row['min_stock_level']
                            ) {

                                echo "<span class='low'>Low Stock</span>";

                            } elseif (
                                $row['batch_status'] === 'inactive'
                            ) {

                                echo "<span class='expired'>Inactive</span>";

                            } elseif (
                                $row['medicine_status'] === 'inactive'
                            ) {

                                echo "<span class='expired'>Inactive</span>";

                            } else {

                                echo "<span class='available'>Available</span>";

                            }

                            ?>

                        </td>


                        <!-- Actions -->
                        <td>

                            <a
                                href="edit_medicine.php?id=<?= (int) $row['id']; ?>&batch_id=<?= (int) $row['batch_id']; ?>"
                                class="edit"
                            >

                                <i class="fa-solid fa-pen"></i>

                            </a>


                            <a
                                href="delete_medicine.php?id=<?= (int) $row['id']; ?>&batch_id=<?= (int) $row['batch_id']; ?>"
                                class="delete"
                                onclick="return confirm('Delete this medicine?')"
                            >

                                <i class="fa-solid fa-trash"></i>

                            </a>

                        </td>

                    </tr>

                <?php endwhile; ?>

            <?php else: ?>

                <tr>

                    <td
                        colspan="10"
                        style="text-align:center;padding:25px;"
                    >

                        No medicine found.

                    </td>

                </tr>

            <?php endif; ?>

        </tbody>

    </table>

</div>


<?php

include '../partials/footer.php';

?>