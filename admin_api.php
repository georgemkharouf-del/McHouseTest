<?php

declare(strict_types=1);

require __DIR__ . '/admin_auth.php';
require __DIR__ . '/db.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/booking_payments.php';
require __DIR__ . '/home_content.php';
startAdminSession();
header('Content-Type: application/json; charset=utf-8');

// Only an authenticated administrator can use this API.
if (($_SESSION['admin_authenticated'] ?? false) !== true) {
    http_response_code(401);
    echo json_encode(['error' => 'Administrator login is required.']);
    exit;
}

function adminApiResponse(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function validateAdminReservationDates(mixed $rawDates): array
{
    if (!is_array($rawDates) || !$rawDates) {
        throw new InvalidArgumentException('Choose at least one reservation date.');
    }

    $uniqueDates = [];
    foreach ($rawDates as $date) {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Choose valid reservation dates.');
        }
        $uniqueDates[$date] = true;
    }
    if (count($uniqueDates) > 14) {
        throw new InvalidArgumentException('A reservation can include no more than 14 dates.');
    }

    $dates = array_keys($uniqueDates);
    sort($dates);
    return $dates;
}

// The dashboard polls this endpoint for reservations, account requests, and summary counts.
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        if (($_GET['action'] ?? '') === 'diagnostics') {
            $errorLog = ini_get('error_log');
            $errorLogLines = [];
            $includeErrors = ($_GET['show_errors'] ?? null) === '1';
            if ($includeErrors && is_string($errorLog) && $errorLog !== '' && is_file($errorLog) && is_readable($errorLog)) {
                $handle = fopen($errorLog, 'rb');
                if (is_resource($handle)) {
                    $size = filesize($errorLog);
                    $readSize = min(is_int($size) ? $size : 0, 256 * 1024);
                    if ($size !== false && $size > $readSize) {
                        fseek($handle, $size - $readSize);
                    }
                    $tail = stream_get_contents($handle);
                    fclose($handle);
                    if (is_string($tail)) {
                        $errorLogLines = array_values(array_filter(
                            preg_split('/\r\n|\r|\n/', $tail) ?: [],
                            static fn (string $line): bool => trim($line) !== ''
                        ));
                        $errorLogLines = array_slice($errorLogLines, -100);
                    }
                }
            }

            $databaseVersion = 'Unavailable';
            try {
                $databaseVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            } catch (Throwable $databaseError) {
                error_log('McHouse diagnostics could not read the database version: ' . $databaseError->getMessage());
            }

            adminApiResponse(200, [
                'diagnostics' => [
                    'server' => $_SERVER['SERVER_SOFTWARE'] ?? 'Unavailable',
                    'php' => PHP_VERSION,
                    'php_sapi' => PHP_SAPI,
                    'os' => PHP_OS_FAMILY,
                    'database' => $databaseVersion,
                    'display_errors' => (bool) ini_get('display_errors'),
                    'log_errors' => (bool) ini_get('log_errors'),
                    'error_log' => is_string($errorLog) && $errorLog !== '' ? $errorLog : 'Unavailable',
                ],
                'php_errors' => $includeErrors ? $errorLogLines : null,
                'csrf_token' => adminCsrfToken(),
            ]);
        }
        if (($_GET['action'] ?? '') === 'calendar') {
            $bookedDates = $pdo->query('SELECT DATE_FORMAT(bd.booked_date, "%Y-%m-%d") AS date, b.name AS guest_name, b.email, b.phone, b.guests, b.selected_dates, b.rate_name, b.rate_amount, b.booking_date, b.status, b.payment_amount, b.payment_deadline_at, b.payment_confirmed_at FROM booking_dates bd INNER JOIN bookings b ON b.id = bd.booking_id ORDER BY bd.booked_date ASC')->fetchAll();
            $blockedDates = $pdo->query('SELECT DATE_FORMAT(blocked_date, "%Y-%m-%d") AS date FROM blocked_dates ORDER BY blocked_date ASC')->fetchAll();
            adminApiResponse(200, [
                'booked_dates' => $bookedDates,
                'blocked_dates' => array_column($blockedDates, 'date'),
                'csrf_token' => adminCsrfToken(),
            ]);
        }
        $bookings = $pdo->query('SELECT id, name, email, phone, guests, selected_dates, rate_key, rate_name, rate_amount, booking_date, status, payment_amount, payment_deadline_at, payment_confirmed_at, payment_notice_sent_at, payment_notice_error, payment_receipt_sent_at, payment_receipt_error FROM bookings WHERE status <> "cancelled" OR cancelled_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY booking_date DESC')->fetchAll();
        $paymentRecords = $pdo->query(
            'SELECT id, booking_id, amount, cumulative_paid, balance_due, deadline_after, recorded_at, recorded_by, is_partial, partial_receipt_sent_at, partial_receipt_error FROM booking_payment_records ORDER BY booking_id ASC, recorded_at ASC, id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        $paymentRecordsByBooking = [];
        foreach ($paymentRecords as $paymentRecord) {
            $paymentRecord['id'] = (int) $paymentRecord['id'];
            $paymentRecord['booking_id'] = (int) $paymentRecord['booking_id'];
            $paymentRecord['amount'] = (float) $paymentRecord['amount'];
            $paymentRecord['cumulative_paid'] = (float) $paymentRecord['cumulative_paid'];
            $paymentRecord['balance_due'] = (float) $paymentRecord['balance_due'];
            $paymentRecord['is_partial'] = (bool) $paymentRecord['is_partial'];
            $paymentRecordsByBooking[$paymentRecord['booking_id']][] = $paymentRecord;
        }
        foreach ($bookings as &$booking) {
            // Dates are stored as a comma-separated string but sent to the dashboard as a list.
            $booking['selected_dates'] = array_values(array_filter(explode(',', (string) $booking['selected_dates'])));
            $booking['payments'] = $paymentRecordsByBooking[(int) $booking['id']] ?? [];
            $booking['amount_paid'] = array_sum(array_column($booking['payments'], 'amount'));
        }
        unset($booking);
        $cancellationRequests = $pdo->query(
            'SELECT cr.id, cr.booking_id, cr.requested_at, b.name, b.email, b.selected_dates, b.status AS booking_status, b.payment_amount, (SELECT COALESCE(SUM(p.amount), 0) FROM booking_payment_records p WHERE p.booking_id = b.id) AS amount_paid FROM booking_cancellation_requests cr INNER JOIN bookings b ON b.id = cr.booking_id WHERE cr.status = "pending" ORDER BY cr.requested_at ASC, cr.id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cancellationRequests as &$cancellationRequest) {
            $cancellationRequest['id'] = (int) $cancellationRequest['id'];
            $cancellationRequest['booking_id'] = (int) $cancellationRequest['booking_id'];
            $cancellationRequest['selected_dates'] = array_values(array_filter(
                explode(',', (string) $cancellationRequest['selected_dates'])
            ));
            $cancellationRequest['amount_paid'] = (float) $cancellationRequest['amount_paid'];
        }
        unset($cancellationRequest);
        $rateOptions = getBookingRateOptions($pdo);
        // Keep pending reviews and unsent decision emails in account requests.
        $accounts = $pdo->query('SELECT id, email, username, phone, status, created_at, reviewed_at, approval_email_error, approval_email_sent_at, denial_email_error, denial_email_sent_at FROM users WHERE status IN ("pending", "approved") OR (status = "denied" AND reviewed_at IS NOT NULL AND denial_email_sent_at IS NULL) ORDER BY created_at ASC')->fetchAll();
        $pendingAccounts = [];
        $approvedAccounts = [];
        foreach ($accounts as &$account) {
            $account['email_valid'] = filter_var((string) $account['email'], FILTER_VALIDATE_EMAIL) !== false;
            if ($account['status'] === 'approved' && $account['approval_email_sent_at'] !== null) {
                $approvedAccounts[] = $account;
            } else {
                $pendingAccounts[] = $account;
            }
        }
        unset($account);
        $counts = $pdo->query('SELECT COUNT(*) AS total_accounts, SUM(status = "pending") AS pending_accounts FROM users')->fetch();
        $carouselSettings = [];
        $availableHomepagePhotos = [];
        $homepagePhotosError = null;
        try {
            $availableHomepagePhotos = getAvailableHomepagePhotos();
        } catch (Throwable $photoError) {
            error_log('McHouse carousel photo library query failed: ' . $photoError->getMessage());
            $homepagePhotosError = 'Photo management is unavailable. Check the Images folder.';
        }
        foreach (['home', 'welcome'] as $carousel) {
            try {
                $settings = getCarouselPhotoSettings($carousel);
                $carouselSettings[$carousel] = [
                    'photos' => $settings['photos'],
                    'max_photos' => $settings['max_photos'],
                    'error' => $homepagePhotosError,
                ];
            } catch (Throwable $photoError) {
                error_log('McHouse ' . $carousel . ' carousel settings query failed: ' . $photoError->getMessage());
                $carouselSettings[$carousel] = [
                    'photos' => [],
                    'max_photos' => null,
                    'error' => $homepagePhotosError
                        ?? 'This carousel photo selection is unavailable. Check its photo settings file and private-folder permissions.',
                ];
            }
        }
        $homepagePhotoSettings = $carouselSettings['home'];
        $homepagePhotos = array_slice($homepagePhotoSettings['photos'], 0, $homepagePhotoSettings['max_photos'] ?? 0);
        adminApiResponse(200, [
            'bookings' => $bookings,
            'cancellation_requests' => $cancellationRequests,
            'rate_options' => $rateOptions,
            'accounts' => $pendingAccounts,
            'approved_accounts' => $approvedAccounts,
            'homepage_photos' => $homepagePhotos,
            'selected_homepage_photos' => $homepagePhotoSettings['photos'] ?? [],
            'homepage_photo_limit' => $homepagePhotoSettings['max_photos'] ?? null,
            'available_homepage_photos' => $availableHomepagePhotos,
            'homepage_photos_error' => $homepagePhotoSettings['error'],
            'carousel_settings' => $carouselSettings,
            'counts' => [
                'reservations' => count($bookings),
                'accounts' => (int) $counts['total_accounts'],
                'pending_accounts' => (int) $counts['pending_accounts'],
            ],
            'csrf_token' => adminCsrfToken(),
        ]);
    } catch (Throwable $error) {
        $calendarRequest = ($_GET['action'] ?? '') === 'calendar';
        error_log(($calendarRequest ? 'McHouse admin calendar query failed: ' : 'McHouse admin dashboard query failed: ') . $error->getMessage());
        $message = $calendarRequest
            ? 'Calendar data is temporarily unavailable.'
            : 'Dashboard data is temporarily unavailable.';
        adminApiResponse(503, ['error' => $message]);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    adminApiResponse(405, ['error' => 'Method not allowed.']);
}

// Require a valid CSRF token before accepting any dashboard changes.
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$data = str_starts_with($contentType, 'multipart/form-data')
    ? $_POST
    : json_decode((string) file_get_contents('php://input'), true);
if (!is_array($data) || !validAdminCsrfToken($data['csrf_token'] ?? null)) {
    adminApiResponse(400, ['error' => 'Your session expired. Refresh the dashboard and try again.']);
}

if (($data['action'] ?? null) === 'review_cancellation_request') {
    $requestId = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $decision = $data['decision'] ?? null;
    if ($requestId === false || !in_array($decision, ['approved', 'denied'], true)) {
        adminApiResponse(422, ['error' => 'Choose a valid cancellation request decision.']);
    }

    try {
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }
        $lookup = $pdo->prepare(
            'SELECT cr.id, cr.booking_id, b.status AS booking_status FROM booking_cancellation_requests cr INNER JOIN bookings b ON b.id = cr.booking_id WHERE cr.id = ? AND cr.status = "pending" FOR UPDATE'
        );
        $lookup->execute([$requestId]);
        $request = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($request)) {
            $pdo->rollBack();
            adminApiResponse(404, ['error' => 'That cancellation request has already been reviewed or no longer exists.']);
        }

        if ($decision === 'approved') {
            if (!in_array($request['booking_status'], ['pending', 'approved', 'awaiting_payment', 'confirmed'], true)) {
                $pdo->rollBack();
                adminApiResponse(409, ['error' => 'This booking is no longer active and cannot be cancelled from this request.']);
            }
            $cancelBooking = $pdo->prepare(
                'UPDATE bookings SET status = "cancelled", cancelled_at = NOW() WHERE id = ?'
            );
            $cancelBooking->execute([(int) $request['booking_id']]);
            $deleteDates = $pdo->prepare('DELETE FROM booking_dates WHERE booking_id = ?');
            $deleteDates->execute([(int) $request['booking_id']]);
        }

        $review = $pdo->prepare(
            'UPDATE booking_cancellation_requests SET status = ?, reviewed_at = NOW(), reviewed_by = ? WHERE id = ? AND status = "pending"'
        );
        $review->execute([
            $decision,
            substr((string) ($_SESSION['admin_username'] ?? 'Administrator'), 0, 100),
            $requestId,
        ]);
        $pdo->commit();
        adminApiResponse(200, [
            'message' => $decision === 'approved'
                ? 'Cancellation approved. The booking was cancelled and its dates were released. Any recorded payments remain in the history; refunds are not automatic.'
                : 'Cancellation request declined. The booking remains active.',
        ]);
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse cancellation request review failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The cancellation request could not be reviewed.']);
    }
}

if (($data['action'] ?? null) === 'save_booking_rates') {
    $rawRates = $data['rates'] ?? null;
    $expectedKeys = ['off_season', 'standard', 'peak', 'holiday'];
    if (!is_array($rawRates) || count($rawRates) !== count($expectedKeys)) {
        adminApiResponse(422, ['error' => 'Provide all four reservation rate options.']);
    }

    $ratesByKey = [];
    $labels = [];
    $defaultCount = 0;
    foreach ($rawRates as $rate) {
        if (!is_array($rate) || !is_string($rate['rate_key'] ?? null)
            || !in_array($rate['rate_key'], $expectedKeys, true)
            || isset($ratesByKey[$rate['rate_key']])) {
            adminApiResponse(422, ['error' => 'The reservation rate options are invalid.']);
        }

        $label = trim((string) ($rate['label'] ?? ''));
        $amountValue = $rate['amount'] ?? null;
        if ($label === '' || mb_strlen($label) > 50 || preg_match('/[\r\n\x00]/', $label)
            || preg_match('/^__rate_swap__/i', $label)
            || !is_numeric($amountValue)) {
            adminApiResponse(422, ['error' => 'Each rate needs a valid label and amount.']);
        }
        $amount = (float) $amountValue;
        $amountInCents = round($amount * 100);
        if (!is_finite($amount) || $amount < 75 || $amount > 150
            || abs(($amount * 100) - $amountInCents) > 0.00001) {
            adminApiResponse(422, ['error' => 'Each per-date rate must be between $75 and $150 with no more than two decimal places.']);
        }

        $normalizedLabel = strtolower($label);
        if (isset($labels[$normalizedLabel])) {
            adminApiResponse(422, ['error' => 'Rate labels must be unique.']);
        }
        $labels[$normalizedLabel] = true;
        $isDefault = in_array($rate['is_default'] ?? false, [true, 1, '1'], true);
        if ($isDefault) $defaultCount++;
        $ratesByKey[$rate['rate_key']] = [
            'rate_key' => $rate['rate_key'],
            'label' => $label,
            'amount' => $amount,
            'is_default' => $isDefault,
        ];
    }

    if (array_diff($expectedKeys, array_keys($ratesByKey)) || $defaultCount !== 1) {
        adminApiResponse(422, ['error' => 'Keep all four rate options and choose exactly one default.']);
    }

    try {
        $pdo = database();
        $pdo->beginTransaction();
        $configuredKeys = $pdo->query('SELECT rate_key FROM booking_rate_options FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
        sort($configuredKeys);
        $expectedSortedKeys = $expectedKeys;
        sort($expectedSortedKeys);
        if ($configuredKeys !== $expectedSortedKeys) {
            throw new RuntimeException('Reservation rate options are not initialized correctly.');
        }

        $temporaryLabel = $pdo->prepare('UPDATE booking_rate_options SET label = ? WHERE rate_key = ?');
        foreach (array_values($ratesByKey) as $rate) {
            $temporaryLabel->execute(['__rate_swap__' . $rate['rate_key'], $rate['rate_key']]);
        }
        $update = $pdo->prepare(
            'UPDATE booking_rate_options SET label = ?, amount = ?, is_default = ?, sort_order = ? WHERE rate_key = ?'
        );
        foreach (array_values($ratesByKey) as $position => $rate) {
            $update->execute([
                $rate['label'],
                $rate['amount'],
                $rate['is_default'] ? 1 : 0,
                $position + 1,
                $rate['rate_key'],
            ]);
        }
        $pdo->commit();
        adminApiResponse(200, [
            'message' => 'Reservation rates have been saved.',
            'rate_options' => getBookingRateOptions($pdo),
        ]);
    } catch (PDOException $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($error->getCode() === '23000') {
            adminApiResponse(409, ['error' => 'Rate labels must be unique.']);
        }
        error_log('McHouse reservation rate update failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'Reservation rates could not be saved.']);
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse reservation rate update failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'Reservation rates could not be saved.']);
    }
}

if (($data['action'] ?? null) === 'update_booking_dates') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($bookingId === false) {
        adminApiResponse(422, ['error' => 'Choose a valid reservation.']);
    }
    try {
        $dates = validateAdminReservationDates($data['selected_dates'] ?? null);
    } catch (InvalidArgumentException $error) {
        adminApiResponse(422, ['error' => $error->getMessage()]);
    }

    try {
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }

        $lookup = $pdo->prepare('SELECT id, status, rate_amount FROM bookings WHERE id = ? FOR UPDATE');
        $lookup->execute([$bookingId]);
        $booking = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)) {
            $pdo->rollBack();
            adminApiResponse(404, ['error' => 'That reservation could not be found.']);
        }
        if (!in_array($booking['status'], ['pending', 'awaiting_payment'], true)) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'Dates can only be changed while a reservation is pending or awaiting payment.']);
        }
        if (getBookingPaymentSummary($pdo, $bookingId)['amount_paid'] > 0) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'Reservation dates cannot be changed after a payment is recorded. Cancel the reservation and handle any refund manually.']);
        }

        $dateParameters = implode(',', array_fill(0, count($dates), '?'));
        $blockedDates = $pdo->prepare("SELECT blocked_date FROM blocked_dates WHERE blocked_date IN ({$dateParameters}) LIMIT 1");
        $blockedDates->execute($dates);
        if ($blockedDates->fetch()) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'One or more selected dates are blocked. No dates were changed.']);
        }

        $bookedDates = $pdo->prepare(
            "SELECT booked_date FROM booking_dates WHERE booked_date IN ({$dateParameters}) AND booking_id <> ? LIMIT 1"
        );
        $bookedDates->execute(array_merge($dates, [$bookingId]));
        if ($bookedDates->fetch()) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'One or more selected dates belong to another reservation. No dates were changed.']);
        }

        $deleteDates = $pdo->prepare('DELETE FROM booking_dates WHERE booking_id = ?');
        $deleteDates->execute([$bookingId]);
        $insertDate = $pdo->prepare('INSERT INTO booking_dates (booking_id, booked_date) VALUES (?, ?)');
        foreach ($dates as $date) {
            $insertDate->execute([$bookingId, $date]);
        }

        $selectedDates = implode(',', $dates);
        $paymentAmount = round((float) $booking['rate_amount'] * count($dates), 2);
        if ($booking['status'] === 'awaiting_payment') {
            $update = $pdo->prepare(
                'UPDATE bookings SET selected_dates = ?, payment_amount = ?, payment_notice_sent_at = NULL, payment_notice_error = NULL WHERE id = ? AND status = "awaiting_payment"'
            );
            $update->execute([$selectedDates, $paymentAmount, $bookingId]);
        } else {
            $update = $pdo->prepare('UPDATE bookings SET selected_dates = ? WHERE id = ? AND status = "pending"');
            $update->execute([$selectedDates, $bookingId]);
        }
        $pdo->commit();
        adminApiResponse(200, [
            'message' => $booking['status'] === 'awaiting_payment'
                ? 'Reservation dates and payment total updated. The deadline was not changed; resend the payment email from the dashboard.'
                : 'Reservation dates have been updated.',
            'booking' => [
                'id' => (int) $bookingId,
                'selected_dates' => $dates,
                'status' => (string) $booking['status'],
                'payment_amount' => $booking['status'] === 'awaiting_payment' ? $paymentAmount : null,
            ],
        ]);
    } catch (PDOException $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($error->getCode() === '23000') {
            adminApiResponse(409, ['error' => 'A selected date was just reserved elsewhere. No dates were changed.']);
        }
        error_log('McHouse reservation date update failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'Reservation dates could not be updated.']);
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse reservation date update failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'Reservation dates could not be updated.']);
    }
}

if (($data['action'] ?? null) === 'update_booking_rate') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $rateKey = $data['rate_key'] ?? null;
    if ($bookingId === false || !is_string($rateKey)
        || !in_array($rateKey, ['off_season', 'standard', 'peak', 'holiday'], true)) {
        adminApiResponse(422, ['error' => 'Choose a valid reservation and rate.']);
    }

    try {
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $pdo->beginTransaction();
        $rateLookup = $pdo->prepare(
            'SELECT rate_key, label, amount FROM booking_rate_options WHERE rate_key = ? FOR UPDATE'
        );
        $rateLookup->execute([$rateKey]);
        $rate = $rateLookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($rate)) {
            $pdo->rollBack();
            adminApiResponse(422, ['error' => 'That rate option is no longer available. Refresh and try again.']);
        }
        $rateAmount = (float) $rate['amount'];
        if (!is_finite($rateAmount) || $rateAmount < 75 || $rateAmount > 150) {
            $pdo->rollBack();
            adminApiResponse(503, ['error' => 'That rate option is outside the allowed $75-$150 range.']);
        }

        $lookup = $pdo->prepare('SELECT id, status, selected_dates FROM bookings WHERE id = ? FOR UPDATE');
        $lookup->execute([$bookingId]);
        $booking = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)) {
            $pdo->rollBack();
            adminApiResponse(404, ['error' => 'That reservation could not be found.']);
        }
        if (!in_array($booking['status'], ['pending', 'awaiting_payment'], true)) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'Rates can only be changed while a reservation is pending or awaiting payment.']);
        }
        if (getBookingPaymentSummary($pdo, $bookingId)['amount_paid'] > 0) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'The rate cannot be changed after a payment is recorded. Cancel the reservation and handle any refund manually.']);
        }

        $dates = array_values(array_filter(explode(',', (string) $booking['selected_dates'])));
        if (!$dates || count($dates) > 14) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'This reservation has an invalid number of dates and cannot be repriced.']);
        }
        $paymentAmount = round($rateAmount * count($dates), 2);
        if ($booking['status'] === 'awaiting_payment') {
            $update = $pdo->prepare(
                'UPDATE bookings SET rate_key = ?, rate_name = ?, rate_amount = ?, payment_amount = ?, payment_notice_sent_at = NULL, payment_notice_error = NULL WHERE id = ? AND status = "awaiting_payment"'
            );
            $update->execute([$rateKey, $rate['label'], $rateAmount, $paymentAmount, $bookingId]);
        } else {
            $update = $pdo->prepare(
                'UPDATE bookings SET rate_key = ?, rate_name = ?, rate_amount = ? WHERE id = ? AND status = "pending"'
            );
            $update->execute([$rateKey, $rate['label'], $rateAmount, $bookingId]);
        }
        $pdo->commit();
        adminApiResponse(200, [
            'message' => $booking['status'] === 'awaiting_payment'
                ? 'Rate updated and payment total recalculated. The deadline was not changed; resend the payment email from the dashboard.'
                : 'Reservation rate has been updated.',
            'booking' => [
                'id' => (int) $bookingId,
                'rate_key' => (string) $rate['rate_key'],
                'rate_name' => (string) $rate['label'],
                'rate_amount' => $rateAmount,
                'status' => (string) $booking['status'],
                'payment_amount' => $booking['status'] === 'awaiting_payment' ? $paymentAmount : null,
            ],
        ]);
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse reservation rate update failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The reservation rate could not be updated.']);
    }
}

if (($data['action'] ?? null) === 'send_booking_email') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $subject = trim((string) ($data['subject'] ?? ''));
    $message = trim((string) ($data['message'] ?? ''));
    if ($bookingId === false || $subject === '' || mb_strlen($subject) > 150
        || preg_match('/[\r\n\x00]/', $subject)
        || $message === '' || mb_strlen($message) > 5000 || str_contains($message, "\0")) {
        adminApiResponse(422, ['error' => 'Enter a subject (up to 150 characters) and message (up to 5,000 characters).']);
    }

    try {
        $pdo = database();
        $lookup = $pdo->prepare('SELECT email FROM bookings WHERE id = ? LIMIT 1');
        $lookup->execute([$bookingId]);
        $recipient = $lookup->fetchColumn();
        if (!is_string($recipient)) {
            adminApiResponse(404, ['error' => 'That reservation could not be found.']);
        }
        $settings = bookingWorkflowMailSettings();
        if (isset($settings['error'])) {
            adminApiResponse(503, ['error' => (string) $settings['error']]);
        }
        $delivery = sendBookingWorkflowEmail(
            $recipient,
            $subject,
            $message,
            'administrator reservation email',
            (string) $settings['from']
        );
        if (!$delivery['sent']) {
            error_log('McHouse administrator reservation email was not sent: ' . (string) $delivery['error']);
            adminApiResponse(503, ['error' => (string) $delivery['error'], 'email_sent' => false]);
        }
        adminApiResponse(200, ['message' => 'Email sent to the customer.', 'email_sent' => true]);
    } catch (Throwable $error) {
        error_log('McHouse administrator reservation email failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The customer email could not be sent.', 'email_sent' => false]);
    }
}

if (($data['action'] ?? null) === 'delete_homepage_photo') {
    $filename = $data['filename'] ?? null;
    if (!is_string($filename) || $filename === '') {
        adminApiResponse(422, ['error' => 'Choose a photo to delete.']);
    }

    try {
        $availablePhotos = getAvailableHomepagePhotos();
        $photosByFilename = [];
        foreach ($availablePhotos as $photo) {
            $photosByFilename[$photo['filename']] = $photo;
        }
        if (!isset($photosByFilename[$filename])) {
            adminApiResponse(404, ['error' => 'That photo is no longer in the image library.']);
        }
        if (count($availablePhotos) <= 1) {
            adminApiResponse(409, ['error' => 'Keep at least one photo in the image library.']);
        }

        $imageDirectory = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'Images');
        $imagePath = $imageDirectory === false
            ? false
            : realpath($imageDirectory . DIRECTORY_SEPARATOR . $filename);
        if ($imagePath === false || dirname($imagePath) !== $imageDirectory || !is_file($imagePath) || !is_writable($imagePath)) {
            adminApiResponse(503, ['error' => 'The photo could not be safely accessed for deletion.']);
        }

        $previousSettings = [];
        foreach (['home', 'welcome'] as $carousel) {
            $previousSettings[$carousel] = getCarouselPhotoSettings($carousel);
        }
        $remainingPhotos = array_values(array_filter(
            $availablePhotos,
            static fn (array $photo): bool => $photo['filename'] !== $filename
        ));
        $updatedSettings = [];
        foreach (['home', 'welcome'] as $carousel) {
            $remainingFilenames = array_values(array_filter(
                array_column($previousSettings[$carousel]['photos'], 'filename'),
                static fn (string $selectedFilename): bool => $selectedFilename !== $filename
            ));
            if (!$remainingFilenames) {
                $remainingFilenames[] = $remainingPhotos[0]['filename'];
            }
            $remainingLimit = max(1, min($previousSettings[$carousel]['max_photos'], count($remainingPhotos)));
            $updatedSettings[$carousel] = [
                'filenames' => $remainingFilenames,
                'max_photos' => $remainingLimit,
            ];
        }

        $savedCarousels = [];
        try {
            foreach ($updatedSettings as $carousel => $settings) {
                saveSelectedCarouselPhotos($carousel, $settings['filenames'], $settings['max_photos']);
                $savedCarousels[] = $carousel;
            }
        } catch (Throwable $settingsError) {
            foreach ($savedCarousels as $carousel) {
                try {
                    saveSelectedCarouselPhotos(
                        $carousel,
                        array_column($previousSettings[$carousel]['photos'], 'filename'),
                        $previousSettings[$carousel]['max_photos']
                    );
                } catch (Throwable $restoreError) {
                    error_log('McHouse photo deletion could not restore ' . $carousel . ' carousel settings: ' . $restoreError->getMessage());
                }
            }
            throw $settingsError;
        }
        if (!unlink($imagePath)) {
            foreach ($savedCarousels as $carousel) {
                try {
                    saveSelectedCarouselPhotos(
                        $carousel,
                        array_column($previousSettings[$carousel]['photos'], 'filename'),
                        $previousSettings[$carousel]['max_photos']
                    );
                } catch (Throwable $restoreError) {
                    error_log('McHouse photo deletion failed and ' . $carousel . ' carousel settings could not be restored: ' . $restoreError->getMessage());
                }
            }
            adminApiResponse(503, ['error' => 'The photo could not be deleted.']);
        }

        $updatedCarouselSettings = [];
        foreach (['home', 'welcome'] as $carousel) {
            $settings = getCarouselPhotoSettings($carousel);
            $updatedCarouselSettings[$carousel] = [
                'photos' => $settings['photos'],
                'max_photos' => $settings['max_photos'],
                'error' => null,
            ];
        }
        adminApiResponse(200, [
            'message' => 'Photo permanently deleted from the image library.',
            'available_homepage_photos' => getAvailableHomepagePhotos(),
            'carousel_settings' => $updatedCarouselSettings,
        ]);
    } catch (InvalidArgumentException $error) {
        adminApiResponse(422, ['error' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('McHouse homepage photo deletion failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The photo could not be deleted. Check the image library and private-folder permissions.']);
    }
}

if (($data['action'] ?? null) === 'upload_homepage_photo') {
    $upload = $_FILES['photo'] ?? null;
    if (!is_array($upload)) {
        adminApiResponse(422, ['error' => 'Choose an image to upload.']);
    }

    $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($uploadError !== UPLOAD_ERR_OK) {
        $status = in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 422;
        $message = $status === 413
            ? 'The image is too large. Choose an image smaller than 10 MB.'
            : 'The image could not be uploaded. Choose a supported image and try again.';
        adminApiResponse($status, ['error' => $message]);
    }

    $temporaryPath = $upload['tmp_name'] ?? '';
    $fileSize = is_string($temporaryPath) && is_file($temporaryPath) ? filesize($temporaryPath) : false;
    if ($fileSize === false || $fileSize < 1) {
        adminApiResponse(422, ['error' => 'The uploaded image is empty or could not be read.']);
    }
    if ($fileSize > 10 * 1024 * 1024) {
        adminApiResponse(413, ['error' => 'The image is too large. Choose an image smaller than 10 MB.']);
    }

    $mimeToExtension = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($temporaryPath);
    $imageInfo = @getimagesize($temporaryPath);
    if (!is_string($mimeType) || !isset($mimeToExtension[$mimeType])
        || $imageInfo === false || ($imageInfo['mime'] ?? null) !== $mimeType) {
        adminApiResponse(422, ['error' => 'Upload a valid JPG, PNG, GIF, or WebP image.']);
    }
    if ($imageInfo[0] > 10000 || $imageInfo[1] > 10000 || $imageInfo[0] * $imageInfo[1] > 40000000) {
        adminApiResponse(422, ['error' => 'The image dimensions are too large. Resize it and try again.']);
    }
    if (!is_uploaded_file($temporaryPath)) {
        adminApiResponse(400, ['error' => 'The uploaded image could not be verified. Please try again.']);
    }

    $originalName = str_replace('\\', '/', (string) ($upload['name'] ?? ''));
    $name = pathinfo(basename($originalName), PATHINFO_FILENAME);
    $safeName = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
    $safeName = trim(substr($safeName, 0, 48), '-');
    if ($safeName === '') {
        $safeName = 'photo';
    }
    try {
        $filename = 'admin-upload-' . bin2hex(random_bytes(12)) . '-' . $safeName . '.' . $mimeToExtension[$mimeType];
    } catch (Throwable $error) {
        error_log('McHouse homepage photo name generation failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The image could not be saved. Please try again.']);
    }
    $imageDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'Images';
    if (!is_dir($imageDirectory) || !is_writable($imageDirectory)) {
        adminApiResponse(503, ['error' => 'The image library is not writable. Check the Images folder permissions.']);
    }
    $destination = $imageDirectory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($temporaryPath, $destination)) {
        error_log('McHouse homepage photo upload could not be moved into the Images folder.');
        adminApiResponse(503, ['error' => 'The image could not be saved. Check the Images folder permissions and try again.']);
    }

    $uploadedPhoto = null;
    try {
        $availablePhotos = getAvailableHomepagePhotos();
    } catch (Throwable $error) {
        error_log('McHouse uploaded homepage photo could not be cataloged: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The image was saved but could not be added to the photo catalog.']);
    }
    foreach ($availablePhotos as $photo) {
        if ($photo['filename'] === $filename) {
            $uploadedPhoto = $photo;
            break;
        }
    }
    if ($uploadedPhoto === null) {
        error_log('McHouse uploaded homepage photo was saved but could not be added to the photo catalog.');
        adminApiResponse(503, ['error' => 'The image was saved but could not be added to the photo catalog.']);
    }
    adminApiResponse(201, [
        'message' => 'Photo uploaded. Select it below and save your homepage photos to use it.',
        'photo' => $uploadedPhoto,
    ]);
}

if (in_array($data['action'] ?? null, ['save_homepage_photos', 'save_carousel_photos'], true)) {
    $carousel = ($data['action'] ?? null) === 'save_homepage_photos'
        ? (string) ($data['carousel'] ?? 'home')
        : (string) ($data['carousel'] ?? '');
    if (!in_array($carousel, ['home', 'welcome'], true)) {
        adminApiResponse(422, ['error' => 'Choose a valid photo carousel.']);
    }
    $requestedPhotos = $data['photos'] ?? null;
    $requestedLimit = $data['max_photos'] ?? null;
    if (!is_array($requestedPhotos) || !$requestedPhotos) {
        adminApiResponse(422, ['error' => 'Select at least one photo for the carousel.']);
    }
    if (!is_int($requestedLimit)) {
        adminApiResponse(422, ['error' => 'Choose a valid maximum number of carousel photos.']);
    }

    try {
        $availablePhotos = getAvailableHomepagePhotos();
        $photosByFilename = [];
        foreach ($availablePhotos as $photo) {
            $photosByFilename[$photo['filename']] = $photo;
        }
        $selectedPhotos = [];
        foreach ($requestedPhotos as $filename) {
            if (!is_string($filename) || !isset($photosByFilename[$filename]) || isset($selectedPhotos[$filename])) {
                adminApiResponse(422, ['error' => 'Choose photos from the available home page gallery.']);
            }
            $selectedPhotos[$filename] = $photosByFilename[$filename];
        }
        if (!$selectedPhotos) {
            adminApiResponse(422, ['error' => 'Select at least one photo for the home page.']);
        }

        saveSelectedCarouselPhotos($carousel, array_keys($selectedPhotos), $requestedLimit);
        $label = $carousel === 'home' ? 'Home page' : 'Welcome page';
        adminApiResponse(200, ['message' => $label . ' carousel photos have been updated.']);
    } catch (InvalidArgumentException $error) {
        adminApiResponse(422, ['error' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('McHouse ' . $carousel . ' carousel photo update failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'Carousel photos could not be saved. Check the private-folder permissions and try again.']);
    }
}

if (in_array($data['action'] ?? null, ['block_date', 'block_dates', 'unblock_date', 'unblock_dates', 'release_booking_date'], true)) {
    $calendarAction = $data['action'];
    if (in_array($calendarAction, ['block_dates', 'unblock_dates'], true)) {
        $requestedDates = $data['dates'] ?? null;
        if (!is_array($requestedDates) || !$requestedDates) {
            adminApiResponse(422, ['error' => 'Select at least one date to change.']);
        }
        $dateSet = [];
        foreach ($requestedDates as $date) {
            if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                adminApiResponse(422, ['error' => 'Choose valid calendar dates.']);
            }
            $dateSet[$date] = true;
        }
        $dates = array_keys($dateSet);
    } else {
        $date = $data['date'] ?? null;
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            adminApiResponse(422, ['error' => 'Choose a valid calendar date.']);
        }
        $dates = [$date];
    }

    try {
        $pdo = database();
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }

        if ($calendarAction === 'block_dates') {
            $dateParameters = implode(',', array_fill(0, count($dates), '?'));
            $booking = $pdo->prepare("SELECT booked_date FROM booking_dates WHERE booked_date IN ({$dateParameters}) LIMIT 1");
            $booking->execute($dates);
            if ($booking->fetch()) {
                $pdo->rollBack();
                adminApiResponse(409, ['error' => 'One or more selected dates are now reserved. No dates were blocked; refresh the calendar and try again.']);
            }
            $existingDates = $pdo->prepare("SELECT blocked_date FROM blocked_dates WHERE blocked_date IN ({$dateParameters})");
            $existingDates->execute($dates);
            $alreadyBlocked = array_fill_keys(array_column($existingDates->fetchAll(), 'blocked_date'), true);
            $insert = $pdo->prepare('INSERT INTO blocked_dates (blocked_date) VALUES (?)');
            foreach ($dates as $selectedDate) {
                if (!isset($alreadyBlocked[$selectedDate])) {
                    $insert->execute([$selectedDate]);
                }
            }
            $pdo->commit();
            $message = count($dates) === 1
                ? 'Selected date blocked; customers can no longer select it.'
                : count($dates) . ' selected dates blocked; customers can no longer select them.';
            adminApiResponse(200, ['message' => $message]);
        }

        if ($calendarAction === 'unblock_dates') {
            $dateParameters = implode(',', array_fill(0, count($dates), '?'));
            $booking = $pdo->prepare("SELECT booked_date FROM booking_dates WHERE booked_date IN ({$dateParameters}) LIMIT 1");
            $booking->execute($dates);
            if ($booking->fetch()) {
                $pdo->rollBack();
                adminApiResponse(409, ['error' => 'One or more selected dates now have reservations. No dates were made available; refresh the calendar and try again.']);
            }

            $existingDates = $pdo->prepare("SELECT blocked_date FROM blocked_dates WHERE blocked_date IN ({$dateParameters})");
            $existingDates->execute($dates);
            $currentlyBlocked = array_fill_keys(array_column($existingDates->fetchAll(), 'blocked_date'), true);
            if (count($currentlyBlocked) !== count($dates)) {
                $pdo->rollBack();
                adminApiResponse(409, ['error' => 'One or more selected dates are no longer blocked. No dates were made available; refresh the calendar and try again.']);
            }

            $delete = $pdo->prepare("DELETE FROM blocked_dates WHERE blocked_date IN ({$dateParameters})");
            $delete->execute($dates);
            $pdo->commit();
            $message = count($dates) === 1
                ? 'Selected date is available to customers.'
                : count($dates) . ' selected dates are available to customers.';
            adminApiResponse(200, ['message' => $message]);
        }

        if ($calendarAction === 'block_date') {
            $booking = $pdo->prepare('SELECT booking_id FROM booking_dates WHERE booked_date = ?');
            $booking->execute([$date]);
            if ($booking->fetch()) {
                $pdo->rollBack();
                adminApiResponse(409, ['error' => 'This date is held by a reservation. Release it first to make it available.']);
            }
            $blocked = $pdo->prepare('SELECT blocked_date FROM blocked_dates WHERE blocked_date = ?');
            $blocked->execute([$date]);
            if (!$blocked->fetch()) {
                $insert = $pdo->prepare('INSERT INTO blocked_dates (blocked_date) VALUES (?)');
                $insert->execute([$date]);
            }
            $pdo->commit();
            adminApiResponse(200, ['message' => 'Date blocked; customers can no longer select it.']);
        }

        if ($calendarAction === 'unblock_date') {
            $booking = $pdo->prepare('SELECT booking_id FROM booking_dates WHERE booked_date = ?');
            $booking->execute([$date]);
            if ($booking->fetch()) {
                $pdo->rollBack();
                adminApiResponse(409, ['error' => 'This date now has a reservation. Refresh the calendar before changing it.']);
            }
            $delete = $pdo->prepare('DELETE FROM blocked_dates WHERE blocked_date = ?');
            $delete->execute([$date]);
            $pdo->commit();
            adminApiResponse(200, ['message' => 'Date is available to customers.']);
        }

        $lookup = $pdo->prepare('SELECT b.id, b.selected_dates, b.status, b.rate_amount FROM booking_dates bd INNER JOIN bookings b ON b.id = bd.booking_id WHERE bd.booked_date = ? FOR UPDATE');
        $lookup->execute([$date]);
        $booking = $lookup->fetch();
        if (!$booking) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'This date is no longer held by a reservation. Refresh the calendar and try again.']);
        }
        if (getBookingPaymentSummary($pdo, (int) $booking['id'])['amount_paid'] > 0) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'Dates cannot be released individually after a payment is recorded. Cancel the reservation and handle any refund manually.']);
        }

        $remainingDates = array_values(array_filter(
            explode(',', (string) $booking['selected_dates']),
            static fn (string $bookingDate): bool => $bookingDate !== $date && $bookingDate !== ''
        ));
        $status = (string) $booking['status'];
        if (!$remainingDates && in_array($status, ['pending', 'approved', 'awaiting_payment', 'confirmed'], true)) {
            $status = 'cancelled';
        }
        if ($status === 'cancelled' && $booking['status'] !== 'cancelled') {
            $update = $pdo->prepare('UPDATE bookings SET selected_dates = ?, status = ?, cancelled_at = NOW() WHERE id = ?');
            $update->execute([implode(',', $remainingDates), $status, $booking['id']]);
        } elseif ($booking['status'] === 'awaiting_payment') {
            $paymentAmount = round((float) $booking['rate_amount'] * count($remainingDates), 2);
            $update = $pdo->prepare(
                'UPDATE bookings SET selected_dates = ?, status = ?, payment_amount = ?, payment_notice_sent_at = NULL, payment_notice_error = NULL WHERE id = ?'
            );
            $update->execute([implode(',', $remainingDates), $status, $paymentAmount, $booking['id']]);
        } else {
            $update = $pdo->prepare('UPDATE bookings SET selected_dates = ?, status = ? WHERE id = ?');
            $update->execute([implode(',', $remainingDates), $status, $booking['id']]);
        }
        $deleteDate = $pdo->prepare('DELETE FROM booking_dates WHERE booked_date = ?');
        $deleteDate->execute([$date]);
        $pdo->commit();
        $message = !$remainingDates
            ? 'Date released; the reservation had no remaining dates and was marked cancelled.'
            : ($booking['status'] === 'awaiting_payment'
                ? 'Date released and payment total recalculated. Resend the payment email from the dashboard.'
                : 'Date released and removed from the reservation.');
        adminApiResponse(200, [
            'message' => $message,
        ]);
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse admin calendar update failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The calendar change could not be saved.']);
    }
}

$userId = filter_var($data['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$status = $data['status'] ?? null;

// Review only pending reservations. A denial releases the dates held by the request.
if (($data['action'] ?? null) === 'review_booking') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $decision = $data['status'] ?? null;
    if ($bookingId === false || !in_array($decision, ['approved', 'denied'], true)) {
        adminApiResponse(422, ['error' => 'Invalid reservation review action.']);
    }
    try {
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $pdo->beginTransaction();
        $lookup = $pdo->prepare('SELECT id, name, email, selected_dates, rate_name, rate_amount FROM bookings WHERE id = ? AND status = "pending" FOR UPDATE');
        $lookup->execute([$bookingId]);
        $booking = $lookup->fetch();
        if (!$booking) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'That reservation was already reviewed or no longer exists.']);
        }
        if ($decision === 'denied') {
            $update = $pdo->prepare('UPDATE bookings SET status = "denied" WHERE id = ? AND status = "pending"');
            $update->execute([$bookingId]);
            $deleteDates = $pdo->prepare('DELETE FROM booking_dates WHERE booking_id = ?');
            $deleteDates->execute([$bookingId]);
        } else {
            $selectedDates = array_values(array_filter(explode(',', (string) $booking['selected_dates'])));
            if (!$selectedDates) {
                $pdo->rollBack();
                adminApiResponse(409, ['error' => 'This reservation has no dates to hold. Refresh the dashboard and review it again.']);
            }
            $paymentAmount = round(count($selectedDates) * (float) $booking['rate_amount'], 2);
            $update = $pdo->prepare('UPDATE bookings SET status = "awaiting_payment", payment_amount = ?, payment_deadline_at = DATE_ADD(NOW(), INTERVAL 48 HOUR), payment_notice_sent_at = NULL, payment_notice_error = NULL WHERE id = ? AND status = "pending"');
            $update->execute([$paymentAmount, $bookingId]);
            $bookingQuery = $pdo->prepare(
                'SELECT b.id, b.name, b.email, b.selected_dates, b.payment_amount, b.payment_deadline_at, (SELECT COALESCE(SUM(p.amount), 0) FROM booking_payment_records p WHERE p.booking_id = b.id) AS amount_paid FROM bookings b WHERE b.id = ?'
            );
            $bookingQuery->execute([$bookingId]);
            $booking = $bookingQuery->fetch();
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse reservation review failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The reservation decision could not be saved.']);
    }

    if ($decision === 'denied') {
        adminApiResponse(200, ['message' => 'Reservation denied and its dates released.']);
    }

    try {
        $delivery = sendBookingPaymentNoticeEmail($booking);
    } catch (Throwable $error) {
        error_log('McHouse reservation payment email preparation failed: ' . $error->getMessage());
        $delivery = ['sent' => false, 'error' => 'Payment email could not be prepared. Check the mail configuration.'];
    }
    $emailStatusRecorded = recordBookingWorkflowEmailOutcome(
        $pdo,
        $bookingId,
        'payment_notice',
        (bool) $delivery['sent'],
        isset($delivery['error']) ? (string) $delivery['error'] : null
    );
    if ($delivery['sent']) {
        adminApiResponse(200, [
            'message' => $emailStatusRecorded
                ? 'Reservation approved and payment instructions emailed.'
                : 'Reservation approved and the payment email was sent, but its status could not be recorded. Check before retrying to avoid duplicate email.',
            'email_sent' => true,
            'email_status_recorded' => $emailStatusRecorded,
        ]);
    }

    adminApiResponse(200, [
        'message' => $emailStatusRecorded
            ? 'Reservation approved, but the payment email was not sent: ' . $delivery['error']
            : 'Reservation approved, but the payment email was not sent and its failure status could not be recorded: ' . $delivery['error'],
        'email_sent' => false,
        'email_status_recorded' => $emailStatusRecorded,
    ]);
}

if (($data['action'] ?? null) === 'retry_payment_notice') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($bookingId === false) {
        adminApiResponse(422, ['error' => 'Invalid reservation.']);
    }
    try {
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $lookup = $pdo->prepare(
            'SELECT b.id, b.name, b.email, b.selected_dates, b.payment_amount, b.payment_deadline_at, (SELECT COALESCE(SUM(p.amount), 0) FROM booking_payment_records p WHERE p.booking_id = b.id) AS amount_paid FROM bookings b WHERE b.id = ? AND b.status = "awaiting_payment" AND b.payment_notice_sent_at IS NULL'
        );
        $lookup->execute([$bookingId]);
        $booking = $lookup->fetch();
        if (!$booking) {
            adminApiResponse(409, ['error' => 'This reservation no longer needs a payment email.']);
        }
        $delivery = sendBookingPaymentNoticeEmail($booking);
        $emailStatusRecorded = recordBookingWorkflowEmailOutcome(
            $pdo,
            $bookingId,
            'payment_notice',
            (bool) $delivery['sent'],
            isset($delivery['error']) ? (string) $delivery['error'] : null
        );
        if ($delivery['sent']) {
            adminApiResponse(200, [
                'message' => $emailStatusRecorded
                    ? 'Payment instructions emailed.'
                    : 'Payment instructions were emailed, but the result could not be recorded. Check before retrying to avoid a duplicate email.',
                'email_sent' => true,
                'email_status_recorded' => $emailStatusRecorded,
            ]);
        }
        adminApiResponse(200, [
            'message' => $emailStatusRecorded
                ? 'Payment email was not sent: ' . $delivery['error']
                : 'Payment email was not sent and its failure status could not be recorded: ' . $delivery['error'],
            'email_sent' => false,
            'email_status_recorded' => $emailStatusRecorded,
        ]);
    } catch (Throwable $error) {
        error_log('McHouse payment email retry failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The payment email could not be retried.']);
    }
}

if (($data['action'] ?? null) === 'confirm_booking_payment') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $amountReceivedInput = $data['amount_received'] ?? null;
    $requestKey = $data['request_key'] ?? null;
    if ($bookingId === false) {
        adminApiResponse(422, ['error' => 'Select a valid reservation.']);
    }
    if (!is_string($requestKey) || !preg_match('/^[a-f0-9]{32}$/', $requestKey)) {
        adminApiResponse(422, ['error' => 'The payment request is invalid. Refresh the dashboard and try again.']);
    }
    if (!is_string($amountReceivedInput) && !is_int($amountReceivedInput) && !is_float($amountReceivedInput)) {
        adminApiResponse(422, ['error' => 'Enter a valid payment amount.']);
    }
    $amountText = trim((string) $amountReceivedInput);
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amountText)) {
        adminApiResponse(422, ['error' => 'Enter a payment amount with no more than two decimal places.']);
    }
    $amountParts = explode('.', $amountText, 2);
    $amountReceivedCents = ((int) $amountParts[0] * 100)
        + (int) str_pad($amountParts[1] ?? '', 2, '0', STR_PAD_RIGHT);
    if ($amountReceivedCents < 1) {
        adminApiResponse(422, ['error' => 'Enter a payment amount greater than zero.']);
    }

    try {
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }
        $existingPaymentQuery = $pdo->prepare(
            'SELECT p.booking_id, p.amount, p.cumulative_paid, p.balance_due, p.is_partial, b.status FROM booking_payment_records p INNER JOIN bookings b ON b.id = p.booking_id WHERE p.request_key = ? FOR UPDATE'
        );
        $existingPaymentQuery->execute([$requestKey]);
        $existingPayment = $existingPaymentQuery->fetch(PDO::FETCH_ASSOC);
        if (is_array($existingPayment)) {
            $pdo->rollBack();
            if ((int) $existingPayment['booking_id'] !== $bookingId
                || (int) round((float) $existingPayment['amount'] * 100) !== $amountReceivedCents) {
                adminApiResponse(409, [
                    'error' => 'This payment request key has already been used for a different payment. Refresh the dashboard and try again.',
                    'code' => 'payment_request_key_conflict',
                ]);
            }
            adminApiResponse(200, [
                'message' => 'This payment was already recorded; no duplicate was created.',
                'amount_received' => (float) $existingPayment['amount'],
                'amount_paid' => (float) $existingPayment['cumulative_paid'],
                'balance_due' => (float) $existingPayment['balance_due'],
                'status' => (string) $existingPayment['status'],
                'already_recorded' => true,
            ]);
        }
        $lookup = $pdo->prepare('SELECT id, name, email, selected_dates, payment_amount, payment_deadline_at FROM bookings WHERE id = ? AND status = "awaiting_payment" AND payment_deadline_at > NOW() FOR UPDATE');
        $lookup->execute([$bookingId]);
        $booking = $lookup->fetch();
        if (!$booking) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'This reservation is no longer awaiting an eligible payment. Refresh the dashboard.']);
        }
        $selectedDates = array_values(array_filter(
            explode(',', (string) $booking['selected_dates']),
            static fn (string $date): bool => $date !== ''
        ));
        sort($selectedDates);
        $heldDatesQuery = $pdo->prepare(
            'SELECT DATE_FORMAT(booked_date, "%Y-%m-%d") FROM booking_dates WHERE booking_id = ? ORDER BY booked_date ASC'
        );
        $heldDatesQuery->execute([$bookingId]);
        $heldDates = $heldDatesQuery->fetchAll(PDO::FETCH_COLUMN);
        if (!$selectedDates || $selectedDates !== $heldDates) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'This reservation no longer has all of its dates held. Payment cannot be confirmed.']);
        }

        $totalCents = (int) round((float) $booking['payment_amount'] * 100);
        $alreadyPaidCents = (int) round(getBookingPaymentSummary($pdo, $bookingId)['amount_paid'] * 100);
        $balanceCents = $totalCents - $alreadyPaidCents;
        if ($totalCents < 1 || $balanceCents < 1) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'The reservation payment balance is invalid. Refresh the dashboard and review the payment history.']);
        }
        if ($amountReceivedCents > $balanceCents) {
            $pdo->rollBack();
            adminApiResponse(422, [
                'error' => 'The payment exceeds the remaining balance of $' . number_format($balanceCents / 100, 2) . '.',
            ]);
        }

        $cumulativePaidCents = $alreadyPaidCents + $amountReceivedCents;
        $remainingBalanceCents = $totalCents - $cumulativePaidCents;
        $isPartial = $remainingBalanceCents > 0;
        if ($isPartial) {
            $update = $pdo->prepare(
                'UPDATE bookings SET payment_deadline_at = DATE_ADD(NOW(), INTERVAL 48 HOUR), payment_notice_sent_at = NULL, payment_notice_error = NULL WHERE id = ? AND status = "awaiting_payment"'
            );
            $update->execute([$bookingId]);
        } else {
            $update = $pdo->prepare(
                'UPDATE bookings SET status = "confirmed", payment_confirmed_at = NOW(), payment_receipt_sent_at = NULL, payment_receipt_error = NULL WHERE id = ? AND status = "awaiting_payment"'
            );
            $update->execute([$bookingId]);
        }

        $bookingQuery = $pdo->prepare('SELECT id, name, email, selected_dates, payment_amount, payment_deadline_at, payment_confirmed_at FROM bookings WHERE id = ?');
        $bookingQuery->execute([$bookingId]);
        $booking = $bookingQuery->fetch();
        $insertPayment = $pdo->prepare(
            'INSERT INTO booking_payment_records (booking_id, request_key, amount, cumulative_paid, balance_due, deadline_after, recorded_by, is_partial) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertPayment->execute([
            $bookingId,
            $requestKey,
            $amountReceivedCents / 100,
            $cumulativePaidCents / 100,
            $remainingBalanceCents / 100,
            $isPartial ? $booking['payment_deadline_at'] : null,
            substr((string) ($_SESSION['admin_username'] ?? 'Administrator'), 0, 100),
            $isPartial ? 1 : 0,
        ]);
        $paymentRecordId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse payment confirmation failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The payment could not be recorded.']);
    }

    if ($isPartial) {
        try {
            $paymentQuery = $pdo->prepare(
                'SELECT p.id AS payment_record_id, p.amount AS amount_received, p.cumulative_paid, p.balance_due, p.deadline_after, p.recorded_at, b.name, b.email, b.selected_dates, b.payment_amount, b.status AS booking_status FROM booking_payment_records p INNER JOIN bookings b ON b.id = p.booking_id WHERE p.id = ?'
            );
            $paymentQuery->execute([$paymentRecordId]);
            $payment = $paymentQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($payment)) {
                throw new RuntimeException('The recorded partial payment could not be loaded for its receipt.');
            }
            $delivery = sendBookingPartialPaymentReceiptEmail($payment);
        } catch (Throwable $error) {
            error_log('McHouse partial payment receipt preparation failed: ' . $error->getMessage());
            $delivery = ['sent' => false, 'error' => 'Partial payment receipt could not be prepared. Check the mail configuration.'];
        }
        $emailStatusRecorded = recordBookingPartialPaymentEmailOutcome(
            $pdo,
            $paymentRecordId,
            (bool) $delivery['sent'],
            isset($delivery['error']) ? (string) $delivery['error'] : null
        );
        $message = 'Payment of $' . number_format($amountReceivedCents / 100, 2)
            . ' recorded. Remaining balance: $' . number_format($remainingBalanceCents / 100, 2)
            . '. The payment deadline is now ' . formatBookingEmailDateTime((string) $booking['payment_deadline_at']) . '.';
        if ($delivery['sent']) {
            $message .= $emailStatusRecorded
                ? ' A partial-payment receipt was emailed.'
                : ' The partial-payment receipt was sent, but its status could not be recorded. Check before retrying to avoid a duplicate email.';
        } else {
            $message .= $emailStatusRecorded
                ? ' The payment was saved, but the partial-payment receipt was not sent: ' . $delivery['error']
                : ' The payment was saved, but the partial-payment receipt was not sent and its failure status could not be recorded: ' . $delivery['error'];
        }
        adminApiResponse(200, [
            'message' => $message,
            'amount_received' => $amountReceivedCents / 100,
            'amount_paid' => $cumulativePaidCents / 100,
            'balance_due' => $remainingBalanceCents / 100,
            'payment_deadline_at' => $booking['payment_deadline_at'],
            'status' => 'awaiting_payment',
            'email_sent' => (bool) $delivery['sent'],
            'email_status_recorded' => $emailStatusRecorded,
        ]);
    }

    try {
        $delivery = sendBookingReceiptEmail($booking);
    } catch (Throwable $error) {
        error_log('McHouse reservation receipt email preparation failed: ' . $error->getMessage());
        $delivery = ['sent' => false, 'error' => 'Receipt email could not be prepared. Check the mail configuration.'];
    }
    $emailStatusRecorded = recordBookingWorkflowEmailOutcome(
        $pdo,
        $bookingId,
        'receipt',
        (bool) $delivery['sent'],
        isset($delivery['error']) ? (string) $delivery['error'] : null
    );
    if ($delivery['sent']) {
        adminApiResponse(200, [
            'message' => $emailStatusRecorded
                ? 'Final payment received in full. Reservation confirmed and receipt emailed.'
                : 'Final payment received in full and reservation confirmed. The receipt was sent, but its status could not be recorded. Check before retrying to avoid a duplicate email.',
            'amount_received' => $amountReceivedCents / 100,
            'amount_paid' => $cumulativePaidCents / 100,
            'balance_due' => 0,
            'status' => 'confirmed',
            'email_sent' => true,
            'email_status_recorded' => $emailStatusRecorded,
        ]);
    }

    adminApiResponse(200, [
        'message' => $emailStatusRecorded
            ? 'Final payment received in full and reservation confirmed, but the receipt email was not sent: ' . $delivery['error']
            : 'Final payment received in full and reservation confirmed, but the receipt email was not sent and its failure status could not be recorded: ' . $delivery['error'],
        'amount_received' => $amountReceivedCents / 100,
        'amount_paid' => $cumulativePaidCents / 100,
        'balance_due' => 0,
        'status' => 'confirmed',
        'email_sent' => false,
        'email_status_recorded' => $emailStatusRecorded,
    ]);
}

if (($data['action'] ?? null) === 'retry_payment_receipt') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($bookingId === false) {
        adminApiResponse(422, ['error' => 'Invalid reservation.']);
    }
    try {
        $pdo = database();
        $lookup = $pdo->prepare('SELECT id, name, email, selected_dates, payment_amount, payment_confirmed_at FROM bookings WHERE id = ? AND status = "confirmed" AND payment_receipt_sent_at IS NULL');
        $lookup->execute([$bookingId]);
        $booking = $lookup->fetch();
        if (!$booking) {
            adminApiResponse(409, ['error' => 'This reservation does not need a receipt email.']);
        }
        $delivery = sendBookingReceiptEmail($booking);
        $emailStatusRecorded = recordBookingWorkflowEmailOutcome(
            $pdo,
            $bookingId,
            'receipt',
            (bool) $delivery['sent'],
            isset($delivery['error']) ? (string) $delivery['error'] : null
        );
        if ($delivery['sent']) {
            adminApiResponse(200, [
                'message' => $emailStatusRecorded
                    ? 'Payment receipt emailed.'
                    : 'Payment receipt was emailed, but its result could not be recorded. Check before retrying to avoid a duplicate email.',
                'email_sent' => true,
                'email_status_recorded' => $emailStatusRecorded,
            ]);
        }
        adminApiResponse(200, [
            'message' => $emailStatusRecorded
                ? 'Receipt email was not sent: ' . $delivery['error']
                : 'Receipt email was not sent and its failure status could not be recorded: ' . $delivery['error'],
            'email_sent' => false,
            'email_status_recorded' => $emailStatusRecorded,
        ]);
    } catch (Throwable $error) {
        error_log('McHouse receipt email retry failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The receipt email could not be retried.']);
    }
}

if (($data['action'] ?? null) === 'retry_partial_payment_receipt') {
    $paymentRecordId = filter_var($data['payment_record_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($paymentRecordId === false) {
        adminApiResponse(422, ['error' => 'Invalid partial payment record.']);
    }
    try {
        $pdo = database();
        $lookup = $pdo->prepare(
            'SELECT p.id AS payment_record_id, p.amount AS amount_received, p.cumulative_paid, p.balance_due, p.deadline_after, p.recorded_at, b.name, b.email, b.selected_dates, b.payment_amount, b.status AS booking_status FROM booking_payment_records p INNER JOIN bookings b ON b.id = p.booking_id WHERE p.id = ? AND p.is_partial = 1 AND p.partial_receipt_sent_at IS NULL'
        );
        $lookup->execute([$paymentRecordId]);
        $payment = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($payment)) {
            adminApiResponse(409, ['error' => 'This partial-payment receipt does not need to be sent.']);
        }

        $delivery = sendBookingPartialPaymentReceiptEmail($payment);
        $emailStatusRecorded = recordBookingPartialPaymentEmailOutcome(
            $pdo,
            $paymentRecordId,
            (bool) $delivery['sent'],
            isset($delivery['error']) ? (string) $delivery['error'] : null
        );
        if ($delivery['sent']) {
            adminApiResponse(200, [
                'message' => $emailStatusRecorded
                    ? 'Partial-payment receipt emailed.'
                    : 'Partial-payment receipt was emailed, but its result could not be recorded. Check before retrying to avoid a duplicate email.',
                'email_sent' => true,
                'email_status_recorded' => $emailStatusRecorded,
            ]);
        }
        adminApiResponse(200, [
            'message' => $emailStatusRecorded
                ? 'Partial-payment receipt was not sent: ' . $delivery['error']
                : 'Partial-payment receipt was not sent and its failure status could not be recorded: ' . $delivery['error'],
            'email_sent' => false,
            'email_status_recorded' => $emailStatusRecorded,
        ]);
    } catch (Throwable $error) {
        error_log('McHouse partial-payment receipt retry failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The partial-payment receipt could not be retried.']);
    }
}

// Cancel a held reservation and release its dates.
if (($data['action'] ?? null) === 'cancel_booking') {
    $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($bookingId === false) {
        adminApiResponse(422, ['error' => 'Invalid reservation.']);
    }
    try {
        $pdo = database();
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }
        $update = $pdo->prepare('UPDATE bookings SET status = "cancelled", cancelled_at = NOW() WHERE id = ? AND status IN ("pending", "approved", "awaiting_payment", "confirmed")');
        $update->execute([$bookingId]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            adminApiResponse(409, ['error' => 'That reservation is already cancelled or no longer exists.']);
        }
        $deleteDates = $pdo->prepare('DELETE FROM booking_dates WHERE booking_id = ?');
        $deleteDates->execute([$bookingId]);
        $pdo->commit();
        adminApiResponse(200, ['message' => 'Reservation cancelled.']);
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('McHouse reservation cancellation failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The reservation could not be cancelled.']);
    }
}

// Retry an account decision email after its account was already approved or denied.
if (($data['action'] ?? null) === 'send_decision_email') {
    $userId = filter_var($data['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($userId === false) {
        adminApiResponse(422, ['error' => 'Invalid account.']);
    }
    try {
        $pdo = database();
        $statement = $pdo->prepare('SELECT email, username, status FROM users WHERE id = ? AND reviewed_at IS NOT NULL AND ((status = "approved" AND approval_email_sent_at IS NULL) OR (status = "denied" AND denial_email_sent_at IS NULL)) LIMIT 1');
        $statement->execute([$userId]);
        $user = $statement->fetch();
        if (!$user) {
            adminApiResponse(409, ['error' => 'This account does not need a decision email.']);
        }
        $decision = (string) $user['status'];
        $delivery = sendAccountDecisionEmail((string) $user['email'], (string) $user['username'], $decision);
        // These column names come only from the validated account status above.
        $sentAtColumn = $decision === 'approved' ? 'approval_email_sent_at' : 'denial_email_sent_at';
        $errorColumn = $decision === 'approved' ? 'approval_email_error' : 'denial_email_error';
        if ($delivery['sent']) {
            $update = $pdo->prepare("UPDATE users SET {$sentAtColumn} = NOW(), {$errorColumn} = NULL WHERE id = ? AND status = ?");
            $update->execute([$userId, $decision]);
            adminApiResponse(200, ['message' => 'Account decision email accepted by the mail transport.', 'email_sent' => true]);
        }
        $update = $pdo->prepare("UPDATE users SET {$errorColumn} = ? WHERE id = ? AND status = ?");
        $update->execute([$delivery['error'], $userId, $decision]);
        adminApiResponse(200, ['message' => 'The account decision was saved, but its email was not sent: ' . $delivery['error'], 'email_sent' => false]);
    } catch (Throwable $error) {
        error_log('McHouse account decision email request failed: ' . $error->getMessage());
        adminApiResponse(503, ['error' => 'The account decision email could not be processed.']);
    }
}

// A revoked account transitions from approved to denied and loses access immediately.
$isRevokingAccount = ($data['action'] ?? null) === 'revoke_account';
if ($isRevokingAccount) {
    $status = 'denied';
}

// Validate the account decision before looking up and updating the request.
if ($userId === false || !in_array($status, ['approved', 'denied'], true)) {
    adminApiResponse(422, ['error' => 'Invalid account review action.']);
}

try {
    $pdo = database();
    $previousStatus = $isRevokingAccount ? 'approved' : 'pending';
    $lookup = $pdo->prepare('SELECT email, username FROM users WHERE id = ? AND status = ? LIMIT 1');
    $lookup->execute([$userId, $previousStatus]);
    $user = $lookup->fetch();
    if (!$user) {
        adminApiResponse(409, ['error' => $isRevokingAccount
            ? 'That account is no longer approved or no longer exists.'
            : 'That account request was already reviewed or no longer exists.']);
    }
    $statement = $pdo->prepare('UPDATE users SET status = ?, reviewed_at = NOW(), approval_email_error = NULL, denial_email_error = NULL, denial_email_sent_at = NULL WHERE id = ? AND status = ?');
    $statement->execute([$status, $userId, $previousStatus]);
    if ($statement->rowCount() !== 1) {
        adminApiResponse(409, ['error' => $isRevokingAccount
            ? 'That account is no longer approved or no longer exists.'
            : 'That account request was already reviewed or no longer exists.']);
    }

    // Save the decision first; email failure is recorded separately so the admin can retry.
    $delivery = sendAccountDecisionEmail((string) $user['email'], (string) $user['username'], $status);
    $sentAtColumn = $status === 'approved' ? 'approval_email_sent_at' : 'denial_email_sent_at';
    $errorColumn = $status === 'approved' ? 'approval_email_error' : 'denial_email_error';
    if ($delivery['sent']) {
        $updateEmail = $pdo->prepare("UPDATE users SET {$sentAtColumn} = NOW(), {$errorColumn} = NULL WHERE id = ?");
        $updateEmail->execute([$userId]);
        $message = $isRevokingAccount
            ? 'Account access revoked and denial email accepted by the mail transport.'
            : 'Account ' . $status . ' and decision email accepted by the mail transport.';
        adminApiResponse(200, ['message' => $message, 'email_sent' => true]);
    }
    $updateEmail = $pdo->prepare("UPDATE users SET {$errorColumn} = ? WHERE id = ?");
    $updateEmail->execute([$delivery['error'], $userId]);
    $message = $isRevokingAccount
        ? 'Account access revoked, but the denial email was not sent: ' . $delivery['error']
        : 'Account ' . $status . ', but its decision email was not sent: ' . $delivery['error'];
    adminApiResponse(200, ['message' => $message, 'email_sent' => false]);
} catch (Throwable $error) {
    error_log('McHouse account review failed: ' . $error->getMessage());
    adminApiResponse(503, ['error' => 'The account review could not be saved.']);
}
