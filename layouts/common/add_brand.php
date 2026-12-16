
<?php
session_start();
require_once __DIR__ . '/../../config/conn.php';
if (!isset($_SESSION['user_id'])) {
    header("Location: ../../sign_in");
    exit;
}
$title = "Add Brand";
$success = "";
$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        $error = "Brand name is required.";
    } else {
        $check = mysqli_prepare($conn, "SELECT id FROM brand_names WHERE name = ?");
        mysqli_stmt_bind_param($check, "s", $name);
        mysqli_stmt_execute($check);
        $result = mysqli_stmt_get_result($check);
        if (mysqli_num_rows($result) > 0) {
            $error = "This brand name already exists.";
        } else {
            $user_id = $_SESSION['user_id'];
            $stmt = mysqli_prepare($conn, "INSERT INTO brand_names (name, created_by) VALUES (?, ?)");
            mysqli_stmt_bind_param($stmt, "si", $name, $user_id);
            if (mysqli_stmt_execute($stmt)) {
                $success = "Brand name added successfully.";
            } else {
                $error = "Unable to add brand name.";
            }
            mysqli_stmt_close($stmt);
        }
        mysqli_stmt_close($check);
    }
}
$brands = mysqli_query($conn, "SELECT id, name, status, created_at FROM brand_names ORDER BY id DESC");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Document</title>
</head>
<body>
    
</body>
</html>

<style>

.medicine-page {
    margin: 40px 16rem;
    padding: 22px 25px;
    min-height: calc(70vh - 70px);
    background: #f8fafc;
    color: #1e293b;
    font-family: Arial, Helvetica, sans-serif;
    border-radius: 10px;
}
.page-header {
    margin-bottom: 18px;
}
.page-header h1 {
    font-size: 23px;
    font-weight: 700;
    margin: 0 0 5px;
    color: #1e293b;
}
.page-header p {
    color: #64748b;
    font-size: 14px;
    margin: 0;
}
.medicine-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 18px;
    margin-bottom: 22px;
}
.card-title {
    font-size: 16px;
    font-weight: 700;
    color: #1e293b;
    margin: 0 0 20px;
}
.medicine-form {
    display: flex;
    align-items: flex-end;
    gap: 15px;
    flex-wrap: wrap;
}
.form-field {
    flex: 1;
    min-width: 220px;
}
.form-field label {
    display: block;
    font-size: 13px;
    font-weight: 600;
    color: #475569;
    margin-bottom: 8px;
}
.form-field input {
    width: 100%;
    height: 41px;
    padding: 0 13px;
    border: 1px solid #dbe2ea;
    border-radius: 8px;
    outline: none;
    font-size: 13px;
    color: #334155;
    background: #fff;
    transition: .2s;
}
.form-field input:focus {
    border-color: #00b894;
    box-shadow: 0 0 0 3px rgba(0,184,148,.10);
}
.add-btn {
    height: 44px;
    padding: 0 22px;
    border: none;
    border-radius: 8px;
    background: #00b894;
    color: #fff;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    transition: .2s;
}
.add-btn:hover {
    background: #009f80;
}
.table-wrapper {
    width: 100%;
    overflow-x: auto;
}
.medicine-table {
    width: 100%;
    border-collapse: collapse;
}
.medicine-table thead {
    background: #f8fafc;
}
.medicine-table th {
    padding: 14px 16px;
    text-align: left;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #64748b;
    white-space: nowrap;
}
.medicine-table td {
    padding: 15px 16px;
    border-top: 1px solid #eef2f6;
    font-size: 13px;
    color: #334155;
}
.medicine-table tbody tr:hover {
    background: #f8fafc;
}
.medicine-name {
    font-weight: 600;
    color: #1e293b;
}
.status-active {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    background: #ecfdf5;
    color: #047857;
    font-size: 11px;
    font-weight: 600;
}
.status-inactive {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    background: #fef2f2;
    color: #b91c1c;
    font-size: 11px;
    font-weight: 600;
}
.alert-success,
.alert-danger {
    padding: 12px 15px;
    border-radius: 8px;
    margin-bottom: 18px;
    font-size: 13px;
}
.alert-success {
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
}
.alert-danger {
    background: #fef2f2;
    color: #b91c1c;
    border: 1px solid #fecaca;
}
.empty-state {
    text-align: center;
    padding: 30px 15px !important;
    color: #94a3b8 !important;
}
@media(max-width: 768px) {
    .medicine-page {
        margin-left: 0;
        padding: 20px 15px;
    }
    .medicine-card {
        padding: 18px;
    }
    .medicine-form {
        align-items: stretch;
        flex-direction: column;
    }
    .form-field {
        width: 100%;
    }
    .add-btn {
        width: 100%;
    }
}

</style>

<div class="medicine-page">
    <div class="page-header">
        <h1>Add Brand</h1>
        <p>Add and manage medicine brand names.</p>
    </div>

    <div class="medicine-card">
        <h3 class="card-title">Add New Brand</h3>

        <?php if ($success): ?>
            <div class="alert-success"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" class="medicine-form">
            <div class="form-field">
                <label for="name">Brand Name *</label>
                <input type="text" id="name" name="name"
                    placeholder="Enter brand name"
                    maxlength="150" required>
            </div>

            <button type="submit" class="add-btn">
                Add Brand
            </button>
        </form>
    </div>

    <div class="medicine-card">
        <h3 class="card-title">
            Brand Names
            <span style="font-size:12px;color:#64748b;font-weight:500;">
                (<?= $brands ? mysqli_num_rows($brands) : 0 ?>)
            </span>
        </h3>

        <div class="table-wrapper">
            <table class="medicine-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Brand Name</th>
                        <th>Status</th>
                        <th>Created At</th>
                    </tr>
                </thead>

                <tbody>
                    <?php if ($brands && mysqli_num_rows($brands) > 0): ?>
                        <?php $i = 1; while ($row = mysqli_fetch_assoc($brands)): ?>
                            <tr>
                                <td><?= $i++ ?></td>
                                <td class="medicine-name">
                                    <?= htmlspecialchars($row['name']) ?>
                                </td>
                                <td>
                                    <span class="<?= $row['status'] === 'active' ? 'status-active' : 'status-inactive' ?>">
                                        <?= htmlspecialchars(ucfirst($row['status'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <?= htmlspecialchars(date('d M Y', strtotime($row['created_at']))) ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="4" class="empty-state">
                                No brand names found.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>


