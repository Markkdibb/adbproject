<?php
/**
 * Authentication and authorization helpers.
 * Include this file at the top of every page that requires a signed-in user.
 */

// Start the session only if it has not already been started.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Redirect guests to the login page.
if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit;
}

/**
 * Require the current user to have the Admin role.
 * Call this after including auth.php.
 */
if (!function_exists("requireAdmin")) {
    function requireAdmin(): void
    {
        if (($_SESSION["role"] ?? "") !== "Admin") {
            http_response_code(403);
            exit("Access denied. This page is restricted to administrators.");
        }
    }
}
