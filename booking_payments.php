<?php

declare(strict_types=1);

function getBookingRateOptions(PDO $pdo): array
{
    $rates = $pdo->query(
        'SELECT rate_key, label, amount, is_default FROM booking_rate_options ORDER BY sort_order ASC, label ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rates as &$rate) {
        $rate['amount'] = (float) $rate['amount'];
        $rate['is_default'] = (bool) $rate['is_default'];
    }
    unset($rate);
    return $rates;
}

function getDefaultBookingRate(PDO $pdo): array
{
    $rate = $pdo->query(
        'SELECT rate_key, label, amount FROM booking_rate_options WHERE is_default = 1 ORDER BY sort_order ASC LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!is_array($rate)) {
        throw new RuntimeException('A default reservation rate is not configured.');
    }

    return [
        'rate_key' => (string) $rate['rate_key'],
        'rate_name' => (string) $rate['label'],
        'rate_amount' => (float) $rate['amount'],
    ];
}

function expireOverduePaymentBookings(PDO $pdo): int
{
    $pdo->beginTransaction();
    try {
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }

        $expiredBookings = $pdo->query('SELECT id FROM bookings WHERE status = "awaiting_payment" AND payment_deadline_at IS NOT NULL AND payment_deadline_at <= NOW() FOR UPDATE')
            ->fetchAll(PDO::FETCH_COLUMN);
        $expire = $pdo->prepare('UPDATE bookings SET status = "expired" WHERE id = ? AND status = "awaiting_payment" AND payment_deadline_at <= NOW()');
        $releaseDates = $pdo->prepare('DELETE FROM booking_dates WHERE booking_id = ?');
        $expiredCount = 0;

        foreach ($expiredBookings as $bookingId) {
            $expire->execute([(int) $bookingId]);
            if ($expire->rowCount() === 1) {
                $releaseDates->execute([(int) $bookingId]);
                $expiredCount++;
            }
        }

        $pdo->commit();
        return $expiredCount;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function bookingPaymentOptions(): array
{
    $paymentDirectory = __DIR__ . '/Images/payments/';
    $venmoLinkPath = __DIR__ . '/venmo links/venmo link.txt';
    $venmoUrl = null;

    if (is_file($venmoLinkPath)) {
        $configuredUrl = file_get_contents($venmoLinkPath);
        if ($configuredUrl === false) {
            throw new RuntimeException('The Venmo payment link could not be read.');
        }

        $venmoUrl = trim($configuredUrl);
        $urlParts = parse_url($venmoUrl);
        if (filter_var($venmoUrl, FILTER_VALIDATE_URL) === false
            || !is_array($urlParts)
            || strtolower((string) ($urlParts['scheme'] ?? '')) !== 'https'
            || !in_array(strtolower((string) ($urlParts['host'] ?? '')), ['venmo.com', 'www.venmo.com'], true)
            || isset($urlParts['user'])
            || isset($urlParts['pass'])) {
            throw new RuntimeException('The configured Venmo payment link is invalid.');
        }
    }

    return [
        'venmo_qr' => is_file($paymentDirectory . 'venmo-qr.png') ? 'Images/payments/venmo-qr.png' : null,
        'zelle_qr' => is_file($paymentDirectory . 'zelle-qr.png') ? 'Images/payments/zelle-qr.png' : null,
        'venmo_url' => $venmoUrl,
    ];
}

function getBookingPaymentSummary(PDO $pdo, int $bookingId): array
{
    $statement = $pdo->prepare(
        'SELECT COALESCE(SUM(amount), 0) FROM booking_payment_records WHERE booking_id = ?'
    );
    $statement->execute([$bookingId]);
    $amountPaid = (float) $statement->fetchColumn();

    return [
        'amount_paid' => $amountPaid,
    ];
}

function recordBookingPartialPaymentEmailOutcome(PDO $pdo, int $paymentRecordId, bool $sent, ?string $error = null): bool
{
    $storedError = substr((string) ($error ?? 'Email delivery failed.'), 0, 255);

    try {
        if ($sent) {
            $update = $pdo->prepare(
                'UPDATE booking_payment_records SET partial_receipt_sent_at = NOW(), partial_receipt_error = NULL WHERE id = ? AND is_partial = 1'
            );
            $update->execute([$paymentRecordId]);
        } else {
            $update = $pdo->prepare(
                'UPDATE booking_payment_records SET partial_receipt_error = ? WHERE id = ? AND is_partial = 1'
            );
            $update->execute([$storedError, $paymentRecordId]);
        }

        $verify = $pdo->prepare(
            'SELECT partial_receipt_sent_at, partial_receipt_error FROM booking_payment_records WHERE id = ? AND is_partial = 1'
        );
        $verify->execute([$paymentRecordId]);
        $record = $verify->fetch(PDO::FETCH_ASSOC);
        if (!is_array($record)) {
            return false;
        }

        return $sent
            ? !empty($record['partial_receipt_sent_at'])
            : $record['partial_receipt_error'] === $storedError;
    } catch (PDOException $databaseError) {
        error_log('McHouse partial payment receipt outcome could not be recorded: ' . $databaseError->getMessage());
        return false;
    }
}

function recordBookingWorkflowEmailOutcome(PDO $pdo, int $bookingId, string $emailType, bool $sent, ?string $error = null): bool
{
    $emailFields = [
        'payment_notice' => ['awaiting_payment', 'payment_notice_sent_at', 'payment_notice_error'],
        'receipt' => ['confirmed', 'payment_receipt_sent_at', 'payment_receipt_error'],
    ];
    if (!isset($emailFields[$emailType])) {
        throw new InvalidArgumentException('Unknown booking email type.');
    }

    [$requiredStatus, $sentColumn, $errorColumn] = $emailFields[$emailType];
    $storedError = substr((string) ($error ?? 'Email delivery failed.'), 0, 255);

    try {
        if ($sent) {
            $update = $pdo->prepare("UPDATE bookings SET {$sentColumn} = NOW(), {$errorColumn} = NULL WHERE id = ? AND status = ?");
            $update->execute([$bookingId, $requiredStatus]);
        } else {
            $update = $pdo->prepare("UPDATE bookings SET {$errorColumn} = ? WHERE id = ? AND status = ?");
            $update->execute([$storedError, $bookingId, $requiredStatus]);
        }

        $verify = $pdo->prepare("SELECT {$sentColumn}, {$errorColumn} FROM bookings WHERE id = ? AND status = ?");
        $verify->execute([$bookingId, $requiredStatus]);
        $record = $verify->fetch(PDO::FETCH_ASSOC);
        if (!is_array($record)) {
            return false;
        }

        return $sent
            ? !empty($record[$sentColumn])
            : $record[$errorColumn] === $storedError;
    } catch (PDOException $databaseError) {
        error_log('McHouse booking email outcome could not be recorded: ' . $databaseError->getMessage());
        return false;
    }
}
