<?php

session_start();

require_once __DIR__ . "/config/database.php";


if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit;
}

$error = "";
$username = "";


if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $username = trim($_POST["username"] ?? "");
    $password = $_POST["password"] ?? "";


    $sql = "SELECT * FROM users
            WHERE username = ?
            AND account_status = 'Active'";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$username]);

    $user = $stmt->fetch();

    // Verify the password
    if ($user && password_verify($password, $user["password_hash"])) {

        session_regenerate_id(true);

        $_SESSION["user_id"] = $user["user_id"];
        $_SESSION["username"] = $user["username"];
        $_SESSION["role"] = $user["role"];

        header("Location: dashboard.php");
        exit;

    } else {
        $error = "Invalid username or password.";
    }
}

$loaderHidden = true;

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Login | Solid Waste Management System</title>

    <link rel="stylesheet" href="assets/style.css">
    <script src="assets/app.js" defer></script>
</head>

<body>

    <?php include __DIR__ . "/includes/loader.php"; ?>

    <main class="login-page login-delivery-page">
        <section class="login-stage login-delivery-stage" aria-label="Solid Waste Management System login">
            <div class="login-road" aria-hidden="true"></div>

            <div class="delivery-unit">
                <section class="login-panel" aria-label="Login panel">
                    <form method="POST" action="" class="login-form" data-loading-text="Signing in…">
                        <p class="cargo-label">SOLID WASTE MANAGEMENT SYSTEM</p>
                        <h2>Administrator / Staff Login</h2>

                        <?php if ($error !== ""): ?>
                            <div class="alert alert-error" role="alert">
                                <?php echo htmlspecialchars($error); ?>
                            </div>
                        <?php endif; ?>

                        <div class="field">
                            <label for="username">Username</label>
                            <input
                                type="text"
                                id="username"
                                name="username"
                                placeholder="Enter your username"
                                autocomplete="username"
                                value="<?php echo htmlspecialchars($username); ?>"
                                required
                                <?php echo $error !== "" ? "autofocus" : ""; ?>
                            >
                        </div>

                        <div class="field">
                            <label for="password">Password</label>
                            <div class="password-wrap">
                                <input
                                    type="password"
                                    id="password"
                                    name="password"
                                    placeholder="Enter your password"
                                    autocomplete="current-password"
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

                        <button type="submit" class="btn btn-primary">Login</button>
                        <p class="login-footer">Solid Waste Collection Scheduling and Monitoring System</p>
                    </form>
                </section>

                <div class="login-truck" aria-hidden="true">
                    <?php include __DIR__ . "/includes/truck.php"; ?>
                </div>
            </div>
        </section>
    </main>

</body>
</html>
