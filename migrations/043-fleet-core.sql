-- 043-fleet-core.sql
-- Fleet Management core schema for ticket 1.63.12 baseline.
-- Additive, rerunnable migration. No seed data, role changes, or core-table alterations.
-- MariaDB 10.4+ / MySQL 5.7+, InnoDB, utf8mb4.
-- Spatial data is stored in the separate PostGIS service, while MariaDB stores geo_ref only.
-- Application services must enforce interval overlap and state-machine rules transactionally.

CREATE TABLE IF NOT EXISTS fleet_vehicles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_code VARCHAR(40) NOT NULL,
    plate_number VARCHAR(40) NOT NULL,
    plate_number_key VARCHAR(40) NOT NULL,
    vehicle_type VARCHAR(40) NOT NULL,
    make VARCHAR(100) NULL,
    model VARCHAR(100) NULL,
    model_year SMALLINT UNSIGNED NULL,
    seat_capacity SMALLINT UNSIGNED NOT NULL,
    operational_capacity SMALLINT UNSIGNED NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'active',
    notes VARCHAR(1000) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_vehicles_code (vehicle_code),
    UNIQUE KEY uq_fleet_vehicles_plate_key (plate_number_key),
    KEY idx_fleet_vehicles_status (status, is_active),
    KEY idx_fleet_vehicles_type (vehicle_type, is_active),
    CONSTRAINT fk_fleet_vehicles_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_drivers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    default_vehicle_id BIGINT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    operational_note VARCHAR(1000) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_drivers_user (user_id),
    UNIQUE KEY uq_fleet_drivers_default_vehicle (default_vehicle_id),
    KEY idx_fleet_drivers_active_user (is_active, user_id),
    CONSTRAINT fk_fleet_drivers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_drivers_vehicle FOREIGN KEY (default_vehicle_id) REFERENCES fleet_vehicles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_drivers_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_driver_vehicle_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    driver_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NULL,
    change_reason VARCHAR(500) NULL,
    approved_by INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_dvh_driver_period (driver_id, starts_at, ends_at),
    KEY idx_fleet_dvh_vehicle_period (vehicle_id, starts_at, ends_at),
    CONSTRAINT fk_fleet_dvh_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_dvh_vehicle FOREIGN KEY (vehicle_id) REFERENCES fleet_vehicles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_dvh_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_dvh_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_vehicle_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(24) NOT NULL,
    started_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    note VARCHAR(500) NULL,
    changed_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_vsh_vehicle_period (vehicle_id, started_at, ended_at),
    CONSTRAINT fk_fleet_vsh_vehicle FOREIGN KEY (vehicle_id) REFERENCES fleet_vehicles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_vsh_actor FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_driver_presence (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    driver_id BIGINT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    status VARCHAR(16) NOT NULL,
    reported_at DATETIME NOT NULL,
    reported_by INT UNSIGNED NULL,
    note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_presence_driver_date (driver_id, work_date),
    KEY idx_fleet_presence_date_status (work_date, status),
    CONSTRAINT fk_fleet_presence_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_presence_reporter FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_driver_status_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    driver_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(32) NOT NULL,
    started_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    source_type VARCHAR(32) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    reason VARCHAR(500) NULL,
    actor_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_driver_status_period (driver_id, started_at, ended_at),
    KEY idx_fleet_driver_status_started (status, started_at),
    KEY idx_fleet_driver_status_source (source_type, source_id),
    CONSTRAINT fk_fleet_driver_status_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_driver_status_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_driver_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    driver_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    reservation_type VARCHAR(24) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    source_type VARCHAR(32) NULL,
    source_id BIGINT UNSIGNED NULL,
    note VARCHAR(500) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_driver_reservation_match (id, driver_id, starts_at, ends_at),
    KEY idx_fleet_driver_reservation_period (driver_id, status, starts_at, ends_at),
    KEY idx_fleet_driver_reservation_source (source_type, source_id),
    CONSTRAINT fk_fleet_driver_reservation_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_driver_reservation_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_vehicle_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    reservation_type VARCHAR(24) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    source_type VARCHAR(32) NULL,
    source_id BIGINT UNSIGNED NULL,
    note VARCHAR(500) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_vehicle_reservation_match (id, vehicle_id, starts_at, ends_at),
    KEY idx_fleet_vehicle_reservation_period (vehicle_id, status, starts_at, ends_at),
    KEY idx_fleet_vehicle_reservation_source (source_type, source_id),
    CONSTRAINT fk_fleet_vehicle_reservation_vehicle FOREIGN KEY (vehicle_id) REFERENCES fleet_vehicles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_vehicle_reservation_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_no VARCHAR(32) NOT NULL,
    requester_user_id INT UNSIGNED NULL,
    requester_name_snapshot VARCHAR(190) NOT NULL,
    org_unit_id INT UNSIGNED NULL,
    org_unit_name_snapshot VARCHAR(190) NULL,
    priority_snapshot INT NOT NULL,
    priority_rule_version INT UNSIGNED NOT NULL DEFAULT 1,
    urgency VARCHAR(16) NOT NULL DEFAULT 'normal',
    required_at DATETIME NOT NULL,
    return_required TINYINT(1) NOT NULL DEFAULT 0,
    return_at DATETIME NULL,
    purpose VARCHAR(500) NOT NULL,
    passenger_count SMALLINT UNSIGNED NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'submitted',
    cancel_reason VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_requests_number (request_no),
    KEY idx_fleet_requests_status_time (status, required_at),
    KEY idx_fleet_requests_priority (priority_snapshot, urgency, created_at),
    KEY idx_fleet_requests_requester (requester_user_id, created_at),
    KEY idx_fleet_requests_org_time (org_unit_id, required_at),
    CONSTRAINT fk_fleet_requests_requester FOREIGN KEY (requester_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_requests_org FOREIGN KEY (org_unit_id) REFERENCES org_units(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_request_stops (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NOT NULL,
    sequence_no SMALLINT UNSIGNED NOT NULL,
    stop_type VARCHAR(16) NOT NULL,
    geo_ref CHAR(36) NULL,
    target_at DATETIME NULL,
    dwell_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    notes VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_request_stop_sequence (request_id, sequence_no),
    UNIQUE KEY uq_fleet_request_stop_pair (id, request_id),
    KEY idx_fleet_request_stop_geo (geo_ref),
    CONSTRAINT fk_fleet_request_stop_request FOREIGN KEY (request_id) REFERENCES fleet_requests(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_request_passengers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    full_name_snapshot VARCHAR(190) NOT NULL,
    passenger_kind VARCHAR(16) NOT NULL DEFAULT 'employee',
    pickup_stop_id BIGINT UNSIGNED NULL,
    dropoff_stop_id BIGINT UNSIGNED NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'planned',
    special_note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_passenger_request_pair (id, request_id),
    KEY idx_fleet_passenger_request_status (request_id, status),
    KEY idx_fleet_passenger_user (user_id),
    KEY idx_fleet_passenger_pickup_request (pickup_stop_id, request_id),
    KEY idx_fleet_passenger_dropoff_request (dropoff_stop_id, request_id),
    CONSTRAINT fk_fleet_passenger_request FOREIGN KEY (request_id) REFERENCES fleet_requests(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_passenger_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_passenger_pickup FOREIGN KEY (pickup_stop_id, request_id) REFERENCES fleet_request_stops(id, request_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_passenger_dropoff FOREIGN KEY (dropoff_stop_id, request_id) REFERENCES fleet_request_stops(id, request_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_request_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NOT NULL,
    event_code VARCHAR(48) NOT NULL,
    from_status VARCHAR(24) NULL,
    to_status VARCHAR(24) NULL,
    actor_user_id INT UNSIGNED NULL,
    reason VARCHAR(1000) NULL,
    metadata_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_request_events_request (request_id, created_at),
    KEY idx_fleet_request_events_code (event_code, created_at),
    KEY idx_fleet_request_events_actor (actor_user_id, created_at),
    CONSTRAINT fk_fleet_request_events_request FOREIGN KEY (request_id) REFERENCES fleet_requests(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_request_events_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_missions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mission_no VARCHAR(32) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'planning',
    planned_start DATETIME NOT NULL,
    planned_end DATETIME NULL,
    actual_start DATETIME NULL,
    actual_end DATETIME NULL,
    created_by INT UNSIGNED NULL,
    dispatcher_note VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_missions_number (mission_no),
    KEY idx_fleet_missions_status_start (status, planned_start),
    KEY idx_fleet_missions_planned_end (planned_end),
    CONSTRAINT fk_fleet_missions_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_mission_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mission_id BIGINT UNSIGNED NOT NULL,
    request_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    active_request_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'active' THEN request_id ELSE NULL END) STORED,
    attached_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    detached_at DATETIME NULL,
    decision_reason VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_mission_request (mission_id, request_id),
    UNIQUE KEY uq_fleet_mission_request_active (active_request_id),
    KEY idx_fleet_mission_request_request_status (request_id, status),
    CONSTRAINT fk_fleet_mission_request_mission FOREIGN KEY (mission_id) REFERENCES fleet_missions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_mission_request_request FOREIGN KEY (request_id) REFERENCES fleet_requests(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_mission_legs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mission_id BIGINT UNSIGNED NOT NULL,
    sequence_no SMALLINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'planned',
    planned_start DATETIME NOT NULL,
    planned_end DATETIME NULL,
    actual_start DATETIME NULL,
    actual_end DATETIME NULL,
    start_geo_ref CHAR(36) NULL,
    end_geo_ref CHAR(36) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_mission_leg_sequence (mission_id, sequence_no),
    UNIQUE KEY uq_fleet_mission_leg_pair (id, mission_id),
    KEY idx_fleet_mission_legs_status_start (status, planned_start),
    CONSTRAINT fk_fleet_mission_leg_mission FOREIGN KEY (mission_id) REFERENCES fleet_missions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mission_leg_id BIGINT UNSIGNED NOT NULL,
    driver_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    driver_reservation_id BIGINT UNSIGNED NULL,
    vehicle_reservation_id BIGINT UNSIGNED NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'proposed',
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_assignment_leg_pair (id, mission_leg_id),
    UNIQUE KEY uq_fleet_assignment_driver_reservation (driver_reservation_id),
    UNIQUE KEY uq_fleet_assignment_vehicle_reservation (vehicle_reservation_id),
    KEY idx_fleet_assignment_driver_period (driver_id, status, starts_at, ends_at),
    KEY idx_fleet_assignment_vehicle_period (vehicle_id, status, starts_at, ends_at),
    KEY idx_fleet_assignment_leg_status (mission_leg_id, status),
    KEY idx_fleet_assignment_driver_res_match (driver_reservation_id, driver_id, starts_at, ends_at),
    KEY idx_fleet_assignment_vehicle_res_match (vehicle_reservation_id, vehicle_id, starts_at, ends_at),
    CONSTRAINT fk_fleet_assignment_leg FOREIGN KEY (mission_leg_id) REFERENCES fleet_mission_legs(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_assignment_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_assignment_vehicle FOREIGN KEY (vehicle_id) REFERENCES fleet_vehicles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_assignment_driver_res FOREIGN KEY (driver_reservation_id, driver_id, starts_at, ends_at) REFERENCES fleet_driver_reservations(id, driver_id, starts_at, ends_at) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_assignment_vehicle_res FOREIGN KEY (vehicle_reservation_id, vehicle_id, starts_at, ends_at) REFERENCES fleet_vehicle_reservations(id, vehicle_id, starts_at, ends_at) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_assignment_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_assignment_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_mission_stops (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mission_leg_id BIGINT UNSIGNED NOT NULL,
    sequence_no SMALLINT UNSIGNED NOT NULL,
    stop_type VARCHAR(16) NOT NULL,
    geo_ref CHAR(36) NULL,
    planned_arrival DATETIME NULL,
    actual_arrival DATETIME NULL,
    actual_departure DATETIME NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'planned',
    note VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_mission_stop_sequence (mission_leg_id, sequence_no),
    UNIQUE KEY uq_fleet_mission_stop_pair (id, mission_leg_id),
    KEY idx_fleet_mission_stop_geo (geo_ref),
    CONSTRAINT fk_fleet_mission_stop_leg FOREIGN KEY (mission_leg_id) REFERENCES fleet_mission_legs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_passenger_itinerary (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    passenger_id BIGINT UNSIGNED NOT NULL,
    request_id BIGINT UNSIGNED NOT NULL,
    mission_id BIGINT UNSIGNED NOT NULL,
    mission_leg_id BIGINT UNSIGNED NOT NULL,
    pickup_mission_stop_id BIGINT UNSIGNED NOT NULL,
    dropoff_mission_stop_id BIGINT UNSIGNED NOT NULL,
    sequence_no SMALLINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'planned',
    boarded_at DATETIME NULL,
    alighted_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_itinerary_passenger_sequence (passenger_id, sequence_no),
    UNIQUE KEY uq_fleet_itinerary_passenger_pair (id, passenger_id),
    UNIQUE KEY uq_fleet_itinerary_leg_pair (id, mission_leg_id),
    KEY idx_fleet_itinerary_passenger_request (passenger_id, request_id),
    KEY idx_fleet_itinerary_mission_request (mission_id, request_id),
    KEY idx_fleet_itinerary_leg_mission (mission_leg_id, mission_id),
    KEY idx_fleet_itinerary_pickup_leg (pickup_mission_stop_id, mission_leg_id),
    KEY idx_fleet_itinerary_dropoff_leg (dropoff_mission_stop_id, mission_leg_id),
    CONSTRAINT fk_fleet_itinerary_passenger_request FOREIGN KEY (passenger_id, request_id) REFERENCES fleet_request_passengers(id, request_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_itinerary_mission_request FOREIGN KEY (mission_id, request_id) REFERENCES fleet_mission_requests(mission_id, request_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_itinerary_leg_mission FOREIGN KEY (mission_leg_id, mission_id) REFERENCES fleet_mission_legs(id, mission_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_itinerary_pickup_leg FOREIGN KEY (pickup_mission_stop_id, mission_leg_id) REFERENCES fleet_mission_stops(id, mission_leg_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_itinerary_dropoff_leg FOREIGN KEY (dropoff_mission_stop_id, mission_leg_id) REFERENCES fleet_mission_stops(id, mission_leg_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_passenger_transfers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    passenger_id BIGINT UNSIGNED NOT NULL,
    from_itinerary_id BIGINT UNSIGNED NOT NULL,
    to_itinerary_id BIGINT UNSIGNED NOT NULL,
    from_mission_leg_id BIGINT UNSIGNED NOT NULL,
    to_mission_leg_id BIGINT UNSIGNED NOT NULL,
    from_assignment_id BIGINT UNSIGNED NOT NULL,
    to_assignment_id BIGINT UNSIGNED NOT NULL,
    geo_ref CHAR(36) NULL,
    transferred_at DATETIME NOT NULL,
    reason VARCHAR(500) NOT NULL,
    passenger_condition VARCHAR(500) NULL,
    from_driver_confirmed_at DATETIME NULL,
    to_driver_confirmed_at DATETIME NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_transfer_passenger_time (passenger_id, transferred_at),
    KEY idx_fleet_transfer_from_assignment (from_assignment_id, from_mission_leg_id),
    KEY idx_fleet_transfer_to_assignment (to_assignment_id, to_mission_leg_id),
    KEY idx_fleet_transfer_from_itinerary_passenger (from_itinerary_id, passenger_id),
    KEY idx_fleet_transfer_to_itinerary_passenger (to_itinerary_id, passenger_id),
    KEY idx_fleet_transfer_from_itinerary_leg (from_itinerary_id, from_mission_leg_id),
    KEY idx_fleet_transfer_to_itinerary_leg (to_itinerary_id, to_mission_leg_id),
    CONSTRAINT fk_fleet_transfer_passenger FOREIGN KEY (passenger_id) REFERENCES fleet_request_passengers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_transfer_from_itinerary_passenger FOREIGN KEY (from_itinerary_id, passenger_id) REFERENCES fleet_passenger_itinerary(id, passenger_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_transfer_to_itinerary_passenger FOREIGN KEY (to_itinerary_id, passenger_id) REFERENCES fleet_passenger_itinerary(id, passenger_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_transfer_from_itinerary_leg FOREIGN KEY (from_itinerary_id, from_mission_leg_id) REFERENCES fleet_passenger_itinerary(id, mission_leg_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_transfer_to_itinerary_leg FOREIGN KEY (to_itinerary_id, to_mission_leg_id) REFERENCES fleet_passenger_itinerary(id, mission_leg_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_transfer_from_assignment FOREIGN KEY (from_assignment_id, from_mission_leg_id) REFERENCES fleet_assignments(id, mission_leg_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_transfer_to_assignment FOREIGN KEY (to_assignment_id, to_mission_leg_id) REFERENCES fleet_assignments(id, mission_leg_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_transfer_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_transfer_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_executive_services (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_code VARCHAR(32) NOT NULL,
    title VARCHAR(190) NOT NULL,
    service_period VARCHAR(12) NOT NULL,
    target_time TIME NOT NULL,
    window_before_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    window_after_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_exec_service_code (service_code),
    KEY idx_fleet_exec_service_period (service_period, is_active),
    CONSTRAINT fk_fleet_exec_service_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_executive_service_members (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_id BIGINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    member_name_snapshot VARCHAR(190) NOT NULL,
    home_geo_ref CHAR(36) NOT NULL,
    valid_from DATE NOT NULL,
    valid_until DATE NULL,
    pickup_sequence SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_exec_member_service (service_id, is_active, pickup_sequence),
    KEY idx_fleet_exec_member_user_validity (user_id, valid_from, valid_until),
    CONSTRAINT fk_fleet_exec_member_service FOREIGN KEY (service_id) REFERENCES fleet_executive_services(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_exec_member_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_executive_service_stops (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_id BIGINT UNSIGNED NOT NULL,
    sequence_no SMALLINT UNSIGNED NOT NULL,
    member_id BIGINT UNSIGNED NULL,
    stop_type VARCHAR(16) NOT NULL,
    geo_ref CHAR(36) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_exec_stop_sequence (service_id, sequence_no),
    KEY idx_fleet_exec_stop_member (member_id),
    CONSTRAINT fk_fleet_exec_stop_service FOREIGN KEY (service_id) REFERENCES fleet_executive_services(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_stop_member FOREIGN KEY (member_id) REFERENCES fleet_executive_service_members(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_executive_service_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    service_id BIGINT UNSIGNED NOT NULL,
    service_date DATE NOT NULL,
    run_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    driver_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    driver_reservation_id BIGINT UNSIGNED NOT NULL,
    vehicle_reservation_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'planned',
    planned_start DATETIME NOT NULL,
    planned_end DATETIME NOT NULL,
    actual_start DATETIME NULL,
    actual_end DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_exec_run_no (service_id, service_date, run_no),
    UNIQUE KEY uq_fleet_exec_run_driver_res (driver_reservation_id),
    UNIQUE KEY uq_fleet_exec_run_vehicle_res (vehicle_reservation_id),
    KEY idx_fleet_exec_run_driver (driver_id, service_date, status),
    KEY idx_fleet_exec_run_vehicle (vehicle_id, service_date, status),
    KEY idx_fleet_exec_run_driver_res_match (driver_reservation_id, driver_id, planned_start, planned_end),
    KEY idx_fleet_exec_run_vehicle_res_match (vehicle_reservation_id, vehicle_id, planned_start, planned_end),
    CONSTRAINT fk_fleet_exec_run_service FOREIGN KEY (service_id) REFERENCES fleet_executive_services(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_run_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_run_vehicle FOREIGN KEY (vehicle_id) REFERENCES fleet_vehicles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_run_driver_res FOREIGN KEY (driver_reservation_id, driver_id, planned_start, planned_end) REFERENCES fleet_driver_reservations(id, driver_id, starts_at, ends_at) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_run_vehicle_res FOREIGN KEY (vehicle_reservation_id, vehicle_id, planned_start, planned_end) REFERENCES fleet_vehicle_reservations(id, vehicle_id, starts_at, ends_at) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_run_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_executive_run_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    service_stop_id BIGINT UNSIGNED NULL,
    event_code VARCHAR(40) NOT NULL,
    event_at DATETIME NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    reason VARCHAR(500) NULL,
    metadata_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_exec_event_run_time (run_id, event_at),
    KEY idx_fleet_exec_event_code_time (event_code, event_at),
    CONSTRAINT fk_fleet_exec_event_run FOREIGN KEY (run_id) REFERENCES fleet_executive_service_runs(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_exec_event_stop FOREIGN KEY (service_stop_id) REFERENCES fleet_executive_service_stops(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_exec_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_destinations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    destination_code VARCHAR(40) NOT NULL,
    title VARCHAR(190) NOT NULL,
    destination_type VARCHAR(24) NOT NULL,
    geo_ref CHAR(36) NOT NULL,
    address_snapshot VARCHAR(500) NULL,
    notes TEXT NULL,
    is_restricted TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_destination_code (destination_code),
    KEY idx_fleet_destination_type (destination_type, is_active),
    KEY idx_fleet_destination_restricted (is_restricted, is_active),
    UNIQUE KEY uq_fleet_destination_geo (geo_ref),
    CONSTRAINT fk_fleet_destination_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_driver_destination_permissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    driver_id BIGINT UNSIGNED NOT NULL,
    destination_id BIGINT UNSIGNED NOT NULL,
    valid_from DATETIME NOT NULL,
    valid_until DATETIME NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    granted_by INT UNSIGNED NULL,
    reason VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_driver_destination_validity (driver_id, destination_id, is_active, valid_from, valid_until),
    CONSTRAINT fk_fleet_driver_destination_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_driver_destination_destination FOREIGN KEY (destination_id) REFERENCES fleet_destinations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_driver_destination_grantor FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_destination_exceptions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    driver_id BIGINT UNSIGNED NOT NULL,
    destination_id BIGINT UNSIGNED NOT NULL,
    mission_id BIGINT UNSIGNED NULL,
    valid_from DATETIME NOT NULL,
    valid_until DATETIME NOT NULL,
    reason VARCHAR(1000) NOT NULL,
    approved_by INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_fleet_destination_exception_window (driver_id, destination_id, valid_from, valid_until),
    CONSTRAINT fk_fleet_destination_exception_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_destination_exception_destination FOREIGN KEY (destination_id) REFERENCES fleet_destinations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_destination_exception_mission FOREIGN KEY (mission_id) REFERENCES fleet_missions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_destination_exception_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_destination_exception_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_priority_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rule_version INT UNSIGNED NOT NULL,
    title VARCHAR(190) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 0,
    organization_weight INT NOT NULL DEFAULT 1000,
    urgency_weight INT NOT NULL DEFAULT 100,
    effective_from DATETIME NOT NULL,
    effective_until DATETIME NULL,
    config_json JSON NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_priority_rule_version (rule_version),
    KEY idx_fleet_priority_active_period (is_active, effective_from, effective_until),
    CONSTRAINT fk_fleet_priority_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_approvals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type VARCHAR(32) NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    approval_type VARCHAR(32) NOT NULL,
    decision VARCHAR(16) NOT NULL,
    decided_by INT UNSIGNED NOT NULL,
    decided_at DATETIME NOT NULL,
    reason VARCHAR(1000) NULL,
    metadata_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fleet_approval_entity (entity_type, entity_id, created_at),
    KEY idx_fleet_approval_actor (decided_by, decided_at),
    CONSTRAINT fk_fleet_approval_decider FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_uuid CHAR(36) NOT NULL,
    entity_type VARCHAR(40) NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    action_code VARCHAR(80) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    result VARCHAR(16) NOT NULL,
    before_json JSON NULL,
    after_json JSON NULL,
    reason VARCHAR(1000) NULL,
    ip_address VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_audit_event_uuid (event_uuid),
    KEY idx_fleet_audit_entity_time (entity_type, entity_id, created_at),
    KEY idx_fleet_audit_actor_time (actor_user_id, created_at),
    KEY idx_fleet_audit_action_time (action_code, created_at),
    CONSTRAINT fk_fleet_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_settings (
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT NOT NULL,
    value_type VARCHAR(16) NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key),
    CONSTRAINT fk_fleet_settings_actor FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_assignment_candidates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mission_id BIGINT UNSIGNED NOT NULL,
    driver_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    score DECIMAL(12,4) NOT NULL,
    algorithm_version VARCHAR(32) NOT NULL,
    eligible TINYINT(1) NOT NULL,
    rejection_codes_json JSON NULL,
    explanation_json JSON NOT NULL,
    generated_at DATETIME NOT NULL,
    decision_status VARCHAR(16) NOT NULL DEFAULT 'pending',
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_fleet_candidate_mission_score (mission_id, eligible, score),
    KEY idx_fleet_candidate_driver_generated (driver_id, generated_at),
    KEY idx_fleet_candidate_decision_generated (decision_status, generated_at),
    CONSTRAINT fk_fleet_candidate_mission FOREIGN KEY (mission_id) REFERENCES fleet_missions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_candidate_driver FOREIGN KEY (driver_id) REFERENCES fleet_drivers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_candidate_vehicle FOREIGN KEY (vehicle_id) REFERENCES fleet_vehicles(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_candidate_decider FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Idempotent upgrade for existing 1.64.0 installs: promote non-unique idx_fleet_destination_geo
-- to UNIQUE KEY uq_fleet_destination_geo when no duplicate geo_ref rows exist.
SET @ticket_043_has_uq_geo := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'fleet_destinations'
      AND INDEX_NAME = 'uq_fleet_destination_geo'
);
SET @ticket_043_dup_geo := (
    SELECT COUNT(*)
    FROM (
        SELECT LOWER(geo_ref) AS g
        FROM fleet_destinations
        GROUP BY LOWER(geo_ref)
        HAVING COUNT(*) > 1
    ) d
);
SET @ticket_043_has_old_geo := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'fleet_destinations'
      AND INDEX_NAME = 'idx_fleet_destination_geo'
);
SET @ticket_043_geo_sql := IF(
    @ticket_043_has_uq_geo = 0 AND @ticket_043_dup_geo = 0 AND @ticket_043_has_old_geo > 0,
    'ALTER TABLE fleet_destinations DROP INDEX idx_fleet_destination_geo, ADD UNIQUE KEY uq_fleet_destination_geo (geo_ref)',
    IF(
        @ticket_043_has_uq_geo = 0 AND @ticket_043_dup_geo = 0,
        'ALTER TABLE fleet_destinations ADD UNIQUE KEY uq_fleet_destination_geo (geo_ref)',
        'SELECT 1'
    )
);
PREPARE ticket_043_geo_stmt FROM @ticket_043_geo_sql;
EXECUTE ticket_043_geo_stmt;
DEALLOCATE PREPARE ticket_043_geo_stmt;
