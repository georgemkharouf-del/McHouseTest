CREATE TABLE IF NOT EXISTS booking_payment_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    request_key CHAR(32) NOT NULL UNIQUE,
    amount DECIMAL(10,2) NOT NULL,
    cumulative_paid DECIMAL(10,2) NOT NULL,
    balance_due DECIMAL(10,2) NOT NULL,
    deadline_after DATETIME NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    recorded_by VARCHAR(100) NOT NULL,
    is_partial TINYINT(1) NOT NULL DEFAULT 0,
    partial_receipt_sent_at DATETIME NULL,
    partial_receipt_error VARCHAR(255) NULL,
    migration_key VARCHAR(64) NULL UNIQUE,
    INDEX idx_booking_payment_records_booking_recorded (booking_id, recorded_at),
    CONSTRAINT fk_booking_payment_records_booking FOREIGN KEY (booking_id)
        REFERENCES bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB;

INSERT INTO booking_payment_records (
    booking_id,
    request_key,
    amount,
    cumulative_paid,
    balance_due,
    deadline_after,
    recorded_at,
    recorded_by,
    is_partial,
    migration_key
)
SELECT
    id,
    MD5(CONCAT('legacy-confirmed-', id)),
    payment_amount,
    payment_amount,
    0.00,
    payment_deadline_at,
    COALESCE(payment_confirmed_at, booking_date),
    'Legacy confirmed booking',
    0,
    CONCAT('legacy-confirmed-', id)
FROM bookings
WHERE status = 'confirmed'
    AND payment_amount IS NOT NULL
    AND payment_amount > 0
ON DUPLICATE KEY UPDATE migration_key = VALUES(migration_key);
