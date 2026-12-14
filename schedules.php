<?php

require_once "includes/auth.php";
require_once "includes/helpers.php";

// Only admin can access.
if (($_SESSION["role"] ?? "") !== "Admin") {
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Access Denied | Solid Waste Management System</title>
        <link rel="stylesheet" href="assets/style.css">
    </head>
    <body class="denied-page">
        <div class="denied">
            <h1>bawal ka dereh</h1>

            <p>
                gina dili para sa mga sama nimo ang pag anhi diri
                <br><br>
                This section is restricted to administrators only.
                Please return to your dashboard.
            </p>

            <a href="dashboard.php" class="btn btn-primary">balik sa gi gikanan</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

require_once "config/database.php";

db_set_actor($pdo);

$error = "";
$success = "";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}


if (isset($_GET["action"]) && $_GET["action"] === "availability") {

    header("Content-Type: application/json");

    $date = $_GET["date"] ?? "";
    $dateObject = DateTime::createFromFormat("!Y-m-d", $date);

    if (!$dateObject || $dateObject->format("Y-m-d") !== $date) {
        http_response_code(400);
        echo json_encode(["error" => "Invalid date."]);
        exit;
    }

    $unavailable = ["vehicles" => [], "drivers" => [], "crew" => []];
    $typeMap = ["vehicle" => "vehicles", "driver" => "drivers", "crew" => "crew"];

    try {

        $rows = db_call_rows($pdo, "CALL sp_get_unavailable_resources(?)", [$date]);

        foreach ($rows as $row) {
            if (isset($typeMap[$row["resource_type"]])) {
                $unavailable[$typeMap[$row["resource_type"]]][] = (string)$row["resource_id"];
            }
        }

    } catch (PDOException $e) {

        error_log("Availability check failed: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(["error" => "Unable to check availability."]);
        exit;
    }

    echo json_encode($unavailable);
    exit;
}

$routes = $pdo->query(
    "SELECT route_id, route_name FROM routes ORDER BY route_name"
)->fetchAll();


$routeZones = [];

$zoneRows = $pdo->query(
    "SELECT rz.route_id, z.zone_id, z.zone_name
     FROM route_zones rz
     INNER JOIN zones z ON rz.zone_id = z.zone_id
     ORDER BY rz.route_id, z.zone_id"
)->fetchAll();

foreach ($zoneRows as $zone) {
    $routeZones[$zone["route_id"]][] = $zone["zone_name"];
}

$vehicles = $pdo->query(
    "SELECT vehicle_id, capacity_tons FROM vehicles ORDER BY vehicle_id"
)->fetchAll();

$drivers = $pdo->query(
    "SELECT personnel_id, full_name
     FROM personnel
     WHERE personnel_role = 'Driver'
     ORDER BY full_name"
)->fetchAll();

$crewMembers = $pdo->query(
    "SELECT personnel_id,
            COALESCE(NULLIF(full_name, ''), personnel_id) AS display_name
     FROM personnel
     WHERE personnel_role = 'Crew'
     ORDER BY personnel_id"
)->fetchAll();


$old = [
    "run_id" => "",
    "scheduled_date" => "",
    "route_id" => "",
    "vehicle_id" => "",
    "driver_id" => "",
    "crew_ids" => [],
];

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {

        $error = "Invalid form submission. Please refresh the page.";

    } else {

        $old["run_id"] = trim($_POST["run_id"] ?? "");
        $old["scheduled_date"] = (string)($_POST["scheduled_date"] ?? "");
        $old["route_id"] = (string)($_POST["route_id"] ?? "");
        $old["vehicle_id"] = (string)($_POST["vehicle_id"] ?? "");
        $old["driver_id"] = (string)($_POST["driver_id"] ?? "");

        
        $crewIds = [];

        if (is_array($_POST["crew_ids"] ?? null)) {
            foreach ($_POST["crew_ids"] as $crewId) {
                if (is_string($crewId) && trim($crewId) !== "" && strpos($crewId, ",") === false) {
                    $crewIds[] = trim($crewId);
                }
            }
        }

        $crewIds = array_values(array_unique($crewIds));
        $old["crew_ids"] = $crewIds;

        $date = DateTime::createFromFormat("!Y-m-d", $old["scheduled_date"]);

        if (
            $old["run_id"] === "" ||
            $old["scheduled_date"] === "" ||
            $old["route_id"] === "" ||
            $old["vehicle_id"] === "" ||
            $old["driver_id"] === "" ||
            count($crewIds) === 0
        ) {

            $error = "Please complete all required fields and select at least one crew member.";

        } elseif (strlen($old["run_id"]) > 50) {

            $error = "Run ID must be 50 characters or fewer.";

        } elseif (!$date || $date->format("Y-m-d") !== $old["scheduled_date"]) {

            $error = "Please enter a valid collection date.";

        } else {

            try {

                db_call(
                    $pdo,
                    "CALL sp_schedule_collection_run(?, ?, ?, ?, ?, ?)",
                    [
                        $old["run_id"],
                        $old["scheduled_date"],
                        $old["route_id"],
                        $old["vehicle_id"],
                        $old["driver_id"],
                        implode(",", $crewIds),
                    ]
                );

                $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                header("Location: schedules.php?created=1");
                exit;

            } catch (PDOException $e) {

                $error = db_business_error($e)
                    ?? "Unable to create the schedule. Please check your entries and try again.";

                if (db_business_error($e) === null) {
                    error_log("Schedule creation failed: " . $e->getMessage());
                }
            }
        }
    }
}

if (isset($_GET["created"])) {
    $success = "Collection schedule created successfully!";
}


$schedules = $pdo->query(
    "SELECT
        cr.run_id,
        cr.scheduled_date,
        r.route_name,
        cr.vehicle_id,
        p.full_name AS driver_name,

        GROUP_CONCAT(
            DISTINCT COALESCE(NULLIF(crew.full_name, ''), crew.personnel_id)
            ORDER BY crew.personnel_id
            SEPARATOR ', '
        ) AS crew_members,

        GROUP_CONCAT(
            DISTINCT z.zone_name
            ORDER BY z.zone_id
            SEPARATOR ', '
        ) AS zones_covered,

        cr.run_status

     FROM collection_runs cr
     JOIN routes r ON cr.route_id = r.route_id
     JOIN vehicles v ON cr.vehicle_id = v.vehicle_id
     JOIN personnel p ON cr.driver_id = p.personnel_id
     LEFT JOIN run_crew rc ON cr.run_id = rc.run_id
     LEFT JOIN personnel crew ON rc.personnel_id = crew.personnel_id
     LEFT JOIN route_zones rz ON cr.route_id = rz.route_id
     LEFT JOIN zones z ON rz.zone_id = z.zone_id

     GROUP BY
        cr.run_id,
        cr.scheduled_date,
        cr.route_id,
        r.route_name,
        cr.vehicle_id,
        p.full_name,
        cr.run_status

     ORDER BY cr.scheduled_date DESC, cr.run_id DESC"
)->fetchAll();

$routeZonesJson = json_encode(
    $routeZones,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
);

$activePage = "schedules";

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Collection Scheduling | Solid Waste Management System</title>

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
                "Collection Scheduling",
                "Create and manage waste collection schedules."
            );
            ?>

            <!-- SCHEDULING FORM -->
            <section class="panel">

                <div class="panel-head">
                    <h2>Create new collection schedule</h2>
                </div>

                <?php if ($error !== ""): ?>
                    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
                <?php endif; ?>

                <?php if ($success !== ""): ?>
                    <div class="alert alert-success" role="status"><?= e($success) ?></div>
                <?php endif; ?>

                <form method="POST" action="schedules.php" data-loading-text="Saving schedule…">

                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_token"]) ?>">

                    <div class="form-grid">

                        <!-- RUN ID -->
                        <div class="field">
                            <label for="run_id">Run ID</label>

                            <input
                                type="text"
                                id="run_id"
                                name="run_id"
                                maxlength="50"
                                placeholder="Example: RUN-07"
                                value="<?= e($old["run_id"]) ?>"
                                required
                            >
                        </div>

                        <!-- SCHEDULED DATE -->
                        <div class="field">
                            <label for="scheduled_date">Scheduled date</label>

                            <input
                                type="date"
                                id="scheduled_date"
                                name="scheduled_date"
                                value="<?= e($old["scheduled_date"]) ?>"
                                required
                            >

                            <small class="field-hint" id="availabilityHint">
                                <svg class="spinner" viewBox="0 0 24 24" aria-hidden="true">
                                    <path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 3v6h-6"/>
                                </svg>
                                <span id="availabilityText">
                                    Booked vehicles, drivers and crew are greyed out once you pick a date.
                                </span>
                            </small>
                        </div>

                        <!-- ROUTE -->
                        <div class="field">
                            <label for="route_id">Collection route</label>

                            <select id="route_id" name="route_id" required>

                                <option value="">Select route</option>

                                <?php foreach ($routes as $route): ?>
                                    <option
                                        value="<?= e($route["route_id"]) ?>"
                                        <?= $old["route_id"] === (string)$route["route_id"] ? "selected" : "" ?>
                                    >
                                        <?= e($route["route_id"] . " - " . $route["route_name"]) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <div class="zones-preview">
                                <strong>Zones covered</strong>

                                <div id="zones-list">
                                    <span class="zone-message">
                                        Select a collection route to view its assigned zones.
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- VEHICLE -->
                        <div class="field">
                            <label for="vehicle_id">Collection vehicle</label>

                            <select id="vehicle_id" name="vehicle_id" required>

                                <option value="">Select vehicle</option>

                                <?php foreach ($vehicles as $vehicle): ?>
                                    <option
                                        value="<?= e($vehicle["vehicle_id"]) ?>"
                                        <?= $old["vehicle_id"] === (string)$vehicle["vehicle_id"] ? "selected" : "" ?>
                                    >
                                        <?= e($vehicle["vehicle_id"]) ?>
                                        (<?= e($vehicle["capacity_tons"]) ?> tons)
                                    </option>
                                <?php endforeach; ?>

                            </select>
                        </div>

                        <!-- DRIVER -->
                        <div class="field">
                            <label for="driver_id">Driver</label>

                            <select id="driver_id" name="driver_id" required>

                                <option value="">Select driver</option>

                                <?php foreach ($drivers as $driver): ?>
                                    <option
                                        value="<?= e($driver["personnel_id"]) ?>"
                                        <?= $old["driver_id"] === (string)$driver["personnel_id"] ? "selected" : "" ?>
                                    >
                                        <?= e($driver["full_name"]) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>
                        </div>

                    </div>

                    <!-- CREW MEMBERS -->
                    <div class="field crew-field">

                        <span class="field-label">Crew members</span>

                        <div class="crew-grid">

                            <?php foreach ($crewMembers as $crew): ?>

                                <label class="crew-chip">
                                    <input
                                        type="checkbox"
                                        name="crew_ids[]"
                                        value="<?= e($crew["personnel_id"]) ?>"
                                        <?= in_array((string)$crew["personnel_id"], $old["crew_ids"], true) ? "checked" : "" ?>
                                    >
                                    <?= e($crew["display_name"]) ?>
                                </label>

                            <?php endforeach; ?>

                        </div>

                    </div>

                    <button type="submit" class="btn btn-primary">
                        Create collection schedule
                    </button>

                </form>

            </section>


            <!-- EXISTING SCHEDULES -->
            <section class="panel">

                <div class="panel-head">
                    <h2>Existing collection schedules</h2>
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
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (count($schedules) > 0): ?>

                                <?php foreach ($schedules as $schedule): ?>

                                    <tr>
                                        <td class="nowrap"><?= e($schedule["run_id"]) ?></td>
                                        <td class="nowrap"><?= e($schedule["scheduled_date"]) ?></td>
                                        <td><?= e($schedule["route_name"]) ?></td>
                                        <td><?= e($schedule["zones_covered"] ?? "No zones assigned") ?></td>
                                        <td><?= e($schedule["vehicle_id"]) ?></td>
                                        <td><?= e($schedule["driver_name"]) ?></td>
                                        <td><?= e($schedule["crew_members"] ?? "Not assigned") ?></td>
                                        <td><?= status_badge((string)$schedule["run_status"]) ?></td>
                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>
                                    <td colspan="8" class="empty-row">
                                        No collection schedules yet. Use the form above to create the first one.
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        </main>

    </div>


    <script>

        // ==========================================
        // ROUTE AND ZONE DISPLAY
        // ==========================================

        const routeZones = <?= $routeZonesJson ?: "{}" ?>;

        const routeSelect = document.getElementById("route_id");
        const zonesList = document.getElementById("zones-list");

        function showZoneMessage(text) {
            zonesList.className = "zone-message";
            zonesList.textContent = text;
        }

        function displayZones() {

            const zones = routeZones[routeSelect.value] || [];

            zonesList.innerHTML = "";

            if (routeSelect.value === "") {
                showZoneMessage("Select a collection route to view its assigned zones.");
                return;
            }

            if (zones.length === 0) {
                showZoneMessage("No zones are assigned to this route.");
                return;
            }

            zonesList.className = "";

            zones.forEach(function (zoneName) {
                const tag = document.createElement("span");
                tag.className = "zone-tag";
                tag.textContent = zoneName;
                zonesList.appendChild(tag);
            });
        }

        routeSelect.addEventListener("change", displayZones);
        displayZones();


        // ==========================================
        // RESOURCE AVAILABILITY
        // ==========================================

        document.addEventListener("DOMContentLoaded", function () {

            const dateInput = document.getElementById("scheduled_date");
            const vehicleSelect = document.getElementById("vehicle_id");
            const driverSelect = document.getElementById("driver_id");
            const crewBoxes = document.querySelectorAll('input[name="crew_ids[]"]');
            const hint = document.getElementById("availabilityHint");
            const hintText = document.getElementById("availabilityText");

            const defaultHint =
                "Booked vehicles, drivers and crew are greyed out once you pick a date.";

            // Grey out the options that are booked (or restore them all).
            function markSelect(select, unavailableIds) {

                Array.from(select.options).forEach(function (option) {

                    if (option.value === "") { return; }

                    if (!option.dataset.originalText) {
                        option.dataset.originalText = option.textContent.trim();
                    }

                    const unavailable = unavailableIds.includes(option.value);

                    option.disabled = unavailable;

                    option.textContent = option.dataset.originalText +
                        (unavailable ? " (Unavailable)" : "");

                    // A booked option cannot stay selected.
                    if (unavailable && select.value === option.value) {
                        select.value = "";
                    }
                });
            }

            function markCrew(unavailableIds) {

                crewBoxes.forEach(function (box) {

                    const unavailable = unavailableIds.includes(box.value);
                    const label = box.closest("label");

                    box.disabled = unavailable;

                    if (unavailable) { box.checked = false; }

                    if (label) {
                        label.classList.toggle("is-unavailable", unavailable);
                        label.title = unavailable
                            ? "Already assigned to an active run on this date."
                            : "";
                    }
                });
            }

            async function updateResourceAvailability() {

                const selectedDate = dateInput.value;

                if (!selectedDate) {
                    markSelect(vehicleSelect, []);
                    markSelect(driverSelect, []);
                    markCrew([]);
                    hintText.textContent = defaultHint;
                    return;
                }

                hint.classList.add("is-checking");
                hintText.textContent = "Checking availability…";

                try {

                    const response = await fetch(
                        "schedules.php?action=availability&date=" +
                        encodeURIComponent(selectedDate)
                    );

                    if (!response.ok) {
                        throw new Error("Unable to check resource availability.");
                    }

                    const availability = await response.json();

                    markSelect(vehicleSelect, availability.vehicles);
                    markSelect(driverSelect, availability.drivers);
                    markCrew(availability.crew);

                    const booked = availability.vehicles.length +
                        availability.drivers.length + availability.crew.length;

                    hintText.textContent = booked === 0
                        ? "Everything is available on this date."
                        : "Greyed-out options are already booked on this date.";

                } catch (error) {

                    console.error(error);

                    hintText.textContent =
                        "Could not check availability. Refresh the page before creating a schedule.";

                } finally {

                    hint.classList.remove("is-checking");
                }
            }

            dateInput.addEventListener("change", updateResourceAvailability);

            // Also check when the page loads (for example after an error).
            updateResourceAvailability();
        });

    </script>

</body>
</html>
