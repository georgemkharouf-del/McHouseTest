ALTER TABLE bookings
    MODIFY status ENUM('pending', 'awaiting_payment', 'approved', 'confirmed', 'denied', 'cancelled', 'expired') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS payment_amount DECIMAL(10,2) NULL AFTER status,
    ADD COLUMN IF NOT EXISTS payment_deadline_at DATETIME NULL AFTER payment_amount,
    ADD COLUMN IF NOT EXISTS payment_confirmed_at DATETIME NULL AFTER payment_deadline_at,
    ADD COLUMN IF NOT EXISTS payment_notice_sent_at DATETIME NULL AFTER payment_confirmed_at,
    ADD COLUMN IF NOT EXISTS payment_notice_error VARCHAR(255) NULL AFTER payment_notice_sent_at,
    ADD COLUMN IF NOT EXISTS payment_receipt_sent_at DATETIME NULL AFTER payment_notice_error,
    ADD COLUMN IF NOT EXISTS payment_receipt_error VARCHAR(255) NULL AFTER payment_receipt_sent_at,
    ADD INDEX IF NOT EXISTS idx_bookings_payment_deadline (status, payment_deadline_at);
