CREATE TABLE IF NOT EXISTS booking_rate_options (
    rate_key VARCHAR(32) PRIMARY KEY,
    label VARCHAR(50) NOT NULL UNIQUE,
    amount DECIMAL(10,2) NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    sort_order TINYINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

INSERT INTO booking_rate_options (rate_key, label, amount, is_default, sort_order) VALUES
    ('off_season', 'Off-season', 75.00, 0, 1),
    ('standard', 'Standard', 100.00, 1, 2),
    ('peak', 'Peak', 125.00, 0, 3),
    ('holiday', 'Holiday', 150.00, 0, 4)
ON DUPLICATE KEY UPDATE rate_key = VALUES(rate_key);

ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS rate_key VARCHAR(32) NOT NULL DEFAULT 'standard' AFTER selected_dates,
    ADD COLUMN IF NOT EXISTS rate_name VARCHAR(50) NOT NULL DEFAULT 'Standard' AFTER rate_key,
    ADD COLUMN IF NOT EXISTS rate_amount DECIMAL(10,2) NOT NULL DEFAULT 100.00 AFTER rate_name,
    ADD COLUMN IF NOT EXISTS cancelled_at DATETIME NULL AFTER status;

UPDATE bookings
SET cancelled_at = NOW()
WHERE status = 'cancelled' AND cancelled_at IS NULL;
