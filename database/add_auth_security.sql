ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS user_id INT NULL AFTER id,
    ADD INDEX IF NOT EXISTS idx_bookings_user_id (user_id);

UPDATE bookings b
INNER JOIN users u ON LOWER(b.email) = LOWER(u.email)
SET b.user_id = u.id
WHERE b.user_id IS NULL;

ALTER TABLE bookings
    ADD CONSTRAINT IF NOT EXISTS fk_bookings_user
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS login_attempts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    scope VARCHAR(20) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    failed_at DATETIME NOT NULL,
    INDEX idx_login_attempt_scope_subject_ip_failed
        (scope, subject, ip_address, failed_at),
    INDEX idx_login_attempt_scope_ip_failed
        (scope, ip_address, failed_at)
) ENGINE=InnoDB;
