ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS cancelled_at DATETIME NULL AFTER status;

UPDATE bookings
SET cancelled_at = NOW()
WHERE status = 'cancelled' AND cancelled_at IS NULL;
