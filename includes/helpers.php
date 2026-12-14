<?php

/**
 * Shared helpers used by every page.
 * Works with the stored routines in database/routines.sql.
 */

// Safely display text inside HTML.
if (!function_exists("e")) {
    function e($value): string
    {
        return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
    }
}

// Tell the database triggers who is making changes, so the activity log
// can record the username. Call once after config/database.php is loaded.
function db_set_actor(PDO $pdo): void
{
    $stmt = $pdo->prepare("SET @app_user = ?");
    $stmt->execute([(string)($_SESSION["username"] ?? "system")]);
}

// Run a CALL statement that returns one result set and return its rows.
function db_call_rows(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    return $rows;
}

// Run a CALL statement that returns no rows (insert, update, delete).
function db_call(PDO $pdo, string $sql, array $params = []): void
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $stmt->closeCursor();
}

// Triggers and procedures report business-rule problems with
// SIGNAL SQLSTATE '45000'. This returns that readable message,
// or null for any other database error.
function db_business_error(PDOException $e): ?string
{
    $info = $e->errorInfo ?? [];

    if (($info[0] ?? "") === "45000" && !empty($info[2])) {
        return (string)$info[2];
    }

    return null;
}

// Coloured status pill: Scheduled, Ongoing, Completed or Cancelled.
function status_badge(string $status): string
{
    $known = ["scheduled", "ongoing", "completed", "cancelled"];
    $key = strtolower($status);

    if (!in_array($key, $known, true)) {
        $key = "scheduled";
    }

    return '<span class="badge badge-' . $key . '">' . e($status) . '</span>';
}

// Page title block with the signed-in user on the right.
function render_page_header(string $title, string $subtitle = ""): void
{
    $role = (string)($_SESSION["role"] ?? "");
    $roleClass = strtolower($role) === "admin" ? "admin" : "staff";

    echo '<header class="page-header"><div><h1>' . e($title) . '</h1>';

    if ($subtitle !== "") {
        echo '<p>' . e($subtitle) . '</p>';
    }

    echo '</div><div class="who"><span class="who-name">'
        . e($_SESSION["username"] ?? "")
        . '</span><span class="badge badge-' . $roleClass . '">'
        . e($role)
        . '</span></div></header>';
}
