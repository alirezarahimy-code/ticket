-- ============================================================================
-- نصب دیتابیس خام سامانه — نسخهٔ ۱.۳۵
-- ============================================================================
-- این فایل «ساختار خالی» کل سامانه است: همهٔ جدول‌ها بدون هیچ دادهٔ کاربری.
-- فقط چند ردیف پیش‌فرض ساختاری در schema هست (انواع CD/DVD، مقصدهای ترافیک،
-- ردیف تنظیمات food_ticket_config و وضعیت Worker) که برای کارکرد سامانه لازم‌اند.
--
-- نحوهٔ استفاده (یکی از دو راه):
--   الف) از خود سامانه: index نصب‌گر → install.php (توصیه‌شده؛ config.php و کلیدهای
--        امنیتی و مدیر اولیه را خودش می‌سازد و همین ساختار را اجرا می‌کند).
--   ب) دستی: این فایل را روی دیتابیس خالی اجرا کنید و سپس config.php را از
--        config.sample.php بسازید (راهنمای کامل: راهنمای-نصب-و-راه‌اندازی.md).
--
--   mysql -u root -p -e "CREATE DATABASE persian_ticketing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
--   mysql -u root -p persian_ticketing < install-empty-db.sql
--
-- ⚠️ هیچ دادهٔ کاربری، درخواست، دارایی، گروه غذا یا فایل پیوستی در این فایل نیست.
-- ⚠️ پس از اجرا، «توکن نصب» ساخته می‌شود؛ مرورگر کاربران با دیدن توکن متفاوت،
--    کش محلی خود (localStorage پنل غذا) را که به نصب قبلی تعلق دارد دور می‌ریزد.
-- ============================================================================

CREATE TABLE IF NOT EXISTS settings (
    `key` VARCHAR(100) PRIMARY KEY,
    `value` TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL UNIQUE,
    code VARCHAR(40) NULL UNIQUE,
    manager_user_id INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    org_root_unit_id INT UNSIGNED NULL,
    INDEX idx_departments_manager (manager_user_id),
    INDEX idx_departments_org_root_unit_id (org_root_unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS org_companies (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(190) NOT NULL,
    company_type VARCHAR(20) NOT NULL DEFAULT 'partner',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_org_companies_active (is_active, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO org_companies (id, code, name, company_type, is_active) VALUES
    (1, 'own', 'شرکت شما', 'own', 1),
    (2, 'partner', 'شرکت همکار', 'partner', 1);

CREATE TABLE IF NOT EXISTS org_units (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL DEFAULT 1,
    name VARCHAR(190) NOT NULL,
    code VARCHAR(60) NULL,
    parent_id INT UNSIGNED NULL,
    unit_type VARCHAR(20) NOT NULL DEFAULT 'department',
    chart_side VARCHAR(10) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    manager_user_id INT UNSIGNED NULL,
    is_primary_admin TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_org_parent (parent_id),
    INDEX idx_org_type (unit_type),
    INDEX idx_org_manager (manager_user_id),
    INDEX idx_org_units_company (company_id, is_active, unit_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO org_units (company_id, name, code, parent_id, unit_type, chart_side, manager_user_id, is_primary_admin, is_active, sort_order)
SELECT 1, 'مدیرعامل', 'CEO', NULL, 'ceo', NULL, NULL, 0, 1, 0
WHERE NOT EXISTS (SELECT 1 FROM org_units WHERE company_id = 1 AND unit_type = 'ceo');
INSERT INTO org_units (company_id, name, code, parent_id, unit_type, chart_side, manager_user_id, is_primary_admin, is_active, sort_order)
SELECT 2, 'مدیر شرکت همکار', 'PARTNER', NULL, 'company_manager', NULL, NULL, 0, 1, 0
WHERE NOT EXISTS (SELECT 1 FROM org_units WHERE company_id = 2 AND unit_type = 'company_manager');

CREATE TABLE IF NOT EXISTS org_unit_managers (
    unit_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (unit_id, user_id),
    INDEX idx_org_mgr_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL DEFAULT 1,
    username VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    full_name VARCHAR(190) NOT NULL,
    first_name VARCHAR(100) NULL,
    last_name VARCHAR(100) NULL,
    profile_photo VARCHAR(255) NULL,
    email VARCHAR(190) NULL,
    employee_number VARCHAR(100) NULL,
    UNIQUE KEY uq_users_employee_number (employee_number),
    national_code VARCHAR(30) NULL,
    phone VARCHAR(80) NULL,
    department VARCHAR(190) NULL,
    department_id INT UNSIGNED NULL,
    requesting_unit_id INT UNSIGNED NULL,
    org_unit_id INT UNSIGNED NULL,
    manager_user_id INT UNSIGNED NULL,
    handling_unit_id INT UNSIGNED NULL,
    is_it_agent TINYINT(1) NOT NULL DEFAULT 0,
    is_primary_admin TINYINT(1) NOT NULL DEFAULT 0,
    role ENUM('user','agent','manager','supervisor','admin','primary_admin','support_manager','inspector','local_user','guard') NOT NULL DEFAULT 'user',
    auth_source ENUM('local','ldap','food') NOT NULL DEFAULT 'local',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_users_company (company_id, is_active, auth_source),
    INDEX idx_users_role (role),
    INDEX idx_users_department (department),
    INDEX idx_users_department_id (department_id),
    INDEX idx_users_national_code (national_code),
    CONSTRAINT fk_users_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE departments ADD CONSTRAINT fk_departments_manager FOREIGN KEY (manager_user_id) REFERENCES users(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS handling_units (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code ENUM('it','support') NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    manager_user_id INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_handling_manager (manager_user_id),
    CONSTRAINT fk_handling_manager FOREIGN KEY (manager_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users ADD CONSTRAINT fk_users_handling_unit FOREIGN KEY (handling_unit_id) REFERENCES handling_units(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS cd_dvd_types (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    is_default TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO cd_dvd_types (name, is_default) VALUES ('عادی', 1), ('محرمانه', 1), ('خیلی محرمانه', 1);

CREATE TABLE IF NOT EXISTS cd_dvd_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    media ENUM('CD','DVD') NOT NULL,
    direction ENUM('IN','OUT') NOT NULL,
    serial VARCHAR(20) NOT NULL,
    info_type VARCHAR(80) NOT NULL,
    info_desc TEXT NOT NULL,
    jy SMALLINT UNSIGNED NOT NULL,
    jm TINYINT UNSIGNED NOT NULL,
    jd TINYINT UNSIGNED NOT NULL,
    date_str VARCHAR(20) NOT NULL,
    sort_key INT UNSIGNED NOT NULL,
    receiver VARCHAR(190) NULL,
    receiver_unit VARCHAR(190) NULL,
    brought_by VARCHAR(190) NULL,
    brought_by_user_id INT UNSIGNED NULL,
    exit_sheet VARCHAR(100) NULL,
    note TEXT NULL,
    department_id INT UNSIGNED NULL,
    recorder_id INT UNSIGNED NOT NULL,
    recorder_name VARCHAR(190) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cd_dvd_serial (serial, media, sort_key, id),
    INDEX idx_cd_dvd_department (department_id),
    INDEX idx_cd_dvd_recorder (recorder_id),
    INDEX idx_cd_dvd_brought_by_user (brought_by_user_id),
    INDEX idx_cd_dvd_direction (direction),
    CONSTRAINT fk_cd_dvd_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_cd_dvd_recorder FOREIGN KEY (recorder_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_cd_dvd_brought_by_user FOREIGN KEY (brought_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS traffic_destinations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(190) NOT NULL,
    approver_name VARCHAR(190) NULL,
    approver_name2 VARCHAR(190) NULL,
    approver_name3 VARCHAR(190) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_traffic_destination (title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS traffic_visits (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    serial_no VARCHAR(30) NOT NULL,
    visit_date DATE NOT NULL,
    full_name VARCHAR(190) NOT NULL,
    national_code VARCHAR(10) DEFAULT NULL,
    phone VARCHAR(20) DEFAULT NULL,
    company VARCHAR(190) DEFAULT NULL,
    entry_time TIME DEFAULT NULL,
    exit_time TIME DEFAULT NULL,
    no_visit TINYINT(1) NOT NULL DEFAULT 0,
    with_car TINYINT(1) NOT NULL DEFAULT 0,
    with_mobile TINYINT(1) NOT NULL DEFAULT 0,
    is_notice TINYINT(1) NOT NULL DEFAULT 0,
    meeting_with VARCHAR(190) DEFAULT NULL,
    destination_id INT UNSIGNED DEFAULT NULL,
    approved_by VARCHAR(190) DEFAULT NULL,
    description TEXT,
    created_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_traffic_national_code (national_code),
    KEY idx_traffic_visit_date (visit_date),
    KEY idx_traffic_destination_id (destination_id),
    KEY idx_traffic_serial (serial_no),
    KEY idx_traffic_created_by (created_by),
    CONSTRAINT fk_traffic_visits_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS traffic_visit_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    visit_id INT UNSIGNED NOT NULL,
    serial_no VARCHAR(30) NOT NULL,
    visitor_name VARCHAR(190) NOT NULL DEFAULT '',
    action VARCHAR(24) NOT NULL DEFAULT 'updated',
    changed_by INT UNSIGNED NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    before_json LONGTEXT NULL,
    after_json LONGTEXT NULL,
    changes_json LONGTEXT NOT NULL,
    INDEX idx_traffic_history_visit (visit_id, changed_at),
    INDEX idx_traffic_history_changed_at (changed_at),
    INDEX idx_traffic_history_user (changed_by),
    CONSTRAINT fk_traffic_history_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO traffic_destinations (title)
SELECT * FROM (SELECT 'مدیرعامل' AS title
    UNION ALL SELECT 'مدیریت اداری'
    UNION ALL SELECT 'فاوا'
    UNION ALL SELECT 'معاونت طرح و برنامه'
    UNION ALL SELECT 'دفتر مدیرعامل'
    UNION ALL SELECT 'مدیریت پشتیبانی'
    UNION ALL SELECT 'معاونت الکترونیک') AS seed
WHERE NOT EXISTS (SELECT 1 FROM traffic_destinations);

CREATE TABLE IF NOT EXISTS categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    code VARCHAR(60) NULL UNIQUE,
    service_group ENUM('it','support') NOT NULL DEFAULT 'it',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_catalog (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    code VARCHAR(60) NOT NULL UNIQUE,
    description TEXT NULL,
    service_group ENUM('it','support') NOT NULL DEFAULT 'it',
    default_priority ENUM('normal','urgent','critical') NOT NULL DEFAULT 'normal',
    department_id INT UNSIGNED NULL,
    category_id INT UNSIGNED NULL,
    handling_unit_id INT UNSIGNED NULL,
    requires_asset TINYINT(1) NOT NULL DEFAULT 1,
    default_ticket_type ENUM('incident','request','problem','change') NOT NULL DEFAULT 'incident',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_services_department (department_id),
    INDEX idx_services_group (service_group, is_active),
    INDEX idx_services_handling (handling_unit_id),
    INDEX idx_services_category (category_id),
    CONSTRAINT fk_services_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_services_handling FOREIGN KEY (handling_unit_id) REFERENCES handling_units(id) ON DELETE SET NULL,
    CONSTRAINT fk_services_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
    CONSTRAINT fk_services_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_catalog_fields (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    service_id INT UNSIGNED NOT NULL,
    field_key VARCHAR(80) NOT NULL,
    label VARCHAR(190) NOT NULL,
    field_type ENUM('text','textarea','number','select','date') NOT NULL DEFAULT 'text',
    options_json JSON NULL,
    is_required TINYINT(1) NOT NULL DEFAULT 0,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_service_field_key (service_id, field_key),
    CONSTRAINT fk_service_field_service FOREIGN KEY (service_id) REFERENCES service_catalog(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_no VARCHAR(40) NULL,
    subject VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    category_id INT UNSIGNED NULL,
    service_id INT UNSIGNED NULL,
    ticket_type ENUM('incident','request','problem','change') NOT NULL DEFAULT 'incident',
    parent_ticket_id INT UNSIGNED NULL,
    custom_fields JSON NULL,
    service_group ENUM('it','support') NOT NULL DEFAULT 'it',
    department_id INT UNSIGNED NULL,
    requesting_unit_id INT UNSIGNED NULL,
    asset_id INT UNSIGNED NULL,
    handling_unit_id INT UNSIGNED NULL,
    support_location VARCHAR(255) NULL,
    support_equipment TEXT NULL,
    priority ENUM('normal','urgent','critical') NOT NULL DEFAULT 'normal',
    status ENUM('new','manager_review','assigned','in_progress','waiting_user','pending','resolved','closed','cancelled','rejected') NOT NULL DEFAULT 'manager_review',
    requester_id INT UNSIGNED NOT NULL,
    assigned_to INT UNSIGNED NULL,
    assigned_at DATETIME NULL,
    first_response_at DATETIME NULL,
    resolved_at DATETIME NULL,
    closed_at DATETIME NULL,
    rejected_at DATETIME NULL,
    cancel_requested_at DATETIME NULL,
    cancel_requested_by INT UNSIGNED NULL,
    cancel_request_reason TEXT NULL,
    due_at DATETIME NULL,
    sla_minutes INT UNSIGNED NULL,
    ola_policy_id INT UNSIGNED NULL,
    ola_response_due_at DATETIME NULL,
    ola_due_at DATETIME NULL,
    ola_escalation_1_at DATETIME NULL,
    ola_escalation_2_at DATETIME NULL,
    sla_paused_at DATETIME NULL,
    sla_pause_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    supervisor_id INT UNSIGNED NULL,
    supervisor_approved_at DATETIME NULL,
    supervisor_note TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_tickets_status (status),
    INDEX idx_tickets_requester (requester_id),
    UNIQUE KEY uq_tickets_no (ticket_no),
    INDEX idx_tickets_department (department_id),
    INDEX idx_tickets_service_group (service_group),
    INDEX idx_tickets_handling (handling_unit_id),
    INDEX idx_tickets_asset (asset_id),
    INDEX idx_tickets_service (service_id),
    INDEX idx_tickets_type (ticket_type),
    INDEX idx_tickets_parent (parent_ticket_id),
    INDEX idx_tickets_created (created_at),
    INDEX idx_tickets_status_created (status, created_at),
    INDEX idx_tickets_assignee_status (assigned_to, status),
    INDEX idx_tickets_requester_created (requester_id, created_at),
    INDEX idx_tickets_requesting_unit (requesting_unit_id),
    CONSTRAINT fk_tickets_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_service FOREIGN KEY (service_id) REFERENCES service_catalog(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_parent FOREIGN KEY (parent_ticket_id) REFERENCES tickets(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_handling FOREIGN KEY (handling_unit_id) REFERENCES handling_units(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_requester FOREIGN KEY (requester_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_tickets_assigned FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_supervisor FOREIGN KEY (supervisor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    is_internal TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_messages_ticket (ticket_id),
    CONSTRAINT fk_messages_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_ratings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL UNIQUE,
    agent_id INT UNSIGNED NULL,
    requester_id INT UNSIGNED NOT NULL,
    score TINYINT UNSIGNED NOT NULL,
    comment TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_ticket_rating_score CHECK (score BETWEEN 1 AND 5),
    CONSTRAINT fk_rating_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_rating_agent FOREIGN KEY (agent_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_rating_requester FOREIGN KEY (requester_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(255) NOT NULL UNIQUE,
    mime VARCHAR(150) NOT NULL,
    size_bytes INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_attachments_message FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- هستهٔ لاگ‌گیری مرکزی (هم‌تراز با migrations/024، 025، 027، 029)
    event_id CHAR(36) NULL,
    request_id CHAR(36) NULL,
    trace_id CHAR(36) NULL,
    operation_id CHAR(36) NULL,
    parent_event_id CHAR(36) NULL,
    result VARCHAR(16) NOT NULL DEFAULT 'unknown',
    code VARCHAR(40) NULL,
    category VARCHAR(24) NOT NULL DEFAULT 'audit',
    user_id INT UNSIGNED NULL,
    username VARCHAR(190) NULL,
    full_name VARCHAR(190) NULL,
    role VARCHAR(40) NULL,
    action_code VARCHAR(120) NOT NULL,
    action_label VARCHAR(190) NULL,
    module VARCHAR(80) NULL,
    target_type VARCHAR(40) NULL,
    target_id BIGINT UNSIGNED NULL,
    target_label VARCHAR(255) NULL,
    meta_json JSON NULL,
    ip_address VARCHAR(64) NULL,
    computer_name VARCHAR(190) NULL,
    hostname VARCHAR(190) NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_activity_created (created_at),
    INDEX idx_activity_user (user_id),
    INDEX idx_activity_action (action_code),
    INDEX idx_activity_module (module),
    INDEX idx_activity_ip (ip_address),
    UNIQUE KEY uq_activity_event_id (event_id),
    KEY idx_activity_request (request_id),
    INDEX idx_activity_category_result_time (category, result, created_at),
    INDEX idx_activity_trace (trace_id, operation_id),
    CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
    role VARCHAR(40) NOT NULL,
    permission VARCHAR(80) NOT NULL,
    PRIMARY KEY (role, permission),
    INDEX idx_role_perm_permission (permission)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    ticket_id INT UNSIGNED NULL,
    notification_type VARCHAR(80) NOT NULL,
    title VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME NULL,
    -- جلوگیری از اعلان تکراری (هم‌تراز با migrations/030)
    idempotency_key CHAR(64) NULL,
    INDEX idx_notifications_user (user_id, is_read, created_at),
    UNIQUE KEY uq_notifications_idempotency (idempotency_key),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    attempt_key CHAR(64) PRIMARY KEY,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    window_started DATETIME NOT NULL,
    locked_until DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_sla_alerts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    alert_type ENUM('due_soon','overdue') NOT NULL,
    due_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ticket_sla_alert (ticket_id, alert_type, due_at),
    CONSTRAINT fk_sla_alert_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- هستهٔ لاگ‌گیری مرکزی (هم‌تراز با migrations/024، 027)
    event_id CHAR(36) NULL,
    request_id CHAR(36) NULL,
    trace_id CHAR(36) NULL,
    operation_id CHAR(36) NULL,
    parent_event_id CHAR(36) NULL,
    ticket_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    event_type VARCHAR(80) NOT NULL,
    from_status VARCHAR(40) NULL,
    to_status VARCHAR(40) NULL,
    details JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_events_ticket (ticket_id),
    INDEX idx_events_created (created_at),
    UNIQUE KEY uq_ticket_event_id (event_id),
    KEY idx_ticket_events_request (request_id),
    INDEX idx_ticket_events_trace (trace_id, operation_id),
    CONSTRAINT fk_events_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS knowledge_articles (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    slug VARCHAR(190) NOT NULL UNIQUE,
    body MEDIUMTEXT NOT NULL,
    category VARCHAR(150) NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FULLTEXT KEY ft_knowledge (title, body),
    CONSTRAINT fk_knowledge_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS holidays (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    holiday_date DATE NOT NULL UNIQUE,
    title VARCHAR(190) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_holiday_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_tag VARCHAR(100) NOT NULL UNIQUE,
    record_number VARCHAR(100) NULL,
    hostname VARCHAR(190) NULL,
    -- یکتاسازی نام میزبان (هم‌تراز با migrations/014، 015، 016)
    hostname_key VARCHAR(191) NULL,
    serial_number VARCHAR(190) NULL,
    computer_type VARCHAR(100) NULL,
    manufacturer VARCHAR(190) NULL,
    model VARCHAR(190) NULL,
    asset_number VARCHAR(100) NULL,
    seal_number VARCHAR(100) NULL,
    plaque_number VARCHAR(100) NULL,
    employee_number VARCHAR(100) NULL,
    person_number VARCHAR(100) NULL,
    city VARCHAR(100) NULL,
    phone VARCHAR(80) NULL,
    owner_user_id INT UNSIGNED NULL,
    department_id INT UNSIGNED NULL,
    operating_system VARCHAR(255) NULL,
    ip_address VARCHAR(100) NULL,
    mac_address VARCHAR(100) NULL,
    cpu VARCHAR(255) NULL,
    memory_mb INT UNSIGNED NULL,
    disks_json JSON NULL,
    software_json JSON NULL,
    hardware_json JSON NULL,
    peripherals_json JSON NULL,
    domain_username VARCHAR(190) NULL,
    antivirus VARCHAR(255) NULL,
    sound_card VARCHAR(255) NULL,
    network_card VARCHAR(255) NULL,
    os_architecture VARCHAR(40) NULL,
    os_serial VARCHAR(190) NULL,
    os_install_date DATETIME NULL,
    registered_users INT UNSIGNED NULL,
    source ENUM('manual','server_inventory','agent','domain') NOT NULL DEFAULT 'manual',
    lifecycle_status ENUM('planned','in_stock','assigned','in_repair','retired','disposed') NOT NULL DEFAULT 'in_stock',
    purchase_date DATE NULL,
    warranty_until DATE NULL,
    vendor VARCHAR(190) NULL,
    acquisition_cost DECIMAL(15,2) NULL,
    disposal_note TEXT NULL,
    retired_at DATETIME NULL,
    last_inventory_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_assets_department (department_id),
    INDEX idx_assets_hostname (hostname),
    INDEX idx_assets_hostname_key (hostname_key),
    UNIQUE KEY uq_assets_hostname_key (hostname_key),
    CONSTRAINT fk_assets_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_assets_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE tickets ADD CONSTRAINT fk_tickets_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS asset_memory_modules (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    slot_no SMALLINT UNSIGNED NOT NULL,
    manufacturer VARCHAR(190) NULL,
    model VARCHAR(190) NULL,
    capacity_mb INT UNSIGNED NULL,
    speed_mhz INT UNSIGNED NULL,
    serial_number VARCHAR(190) NULL,
    collected_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_asset_memory_slot (asset_id, slot_no),
    CONSTRAINT fk_memory_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_storage_devices (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    slot_no SMALLINT UNSIGNED NOT NULL,
    device_type VARCHAR(60) NULL,
    model VARCHAR(190) NULL,
    capacity_bytes BIGINT UNSIGNED NULL,
    serial_number VARCHAR(190) NULL,
    media_type VARCHAR(100) NULL,
    interface_type VARCHAR(100) NULL,
    collected_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_asset_storage_slot (asset_id, slot_no),
    CONSTRAINT fk_storage_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_graphics_adapters (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    slot_no SMALLINT UNSIGNED NOT NULL,
    model VARCHAR(255) NULL,
    vram_mb INT UNSIGNED NULL,
    driver_version VARCHAR(100) NULL,
    collected_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_asset_graphics_slot (asset_id, slot_no),
    CONSTRAINT fk_graphics_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_peripherals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    peripheral_type ENUM('monitor','printer','scanner','modem','network_card','sound_card','case','mouse','keyboard','other') NOT NULL,
    slot_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    model VARCHAR(255) NULL,
    manufacturer VARCHAR(190) NULL,
    serial_number VARCHAR(190) NULL,
    asset_number VARCHAR(100) NULL,
    seal_number VARCHAR(100) NULL,
    details_json JSON NULL,
    source ENUM('manual','agent','server_inventory','domain') NOT NULL DEFAULT 'manual',
    collected_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_asset_peripheral_slot (asset_id, peripheral_type, slot_no),
    CONSTRAINT fk_peripheral_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_inventory_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    snapshot_json JSON NOT NULL,
    collected_by INT UNSIGNED NULL,
    collected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_asset_history_asset (asset_id),
    CONSTRAINT fk_asset_history_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
    CONSTRAINT fk_asset_history_user FOREIGN KEY (collected_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_history_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    ticket_id INT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    event_type VARCHAR(80) NOT NULL,
    title VARCHAR(255) NOT NULL,
    details TEXT NULL,
    before_json JSON NULL,
    after_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_asset_events_asset (asset_id),
    INDEX idx_asset_events_ticket (ticket_id),
    CONSTRAINT fk_asset_event_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
    CONSTRAINT fk_asset_event_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE SET NULL,
    CONSTRAINT fk_asset_event_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_relations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_asset_id INT UNSIGNED NOT NULL,
    target_asset_id INT UNSIGNED NOT NULL,
    relation_type ENUM('depends_on','connected_to','replaces','located_with','related_to') NOT NULL DEFAULT 'related_to',
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_asset_relation (source_asset_id, target_asset_id, relation_type),
    CONSTRAINT fk_relation_source FOREIGN KEY (source_asset_id) REFERENCES assets(id) ON DELETE CASCADE,
    CONSTRAINT fk_relation_target FOREIGN KEY (target_asset_id) REFERENCES assets(id) ON DELETE CASCADE,
    CONSTRAINT fk_relation_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_profiles (
    asset_id INT UNSIGNED NOT NULL PRIMARY KEY,
    record_number VARCHAR(100) NULL,
    registrar_name VARCHAR(190) NULL,
    registry_date DATETIME NULL,
    unit_name VARCHAR(190) NULL,
    computer_type VARCHAR(100) NULL,
    user_login VARCHAR(190) NULL,
    owner_full_name VARCHAR(190) NULL,
    education VARCHAR(190) NULL,
    phone VARCHAR(80) NULL,
    degree VARCHAR(190) NULL,
    skill_level VARCHAR(190) NULL,
    personnel_number VARCHAR(100) NULL,
    training_skills TEXT NULL,
    secure_info TEXT NULL,
    unit_software TEXT NULL,
    os_name VARCHAR(255) NULL,
    hostname VARCHAR(190) NULL,
    windows_serial VARCHAR(190) NULL,
    os_version VARCHAR(100) NULL,
    os_install_path VARCHAR(255) NULL,
    user_count VARCHAR(40) NULL,
    os_install_date DATETIME NULL,
    disk1_model VARCHAR(190) NULL,
    disk1_capacity VARCHAR(60) NULL,
    disk1_serial VARCHAR(190) NULL,
    disk2_model VARCHAR(190) NULL,
    disk2_capacity VARCHAR(60) NULL,
    disk2_serial VARCHAR(190) NULL,
    motherboard_model VARCHAR(190) NULL,
    motherboard_product VARCHAR(190) NULL,
    motherboard_serial VARCHAR(190) NULL,
    cpu_model VARCHAR(190) NULL,
    cpu_serial VARCHAR(190) NULL,
    cpu_cores VARCHAR(40) NULL,
    ram1 VARCHAR(190) NULL,
    ram2 VARCHAR(190) NULL,
    ram_total VARCHAR(60) NULL,
    gpu1_model VARCHAR(190) NULL,
    gpu1_memory VARCHAR(60) NULL,
    gpu2_model VARCHAR(190) NULL,
    gpu2_memory VARCHAR(60) NULL,
    audio VARCHAR(190) NULL,
    ip_address VARCHAR(100) NULL,
    mac_address VARCHAR(100) NULL,
    netcard VARCHAR(190) NULL,
    net_node VARCHAR(100) NULL,
    connected_internet TINYINT(1) NOT NULL DEFAULT 0,
    connected_network TINYINT(1) NOT NULL DEFAULT 0,
    lock_usb TINYINT(1) NOT NULL DEFAULT 0,
    lock_case TINYINT(1) NOT NULL DEFAULT 0,
    lock_cd_dvd TINYINT(1) NOT NULL DEFAULT 0,
    monitor_model VARCHAR(190) NULL,
    printer_model VARCHAR(190) NULL,
    scanner_model VARCHAR(190) NULL,
    keyboard_model VARCHAR(190) NULL,
    mouse_model VARCHAR(190) NULL,
    barcode_reader VARCHAR(190) NULL,
    antivirus VARCHAR(255) NULL,
    power_model VARCHAR(190) NULL,
    case_model VARCHAR(190) NULL,
    plaque_number VARCHAR(100) NULL,
    plaque_monitor VARCHAR(100) NULL,
    plaque_printer VARCHAR(100) NULL,
    plaque_printer2 VARCHAR(100) NULL,
    plaque_scanner VARCHAR(100) NULL,
    case_seal TEXT NULL,
    ad_dn VARCHAR(255) NULL,
    ad_os VARCHAR(255) NULL,
    ad_os_version VARCHAR(255) NULL,
    ad_last_logon DATETIME NULL,
    ad_last_seen DATETIME NULL,
    ad_scanned_at DATETIME NULL,
    ad_online TINYINT(1) NOT NULL DEFAULT 0,
    ad_description VARCHAR(255) NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_asset_profile_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
    CONSTRAINT fk_asset_profile_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ola_policies (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    department_id INT UNSIGNED NULL,
    priority ENUM('normal','urgent','critical') NOT NULL,
    response_minutes INT UNSIGNED NOT NULL,
    resolution_minutes INT UNSIGNED NOT NULL,
    escalation_1_minutes INT UNSIGNED NOT NULL,
    escalation_2_minutes INT UNSIGNED NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ola_lookup (department_id, priority, is_active),
    CONSTRAINT fk_ola_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
    CONSTRAINT fk_ola_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_ola_alerts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    alert_type ENUM('response_overdue','resolution_overdue','escalation_1','escalation_2') NOT NULL,
    due_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ticket_ola_alert (ticket_id, alert_type, due_at),
    CONSTRAINT fk_ola_alert_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE tickets ADD CONSTRAINT fk_tickets_ola_policy FOREIGN KEY (ola_policy_id) REFERENCES ola_policies(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS change_records (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    change_number VARCHAR(40) NOT NULL UNIQUE,
    title VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    justification TEXT NULL,
    risk_level ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
    impact TEXT NULL,
    planned_start DATETIME NULL,
    planned_end DATETIME NULL,
    status ENUM('draft','submitted','cab_review','approved','rejected','scheduled','implemented','rolled_back','closed') NOT NULL DEFAULT 'draft',
    department_id INT UNSIGNED NULL,
    requester_id INT UNSIGNED NOT NULL,
    owner_id INT UNSIGNED NULL,
    cab_decided_by INT UNSIGNED NULL,
    cab_decided_at DATETIME NULL,
    cab_note TEXT NULL,
    implementation_note TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_changes_status (status),
    INDEX idx_changes_department (department_id),
    INDEX idx_changes_owner (owner_id),
    CONSTRAINT fk_changes_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_changes_requester FOREIGN KEY (requester_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_changes_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_changes_cab_user FOREIGN KEY (cab_decided_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS change_approvals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    change_id INT UNSIGNED NOT NULL,
    approver_id INT UNSIGNED NULL,
    decision ENUM('submitted','approved','rejected','scheduled','implemented','rolled_back','closed') NOT NULL,
    note TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_change_approvals_change (change_id),
    CONSTRAINT fk_change_approval_change FOREIGN KEY (change_id) REFERENCES change_records(id) ON DELETE CASCADE,
    CONSTRAINT fk_change_approval_user FOREIGN KEY (approver_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS change_ticket_links (
    change_id INT UNSIGNED NOT NULL,
    ticket_id INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (change_id, ticket_id),
    CONSTRAINT fk_change_link_change FOREIGN KEY (change_id) REFERENCES change_records(id) ON DELETE CASCADE,
    CONSTRAINT fk_change_link_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_change_link_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS problem_records (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    problem_number VARCHAR(40) NOT NULL UNIQUE,
    title VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    root_cause TEXT NULL,
    workaround TEXT NULL,
    known_error TINYINT(1) NOT NULL DEFAULT 0,
    priority ENUM('normal','urgent','critical') NOT NULL DEFAULT 'normal',
    status ENUM('open','investigation','known_error','resolved','closed') NOT NULL DEFAULT 'open',
    department_id INT UNSIGNED NULL,
    created_by INT UNSIGNED NOT NULL,
    owner_id INT UNSIGNED NULL,
    resolved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_problems_status (status),
    INDEX idx_problems_department (department_id),
    INDEX idx_problems_owner (owner_id),
    CONSTRAINT fk_problems_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
    CONSTRAINT fk_problems_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_problems_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS problem_ticket_links (
    problem_id INT UNSIGNED NOT NULL,
    ticket_id INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (problem_id, ticket_id),
    CONSTRAINT fk_problem_link_problem FOREIGN KEY (problem_id) REFERENCES problem_records(id) ON DELETE CASCADE,
    CONSTRAINT fk_problem_link_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_problem_link_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_ticket_config (
    id TINYINT UNSIGNED PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    attendance_path VARCHAR(500) NOT NULL DEFAULT '',
    attendance_password_enc TEXT NULL,
    printer_mode ENUM('tcp_raw','windows_share') NOT NULL DEFAULT 'tcp_raw',
    printer_host VARCHAR(255) NOT NULL DEFAULT '',
    printer_port SMALLINT UNSIGNED NOT NULL DEFAULT 9100,
    printer_share VARCHAR(255) NOT NULL DEFAULT '',
    poll_seconds TINYINT UNSIGNED NOT NULL DEFAULT 2,
    max_batch SMALLINT UNSIGNED NOT NULL DEFAULT 100,
    guest_card_uids TEXT NULL,
    max_guest_daily SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    cut_source_rows TINYINT(1) NOT NULL DEFAULT 1,
    -- پنجرهٔ کاری Worker (هم‌تراز با migrations/031-food-worker-window.sql)
    window_enabled TINYINT(1) NOT NULL DEFAULT 0,
    window_days VARCHAR(32) NOT NULL DEFAULT '6,7,1,2,3',
    window_start TIME NOT NULL DEFAULT '11:00:00',
    window_end TIME NOT NULL DEFAULT '14:00:00',
    window_margin_before_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    window_margin_after_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
    idle_poll_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    active_poll_ms SMALLINT UNSIGNED NOT NULL DEFAULT 500,
    persistent_source_connection TINYINT(1) NOT NULL DEFAULT 1,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_food_config_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO food_ticket_config (id) VALUES (1);

CREATE TABLE IF NOT EXISTS food_ticket_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_key CHAR(64) NOT NULL UNIQUE,
    source_uid VARCHAR(80) NULL,
    source_card VARCHAR(120) NULL,
    punch_date DATE NULL,
    punch_time TIME NULL,
    personnel_code VARCHAR(100) NULL,
    user_id INT UNSIGNED NULL,
    national_code VARCHAR(30) NULL,
    full_name VARCHAR(190) NULL,
    food_type VARCHAR(190) NULL,
    ticket_key VARCHAR(190) NULL UNIQUE,
    print_job_id VARCHAR(64) NULL,
    event_type ENUM('printed','print','print_error','no_food','unknown','inactive','repeat','guest','auto_printed','auto_guest','guest_limit','config_error') NOT NULL,
    meal_type ENUM('lunch','dinner') NOT NULL DEFAULT 'lunch',
    print_status ENUM('not_printed','pending','printing','printed','print_error','failed','held_absent') NOT NULL DEFAULT 'not_printed',
    delivery_status ENUM('pending','delivered') NOT NULL DEFAULT 'pending',
    delivered_at DATETIME NULL,
    delivered_by INT UNSIGNED NULL,
    -- وضعیت واقعی حذف ردیف منبع از SOURCE_TABLE (۱.۳۳): ۱ = ردیف با اطمینان یکتا از SOURCE_TABLE پاک شده است.
    source_deleted TINYINT(1) NOT NULL DEFAULT 0,
    source_deleted_at DATETIME NULL,
    source_delete_note VARCHAR(255) NULL,
    print_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    retry_count INT NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    printer_name VARCHAR(190) NULL,
    source_payload LONGTEXT NULL,
    processed_at DATETIME NULL,
    next_retry_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_food_events_date (punch_date, created_at),
    INDEX idx_food_events_status (print_status, event_type),
    INDEX idx_food_events_user (user_id),
    CONSTRAINT fk_food_event_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_ticket_worker_status (
    id TINYINT UNSIGNED PRIMARY KEY,
    host_name VARCHAR(190) NOT NULL DEFAULT '',
    process_id INT UNSIGNED NOT NULL DEFAULT 0,
    last_seen DATETIME NULL,
    status ENUM('ok','warning','error') NOT NULL DEFAULT 'ok',
    last_message TEXT NULL,
    last_error TEXT NULL,
    processed_count INT UNSIGNED NOT NULL DEFAULT 0,
    printed_count INT UNSIGNED NOT NULL DEFAULT 0,
    error_count INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO food_ticket_worker_status (id) VALUES (1);

CREATE TABLE IF NOT EXISTS food_ticket_guest_cards (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    card_uid VARCHAR(120) NOT NULL,
    guest_name VARCHAR(190) NOT NULL DEFAULT 'مهمان',
    daily_limit SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_guest_card_uid (card_uid),
    INDEX idx_food_guest_card_active (is_active),
    CONSTRAINT fk_food_guest_card_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_ticket_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(190) NOT NULL,
    -- شناسهٔ نمایندهٔ گروه: L_UID دستگاه حضور و غیاب (شناسهٔ اصلی شناسایی)
    l_uid VARCHAR(80) NULL,
    -- کارت RFID فقط برای سازگاری با گروه‌های قدیمی؛ مبنای شناسایی نماینده نیست
    rfid_card VARCHAR(120) NULL,
    description VARCHAR(500) NULL,
    -- مهلت اعلام تغییر سلف امروز به این گروه (خالی = بدون محدودیت ساعت)
    visit_change_until TIME NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_group_uid (l_uid),
    UNIQUE KEY uq_food_group_card (rfid_card),
    INDEX idx_food_group_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_ticket_group_members (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_group_member_user (user_id),
    INDEX idx_food_group_member_group (group_id),
    CONSTRAINT fk_food_group_member_group FOREIGN KEY (group_id) REFERENCES food_ticket_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_food_group_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ثبت اجرای کارت گروهی: فقط گزارش و تشخیص تکرارِ خودِ کارت گروهی (جایگزین کنترل «یک فیش در روز» هر کاربر نیست)
CREATE TABLE IF NOT EXISTS food_ticket_group_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id INT UNSIGNED NULL,
    group_title VARCHAR(190) NULL,
    rfid_card VARCHAR(120) NOT NULL DEFAULT '',
    trigger_kind ENUM('uid','card','legacy_card') NOT NULL DEFAULT 'card',
    trigger_uid VARCHAR(80) NULL,
    source_key CHAR(64) NOT NULL,
    punch_date DATE NOT NULL,
    punch_time TIME NULL,
    run_kind ENUM('first','repeat','inactive') NOT NULL,
    status ENUM('processing','done') NOT NULL DEFAULT 'done',
    members_total INT UNSIGNED NOT NULL DEFAULT 0,
    printed_count INT UNSIGNED NOT NULL DEFAULT 0,
    repeat_count INT UNSIGNED NOT NULL DEFAULT 0,
    no_food_count INT UNSIGNED NOT NULL DEFAULT 0,
    absent_count INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_count INT UNSIGNED NOT NULL DEFAULT 0,
    error_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_group_run_source (source_key),
    INDEX idx_food_group_run_day (group_id, punch_date, run_kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- غیبت روزانه: «غیبت» به‌صورت Exception ذخیره می‌شود (نبودِ رکورد = حاضر).
-- برای هر تاریخ مستقل است؛ هیچ Reset روزانه/Cron لازم نیست.
CREATE TABLE IF NOT EXISTS food_ticket_daily_absence (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    absence_date DATE NOT NULL,
    group_id INT UNSIGNED NULL,
    user_id INT UNSIGNED NOT NULL,
    reason VARCHAR(300) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_absence_day_user (absence_date, user_id),
    INDEX idx_food_absence_group_day (group_id, absence_date),
    CONSTRAINT fk_food_absence_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_food_absence_group FOREIGN KEY (group_id) REFERENCES food_ticket_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- خوداظهاری یک‌روزه: کاربرِ بدون گروه دائم اعلام می‌کند امروز غذا را از کدام گروه می‌گیرد.
CREATE TABLE IF NOT EXISTS food_ticket_day_visits (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    visit_date DATE NOT NULL,
    group_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_day_visit_user_date (user_id, visit_date),
    INDEX idx_food_day_visit_group_date (group_id, visit_date),
    CONSTRAINT fk_food_day_visit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_food_day_visit_group FOREIGN KEY (group_id) REFERENCES food_ticket_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- تاریخچهٔ L_UID نماینده‌ها (تشخیص تردد با شناسهٔ ناشناخته + Audit)
CREATE TABLE IF NOT EXISTS food_ticket_group_uid_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uid VARCHAR(80) NOT NULL,
    group_id INT UNSIGNED NULL,
    action ENUM('set','changed','removed') NOT NULL,
    actor_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_food_uid_history_uid (uid),
    INDEX idx_food_uid_history_group (group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_ticket_print_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  event_id BIGINT UNSIGNED NULL,
  print_job_id VARCHAR(64) NULL,
  source_key CHAR(64) NULL,
  ticket_key VARCHAR(190) NULL,
  printer VARCHAR(190) NULL,
  status VARCHAR(40) NOT NULL,
  retry_count INT NOT NULL DEFAULT 0,
  message VARCHAR(500) NULL,
  INDEX idx_ftpl_event (event_id),
  INDEX idx_ftpl_job (print_job_id),
  INDEX idx_ftpl_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- هستهٔ لاگ‌گیری مرکزی (هم‌تراز با migrations/024، 025، 027، 028)
    event_id CHAR(36) NULL,
    request_id CHAR(36) NULL,
    trace_id CHAR(36) NULL,
    operation_id CHAR(36) NULL,
    parent_event_id CHAR(36) NULL,
    code VARCHAR(40) NULL,
    category VARCHAR(24) NOT NULL DEFAULT 'system',
    fingerprint CHAR(64) NULL,
    level VARCHAR(20) NOT NULL DEFAULT 'error',
    context VARCHAR(120) NULL,
    message TEXT NULL,
    meta_json JSON NULL,
    -- هم‌تراز با migrations/034 (تشدید و برچسب شدت)
    escalation_count INT UNSIGNED NOT NULL DEFAULT 0,
    escalation_label VARCHAR(64) NULL,
    user_id INT UNSIGNED NULL,
    request_uri VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_system_logs_created (created_at),
    INDEX idx_system_logs_level (level),
    -- هم‌تراز با migrations/034 (کوئری خلاصهٔ هوشمند: سطح + زمان)
    INDEX idx_system_logs_level_time (level, created_at),
    UNIQUE KEY uq_system_event_id (event_id),
    KEY idx_system_logs_request (request_id),
    KEY idx_system_logs_fingerprint_time (fingerprint, created_at),
    INDEX idx_system_logs_code_category_level_time (code, category, level, created_at),
    INDEX idx_system_logs_trace (trace_id, operation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_number_seq (
    prefix VARCHAR(20) NOT NULL PRIMARY KEY,
    seq INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- API Rate Limiting
CREATE TABLE IF NOT EXISTS api_rate_limits (
    rate_key CHAR(64) PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    window_started DATETIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_api_rate_window (window_started)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Domain scan (Active Directory computers)
CREATE TABLE IF NOT EXISTS domain_scan_runs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    started_by INT UNSIGNED NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'running',
    total INT NOT NULL DEFAULT 0,
    done INT NOT NULL DEFAULT 0,
    online INT NOT NULL DEFAULT 0,
    offline INT NOT NULL DEFAULT 0,
    failed INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS domain_scan_queue (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    run_id INT UNSIGNED NOT NULL,
    asset_id INT UNSIGNED NULL,
    hostname VARCHAR(190) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    online TINYINT(1) NOT NULL DEFAULT 0,
    message VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY run_status (run_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Additional query indexes not already covered by a key or foreign-key index.
CREATE INDEX idx_tickets_status_priority ON tickets(status, priority);
CREATE INDEX idx_users_is_active ON users(is_active);
CREATE INDEX idx_assets_lifecycle_status ON assets(lifecycle_status);
CREATE INDEX idx_ola_priority_active ON ola_policies(priority, is_active);
CREATE INDEX idx_food_ticket_events_event_type ON food_ticket_events(event_type);
CREATE INDEX idx_login_attempts_locked_until ON login_attempts(locked_until);
CREATE INDEX idx_ticket_sla_alerts_alert_type ON ticket_sla_alerts(alert_type);
CREATE INDEX idx_ticket_ola_alerts_alert_type ON ticket_ola_alerts(alert_type);
CREATE INDEX idx_ticket_events_event_type ON ticket_events(event_type);
CREATE INDEX idx_knowledge_articles_is_published ON knowledge_articles(is_published);
CREATE INDEX idx_holidays_is_active ON holidays(is_active);
CREATE INDEX idx_departments_is_active ON departments(is_active);
CREATE INDEX idx_handling_units_is_active ON handling_units(is_active);
CREATE INDEX idx_categories_group_active ON categories(service_group, is_active);
CREATE INDEX idx_service_catalog_group_active ON service_catalog(service_group, is_active);
CREATE INDEX idx_cd_dvd_records_media ON cd_dvd_records(media);
CREATE INDEX idx_traffic_destinations_is_active ON traffic_destinations(is_active);
CREATE INDEX idx_domain_scan_runs_status ON domain_scan_runs(status);
CREATE INDEX idx_domain_scan_queue_status ON domain_scan_queue(status);

-- نگاشت شمارهٔ کارت RFID به کاربر (یادگیری خودکار از ردیف‌های دارای L_UID و C_Card)
CREATE TABLE IF NOT EXISTS food_ticket_card_map (
    card_key VARCHAR(120) NOT NULL PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    personnel_code VARCHAR(100) NULL,
    hits INT NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_food_card_map_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_ticket_templates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    paper_width DECIMAL(6,1) NOT NULL DEFAULT 80.0,
    paper_height DECIMAL(6,1) NOT NULL DEFAULT 0.0,
    template_json LONGTEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_food_tpl_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================================
-- هویت نصب (توکن یگانه) و نشانگر «نصب خام»
-- ============================================================================
INSERT INTO settings (`key`, `value`)
SELECT 'db_install_token', REPLACE(UUID(), '-', '')
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM settings WHERE `key` = 'db_install_token');

INSERT INTO settings (`key`, `value`) VALUES ('installed_mode', 'empty-db')
ON DUPLICATE KEY UPDATE value = VALUES(value);

-- ============================================================================
-- بررسی سلامت نصب (اختیاری) — انتظار: هیچ رکورد کاربری گزارش نمی‌شود
-- ============================================================================
-- SELECT 'users' AS tbl, COUNT(*) AS n FROM users
-- UNION ALL SELECT 'tickets', COUNT(*) FROM tickets
-- UNION ALL SELECT 'assets', COUNT(*) FROM assets
-- UNION ALL SELECT 'food_ticket_events', COUNT(*) FROM food_ticket_events
-- UNION ALL SELECT 'food_ticket_groups', COUNT(*) FROM food_ticket_groups;
-- SELECT `value` AS db_install_token FROM settings WHERE `key` = 'db_install_token';

-- ============================================================================
-- برنامه غذایی و سفارش غذای داخلی (پنج جدول جدید، نسخه 1.38)
-- ============================================================================
-- برنامه غذایی و سفارش غذای داخلی — upgrade از 1.37.9
-- فقط پنج جدول جدید ایجاد می‌شوند. هیچ جدول/ستون/دادهٔ موجودی تغییر نمی‌کند.
-- Access فایل/جدول سفارش و Access حضور و غیاب (TENTER) دست‌نخورده باقی می‌مانند.

CREATE TABLE IF NOT EXISTS food_catalog (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    food_name VARCHAR(190) NOT NULL,
    category VARCHAR(40) NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_catalog_name (food_name),
    INDEX idx_food_catalog_active (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_calendar (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    food_date DATE NOT NULL,
    meal_type ENUM('lunch','dinner') NOT NULL DEFAULT 'lunch',
    order_status ENUM('open','closed') NOT NULL DEFAULT 'open',
    note VARCHAR(255) NULL,
    closed_by INT UNSIGNED NULL,
    closed_at DATETIME NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_calendar_date_meal (food_date, meal_type),
    INDEX idx_food_calendar_status_date (order_status, food_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_calendar_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    calendar_id INT UNSIGNED NOT NULL,
    food_id INT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_calendar_item (calendar_id, food_id),
    INDEX idx_food_calendar_items_food (food_id),
    INDEX idx_food_calendar_items_active (calendar_id, active),
    CONSTRAINT fk_food_calendar_item_calendar FOREIGN KEY (calendar_id) REFERENCES food_calendar(id) ON DELETE CASCADE,
    CONSTRAINT fk_food_calendar_item_food FOREIGN KEY (food_id) REFERENCES food_catalog(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_id INT UNSIGNED NOT NULL,
    calendar_item_id INT UNSIGNED NOT NULL,
    food_date DATE NOT NULL,
    meal_type ENUM('lunch','dinner') NOT NULL DEFAULT 'lunch',
    created_by INT UNSIGNED NOT NULL,
    status ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_order_employee_date_meal (employee_id, food_date, meal_type),
    INDEX idx_food_orders_date_status (food_date, status),
    INDEX idx_food_orders_item_status (calendar_item_id, status),
    CONSTRAINT fk_food_order_calendar_item FOREIGN KEY (calendar_item_id) REFERENCES food_calendar_items(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_order_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NULL,
    calendar_id INT UNSIGNED NULL,
    action VARCHAR(40) NOT NULL,
    user_id INT UNSIGNED NULL,
    old_value TEXT NULL,
    new_value TEXT NULL,
    reason VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_food_order_logs_order (order_id),
    INDEX idx_food_order_logs_calendar (calendar_id),
    INDEX idx_food_order_logs_created (created_at),
    CONSTRAINT fk_food_order_log_order FOREIGN KEY (order_id) REFERENCES food_orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_food_order_log_calendar FOREIGN KEY (calendar_id) REFERENCES food_calendar(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- درخواست لغو سفارش در روز بسته‌شده؛ تأیید با مدیر پشتیبانی
CREATE TABLE IF NOT EXISTS food_order_cancel_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    requested_by INT UNSIGNED NOT NULL,
    food_date DATE NOT NULL,
    note VARCHAR(300) NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(300) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_food_cancel_req_status (status, created_at),
    INDEX idx_food_cancel_req_order (order_id),
    INDEX idx_food_cancel_req_employee (employee_id, food_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- همگامسازی با schema.sql (نسخهٔ ۱.۶۲.۳۶): چهار جدولی که فقط در schema.sql
-- تعریف شده بودند. فقط ایجاد میشوند (IF NOT EXISTS)؛ هیچ داده یا جدولی حذف نمیشود.
-- ترتیب: بعد از food_catalog است تا کلید خارجی food_guest_requests برقرار باشد.
-- ============================================================================

CREATE TABLE IF NOT EXISTS chatbot_faq (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    question VARCHAR(255) NOT NULL,
    answer TEXT NOT NULL,
    keywords VARCHAR(500) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    INDEX idx_chatbot_faq_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chatbot_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    question VARCHAR(500) NOT NULL,
    faq_id INT UNSIGNED NULL,
    intent VARCHAR(80) NULL,
    score DECIMAL(6,3) NOT NULL DEFAULT 0,
    helpful TINYINT(1) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chatbot_logs_created (created_at),
    INDEX idx_chatbot_logs_faq (faq_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_incidents (
    fingerprint CHAR(40) NOT NULL PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    status ENUM('open','investigating','resolved') NOT NULL DEFAULT 'open',
    note TEXT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_guest_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_date DATE NOT NULL,
    meal_type ENUM('lunch','dinner') NOT NULL DEFAULT 'lunch',
    organization VARCHAR(190) NOT NULL,
    guest_count SMALLINT UNSIGNED NOT NULL,
    food_id INT UNSIGNED NULL,
    requester_name VARCHAR(150) NOT NULL,
    deputy_unit_id INT UNSIGNED NULL,
    note VARCHAR(500) NULL,
    status ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_by INT UNSIGNED NULL,
    cancelled_at DATETIME NULL,
    KEY idx_food_guest_requests_date_status (request_date, status),
    KEY idx_food_guest_requests_deputy (deputy_unit_id, request_date),
    CONSTRAINT fk_food_guest_requests_food FOREIGN KEY (food_id) REFERENCES food_catalog (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- همگام‌سازی با مهاجرت 022: تطبیق روزانه و فاکتورهای ماهانهٔ غذا.
-- تطبیق سفارش و توزیع غذای روزانه و بایگانی فاکتورهای ماهانه.
-- افزایشی است؛ سفارش‌ها، درخواست مهمان و سوابق غیبت موجود را تغییر یا حذف نمی‌کند.

CREATE TABLE IF NOT EXISTS food_meal_reconciliations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    food_date DATE NOT NULL,
    meal_type ENUM('lunch','dinner') NOT NULL DEFAULT 'lunch',
    employee_orders_at_order INT UNSIGNED NULL,
    guest_meals_at_order INT UNSIGNED NULL,
    supplier_order_quantity INT UNSIGNED NOT NULL DEFAULT 0,
    received_quantity INT UNSIGNED NULL,
    employee_served_quantity INT UNSIGNED NULL,
    guest_served_quantity INT UNSIGNED NULL,
    waste_quantity INT UNSIGNED NOT NULL DEFAULT 0,
    leftover_staff_quantity INT UNSIGNED NULL,
    leftover_waste_quantity INT UNSIGNED NULL,
    leftover_keep_quantity INT UNSIGNED NULL,
    leftover_other_quantity INT UNSIGNED NULL,
    leftover_other_note VARCHAR(500) NULL,
    status ENUM('ordered','closed') NOT NULL DEFAULT 'ordered',
    note VARCHAR(1000) NULL,
    ordered_by INT UNSIGNED NULL,
    ordered_at DATETIME NULL,
    snapshot_at DATETIME NULL,
    closed_by INT UNSIGNED NULL,
    closed_at DATETIME NULL,
    created_by INT UNSIGNED NULL,
    updated_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_meal_reconciliation_date_meal (food_date, meal_type),
    INDEX idx_food_meal_reconciliation_status_date (status, food_date),
    INDEX idx_food_meal_reconciliation_month_meal (food_date, meal_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_guest_actuals (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    food_date DATE NOT NULL,
    meal_type ENUM('lunch','dinner') NOT NULL DEFAULT 'lunch',
    root_unit_id INT UNSIGNED NOT NULL DEFAULT 0,
    root_name VARCHAR(190) NOT NULL DEFAULT '',
    root_type VARCHAR(32) NOT NULL DEFAULT '',
    requested_count INT UNSIGNED NOT NULL DEFAULT 0,
    actual_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_by INT UNSIGNED NULL,
    updated_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_guest_actuals_day (food_date, meal_type, root_unit_id),
    KEY idx_food_guest_actuals_root (root_unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_monthly_invoices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invoice_month DATE NOT NULL,
    invoice_date DATE NOT NULL,
    supplier_name VARCHAR(190) NOT NULL,
    invoice_number VARCHAR(100) NOT NULL,
    portion_count INT UNSIGNED NOT NULL,
    amount_toman BIGINT UNSIGNED NULL,
    amount_irr BIGINT UNSIGNED NULL,
    finalized_at DATETIME NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(96) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    size_bytes INT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    uploaded_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_monthly_invoice_number (invoice_month, supplier_name, invoice_number),
    UNIQUE KEY uq_food_monthly_invoice_stored_name (stored_name),
    INDEX idx_food_monthly_invoice_month (invoice_month, invoice_date),
    INDEX idx_food_monthly_invoice_finalized (invoice_month, finalized_at),
    INDEX idx_food_monthly_invoice_uploaded_by (uploaded_by, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- گروه‌های عمومی دسترسی؛ مجوزهای گروه به مجوزهای نقش اضافه می‌شوند.
CREATE TABLE IF NOT EXISTS user_access_groups (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NULL,
    created_by INT UNSIGNED NULL,
    updated_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_access_groups_name (name),
    INDEX idx_user_access_groups_updated_at (updated_at),
    CONSTRAINT fk_user_access_groups_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_user_access_groups_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_access_group_members (
    group_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    added_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, user_id),
    INDEX idx_user_access_group_members_user (user_id, group_id),
    CONSTRAINT fk_user_access_group_members_group FOREIGN KEY (group_id) REFERENCES user_access_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_access_group_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_access_group_members_added_by FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_access_group_permissions (
    group_id INT UNSIGNED NOT NULL,
    permission_code VARCHAR(100) NOT NULL,
    assigned_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, permission_code),
    INDEX idx_user_access_group_permissions_code (permission_code),
    CONSTRAINT fk_user_access_group_permissions_group FOREIGN KEY (group_id) REFERENCES user_access_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_access_group_permissions_assigned_by FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────────
-- پیگیری خطاهای لاگ و هشدار سلامت (هم‌تراز با migrations/025 و 026).
-- این جدول‌ها پیش از این فقط در مهاجرت‌ها بودند و چون install.php پوشهٔ
-- migrations/ را اجرا نمی‌کند، یک نصب تازه اصلاً آن‌ها را نداشت.
-- ─────────────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS log_issues (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fingerprint CHAR(64) NOT NULL,
    code VARCHAR(40) NOT NULL,
    category VARCHAR(24) NOT NULL DEFAULT 'system',
    context VARCHAR(120) NOT NULL DEFAULT 'system',
    severity VARCHAR(20) NOT NULL DEFAULT 'error',
    title VARCHAR(255) NOT NULL,
    first_seen DATETIME NOT NULL,
    last_seen DATETIME NOT NULL,
    occurrences BIGINT UNSIGNED NOT NULL DEFAULT 1,
    last_event_id CHAR(36) NULL,
    last_request_id CHAR(36) NULL,
    status ENUM('open','investigating','resolved') NOT NULL DEFAULT 'open',
    resolution_note VARCHAR(1000) NULL,
    assigned_to INT UNSIGNED NULL,
    last_notified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_log_issues_fingerprint (fingerprint),
    KEY idx_log_issues_status_severity (status, severity),
    KEY idx_log_issues_last_seen (last_seen),
    KEY idx_log_issues_code_category (code, category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS logging_health_alerts (
    alert_key VARCHAR(80) NOT NULL,
    last_sent_at DATETIME NULL,
    last_state VARCHAR(20) NOT NULL DEFAULT 'clear',
    occurrences BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (alert_key),
    KEY idx_logging_alert_sent (last_sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS log_issue_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    fingerprint CHAR(64) NOT NULL,
    actor_id INT UNSIGNED NULL,
    request_id CHAR(36) NULL,
    before_status VARCHAR(20) NULL,
    after_status VARCHAR(20) NOT NULL,
    before_assigned_to INT UNSIGNED NULL,
    after_assigned_to INT UNSIGNED NULL,
    before_note VARCHAR(1000) NULL,
    after_note VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_log_issue_history_fingerprint_time (fingerprint, created_at),
    KEY idx_log_issue_history_actor_time (actor_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS log_issue_events (
    event_id CHAR(36) NOT NULL PRIMARY KEY,
    fingerprint CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_log_issue_events_fingerprint_time (fingerprint, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS log_issue_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    notification_key CHAR(64) NOT NULL,
    fingerprint CHAR(64) NOT NULL,
    recipient_id INT UNSIGNED NOT NULL,
    state ENUM('pending','sending','sent','failed') NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_error VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    delivered_at DATETIME NULL,
    UNIQUE KEY uq_log_issue_notification_key (notification_key),
    KEY idx_log_issue_notification_due (state, next_attempt_at),
    KEY idx_log_issue_notification_fingerprint (fingerprint)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- رجیستری مهاجرت‌های اجراشده. تا پیش از این فقط system-update.php آن را
-- در لحظهٔ نیاز می‌ساخت؛ بودنش در اسکیمای پایه، نصب تازه را هم‌شکل می‌کند.
CREATE TABLE IF NOT EXISTS schema_updates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    version VARCHAR(32) NOT NULL,
    migration VARCHAR(190) NOT NULL,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_schema_update (version, migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- برنامهٔ نوبت‌های رسیدگی کارشناسان (مرکز درخواست‌ها — فاز ۴)
-- همتای افزایشی migrations/035-request-center-appointments.sql؛ هر دو idempotent هستند تا نصب تازه و ارتقاء به یک نتیجه برسند.
CREATE TABLE IF NOT EXISTS request_center_appointments (
    id               INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    ticket_id        INT UNSIGNED      NOT NULL,
    assignee_id      INT UNSIGNED      NOT NULL,
    starts_at        DATETIME          NOT NULL,
    ends_at          DATETIME          NOT NULL,
    kind             VARCHAR(24)       NOT NULL DEFAULT 'work',
    status           VARCHAR(16)       NOT NULL DEFAULT 'planned',
    note             VARCHAR(500)      NULL,
    created_by       INT UNSIGNED      NOT NULL,
    created_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rc_appt_assignee_time (assignee_id, starts_at, ends_at),
    KEY idx_rc_appt_ticket (ticket_id),
    KEY idx_rc_appt_status_time (status, starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- نصب تازه از اسکیما‌ی تجمیعی ساخته می‌شود؛ مهاجرت‌های تاریخی در همین اسکیما اعمال شده‌اند.
-- ثبت baseline مانع گزارش کاذب «مهاجرت اجرا نشده» روی نصب تازه می‌شود.
INSERT IGNORE INTO schema_updates (version, migration) VALUES
    ('1.62.88', '001-local-accounts.sql'),
    ('1.62.88', '002-traffic-notices.sql'),
    ('1.62.88', '003-sync-schema-151.sql'),
    ('1.62.88', '004-ticket-cancellation.sql'),
    ('1.62.88', '005-normalize-pending-status.sql'),
    ('1.62.88', '006-food-meal-type.sql'),
    ('1.62.88', '007-traffic-visit-history.sql'),
    ('1.62.88', '008-traffic-destination-approver.sql'),
    ('1.62.88', '009-traffic-destination-multi-approver.sql'),
    ('1.62.88', '010-org-liaison-units.sql'),
    ('1.62.88', '011-manual-attendance-delivery.sql'),
    ('1.62.88', '012-manual-attendance-clears-absences.sql'),
    ('1.62.88', '013-manual-attendance-record-backfill.sql'),
    ('1.62.88', '014-asset-identity-dedupe.sql'),
    ('1.62.88', '015-asset-identity-hotfix.sql'),
    ('1.62.88', '016-auto-asset-finish.sql'),
    ('1.62.88', '017-org-tree-order.sql'),
    ('1.62.88', '018-org-company-separation.sql'),
    ('1.62.88', '019-traffic-destination-link.sql'),
    ('1.62.88', '020-traffic-destination-upgrade.sql'),
    ('1.62.88', '021-food-auto-receipts.sql'),
    ('1.62.88', '022-food-meal-reconciliation-invoices.sql'),
    ('1.62.88', '023-user-access-groups.sql'),
    ('1.62.88', '024-central-logging.sql'),
    ('1.62.88', '025-logging-issues-alerts.sql'),
    ('1.62.88', '026-logging-legacy-result-unknown.sql'),
    ('1.62.88', '027-logging-correlation-ids.sql'),
    ('1.62.88', '028-logging-fingerprint-v2.sql'),
    ('1.62.88', '029-activity-result-default-unknown.sql'),
    ('1.62.88', '030-logging-notification-idempotency-and-ticket-history.sql'),
    ('1.62.88', '031-food-worker-window.sql'),
    ('1.62.88', '032-schema-updates-baseline.sql'),
    -- ۰۳۳ فقط داده‌های قدیمی را اصلاح می‌کند؛ عمداً در خط مبنا ثبت نمی‌شود تا
    -- به‌عنوان مهاجرت داده‌ایِ امن و قابل‌اجرای مجدد جداگانه انجام شود.
    ('1.62.88', '034-logging-escalation.sql'),
    -- ۰۳۶ و ۰۳۷ هم در اسکیما اعمال شده‌اند (ستون‌های leftover_* و backfill تحویل).
    ('1.62.95', '036-food-meal-leftover-disposition.sql'),
    ('1.62.95', '037-food-auto-receipts-delivered.sql'),
    -- ۰۳۵: جدولش را همین فایل در بالا می‌سازد (request_center_appointments)؛
    -- بدون این ردیف، نصب تازه از install-empty-db هشدار کاذب «۰۳۵ اجرا نشده» می‌داد.
    ('1.63', '035-request-center-appointments.sql'),
    -- ۰۳۸ و ۰۳۹ نیز در این اسکیما اعمال/idempotent هستند؛ بدون این ردیف‌ها نصب تازه هشدار کاذب «اجرا نشده» می‌داد.
    ('1.63.2', '038-food-guest-actuals.sql'),
    ('1.63.2', '039-liaison-manager-role-sync.sql'),
    -- ۰۴۰ نیز idempotent است و در این اسکیما اعمال می‌شود (نگاشت پایدار ردیف رسیدگی به واحد چارت).
    ('1.63.3', '040-org-routing-departments.sql'),
    ('1.63.4', '041-food-monthly-prices-and-leftover-allocations.sql'),
    ('1.63.4', '042-food-invoice-finalization-state.sql'),
    ('1.64.0', '043-fleet-core.sql');



-- Tables added in 1.63.4
-- 041 — قیمت قطعی ماهانه، تخصیص مستقل مانده و مبلغ فاکتور به ریال.

CREATE TABLE IF NOT EXISTS food_monthly_prices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invoice_month DATE NOT NULL,
    food_id INT UNSIGNED NOT NULL,
    price_irr BIGINT UNSIGNED NOT NULL,
    invoice_id BIGINT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_month_price (invoice_month, food_id),
    INDEX idx_food_month_price_food_month (food_id, invoice_month),
    CONSTRAINT fk_food_month_price_food FOREIGN KEY (food_id) REFERENCES food_catalog(id) ON DELETE RESTRICT,
    CONSTRAINT fk_food_month_price_invoice FOREIGN KEY (invoice_id) REFERENCES food_monthly_invoices(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_leftover_allocations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reconciliation_id BIGINT UNSIGNED NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    is_current TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_food_leftover_reconciliation (reconciliation_id),
    INDEX idx_food_leftover_employee (employee_id, created_at),
    CONSTRAINT fk_food_leftover_reconciliation FOREIGN KEY (reconciliation_id) REFERENCES food_meal_reconciliations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_reconciliation_change_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reconciliation_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(80) NOT NULL,
    changed_by INT UNSIGNED NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reason VARCHAR(500) NULL,
    old_value LONGTEXT NULL,
    new_value LONGTEXT NULL,
    INDEX idx_food_recon_audit_target (reconciliation_id, changed_at),
    INDEX idx_food_recon_audit_user (changed_by, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fleet Management fresh-install schema (kept in sync with migrations/043-fleet-core.sql)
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

-- Hardware Inventory (1.63.13) — شناسنامهٔ سخت‌افزاری، مستقل از assets/tickets
-- ============================================================================
-- Hardware Inventory fresh-install baseline (migrations 043 through 048).
-- Hardware Inventory مستقل؛ مالک داده: ماژول hardware-inventory
-- فقط جداول جدید؛ هیچ تغییری در assets یا tickets انجام نمی‌شود.
CREATE TABLE IF NOT EXISTS hardware_inventory_agents (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_uuid CHAR(36) NOT NULL,
 asset_tag VARCHAR(100) NULL, hostname VARCHAR(190) NULL, machine_guid VARCHAR(100) NULL,
 token_hash CHAR(64) NOT NULL, token_label VARCHAR(120) NOT NULL DEFAULT 'agent',
 is_enabled TINYINT(1) NOT NULL DEFAULT 1, last_seen_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id), UNIQUE KEY uq_hwi_agent_uuid (agent_uuid),
 KEY idx_hwi_agent_enabled_seen (is_enabled,last_seen_at), KEY idx_hwi_agent_hostname (hostname), KEY idx_hwi_agent_asset_tag (asset_tag)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS hardware_inventory_snapshots (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id BIGINT UNSIGNED NOT NULL,
 captured_at DATETIME NOT NULL, received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 payload_sha256 CHAR(64) NOT NULL, payload_json MEDIUMTEXT NOT NULL,
 search_text MEDIUMTEXT NULL,
 PRIMARY KEY (id), UNIQUE KEY uq_hwi_snapshot_dedupe (agent_id,payload_sha256),
 KEY idx_hwi_snapshot_agent_time (agent_id,captured_at),
 FULLTEXT KEY ft_hwi_snapshot_search (search_text),
 CONSTRAINT fk_hwi_snapshot_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS hardware_inventory_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id BIGINT UNSIGNED NOT NULL,
 event_uuid CHAR(36) NOT NULL, event_type VARCHAR(80) NOT NULL,
 occurred_at DATETIME NOT NULL, received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 payload_json TEXT NOT NULL, PRIMARY KEY (id), UNIQUE KEY uq_hwi_event_uuid (event_uuid),
 KEY idx_hwi_event_agent_time (agent_id,occurred_at),
 CONSTRAINT fk_hwi_event_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS hardware_inventory_nonces (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, agent_id BIGINT UNSIGNED NOT NULL,
 nonce CHAR(36) NOT NULL, seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id), UNIQUE KEY uq_hwi_nonce_agent (agent_id,nonce), KEY idx_hwi_nonce_seen (seen_at),
 CONSTRAINT fk_hwi_nonce_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Hardware Inventory: operator-managed tags and append-only notes.
CREATE TABLE IF NOT EXISTS hardware_inventory_notes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 agent_id BIGINT UNSIGNED NOT NULL,
 category VARCHAR(80) NOT NULL DEFAULT 'general',
 note TEXT NOT NULL,
 created_by INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 KEY idx_hwi_notes_agent_time (agent_id,created_at),
 FULLTEXT KEY ft_hwi_notes_note (note),
 CONSTRAINT fk_hwi_note_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
 CONSTRAINT fk_hwi_note_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hardware_inventory_tags (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 agent_id BIGINT UNSIGNED NOT NULL,
 tag VARCHAR(100) NOT NULL,
 created_by INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_hwi_agent_tag (agent_id,tag),
 FULLTEXT KEY ft_hwi_tags_tag (tag),
 CONSTRAINT fk_hwi_tag_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
 CONSTRAINT fk_hwi_tag_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Hardware Inventory: printed hand-over forms (فرم تحویل دستگاه).
CREATE TABLE IF NOT EXISTS hardware_inventory_handovers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    agent_id BIGINT UNSIGNED NOT NULL,
    form_number VARCHAR(40) NOT NULL,
    hostname VARCHAR(190) NOT NULL,
    asset_tag VARCHAR(100) NULL,
    recipient_name VARCHAR(190) NOT NULL,
    recipient_unit VARCHAR(190) NULL,
    recipient_personnel_number VARCHAR(100) NULL,
    recipient_phone VARCHAR(80) NULL,
    delivered_by VARCHAR(190) NULL,
    device_json MEDIUMTEXT NOT NULL,
    notes TEXT NULL,
    printed_by INT UNSIGNED NULL,
    printed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    signed_at DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_hwi_handover_form (form_number),
    KEY idx_hwi_handover_agent (agent_id, printed_at),
    KEY idx_hwi_handover_date (printed_at),
    CONSTRAINT fk_hwi_handover_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
    CONSTRAINT fk_hwi_handover_user FOREIGN KEY (printed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hardware Inventory: preserve the 76-field legacy equipment profile independently per managed endpoint.
CREATE TABLE IF NOT EXISTS hardware_inventory_profiles (
    agent_id BIGINT UNSIGNED NOT NULL,
    profile_json LONGTEXT NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (agent_id),
    KEY idx_hwi_profile_updated (updated_at),
    CONSTRAINT fk_hwi_profile_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE,
    CONSTRAINT fk_hwi_profile_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Hardware Inventory hardening: token grace, request rate limits and searchable snapshots.
CREATE TABLE IF NOT EXISTS hardware_inventory_previous_tokens (
    agent_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (agent_id,token_hash),
    KEY idx_hwi_previous_token_expiry (expires_at),
    KEY idx_hwi_previous_agent_expiry (agent_id,expires_at),
    CONSTRAINT fk_hwi_previous_token_agent FOREIGN KEY (agent_id) REFERENCES hardware_inventory_agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hardware_inventory_rate_limits (
    scope_type VARCHAR(8) NOT NULL,
    scope_key CHAR(64) NOT NULL,
    window_started_at DATETIME NOT NULL,
    request_count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (scope_type,scope_key),
    KEY idx_hwi_rate_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- 1.63.13: principals that can manage or export Inventory must also be able to view it.

CREATE TABLE IF NOT EXISTS schema_updates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    version VARCHAR(32) NOT NULL,
    migration VARCHAR(190) NOT NULL,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_schema_update (version, migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- برنامهٔ نوبت‌های رسیدگی کارشناسان (مرکز درخواست‌ها — فاز ۴)
-- همتای افزایشی migrations/035-request-center-appointments.sql؛ هر دو idempotent هستند تا نصب تازه و ارتقاء به یک نتیجه برسند.
CREATE TABLE IF NOT EXISTS request_center_appointments (
    id               INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    ticket_id        INT UNSIGNED      NOT NULL,
    assignee_id      INT UNSIGNED      NOT NULL,
    starts_at        DATETIME          NOT NULL,
    ends_at          DATETIME          NOT NULL,
    kind             VARCHAR(24)       NOT NULL DEFAULT 'work',
    status           VARCHAR(16)       NOT NULL DEFAULT 'planned',
    note             VARCHAR(500)      NULL,
    created_by       INT UNSIGNED      NOT NULL,
    created_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rc_appt_assignee_time (assignee_id, starts_at, ends_at),
    KEY idx_rc_appt_ticket (ticket_id),
    KEY idx_rc_appt_status_time (status, starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- نصب تازه از اسکیما‌ی تجمیعی ساخته می‌شود؛ مهاجرت‌های تاریخی در همین اسکیما اعمال شده‌اند.
-- ثبت baseline مانع گزارش کاذب «مهاجرت اجرا نشده» روی نصب تازه می‌شود.
INSERT IGNORE INTO schema_updates (version, migration) VALUES
    ('1.62.88', '001-local-accounts.sql'),
    ('1.62.88', '002-traffic-notices.sql'),
    ('1.62.88', '003-sync-schema-151.sql'),
    ('1.62.88', '004-ticket-cancellation.sql'),
    ('1.62.88', '005-normalize-pending-status.sql'),
    ('1.62.88', '006-food-meal-type.sql'),
    ('1.62.88', '007-traffic-visit-history.sql'),
    ('1.62.88', '008-traffic-destination-approver.sql'),
    ('1.62.88', '009-traffic-destination-multi-approver.sql'),
    ('1.62.88', '010-org-liaison-units.sql'),
    ('1.62.88', '011-manual-attendance-delivery.sql'),
    ('1.62.88', '012-manual-attendance-clears-absences.sql'),
    ('1.62.88', '013-manual-attendance-record-backfill.sql'),
    ('1.62.88', '014-asset-identity-dedupe.sql'),
    ('1.62.88', '015-asset-identity-hotfix.sql'),
    ('1.62.88', '016-auto-asset-finish.sql'),
    ('1.62.88', '017-org-tree-order.sql'),
    ('1.62.88', '018-org-company-separation.sql'),
    ('1.62.88', '019-traffic-destination-link.sql'),
    ('1.62.88', '020-traffic-destination-upgrade.sql'),
    ('1.62.88', '021-food-auto-receipts.sql'),
    ('1.62.88', '022-food-meal-reconciliation-invoices.sql'),
    ('1.62.88', '023-user-access-groups.sql'),
    ('1.62.88', '024-central-logging.sql'),
    ('1.62.88', '025-logging-issues-alerts.sql'),
    ('1.62.88', '026-logging-legacy-result-unknown.sql'),
    ('1.62.88', '027-logging-correlation-ids.sql'),
    ('1.62.88', '028-logging-fingerprint-v2.sql'),
    ('1.62.88', '029-activity-result-default-unknown.sql'),
    ('1.62.88', '030-logging-notification-idempotency-and-ticket-history.sql'),
    ('1.62.88', '031-food-worker-window.sql'),
    ('1.62.88', '032-schema-updates-baseline.sql'),
    -- ۰۳۳ فقط داده‌های قدیمی را اصلاح می‌کند؛ عمداً در خط مبنا ثبت نمی‌شود تا
    -- به‌عنوان مهاجرت داده‌ایِ امن و قابل‌اجرای مجدد جداگانه انجام شود.
    ('1.62.88', '034-logging-escalation.sql'),
    -- ۰۳۶ و ۰۳۷ هم در اسکیما اعمال شده‌اند (ستون‌های leftover_* و backfill تحویل).
    ('1.62.95', '036-food-meal-leftover-disposition.sql'),
    ('1.62.95', '037-food-auto-receipts-delivered.sql'),
    -- ۰۳۵: جدولش را همین فایل در بالا می‌سازد (request_center_appointments)؛
    -- بدون این ردیف، نصب تازه از install-empty-db هشدار کاذب «۰۳۵ اجرا نشده» می‌داد.
    ('1.63', '035-request-center-appointments.sql'),
    -- ۰۳۸ و ۰۳۹ نیز در این اسکیما اعمال/idempotent هستند؛ بدون این ردیف‌ها نصب تازه هشدار کاذب «اجرا نشده» می‌داد.
    ('1.63.2', '038-food-guest-actuals.sql'),
    ('1.63.2', '039-liaison-manager-role-sync.sql'),
    -- ۰۴۰ نیز idempotent است و در این اسکیما اعمال می‌شود (نگاشت پایدار ردیف رسیدگی به واحد چارت).
    ('1.63.3', '040-org-routing-departments.sql'),
    ('1.63.4', '041-food-monthly-prices-and-leftover-allocations.sql'),
    ('1.63.4', '042-food-invoice-finalization-state.sql'),
    ('1.63.13', '043-hardware-inventory-core.sql'),
    ('1.63.13', '044-hardware-inventory-notes-and-tags.sql'),
    ('1.63.13', '045-hardware-inventory-profiles.sql'),
    ('1.63.13', '046-hardware-inventory-security-hardening.sql'),
    ('1.63.13', '047-hardware-inventory-independent-permissions.sql'),
    ('1.63.13', '048-hardware-inventory-view-permission-dependency.sql'),
    ('1.63.13', '049-hardware-inventory-search-index.sql'),
    ('1.63.13', '050-hardware-inventory-handovers.sql');



-- Tables added in 1.63.4
-- 041 — قیمت قطعی ماهانه، تخصیص مستقل مانده و مبلغ فاکتور به ریال.

CREATE TABLE IF NOT EXISTS food_monthly_prices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invoice_month DATE NOT NULL,
    food_id INT UNSIGNED NOT NULL,
    price_irr BIGINT UNSIGNED NOT NULL,
    invoice_id BIGINT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_food_month_price (invoice_month, food_id),
    INDEX idx_food_month_price_food_month (food_id, invoice_month),
    CONSTRAINT fk_food_month_price_food FOREIGN KEY (food_id) REFERENCES food_catalog(id) ON DELETE RESTRICT,
    CONSTRAINT fk_food_month_price_invoice FOREIGN KEY (invoice_id) REFERENCES food_monthly_invoices(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_leftover_allocations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reconciliation_id BIGINT UNSIGNED NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    is_current TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_food_leftover_reconciliation (reconciliation_id),
    INDEX idx_food_leftover_employee (employee_id, created_at),
    CONSTRAINT fk_food_leftover_reconciliation FOREIGN KEY (reconciliation_id) REFERENCES food_meal_reconciliations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_reconciliation_change_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reconciliation_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(80) NOT NULL,
    changed_by INT UNSIGNED NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reason VARCHAR(500) NULL,
    old_value LONGTEXT NULL,
    new_value LONGTEXT NULL,
    INDEX idx_food_recon_audit_target (reconciliation_id, changed_at),
    INDEX idx_food_recon_audit_user (changed_by, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1.63.13: whoever can manage or export Inventory must also be able to view it.
-- (همان دو ردیف ساختاری schema.sql؛ نصب تازه بدون آن‌ها صفحهٔ ماژول را برای مدیر باز نمی‌کند.)
INSERT IGNORE INTO role_permissions (role, permission)
SELECT DISTINCT role, 'hardware_inventory.view'
FROM role_permissions
WHERE permission IN ('hardware_inventory.manage', 'hardware_inventory.export');

INSERT IGNORE INTO user_access_group_permissions (group_id, permission_code, assigned_by)
SELECT group_id, 'hardware_inventory.view', MAX(assigned_by)
FROM user_access_group_permissions
WHERE permission_code IN ('hardware_inventory.manage', 'hardware_inventory.export')
GROUP BY group_id;

CREATE TABLE IF NOT EXISTS food_absence_excuse_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    absence_date DATE NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    meal_type ENUM('lunch','dinner') NOT NULL DEFAULT 'lunch',
    is_excused TINYINT(1) NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    changed_by INT UNSIGNED NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_food_excuse_day (absence_date, meal_type, employee_id, id),
    KEY idx_food_excuse_employee (employee_id, meal_type, absence_date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hardware Inventory: schema only for switch metadata and MAC-to-port links.
-- Match the R6 runtime definitions without modifying existing tables.
CREATE TABLE IF NOT EXISTS hardware_inventory_switch_links (
    mac VARCHAR(12) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    switch_name VARCHAR(255) NOT NULL DEFAULT '',
    switch_ip VARCHAR(45) NOT NULL DEFAULT '',
    switch_port VARCHAR(255) NOT NULL DEFAULT '',
    switch_port_desc VARCHAR(255) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (mac),
    KEY idx_hwi_switch_links_switch (switch_ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hardware_inventory_switches (
    switch_ip VARCHAR(45) NOT NULL,
    community VARCHAR(128) NOT NULL DEFAULT '',
    version TINYINT UNSIGNED NOT NULL DEFAULT 1,
    system_name VARCHAR(255) NOT NULL DEFAULT '',
    system_description VARCHAR(512) NOT NULL DEFAULT '',
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (switch_ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_updates (version, migration) VALUES
 ('1.63.12', '051-food-absence-excuses.sql'),
 ('1.63.13', '052-hardware-inventory-switches.sql');
