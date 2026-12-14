<?php
// Shared sidebar. Set $activePage before including:
// "dashboard", "schedules", "monitoring" or "users".
$activePage = $activePage ?? "";
$isAdmin = ($_SESSION["role"] ?? "") === "Admin";

$icons = [
    "dashboard"  => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
    "schedules"  => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
    "monitoring" => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
    "users"      => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6M16 4.8a3.5 3.5 0 0 1 0 6.4M18 14.4c2.2.7 3.5 2.6 3.5 5.6"/>',
    "logout"     => '<path d="M9 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h4M16 8l4 4-4 4M20 12H9"/>',
];

$links = [
    "dashboard"  => ["dashboard.php", "Dashboard"],
    "schedules"  => ["schedules.php", "Collection Scheduling"],
    "monitoring" => ["monitoring.php", "Collection Monitoring"],
];

if ($isAdmin) {
    $links["users"] = ["users.php", "User Management"];
}
?>
<aside class="sidebar" id="app-sidebar">

    <div class="brand">
        <div class="brand-truck">
            <?php include __DIR__ . "/truck.php"; ?>
        </div>
        <h2>Solid Waste</h2>
        <p>Management System</p>
    </div>

    <nav class="nav" aria-label="Main">

        <?php foreach ($links as $key => $link): ?>
            <a
                href="<?= e($link[0]) ?>"
                <?= $activePage === $key ? 'class="active" aria-current="page"' : "" ?>
            >
                <svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$key] ?></svg>
                <?= e($link[1]) ?>
            </a>
        <?php endforeach; ?>

        <a href="logout.php" class="nav-logout" data-loading-text="Signing out…">
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons["logout"] ?></svg>
            Logout
        </a>

    </nav>

</aside>
<button class="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
<button
    class="sidebar-toggle"
    type="button"
    aria-label="Open navigation"
    aria-controls="app-sidebar"
    aria-expanded="false"
    hidden
>
    <svg viewBox="0 0 24 24" aria-hidden="true">
        <path class="menu-icon" d="M4 6h16M4 12h16M4 18h16"/>
        <path class="close-icon" d="m6 6 12 12M18 6 6 18"/>
    </svg>
</button>
