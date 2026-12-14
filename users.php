<?php
require_once "includes/auth.php";
require_once "config/database.php";
require_once "includes/helpers.php";

// Only administrators can access User Management.
requireAdmin();

// Triggers record this name in the activity log.
db_set_actor($pdo);

// Create CSRF token.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

// Handle form submissions.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $token)) {
        $error = "Invalid request. Please refresh the page.";
    } else {

        $action = $_POST["action"] ?? "";

        // ADD USER
        if ($action === "add") {

            $username = trim($_POST["username"] ?? "");
            $password = $_POST["password"] ?? "";
            $role = $_POST["role"] ?? "";

            if ($username === "" || $password === "") {
                $error = "Please complete all required fields.";
            } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $username)) {
                $error = "Username must be 3–30 characters and contain only letters, numbers, dots, underscores, or hyphens.";
            } elseif (strlen($password) < 8) {
                $error = "Password must contain at least 8 characters.";
            } elseif (!in_array($role, ["Admin", "Staff"], true)) {
                $error = "Please select a valid user role.";
            } else {

                try {
                    $password_hash = password_hash($password, PASSWORD_DEFAULT);

                    $sql = "
                        INSERT INTO users
                            (username, password_hash, role, personnel_id, account_status)
                        VALUES
                            (:username, :password_hash, :role, NULL, 'Active')
                    ";

                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([
                        ":username" => $username,
                        ":password_hash" => $password_hash,
                        ":role" => $role
                    ]);

                    header("Location: users.php?success=added");
                    exit;

                } catch (PDOException $e) {
                    if ($e->getCode() === "23000") {
                        $error = "That username is already registered.";
                    } else {
                        $error = "Unable to create the user account.";
                    }
                }
            }
        }

        // CHANGE ACCOUNT STATUS
        elseif ($action === "toggle") {

            $user_id = (int)($_POST["user_id"] ?? 0);

            if ($user_id <= 0) {
                $error = "Invalid user account.";
            } elseif ($user_id === (int)$_SESSION["user_id"]) {
                $error = "You cannot deactivate your own account.";
            } else {

                $stmt = $pdo->prepare("
                    SELECT user_id, role, account_status
                    FROM users
                    WHERE user_id = ?
                ");
                $stmt->execute([$user_id]);
                $target = $stmt->fetch();

                if (!$target) {
                    $error = "User account not found.";
                } else {

                    $new_status = $target["account_status"] === "Active"
                        ? "Inactive"
                        : "Active";

                    // Prevent deactivating the last active administrator.
                    if ($target["role"] === "Admin" && $new_status === "Inactive") {
                        $stmt = $pdo->query("
                            SELECT COUNT(*)
                            FROM users
                            WHERE role = 'Admin'
                              AND account_status = 'Active'
                        ");

                        if ((int)$stmt->fetchColumn() <= 1) {
                            $error = "You cannot deactivate the last active administrator.";
                        }
                    }

                    if ($error === "") {

                        try {
                            // trg_users_bu also blocks this at the database level.
                            $stmt = $pdo->prepare("
                                UPDATE users
                                SET account_status = ?
                                WHERE user_id = ?
                            ");
                            $stmt->execute([$new_status, $user_id]);

                            header("Location: users.php?success=status");
                            exit;

                        } catch (PDOException $e) {
                            $error = db_business_error($e)
                                ?? "Unable to update the account status.";
                        }
                    }
                }
            }
        }

        // DELETE USER
        elseif ($action === "delete") {

            $user_id = (int)($_POST["user_id"] ?? 0);

            if ($user_id <= 0) {
                $error = "Invalid user account.";
            } elseif ($user_id === (int)$_SESSION["user_id"]) {
                $error = "You cannot delete your own account.";
            } else {

                $stmt = $pdo->prepare("
                    SELECT user_id, role, account_status
                    FROM users
                    WHERE user_id = ?
                ");
                $stmt->execute([$user_id]);
                $target = $stmt->fetch();

                if (!$target) {
                    $error = "User account not found.";
                } else {

                    // Prevent deleting the last active administrator.
                    if (
                        $target["role"] === "Admin" &&
                        $target["account_status"] === "Active"
                    ) {
                        $stmt = $pdo->query("
                            SELECT COUNT(*)
                            FROM users
                            WHERE role = 'Admin'
                              AND account_status = 'Active'
                        ");

                        if ((int)$stmt->fetchColumn() <= 1) {
                            $error = "You cannot delete the last active administrator.";
                        }
                    }

                    if ($error === "") {

                        try {
                            // trg_users_bd also blocks this at the database level.
                            $stmt = $pdo->prepare("
                                DELETE FROM users
                                WHERE user_id = ?
                            ");
                            $stmt->execute([$user_id]);

                            header("Location: users.php?success=deleted");
                            exit;

                        } catch (PDOException $e) {
                            $error = db_business_error($e)
                                ?? "Unable to delete the user account.";
                        }
                    }
                }
            }
        }

        else {
            $error = "Invalid action.";
        }
    }
}

// Success messages.
if (isset($_GET["success"])) {
    switch ($_GET["success"]) {
        case "added":
            $message = "User account successfully created.";
            break;
        case "status":
            $message = "Account status successfully updated.";
            break;
        case "deleted":
            $message = "User account successfully deleted.";
            break;
    }
}

// Retrieve all user accounts.
$stmt = $pdo->query("
    SELECT user_id, username, role, account_status, created_at
    FROM users
    ORDER BY user_id DESC
");

$users = $stmt->fetchAll();

$activePage = "users";

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>User Management | Solid Waste Management System</title>

    <link rel="stylesheet" href="assets/style.css">
    <script src="assets/app.js" defer></script>
</head>

<body>

    <?php include __DIR__ . "/includes/loader.php"; ?>

    <div class="app">

        <?php include __DIR__ . "/includes/sidebar.php"; ?>

        <main class="main">

            <?php
            render_page_header(
                "User Management",
                "Create accounts, manage user access, and monitor registered system users."
            );
            ?>

            <?php if ($message !== ""): ?>
                <div class="alert alert-success" role="status"><?= e($message) ?></div>
            <?php endif; ?>

            <?php if ($error !== ""): ?>
                <div class="alert alert-error" role="alert"><?= e($error) ?></div>
            <?php endif; ?>


            <!-- ADD USER FORM -->
            <section class="panel">

                <div class="panel-head">
                    <h2>Create new user</h2>
                    <p class="panel-note">
                        New accounts start as Active. Passwords are hashed before they are stored.
                    </p>
                </div>

                <form method="POST" action="users.php" data-loading-text="Creating account…">

                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_token"]) ?>">
                    <input type="hidden" name="action" value="add">

                    <div class="form-grid">

                        <div class="field">
                            <label for="username">Username</label>

                            <input
                                type="text"
                                name="username"
                                id="username"
                                placeholder="Enter username"
                                autocomplete="off"
                                minlength="3"
                                maxlength="30"
                                required
                            >
                        </div>

                        <div class="field">
                            <label for="password">Password</label>

                            <div class="password-wrap">
                                <input
                                    type="password"
                                    name="password"
                                    id="password"
                                    placeholder="At least 8 characters"
                                    autocomplete="new-password"
                                    minlength="8"
                                    required
                                >

                                <button
                                    type="button"
                                    class="password-toggle"
                                    data-toggle-password="password"
                                    aria-pressed="false"
                                >Show</button>
                            </div>
                        </div>

                        <div class="field">
                            <label for="role">User role</label>

                            <select name="role" id="role" required>
                                <option value="">Select role</option>
                                <option value="Admin">Admin</option>
                                <option value="Staff">Staff</option>
                            </select>
                        </div>

                    </div>

                    <button type="submit" class="btn btn-primary">
                        Create account
                    </button>

                </form>

            </section>


            <!-- REGISTERED USERS TABLE -->
            <section class="panel">

                <div class="panel-head">
                    <h2>Registered users</h2>
                </div>

                <div class="table-wrap">

                    <table class="data-table">

                        <thead>
                            <tr>
                                <th>User ID</th>
                                <th>Username</th>
                                <th>Role</th>
                                <th>Account status</th>
                                <th>Date created</th>
                                <th>Actions</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (count($users) > 0): ?>

                                <?php foreach ($users as $user): ?>

                                    <tr>

                                        <td><?= e($user["user_id"]) ?></td>

                                        <td><?= e($user["username"]) ?></td>

                                        <td>
                                            <span class="badge badge-<?= strtolower($user["role"]) === "admin" ? "admin" : "staff" ?>">
                                                <?= e($user["role"]) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <span class="badge badge-<?= strtolower($user["account_status"]) === "active" ? "active" : "inactive" ?>">
                                                <?= e($user["account_status"]) ?>
                                            </span>
                                        </td>

                                        <td class="nowrap">
                                            <?= $user["created_at"]
                                                ? e(date("M d, Y", strtotime($user["created_at"])))
                                                : "—" ?>
                                        </td>

                                        <td>

                                            <?php if ((int)$user["user_id"] !== (int)$_SESSION["user_id"]): ?>

                                                <div class="row-actions">

                                                    <!-- ACTIVATE / DEACTIVATE -->
                                                    <form method="POST" action="users.php" data-loading-text="Updating account…">

                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_token"]) ?>">
                                                        <input type="hidden" name="action" value="toggle">
                                                        <input type="hidden" name="user_id" value="<?= e($user["user_id"]) ?>">

                                                        <button type="submit" class="btn btn-ghost btn-sm">
                                                            <?= $user["account_status"] === "Active" ? "Deactivate" : "Activate" ?>
                                                        </button>

                                                    </form>

                                                    <!-- DELETE -->
                                                    <form
                                                        method="POST"
                                                        action="users.php"
                                                        data-loading-text="Deleting account…"
                                                        onsubmit="return confirm('Are you sure you want to delete this user account?');"
                                                    >

                                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_token"]) ?>">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="user_id" value="<?= e($user["user_id"]) ?>">

                                                        <button type="submit" class="btn btn-danger btn-sm">
                                                            Delete
                                                        </button>

                                                    </form>

                                                </div>

                                            <?php else: ?>

                                                <span class="muted">Current account</span>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>
                                    <td colspan="6" class="empty-row">
                                        No user accounts found.
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        </main>

    </div>

</body>
</html>
