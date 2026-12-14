
<?php

$host = getenv("DB_HOST") ?: getenv("MYSQLHOST") ?: "localhost";
$port = getenv("DB_PORT") ?: getenv("MYSQLPORT") ?: "3306";
$dbname = getenv("DB_NAME") ?: getenv("MYSQLDATABASE") ?: "solid_waste_db";
$username = getenv("DB_USER") ?: getenv("MYSQLUSER") ?: "root";
$password = getenv("DB_PASSWORD");
if ($password === false) {
    $password = getenv("MYSQLPASSWORD") ?: "";
}

try {
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Database connection failed: " . $e->getMessage());
    http_response_code(500);
    die("Database connection failed.");
}

?>
