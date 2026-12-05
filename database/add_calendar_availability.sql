CREATE TABLE IF NOT EXISTS blocked_dates (
    blocked_date DATE PRIMARY KEY,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS calendar_availability_lock (
    lock_id TINYINT UNSIGNED PRIMARY KEY
) ENGINE=InnoDB;

INSERT IGNORE INTO calendar_availability_lock (lock_id) VALUES (1);
