<?php

require_once "includes/auth.php";
require_once "config/database.php";
require_once "includes/helpers.php";

// Only Admin and Staff can access monitoring.
if (!in_array($_SESSION["role"] ?? "", ["Admin", "Staff"], true)) {
    http_response_code(403);
    die("Access denied. Only administrators and staff can access collection monitoring.");
}

// Triggers record this name in the activity log.
db_set_actor($pdo);

// Create CSRF token.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

$allowedStatuses = ["Scheduled", "Ongoing", "Completed", "Cancelled"];

// Handle update or delete submission.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $token)) {

        $error = "Invalid request. Please refresh the page and try again.";

    } else {

        $action = $_POST["action"] ?? "update";
        $run_id = trim($_POST["run_id"] ?? "");

        // ==========================================
        // DELETE COLLECTION RECORD
        // ==========================================
        if ($action === "delete") {

            // Only Admin can delete collection records.
            if (($_SESSION["role"] ?? "") !== "Admin") {

                http_response_code(403);
                die("Access denied. Only administrators can delete collection records.");

            } elseif ($run_id === "") {

                $error = "Invalid collection record.";

            } else {

                try {

                    // Deletes the crew assignments and the run in one transaction.
                    db_call($pdo, "CALL sp_delete_collection_run(?)", [$run_id]);

                    header("Location: monitoring.php?deleted=1");
                    exit;

                } catch (PDOException $e) {

                    $error = db_business_error($e)
                        ?? "Unable to delete the collection record. Please try again.";
                }
            }

        // ==========================================
        // UPDATE COLLECTION RECORD
        // ==========================================
        } elseif ($action === "update") {

            $run_status = $_POST["run_status"] ?? "";
            $weight_input = trim($_POST["collected_weight_tons"] ?? "");
            $completion_time = trim($_POST["completion_time"] ?? "");

            if ($run_id === "" || !in_array($run_status, $allowedStatuses, true)) {

                $error = "Please provide a valid collection run and status.";

            } elseif ($run_status === "Completed") {

                if (
                    $weight_input === "" ||
                    !is_numeric($weight_input) ||
                    (float)$weight_input < 0
                ) {

                    $error = "Please enter a valid collected weight.";

                } elseif (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $completion_time)) {

                    $error = "Please enter a valid completion time.";
                }
            }

            if ($error === "") {

                // Weight and time only apply to completed runs.
                $weight = $run_status === "Completed"
                    ? number_format((float)$weight_input, 2, ".", "")
                    : null;

                $time = $run_status === "Completed" ? $completion_time : null;

                try {

                    // The procedure validates; triggers enforce vehicle capacity,
                    // re-check availability and write the activity log.
                    db_call(
                        $pdo,
                        "CALL sp_update_collection_run(?, ?, ?, ?)",
                        [$run_id, $run_status, $weight, $time]
                    );

                    header("Location: monitoring.php?updated=1");
                    exit;

                } catch (PDOException $e) {

                    $error = db_business_error($e)
                        ?? "Unable to update the collection record. Please try again.";
                }
            }

        } else {

            $error = "Invalid action requested.";
        }
    }
}

// ==========================================
// SUCCESS MESSAGES
// ==========================================

if (isset($_GET["updated"])) {
    $message = "Collection record successfully updated.";
}

if (isset($_GET["deleted"])) {
    $message = "Collection record successfully deleted.";
}

// ==========================================
// GET COLLECTION RECORDS, INCLUDING ZONES
// fn_run_load_percent() is a stored function (database/routines.sql).
// ==========================================

$sql = "
    SELECT
        cr.run_id,
        cr.scheduled_date,
        cr.run_status,
        cr.collected_weight_tons,
        cr.completion_time,

        r.route_name,
        v.vehicle_id,
        v.capacity_tons,
        p.full_name AS driver_name,

        fn_run_load_percent(cr.run_id) AS load_pct,

        GROUP_CONCAT(
            DISTINCT COALESCE(NULLIF(c.full_name, ''), c.personnel_id)
            ORDER BY c.personnel_id
            SEPARATOR ', '
        ) AS crew_members,

        GROUP_CONCAT(
            DISTINCT z.zone_name
            ORDER BY z.zone_id
            SEPARATOR ', '
        ) AS zones_covered

    FROM collection_runs cr

    LEFT JOIN routes r ON cr.route_id = r.route_id
    LEFT JOIN vehicles v ON cr.vehicle_id = v.vehicle_id
    LEFT JOIN personnel p ON cr.driver_id = p.personnel_id
    LEFT JOIN run_crew rc ON cr.run_id = rc.run_id
    LEFT JOIN personnel c ON rc.personnel_id = c.personnel_id
    LEFT JOIN route_zones rz ON cr.route_id = rz.route_id
    LEFT JOIN zones z ON rz.zone_id = z.zone_id

    GROUP BY
        cr.run_id,
        cr.scheduled_date,
        cr.run_status,
        cr.collected_weight_tons,
        cr.completion_time,
        r.route_name,
        v.vehicle_id,
        v.capacity_tons,
        p.full_name

    ORDER BY cr.scheduled_date DESC, cr.run_id DESC
";

$runs = $pdo->query($sql)->fetchAll();

// ==========================================
// FIND SELECTED RECORD
// ==========================================

$selected_run = null;
$edit_id = trim($_GET["edit"] ?? $_POST["run_id"] ?? "");

if ($edit_id !== "") {

    foreach ($runs as $run) {
        if ($run["run_id"] === $edit_id) {
            $selected_run = $run;
            break;
        }
    }

    if ($selected_run === null) {

        $error = "The selected collection record could not be found.";

    } elseif ($_SERVER["REQUEST_METHOD"] === "POST" && $error !== "") {

        // Preserve entered values after validation errors.
        if (in_array($_POST["run_status"] ?? "", $allowedStatuses, true)) {
            $selected_run["run_status"] = $_POST["run_status"];
        }

        $selected_run["collected_weight_tons"] =
            $_POST["collected_weight_tons"] ?? $selected_run["collected_weight_tons"];

        $selected_run["completion_time"] =
            $_POST["completion_time"] ?? $selected_run["completion_time"];
    }
}

$activePage = "monitoring";

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Collection Monitoring | Solid Waste Management System</title>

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
                "Collection Monitoring",
                "View collection activities and update their status, collected weight, and completion time."
            );
            ?>

            <?php if ($message !== ""): ?>
                <div class="alert alert-success" role="status"><?= e($message) ?></div>
            <?php endif; ?>

            <?php if ($error !== ""): ?>
                <div class="alert alert-error" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <section class="panel">

                <div class="panel-head">
                    <h2>Collection records</h2>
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
                                <th>Driver</th>
                                <th>Crew members</th>
                                <th>Status</th>
                                <th>Collected weight</th>
                                <th>Completion time</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (count($runs) > 0): ?>

                                <?php foreach ($runs as $run): ?>

                                    <tr>

                                        <td class="nowrap"><?= e($run["run_id"]) ?></td>

                                        <td class="nowrap">
                                            <?= e(date("M d, Y", strtotime($run["scheduled_date"]))) ?>
                                        </td>

                                        <td><?= e($run["route_name"]) ?></td>

                                        <td><?= e($run["zones_covered"] ?: "No zones assigned") ?></td>

                                        <td><?= e($run["vehicle_id"]) ?></td>

                                        <td><?= e($run["driver_name"]) ?></td>

                                        <td><?= e($run["crew_members"] ?: "No crew assigned") ?></td>

                                        <td><?= status_badge((string)$run["run_status"]) ?></td>

                                        <td>

                                            <?php if ($run["collected_weight_tons"] !== null): ?>

                                                <div class="weight-cell">

                                                    <span class="nowrap">
                                                        <?= e(number_format((float)$run["collected_weight_tons"], 2)) ?> tons
                                                    </span>

                                                    <?php if ($run["load_pct"] !== null): ?>

                                                        <?php $pct = max(0, min(100, (float)$run["load_pct"])); ?>

                                                        <span class="meter" aria-hidden="true">
                                                            <span
                                                                class="meter-fill<?= $pct >= 90 ? " is-high" : "" ?>"
                                                                style="--p: <?= number_format($pct, 1, ".", "") ?>%"
                                                            ></span>
                                                        </span>

                                                        <span class="meter-caption">
                                                            <?= e(number_format((float)$run["load_pct"], 0)) ?>% of
                                                            <?= e($run["capacity_tons"]) ?>-ton capacity
                                                        </span>

                                                    <?php endif; ?>

                                                </div>

                                            <?php else: ?>

                                                <span class="muted">—</span>

                                            <?php endif; ?>

                                        </td>

                                        <td class="nowrap">

                                            <?php if (!empty($run["completion_time"])): ?>
                                                <?= e(date("h:i A", strtotime($run["completion_time"]))) ?>
                                            <?php else: ?>
                                                <span class="muted">—</span>
                                            <?php endif; ?>

                                        </td>

                                        <td>
                                            <a
                                                class="btn btn-ghost btn-sm"
                                                href="monitoring.php?edit=<?= urlencode($run["run_id"]) ?>#update-form"
                                            >
                                                Update
                                            </a>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>
                                    <td colspan="11" class="empty-row">
                                        No collection records found.
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

            <?php if ($selected_run !== null): ?>

                <section class="panel update-panel" id="update-form">

                    <div class="panel-head">

                        <div>
                            <h2>Update collection record</h2>
                            <p class="panel-note">
                                Editing collection run
                                <strong><?= e($selected_run["run_id"]) ?></strong>
                            </p>
                        </div>

                        <a href="monitoring.php" class="btn btn-ghost btn-sm">Close</a>

                    </div>

                    <form
                        method="POST"
                        action="monitoring.php"
                        id="updateCollectionForm"
                    >

                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_token"]) ?>">
                        <input type="hidden" name="run_id" value="<?= e($selected_run["run_id"]) ?>">

                        <div class="form-grid">

                            <div class="field">
                                <label for="run_status">Collection status</label>

                                <select name="run_status" id="run_status" required>

                                    <option value="">Select status</option>

                                    <?php foreach ($allowedStatuses as $status): ?>
                                        <option
                                            value="<?= e($status) ?>"
                                            <?= ($selected_run["run_status"] === $status) ? "selected" : "" ?>
                                        >
                                            <?= e($status) ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </div>

                            <div class="field" id="weightField">
                                <label for="collected_weight_tons">Collected weight (tons)</label>

                                <input
                                    type="number"
                                    name="collected_weight_tons"
                                    id="collected_weight_tons"
                                    min="0"
                                    step="0.01"
                                    placeholder="Example: 2.80"
                                    value="<?= $selected_run["collected_weight_tons"] !== null
                                        ? e($selected_run["collected_weight_tons"])
                                        : "" ?>"
                                >
                            </div>

                            <div class="field" id="timeField">
                                <label for="completion_time">Completion time</label>

                                <input
                                    type="time"
                                    name="completion_time"
                                    id="completion_time"
                                    value="<?= !empty($selected_run["completion_time"])
                                        ? e(substr($selected_run["completion_time"], 0, 5))
                                        : "" ?>"
                                >
                            </div>

                        </div>

                        <div class="form-actions">

                            <button
                                type="submit"
                                name="action"
                                value="update"
                                class="btn btn-primary"
                            >
                                Save update
                            </button>

                            <button type="button" class="btn btn-ghost" id="clearFormBtn">
                                Clear form
                            </button>

                            <!-- DELETE RECORD: ADMIN ONLY -->
                            <?php if (($_SESSION["role"] ?? "") === "Admin"): ?>

                                <button
                                    type="submit"
                                    name="action"
                                    value="delete"
                                    class="btn btn-danger"
                                    onclick="return confirm('Are you sure you want to permanently delete collection run <?= e($selected_run["run_id"]) ?>? This action cannot be undone.');"
                                >
                                    Delete record
                                </button>

                            <?php endif; ?>

                        </div>

                        <p class="form-note">
                            Collected weight and completion time are required when the status is
                            Completed, and are cleared for any other status.
                        </p>

                    </form>

                </section>

            <?php endif; ?>

        </main>

    </div>

    <script>

        (function () {

            const status = document.getElementById("run_status");
            const weight = document.getElementById("collected_weight_tons");
            const time = document.getElementById("completion_time");
            const clearButton = document.getElementById("clearFormBtn");

            if (!status) { return; }

            // Weight and time only apply to completed runs.
            function syncFields() {

                const completed = status.value === "Completed";

                [weight, time].forEach(function (input) {
                    input.disabled = !completed;
                    input.closest(".field").classList.toggle("is-muted", !completed);
                });
            }

            status.addEventListener("change", syncFields);

            clearButton.addEventListener("click", function () {
                status.value = "";
                weight.value = "";
                time.value = "";
                syncFields();
            });

            syncFields();

        })();

    </script>

</body>
</html>
