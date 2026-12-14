-- =====================================================================
-- Solid Waste Management System
-- Stored functions, stored procedures and triggers
--
-- Targets MySQL 5.7 / 8.0 and MariaDB 10.3+.
-- Safe to re-run: every object is dropped before it is created.
--
-- Import:   mysql -u USER -p DATABASE_NAME < database/routines.sql
-- phpMyAdmin: select the database, open Import, choose this file.
--
-- Tables this script expects (taken from the existing PHP pages):
--   users, collection_runs, run_crew, routes, route_zones, zones,
--   vehicles, personnel
-- It also creates one new table: activity_log.
--
-- If you see "ERROR 1419 ... SUPER privilege and binary logging is
-- enabled", run:  SET GLOBAL log_bin_trust_function_creators = 1;
-- If you see "ERROR 1267 Illegal mix of collations", change the
-- VARCHAR(50) parameters below to match your tables' collation.
-- =====================================================================


-- ---------------------------------------------------------------------
-- 0. SUPPORT TABLE: activity log (filled automatically by triggers)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS activity_log (
    log_id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type  VARCHAR(30)     NOT NULL,
    entity_id    VARCHAR(50)     NOT NULL,
    action       VARCHAR(30)     NOT NULL,
    details      VARCHAR(255)    NULL,
    performed_by VARCHAR(50)     NOT NULL DEFAULT 'system',
    performed_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (log_id),
    KEY idx_activity_entity (entity_type, entity_id),
    KEY idx_activity_time (performed_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;


DELIMITER $$

-- =====================================================================
-- 1. FUNCTIONS
-- =====================================================================

-- Is the vehicle free on this date?  1 = free, 0 = already booked.
-- p_exclude_run_id lets a run ignore itself (use NULL for "no exclusion").
DROP FUNCTION IF EXISTS fn_is_vehicle_available$$
CREATE FUNCTION fn_is_vehicle_available(
    p_vehicle_id     VARCHAR(50),
    p_date           DATE,
    p_exclude_run_id VARCHAR(50)
)
RETURNS TINYINT(1)
READS SQL DATA
BEGIN
    DECLARE v_conflicts INT DEFAULT 0;

    SELECT COUNT(*) INTO v_conflicts
      FROM collection_runs
     WHERE vehicle_id     = p_vehicle_id
       AND scheduled_date = p_date
       AND run_status IN ('Scheduled', 'Ongoing')
       AND (p_exclude_run_id IS NULL OR run_id <> p_exclude_run_id);

    RETURN IF(v_conflicts = 0, 1, 0);
END$$


-- Is the driver free on this date?  1 = free, 0 = already booked.
DROP FUNCTION IF EXISTS fn_is_driver_available$$
CREATE FUNCTION fn_is_driver_available(
    p_driver_id      VARCHAR(50),
    p_date           DATE,
    p_exclude_run_id VARCHAR(50)
)
RETURNS TINYINT(1)
READS SQL DATA
BEGIN
    DECLARE v_conflicts INT DEFAULT 0;

    SELECT COUNT(*) INTO v_conflicts
      FROM collection_runs
     WHERE driver_id      = p_driver_id
       AND scheduled_date = p_date
       AND run_status IN ('Scheduled', 'Ongoing')
       AND (p_exclude_run_id IS NULL OR run_id <> p_exclude_run_id);

    RETURN IF(v_conflicts = 0, 1, 0);
END$$


-- Is the crew member free on this date?  1 = free, 0 = already booked.
DROP FUNCTION IF EXISTS fn_is_crew_available$$
CREATE FUNCTION fn_is_crew_available(
    p_personnel_id   VARCHAR(50),
    p_date           DATE,
    p_exclude_run_id VARCHAR(50)
)
RETURNS TINYINT(1)
READS SQL DATA
BEGIN
    DECLARE v_conflicts INT DEFAULT 0;

    SELECT COUNT(*) INTO v_conflicts
      FROM run_crew rc
      JOIN collection_runs cr ON cr.run_id = rc.run_id
     WHERE rc.personnel_id = p_personnel_id
       AND cr.scheduled_date = p_date
       AND cr.run_status IN ('Scheduled', 'Ongoing')
       AND (p_exclude_run_id IS NULL OR cr.run_id <> p_exclude_run_id);

    RETURN IF(v_conflicts = 0, 1, 0);
END$$


-- How many zones are assigned to a route?
DROP FUNCTION IF EXISTS fn_route_zone_count$$
CREATE FUNCTION fn_route_zone_count(p_route_id VARCHAR(50))
RETURNS INT
READS SQL DATA
BEGIN
    DECLARE v_count INT DEFAULT 0;

    SELECT COUNT(*) INTO v_count
      FROM route_zones
     WHERE route_id = p_route_id;

    RETURN v_count;
END$$


-- Vehicle capacity in tons (NULL if the vehicle does not exist).
DROP FUNCTION IF EXISTS fn_vehicle_capacity$$
CREATE FUNCTION fn_vehicle_capacity(p_vehicle_id VARCHAR(50))
RETURNS DECIMAL(10,2)
READS SQL DATA
BEGIN
    RETURN (SELECT capacity_tons
              FROM vehicles
             WHERE vehicle_id = p_vehicle_id
             LIMIT 1);
END$$


-- Collected weight as a percentage of the vehicle's capacity.
-- NULL when the run has no recorded weight or the capacity is unknown.
DROP FUNCTION IF EXISTS fn_run_load_percent$$
CREATE FUNCTION fn_run_load_percent(p_run_id VARCHAR(50))
RETURNS DECIMAL(8,2)
READS SQL DATA
BEGIN
    DECLARE v_weight   DECIMAL(10,2) DEFAULT NULL;
    DECLARE v_capacity DECIMAL(10,2) DEFAULT NULL;

    SELECT cr.collected_weight_tons, v.capacity_tons
      INTO v_weight, v_capacity
      FROM collection_runs cr
      JOIN vehicles v ON v.vehicle_id = cr.vehicle_id
     WHERE cr.run_id = p_run_id;

    IF v_weight IS NULL OR v_capacity IS NULL OR v_capacity <= 0 THEN
        RETURN NULL;
    END IF;

    RETURN ROUND(v_weight / v_capacity * 100, 2);
END$$


-- Share of non-cancelled runs that are completed (0.00 to 100.00).
DROP FUNCTION IF EXISTS fn_completion_rate$$
CREATE FUNCTION fn_completion_rate()
RETURNS DECIMAL(5,2)
READS SQL DATA
BEGIN
    DECLARE v_done  INT DEFAULT 0;
    DECLARE v_total INT DEFAULT 0;

    SELECT COALESCE(SUM(run_status = 'Completed'), 0),
           COALESCE(SUM(run_status <> 'Cancelled'), 0)
      INTO v_done, v_total
      FROM collection_runs;

    IF v_total = 0 THEN
        RETURN 0;
    END IF;

    RETURN ROUND(v_done / v_total * 100, 2);
END$$


-- Number of active administrator accounts.
DROP FUNCTION IF EXISTS fn_active_admin_count$$
CREATE FUNCTION fn_active_admin_count()
RETURNS INT
READS SQL DATA
BEGIN
    DECLARE v_count INT DEFAULT 0;

    SELECT COUNT(*) INTO v_count
      FROM users
     WHERE role = 'Admin'
       AND account_status = 'Active';

    RETURN v_count;
END$$


-- =====================================================================
-- 2. STORED PROCEDURES
-- =====================================================================

-- Create a collection run and assign its crew in one transaction.
-- p_crew_ids is a comma-separated list, for example 'CRW-01,CRW-02'.
-- Vehicle, driver and crew availability are enforced by the triggers
-- in section 3, so any failure rolls everything back and raises a
-- readable message (SQLSTATE 45000).
DROP PROCEDURE IF EXISTS sp_schedule_collection_run$$
CREATE PROCEDURE sp_schedule_collection_run(
    IN p_run_id         VARCHAR(50),
    IN p_scheduled_date DATE,
    IN p_route_id       VARCHAR(50),
    IN p_vehicle_id     VARCHAR(50),
    IN p_driver_id      VARCHAR(50),
    IN p_crew_ids       TEXT
)
BEGIN
    DECLARE v_remaining  TEXT;
    DECLARE v_pos        INT;
    DECLARE v_crew_id    VARCHAR(50);
    DECLARE v_crew_count INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF p_run_id IS NULL OR TRIM(p_run_id) = ''
       OR p_scheduled_date IS NULL
       OR p_route_id IS NULL OR p_vehicle_id IS NULL OR p_driver_id IS NULL
       OR p_crew_ids IS NULL OR TRIM(p_crew_ids) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Please complete all required fields and select at least one crew member.';
    END IF;

    IF EXISTS (SELECT 1 FROM collection_runs WHERE run_id = p_run_id) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'That Run ID already exists. Please use another one.';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM routes   WHERE route_id   = p_route_id)
       OR NOT EXISTS (SELECT 1 FROM vehicles WHERE vehicle_id = p_vehicle_id)
       OR NOT EXISTS (SELECT 1 FROM personnel
                       WHERE personnel_id = p_driver_id
                         AND personnel_role = 'Driver') THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'One or more selected options are invalid.';
    END IF;

    IF fn_route_zone_count(p_route_id) = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The selected route has no assigned zones. Please assign at least one zone to this route first.';
    END IF;

    START TRANSACTION;

    INSERT INTO collection_runs
        (run_id, scheduled_date, route_id, vehicle_id, driver_id,
         collected_weight_tons, completion_time, run_status)
    VALUES
        (p_run_id, p_scheduled_date, p_route_id, p_vehicle_id, p_driver_id,
         NULL, NULL, 'Scheduled');

    -- Walk through the comma-separated crew list.
    SET v_remaining = TRIM(p_crew_ids);

    WHILE CHAR_LENGTH(v_remaining) > 0 DO
        SET v_pos = LOCATE(',', v_remaining);

        IF v_pos = 0 THEN
            SET v_crew_id   = TRIM(v_remaining);
            SET v_remaining = '';
        ELSE
            SET v_crew_id   = TRIM(SUBSTRING(v_remaining, 1, v_pos - 1));
            SET v_remaining = SUBSTRING(v_remaining, v_pos + 1);
        END IF;

        IF v_crew_id <> ''
           AND NOT EXISTS (SELECT 1 FROM run_crew
                            WHERE run_id = p_run_id
                              AND personnel_id = v_crew_id) THEN
            -- trg_run_crew_bi checks the role and availability here.
            INSERT INTO run_crew (run_id, personnel_id)
            VALUES (p_run_id, v_crew_id);

            SET v_crew_count = v_crew_count + 1;
        END IF;
    END WHILE;

    IF v_crew_count = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Please select at least one crew member.';
    END IF;

    COMMIT;
END$$


-- Update a run's status, weight and completion time.
-- Weight and time are only kept when the status is Completed.
DROP PROCEDURE IF EXISTS sp_update_collection_run$$
CREATE PROCEDURE sp_update_collection_run(
    IN p_run_id          VARCHAR(50),
    IN p_status          VARCHAR(20),
    IN p_weight          DECIMAL(10,2),
    IN p_completion_time TIME
)
BEGIN
    IF NOT EXISTS (SELECT 1 FROM collection_runs WHERE run_id = p_run_id) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The selected collection record could not be found.';
    END IF;

    IF p_status IS NULL
       OR p_status NOT IN ('Scheduled', 'Ongoing', 'Completed', 'Cancelled') THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Please provide a valid collection run and status.';
    END IF;

    IF p_status = 'Completed' THEN
        IF p_weight IS NULL OR p_weight < 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Please enter a valid collected weight.';
        END IF;

        IF p_completion_time IS NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Please enter a valid completion time.';
        END IF;
    END IF;

    -- trg_collection_runs_bu enforces capacity and availability rules.
    UPDATE collection_runs
       SET run_status            = p_status,
           collected_weight_tons = IF(p_status = 'Completed', p_weight, NULL),
           completion_time       = IF(p_status = 'Completed', p_completion_time, NULL)
     WHERE run_id = p_run_id;
END$$


-- Delete a run together with its crew assignments.
DROP PROCEDURE IF EXISTS sp_delete_collection_run$$
CREATE PROCEDURE sp_delete_collection_run(IN p_run_id VARCHAR(50))
BEGIN
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF p_run_id IS NULL OR NOT EXISTS (SELECT 1 FROM collection_runs WHERE run_id = p_run_id) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Collection record not found.';
    END IF;

    START TRANSACTION;

    DELETE FROM run_crew        WHERE run_id = p_run_id;
    DELETE FROM collection_runs WHERE run_id = p_run_id;

    COMMIT;
END$$


-- One-row summary for the dashboard cards and progress strip.
DROP PROCEDURE IF EXISTS sp_get_dashboard_summary$$
CREATE PROCEDURE sp_get_dashboard_summary()
BEGIN
    SELECT COUNT(*)                                          AS total_runs,
           COALESCE(SUM(run_status = 'Completed'), 0)        AS completed_runs,
           COALESCE(SUM(run_status = 'Scheduled'), 0)        AS scheduled_runs,
           COALESCE(SUM(run_status = 'Ongoing'), 0)          AS ongoing_runs,
           COALESCE(SUM(run_status = 'Cancelled'), 0)        AS cancelled_runs,
           COALESCE(SUM(collected_weight_tons), 0)           AS total_weight,
           fn_completion_rate()                              AS completion_rate
      FROM collection_runs;
END$$


-- Most recent runs, newest first, with the zones each route covers.
DROP PROCEDURE IF EXISTS sp_get_recent_runs$$
CREATE PROCEDURE sp_get_recent_runs(IN p_limit INT)
BEGIN
    IF p_limit IS NULL OR p_limit < 1 THEN
        SET p_limit = 5;
    END IF;

    SELECT cr.run_id,
           cr.scheduled_date,
           r.route_name,
           v.vehicle_id,
           GROUP_CONCAT(DISTINCT z.zone_name ORDER BY z.zone_id SEPARATOR ', ') AS zones_covered,
           cr.collected_weight_tons,
           cr.run_status
      FROM collection_runs cr
      JOIN routes   r ON cr.route_id   = r.route_id
      JOIN vehicles v ON cr.vehicle_id = v.vehicle_id
      LEFT JOIN route_zones rz ON cr.route_id = rz.route_id
      LEFT JOIN zones       z  ON rz.zone_id  = z.zone_id
     GROUP BY cr.run_id, cr.scheduled_date, r.route_name, cr.route_id,
              cr.vehicle_id, v.vehicle_id, cr.collected_weight_tons, cr.run_status
     ORDER BY cr.scheduled_date DESC, cr.run_id DESC
     LIMIT p_limit;
END$$


-- Everything already booked on a date: one (type, id) row per resource.
-- type is 'vehicle', 'driver' or 'crew'.
DROP PROCEDURE IF EXISTS sp_get_unavailable_resources$$
CREATE PROCEDURE sp_get_unavailable_resources(IN p_date DATE)
BEGIN
    SELECT 'vehicle' AS resource_type, cr.vehicle_id AS resource_id
      FROM collection_runs cr
     WHERE cr.scheduled_date = p_date
       AND cr.run_status IN ('Scheduled', 'Ongoing')

    UNION

    SELECT 'driver', cr.driver_id
      FROM collection_runs cr
     WHERE cr.scheduled_date = p_date
       AND cr.run_status IN ('Scheduled', 'Ongoing')

    UNION

    SELECT 'crew', rc.personnel_id
      FROM run_crew rc
      JOIN collection_runs cr ON cr.run_id = rc.run_id
     WHERE cr.scheduled_date = p_date
       AND cr.run_status IN ('Scheduled', 'Ongoing');
END$$


-- Latest entries of the activity log.
DROP PROCEDURE IF EXISTS sp_get_recent_activity$$
CREATE PROCEDURE sp_get_recent_activity(IN p_limit INT)
BEGIN
    IF p_limit IS NULL OR p_limit < 1 THEN
        SET p_limit = 10;
    END IF;

    SELECT entity_type, entity_id, action, details, performed_by, performed_at
      FROM activity_log
     ORDER BY performed_at DESC, log_id DESC
     LIMIT p_limit;
END$$


-- =====================================================================
-- 3. TRIGGERS
-- The application sets  @app_user  (see includes/helpers.php) so the
-- activity log can record who made each change.
-- =====================================================================

-- ---- collection_runs ------------------------------------------------

-- Before a run is inserted: normalise the row and block double-booking.
DROP TRIGGER IF EXISTS trg_collection_runs_bi$$
CREATE TRIGGER trg_collection_runs_bi
BEFORE INSERT ON collection_runs
FOR EACH ROW
BEGIN
    DECLARE v_capacity DECIMAL(10,2);

    IF NEW.run_status IS NULL OR NEW.run_status = '' THEN
        SET NEW.run_status = 'Scheduled';
    END IF;

    IF NEW.run_status <> 'Completed' THEN
        SET NEW.collected_weight_tons = NULL;
        SET NEW.completion_time       = NULL;
    ELSE
        IF NEW.collected_weight_tons IS NULL OR NEW.collected_weight_tons < 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Please enter a valid collected weight.';
        END IF;

        IF NEW.completion_time IS NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Please enter a valid completion time.';
        END IF;

        SET v_capacity = fn_vehicle_capacity(NEW.vehicle_id);
        IF v_capacity IS NOT NULL AND NEW.collected_weight_tons > v_capacity THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Collected weight cannot be more than the vehicle capacity.';
        END IF;
    END IF;

    IF NEW.run_status IN ('Scheduled', 'Ongoing') THEN
        IF fn_is_vehicle_available(NEW.vehicle_id, NEW.scheduled_date, NEW.run_id) = 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The selected vehicle is already assigned to another active collection run on this date.';
        END IF;

        IF fn_is_driver_available(NEW.driver_id, NEW.scheduled_date, NEW.run_id) = 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The selected driver is already assigned to another active collection run on this date.';
        END IF;
    END IF;
END$$


-- Before a run is updated: keep weight and time consistent with the
-- status, cap weight at vehicle capacity, and re-check availability
-- whenever a run becomes active again or moves to another date/resource.
DROP TRIGGER IF EXISTS trg_collection_runs_bu$$
CREATE TRIGGER trg_collection_runs_bu
BEFORE UPDATE ON collection_runs
FOR EACH ROW
BEGIN
    DECLARE v_capacity  DECIMAL(10,2);
    DECLARE v_conflicts INT DEFAULT 0;

    IF NEW.run_status <> 'Completed' THEN
        SET NEW.collected_weight_tons = NULL;
        SET NEW.completion_time       = NULL;
    ELSE
        IF NEW.collected_weight_tons IS NULL OR NEW.collected_weight_tons < 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Please enter a valid collected weight.';
        END IF;

        IF NEW.completion_time IS NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Please enter a valid completion time.';
        END IF;

        -- Business rule: a truck cannot collect more than it can carry.
        -- Delete this block if your crews record multi-trip totals.
        SET v_capacity = fn_vehicle_capacity(NEW.vehicle_id);
        IF v_capacity IS NOT NULL AND NEW.collected_weight_tons > v_capacity THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Collected weight cannot be more than the vehicle capacity.';
        END IF;
    END IF;

    IF NEW.run_status IN ('Scheduled', 'Ongoing')
       AND (   OLD.run_status NOT IN ('Scheduled', 'Ongoing')
            OR NEW.scheduled_date <> OLD.scheduled_date
            OR NEW.vehicle_id     <> OLD.vehicle_id
            OR NEW.driver_id      <> OLD.driver_id) THEN

        IF fn_is_vehicle_available(NEW.vehicle_id, NEW.scheduled_date, NEW.run_id) = 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The selected vehicle is already assigned to another active collection run on this date.';
        END IF;

        IF fn_is_driver_available(NEW.driver_id, NEW.scheduled_date, NEW.run_id) = 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The selected driver is already assigned to another active collection run on this date.';
        END IF;

        SELECT COUNT(*) INTO v_conflicts
          FROM run_crew mine
          JOIN run_crew other
            ON other.personnel_id = mine.personnel_id
           AND other.run_id <> mine.run_id
          JOIN collection_runs cr ON cr.run_id = other.run_id
         WHERE mine.run_id = NEW.run_id
           AND cr.scheduled_date = NEW.scheduled_date
           AND cr.run_status IN ('Scheduled', 'Ongoing');

        IF v_conflicts > 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'One or more crew members on this run are already assigned to another active run on this date.';
        END IF;
    END IF;
END$$


-- Activity log: run created.
DROP TRIGGER IF EXISTS trg_collection_runs_ai$$
CREATE TRIGGER trg_collection_runs_ai
AFTER INSERT ON collection_runs
FOR EACH ROW
BEGIN
    INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
    VALUES ('collection_run', NEW.run_id, 'created',
            CONCAT('Scheduled for ', NEW.scheduled_date, ' on route ', NEW.route_id),
            COALESCE(@app_user, 'system'));
END$$


-- Activity log: status changes and weight/time edits.
DROP TRIGGER IF EXISTS trg_collection_runs_au$$
CREATE TRIGGER trg_collection_runs_au
AFTER UPDATE ON collection_runs
FOR EACH ROW
BEGIN
    IF OLD.run_status <> NEW.run_status THEN
        INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
        VALUES ('collection_run', NEW.run_id, 'status_changed',
                CONCAT(OLD.run_status, ' to ', NEW.run_status,
                       IF(NEW.collected_weight_tons IS NULL, '',
                          CONCAT(', ', NEW.collected_weight_tons, ' tons collected'))),
                COALESCE(@app_user, 'system'));

    ELSEIF NOT (OLD.collected_weight_tons <=> NEW.collected_weight_tons)
        OR NOT (OLD.completion_time <=> NEW.completion_time) THEN
        INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
        VALUES ('collection_run', NEW.run_id, 'updated',
                'Collected weight or completion time was edited',
                COALESCE(@app_user, 'system'));
    END IF;
END$$


-- Activity log: run deleted.
DROP TRIGGER IF EXISTS trg_collection_runs_ad$$
CREATE TRIGGER trg_collection_runs_ad
AFTER DELETE ON collection_runs
FOR EACH ROW
BEGIN
    INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
    VALUES ('collection_run', OLD.run_id, 'deleted',
            CONCAT('Run was ', OLD.run_status, ' for ', OLD.scheduled_date),
            COALESCE(@app_user, 'system'));
END$$


-- ---- run_crew -------------------------------------------------------

-- Only personnel with the Crew role can be assigned, and only if they
-- are free on the run's date.
DROP TRIGGER IF EXISTS trg_run_crew_bi$$
CREATE TRIGGER trg_run_crew_bi
BEFORE INSERT ON run_crew
FOR EACH ROW
BEGIN
    DECLARE v_role VARCHAR(50);
    DECLARE v_date DATE;

    SET v_role = (SELECT personnel_role
                    FROM personnel
                   WHERE personnel_id = NEW.personnel_id
                   LIMIT 1);

    IF v_role IS NULL OR v_role <> 'Crew' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Invalid crew member selected.';
    END IF;

    SET v_date = (SELECT scheduled_date
                    FROM collection_runs
                   WHERE run_id = NEW.run_id
                     AND run_status IN ('Scheduled', 'Ongoing')
                   LIMIT 1);

    IF v_date IS NOT NULL
       AND fn_is_crew_available(NEW.personnel_id, v_date, NEW.run_id) = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'One or more selected crew members are already assigned to another active collection run on this date.';
    END IF;
END$$


-- ---- users ----------------------------------------------------------

-- The last active administrator cannot be deactivated or demoted.
DROP TRIGGER IF EXISTS trg_users_bu$$
CREATE TRIGGER trg_users_bu
BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
    IF OLD.role = 'Admin'
       AND OLD.account_status = 'Active'
       AND (NEW.role <> 'Admin' OR NEW.account_status <> 'Active')
       AND fn_active_admin_count() <= 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The last active administrator cannot be deactivated or demoted.';
    END IF;
END$$


-- The last active administrator cannot be deleted.
DROP TRIGGER IF EXISTS trg_users_bd$$
CREATE TRIGGER trg_users_bd
BEFORE DELETE ON users
FOR EACH ROW
BEGIN
    IF OLD.role = 'Admin'
       AND OLD.account_status = 'Active'
       AND fn_active_admin_count() <= 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The last active administrator cannot be deleted.';
    END IF;
END$$


-- Activity log: account created.  Passwords are never logged.
DROP TRIGGER IF EXISTS trg_users_ai$$
CREATE TRIGGER trg_users_ai
AFTER INSERT ON users
FOR EACH ROW
BEGIN
    INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
    VALUES ('user', NEW.username, 'created',
            CONCAT('New ', NEW.role, ' account'),
            COALESCE(@app_user, 'system'));
END$$


-- Activity log: account status or role changed.
DROP TRIGGER IF EXISTS trg_users_au$$
CREATE TRIGGER trg_users_au
AFTER UPDATE ON users
FOR EACH ROW
BEGIN
    IF OLD.account_status <> NEW.account_status THEN
        INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
        VALUES ('user', NEW.username, 'status_changed',
                CONCAT(OLD.account_status, ' to ', NEW.account_status),
                COALESCE(@app_user, 'system'));
    END IF;

    IF OLD.role <> NEW.role THEN
        INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
        VALUES ('user', NEW.username, 'role_changed',
                CONCAT(OLD.role, ' to ', NEW.role),
                COALESCE(@app_user, 'system'));
    END IF;
END$$


-- Activity log: account deleted.
DROP TRIGGER IF EXISTS trg_users_ad$$
CREATE TRIGGER trg_users_ad
AFTER DELETE ON users
FOR EACH ROW
BEGIN
    INSERT INTO activity_log (entity_type, entity_id, action, details, performed_by)
    VALUES ('user', OLD.username, 'deleted',
            CONCAT(OLD.role, ' account removed'),
            COALESCE(@app_user, 'system'));
END$$

DELIMITER ;


-- =====================================================================
-- 4. QUICK CHECKS (optional, run by hand)
-- =====================================================================
-- SHOW FUNCTION  STATUS WHERE Db = DATABASE();
-- SHOW PROCEDURE STATUS WHERE Db = DATABASE();
-- SHOW TRIGGERS;
--
-- SELECT fn_completion_rate();
-- SELECT fn_is_vehicle_available('VEH-01', '2026-12-01', NULL);
-- CALL sp_get_dashboard_summary();
-- CALL sp_schedule_collection_run('RUN-99', '2026-12-01', 'RT-01',
--                                 'VEH-01', 'DRV-01', 'CRW-01,CRW-02');
