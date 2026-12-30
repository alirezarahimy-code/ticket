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
