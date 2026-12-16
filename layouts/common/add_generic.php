
<?php
session_start();
require_once __DIR__ . '/../../config/conn.php';
if (!isset($_SESSION['user_id'])) {
    header("Location: ../../sign_in");
    exit;
}
$title = "Add Generic";
$success = "";
$error = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        $error = "Generic name is required.";
    } else {
        $check = mysqli_prepare($conn, "SELECT id FROM generic_names WHERE name = ?");
        mysqli_stmt_bind_param($check, "s", $name);
        mysqli_stmt_execute($check);
        $result = mysqli_stmt_get_result($check);
        if (mysqli_num_rows($result) > 0) {
            $error = "This generic name already exists.";
        } else {
            $user_id = $_SESSION['user_id'];
            $stmt = mysqli_prepare($conn, "INSERT INTO generic_names (name, created_by) VALUES (?, ?)");
            mysqli_stmt_bind_param($stmt, "si", $name, $user_id);
            if (mysqli_stmt_execute($stmt)) {
                $success = "Generic name added successfully.";
            } else {
                $error = "Unable to add generic name.";
            }
            mysqli_stmt_close($stmt);
        }
        mysqli_stmt_close($check);
    }
}
$generics = mysqli_query($conn, "SELECT id, name, status, created_at FROM generic_names ORDER BY id DESC");
?>

<style>

.medicine-page {
    margin: 40px 16rem;
    padding: 22px 25px;
    min-height: calc(70vh - 70px);
    background: #edf1f5;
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
    font-size: 13px;
    margin: 0;
}
.medicine-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 18px 20px;
    margin-bottom: 16px;
}
.card-title {
    font-size: 15px;
    font-weight: 700;
    color: #1e293b;
    margin: 0 0 15px;
}
.medicine-form {
    display: flex;
    align-items: flex-end;
    gap: 12px;
}
.form-field {
    flex: 1;
    min-width: 220px;
}
.form-field label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    color: #475569;
    margin-bottom: 6px;
}
.form-field input {
    width: 100%;
    height: 40px;
    padding: 0 12px;
    border: 1px solid #dbe2ea;
    border-radius: 7px;
    outline: none;
    font-size: 13px;
    color: #334155;
    background: #fff;
    transition: .2s;
    box-sizing: border-box;
}
.form-field input:focus {
    border-color: #00b894;
    box-shadow: 0 0 0 3px rgba(0,184,148,.10);
}
.add-btn {
    height: 40px;
    padding: 0 20px;
    border: none;
    border-radius: 7px;
    background: #00b894;
    color: #fff;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: .2s;
    white-space: nowrap;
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
    padding: 11px 14px;
    text-align: left;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #64748b;
    white-space: nowrap;
}
.medicine-table td {
    padding: 12px 14px;
    border-top: 1px solid #eef2f6;
    font-size: 12px;
    color: #334155;
}
.medicine-table tbody tr:hover {
    background: #f8fafc;
}
.medicine-name {
    font-weight: 600;
    color: #1e293b;
}
.status-active,
.status-inactive {
    display: inline-block;
    padding: 4px 9px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: 600;
}
.status-active {
    background: #ecfdf5;
    color: #047857;
}
.status-inactive {
    background: #fef2f2;
    color: #b91c1c;
}
.alert-success,
.alert-danger {
    padding: 10px 13px;
    border-radius: 7px;
    margin-bottom: 14px;
    font-size: 12px;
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
    padding: 25px 12px !important;
    color: #94a3b8 !important;
}
@media(max-width: 768px) {
    .medicine-page {
        padding: 18px 14px;
    }
    .medicine-card {
        padding: 16px;
    }
    .medicine-form {
        flex-direction: column;
        align-items: stretch;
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
        <h1>Add Generic</h1>
        <p>Add and manage generic medicine names.</p>
    </div>

    <div class="medicine-card">
        <h3 class="card-title">Add New Generic</h3>

        <?php if ($success): ?>
            <div class="alert-success"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" class="medicine-form">
            <div class="form-field">
                <label for="name">Generic Name *</label>
                <input type="text" id="name" name="name"
                    placeholder="Enter generic name"
                    maxlength="150" required>
            </div>

            <button type="submit" class="add-btn">
                Add Generic
            </button>
        </form>
    </div>

    <div class="medicine-card">
        <h3 class="card-title">Generic Names</h3>

        <div class="table-wrapper">
            <table class="medicine-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Generic Name</th>
                        <th>Status</th>
                        <th>Created At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($generics && mysqli_num_rows($generics) > 0): ?>
                        <?php $i = 1; while ($row = mysqli_fetch_assoc($generics)): ?>
                            <tr>
                                <td><?= $i++ ?></td>
                                <td class="medicine-name"><?= htmlspecialchars($row['name']) ?></td>
                                <td>
                                    <span class="<?= $row['status'] === 'active' ? 'status-active' : 'status-inactive' ?>">
                                        <?= htmlspecialchars(ucfirst($row['status'])) ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars(date('d M Y', strtotime($row['created_at']))) ?></td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="4" class="empty-state">No generic names found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php 
// include 'partials/footer.php';
 ?>
