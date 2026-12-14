<?php

require_once "includes/auth.php";
require_once "config/database.php";
require_once "includes/helpers.php";

$isAdmin = ($_SESSION["role"] ?? "") === "Admin";

$setupError = "";
$summary = [];
$recentRuns = [];
$activity = [];

try {

    $rows = db_call_rows($pdo, "CALL sp_get_dashboard_summary()");
    $summary = $rows[0] ?? [];

    $recentRuns = db_call_rows($pdo, "CALL sp_get_recent_runs(?)", [5]);

    if ($isAdmin) {
        $activity = db_call_rows($pdo, "CALL sp_get_recent_activity(?)", [6]);
    }

} catch (PDOException $e) {

    error_log("Dashboard query failed: " . $e->getMessage());

    $setupError = "Some dashboard data could not be loaded. "
        . "Make sure database/routines.sql has been imported into this database.";
}

$totalRuns = (int)($summary["total_runs"] ?? 0);
$completedRuns = (int)($summary["completed_runs"] ?? 0);
$scheduledRuns = (int)($summary["scheduled_runs"] ?? 0);
$cancelledRuns = (int)($summary["cancelled_runs"] ?? 0);
$totalWeight = (float)($summary["total_weight"] ?? 0);

$completionRate = max(0, min(100, (float)($summary["completion_rate"] ?? 0)));
$countedRuns = $totalRuns - $cancelledRuns;

$activePage = "dashboard";

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Dashboard | Solid Waste Management System</title>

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
                "Dashboard",
                "Welcome, " . ($_SESSION["username"] ?? "")
            );
            ?>

            <?php if ($setupError !== ""): ?>
                <div class="alert alert-warning" role="alert">
                    <?= e($setupError) ?>
                </div>
            <?php endif; ?>

            <!-- SUMMARY -->
            <section class="stat-row" aria-label="Summary">

                <div class="stat">
                    <div class="stat-value"><?= $totalRuns ?></div>
                    <div class="stat-label">Total collection runs</div>
                </div>

                <div class="stat">
                    <div class="stat-value"><?= $completedRuns ?></div>
                    <div class="stat-label dot-completed">Completed runs</div>
                </div>

                <div class="stat">
                    <div class="stat-value"><?= $scheduledRuns ?></div>
                    <div class="stat-label dot-scheduled">Scheduled runs</div>
                </div>

                <div class="stat">
                    <div class="stat-value">
                        <?= number_format($totalWeight, 2) ?> <small>tons</small>
                    </div>
                    <div class="stat-label">Total waste collected</div>
                </div>

            </section>

            <!-- COLLECTION PROGRESS -->
            <section class="panel" aria-label="Collection progress">

                <div class="panel-head">
                    <div>
                        <h2>Collection progress</h2>
                        <p class="panel-note">
                            <?= $completedRuns ?> of <?= max(0, $countedRuns) ?>
                            runs completed (cancelled runs are not counted)
                        </p>
                    </div>

                    <div class="route-percent">
                        <?= number_format($completionRate, 0) ?>%
                    </div>
                </div>

                <div class="route-track" style="--p: <?= number_format($completionRate, 1, ".", "") ?>%">
                    <div class="route-fill"></div>

                    <div class="route-truck">
                        <?php include __DIR__ . "/includes/truck.php"; ?>
                    </div>
                </div>

            </section>

            <!-- RECENT COLLECTION RUNS -->
            <section class="panel">

                <div class="panel-head">
                    <h2>Recent collection runs</h2>
                </div>

                <div class="table-wrap">

                    <table class="data-table">

                        <thead>
                            <tr>
                                <th>Run ID</th>
                                <th>Date</th>
                                <th>Route</th>
                                <th>Zones covered</th>
                                <th>Vehicle</th>
                                <th>Weight (tons)</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (count($recentRuns) > 0): ?>

                                <?php foreach ($recentRuns as $run): ?>

                                    <tr>
                                        <td class="nowrap"><?= e($run["run_id"]) ?></td>
                                        <td class="nowrap"><?= e($run["scheduled_date"]) ?></td>
                                        <td><?= e($run["route_name"]) ?></td>
                                        <td><?= e($run["zones_covered"] ?? "No zones assigned") ?></td>
                                        <td><?= e($run["vehicle_id"]) ?></td>
                                        <td class="nowrap">
                                            <?= $run["collected_weight_tons"] !== null
                                                ? e(number_format((float)$run["collected_weight_tons"], 2))
                                                : '<span class="muted">Not recorded</span>' ?>
                                        </td>
                                        <td><?= status_badge((string)$run["run_status"]) ?></td>
                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>
                                    <td colspan="7" class="empty-row">
                                        No collection runs yet. Create one under Collection Scheduling.
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

            <!-- ACTIVITY LOG (administrators) -->
            <?php if ($isAdmin): ?>

                <section class="panel">

                    <div class="panel-head">
                        <h2>Recent activity</h2>
                        <p class="panel-note">Recorded automatically by database triggers.</p>
                    </div>

                    <?php if (count($activity) > 0): ?>

                        <ul class="activity-list">

                            <?php foreach ($activity as $entry): ?>

                                <li>
                                    <strong><?= e($entry["entity_id"]) ?></strong>
                                    <?= e(str_replace("_", " ", (string)$entry["action"])) ?>

                                    <?php if (!empty($entry["details"])): ?>
                                        <p class="activity-detail"><?= e($entry["details"]) ?></p>
                                    <?php endif; ?>

                                    <p class="activity-meta">
                                        By <?= e($entry["performed_by"]) ?>,
                                        <?= e(date("M j, g:i A", strtotime((string)$entry["performed_at"]))) ?>
                                    </p>
                                </li>

                            <?php endforeach; ?>

                        </ul>

                    <?php else: ?>

                        <p class="panel-note">
                            No activity recorded yet. Schedule or update a run and it will appear here.
                        </p>

                    <?php endif; ?>

                </section>

            <?php endif; ?>

        </main>

    </div>

</body>
</html>
