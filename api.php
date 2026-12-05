<?php

declare(strict_types=1);

require __DIR__ . '/admin_auth.php';
require __DIR__ . '/db.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/customer_auth.php';
require __DIR__ . '/auth_security.php';
require __DIR__ . '/home_content.php';
require __DIR__ . '/booking_payments.php';
startAdminSession();
header('Content-Type: application/json; charset=utf-8');

// Send a JSON response and stop processing the request.
function apiResponse(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function requestData(): array
{
    // The browser sends JSON; fall back to form fields for regular POST requests.
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : $_POST;
}

function requireCsrf(array $data): void
{
    // Reject state-changing requests without the token tied to this session.
    if (!validAdminCsrfToken($data['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        apiResponse(400, ['error' => 'Your session expired. Refresh the page and try again.']);
    }
}

function validateSelectedDates(mixed $rawDates): array
{
    if (!is_array($rawDates) || count($rawDates) < 1) {
        apiResponse(422, ['error' => 'Choose at least one date.']);
    }

    // Validate each date, remove duplicates, and enforce the 14-date reservation limit.
    $uniqueDates = [];
    foreach ($rawDates as $date) {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            apiResponse(422, ['error' => 'One or more selected dates are invalid.']);
        }
        $uniqueDates[$date] = true;
    }

    if (count($uniqueDates) > 14) {
        apiResponse(422, ['error' => 'Choose no more than 14 dates per reservation.']);
    }
    $dates = array_keys($uniqueDates);
    sort($dates);
    return $dates;
}

$action = (string) ($_GET['action'] ?? '');

// Provide a session-bound token that clients include with POST requests.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'csrf') {
    apiResponse(200, ['csrf_token' => adminCsrfToken()]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'booking_rate') {
    if (($_SESSION['admin_authenticated'] ?? false) !== true) {
        if (!isset($_SESSION['user_id'])) {
            apiResponse(401, ['error' => 'Please log in to view the current nightly rate.']);
        }
        try {
            if (!isApprovedCustomerSession()) {
                apiResponse(403, ['error' => 'This account is not approved for access.']);
            }
        } catch (Throwable $error) {
            error_log('McHouse checkout rate authorization failed: ' . $error->getMessage());
            apiResponse(503, ['error' => 'Account access is temporarily unavailable.']);
        }
    }
    header('Cache-Control: no-store, private');
    try {
        apiResponse(200, ['rate' => getDefaultBookingRate(database())]);
    } catch (Throwable $error) {
        error_log('McHouse checkout rate query failed: ' . $error->getMessage());
        apiResponse(503, ['error' => 'The current nightly rate is temporarily unavailable.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'homepage_photos') {
    $carousel = (string) ($_GET['carousel'] ?? 'home');
    if (!in_array($carousel, ['home', 'welcome'], true)) {
        apiResponse(422, ['error' => 'Choose a valid photo carousel.']);
    }
    try {
        apiResponse(200, ['photos' => getSelectedCarouselPhotos($carousel)]);
    } catch (Throwable $error) {
        error_log('McHouse ' . $carousel . ' carousel photo query failed: ' . $error->getMessage());
        apiResponse(503, ['error' => 'Carousel photos are temporarily unavailable.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'availability') {
    // Only logged-in customers and administrators may view booked dates.
    try {
        if (isset($_SESSION['user_id']) && ($_SESSION['admin_authenticated'] ?? false) !== true
            && !isApprovedCustomerSession()) {
            apiResponse(403, ['error' => 'This account is not approved for access.']);
        }
        if (!isset($_SESSION['user_id']) && ($_SESSION['admin_authenticated'] ?? false) !== true) {
            apiResponse(401, ['error' => 'Please log in to view availability.']);
        }
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $ownDates = [];
        if (array_key_exists('booking_id', $_GET)) {
            if (($_SESSION['admin_authenticated'] ?? false) === true) {
                apiResponse(403, ['error' => 'Customer reservations can only be edited by their owner.']);
            }
            $editBookingId = filter_var($_GET['booking_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($editBookingId === false) {
                apiResponse(422, ['error' => 'Choose a valid reservation.']);
            }
            $editBookingQuery = $pdo->prepare(
                'SELECT id, status FROM bookings WHERE id = ? AND user_id = ? LIMIT 1'
            );
            $editBookingQuery->execute([$editBookingId, (int) $_SESSION['user_id']]);
            $editBooking = $editBookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($editBooking)) {
                apiResponse(404, ['error' => 'That reservation could not be found.']);
            }
            if (!in_array($editBooking['status'], ['pending', 'awaiting_payment'], true)
                || getBookingPaymentSummary($pdo, (int) $editBookingId)['amount_paid'] > 0) {
                apiResponse(409, ['error' => 'Dates can only be changed on unpaid pending or awaiting-payment reservations.']);
            }
            $pendingCancellation = $pdo->prepare(
                'SELECT id FROM booking_cancellation_requests WHERE booking_id = ? AND status = "pending" LIMIT 1'
            );
            $pendingCancellation->execute([(int) $editBookingId]);
            if ($pendingCancellation->fetchColumn()) {
                apiResponse(409, ['error' => 'Dates cannot be changed while a cancellation request is waiting for review.']);
            }
            $ownDatesQuery = $pdo->prepare(
                'SELECT DATE_FORMAT(booked_date, "%Y-%m-%d") FROM booking_dates WHERE booking_id = ? ORDER BY booked_date ASC'
            );
            $ownDatesQuery->execute([(int) $editBookingId]);
            $ownDates = array_map('strval', $ownDatesQuery->fetchAll(PDO::FETCH_COLUMN));
        }
        $rows = $pdo->query('SELECT DATE_FORMAT(booked_date, "%Y-%m-%d") AS booked_date FROM booking_dates')->fetchAll();
        $blockedRows = $pdo->query('SELECT DATE_FORMAT(blocked_date, "%Y-%m-%d") AS blocked_date FROM blocked_dates')->fetchAll();
        apiResponse(200, [
            'booked_dates' => array_column($rows, 'booked_date'),
            'blocked_dates' => array_column($blockedRows, 'blocked_date'),
            'own_dates' => $ownDates,
        ]);
    } catch (Throwable $error) {
        error_log('McHouse availability query failed: ' . $error->getMessage());
        apiResponse(503, ['error' => 'Availability is temporarily unavailable.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'my_bookings') {
    // Administrators review all reservations in their dashboard, not this customer-only endpoint.
    if (($_SESSION['admin_authenticated'] ?? false) === true) {
        apiResponse(403, ['error' => 'My Bookings is for customer accounts. Administrators can review all reservations in the admin dashboard.']);
    }
    if (!isset($_SESSION['user_id'])) {
        apiResponse(401, ['error' => 'Please log in to view your bookings.']);
    }
    try {
        if (!isApprovedCustomerSession()) {
            apiResponse(403, ['error' => 'This account is not approved for access.']);
        }
        // Restrict results to the account that owns the authenticated session.
        $pdo = database();
        expireOverduePaymentBookings($pdo);
        $statement = $pdo->prepare(
            'SELECT b.id, b.name, b.email, b.phone, b.guests, b.selected_dates, b.rate_key, b.rate_name, b.rate_amount, b.booking_date, b.status, b.payment_amount, (SELECT COALESCE(SUM(p.amount), 0) FROM booking_payment_records p WHERE p.booking_id = b.id) AS amount_paid, b.payment_deadline_at, b.payment_confirmed_at, b.payment_receipt_sent_at, u.full_name AS customer_name, cr.status AS cancellation_request_status, cr.requested_at AS cancellation_requested_at FROM bookings b LEFT JOIN users u ON u.id = b.user_id LEFT JOIN booking_cancellation_requests cr ON cr.id = (SELECT MAX(cr_latest.id) FROM booking_cancellation_requests cr_latest WHERE cr_latest.booking_id = b.id) WHERE b.user_id = ? ORDER BY b.booking_date DESC'
        );
        $statement->execute([(int) $_SESSION['user_id']]);
        $bookings = $statement->fetchAll();
        foreach ($bookings as &$booking) {
            $booking['selected_dates'] = array_values(array_filter(explode(',', (string) $booking['selected_dates'])));
        }
        unset($booking);
        apiResponse(200, [
            'bookings' => $bookings,
            'payment_options' => bookingPaymentOptions(),
        ]);
    } catch (Throwable $error) {
        error_log('McHouse user bookings query failed: ' . $error->getMessage());
        apiResponse(503, ['error' => 'Your bookings are temporarily unavailable.']);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(405, ['error' => 'Method not allowed.']);
}

// All POST actions require valid session CSRF protection.
$data = requestData();
requireCsrf($data);

try {
    $pdo = database();
    if ($action === 'booking') {
        expireOverduePaymentBookings($pdo);
    }
    if ($action === 'request_password_reset') {
        $username = trim((string) ($data['username'] ?? ''));
        if (mb_strlen($username) < 2 || mb_strlen($username) > 100) {
            apiResponse(422, ['error' => 'Enter a valid username.']);
        }

        $userStatement = $pdo->prepare('SELECT id, email, username FROM users WHERE username = ? LIMIT 1');
        $userStatement->execute([$username]);
        $user = $userStatement->fetch();
        $userId = $user ? (int) $user['id'] : null;
        $clientIp = loginClientIp();

        $pdo->exec('DELETE FROM password_reset_requests WHERE requested_at < (NOW() - INTERVAL 1 DAY)');
        $ipRequestCount = $pdo->prepare(
            'SELECT COUNT(*) FROM password_reset_requests
             WHERE ip_address = ? AND requested_at >= (NOW() - INTERVAL 1 HOUR)'
        );
        $ipRequestCount->execute([$clientIp]);
        $rateLimited = (int) $ipRequestCount->fetchColumn() >= 10;

        if ($userId !== null) {
            $userRequestCount = $pdo->prepare(
                'SELECT COUNT(*) FROM password_reset_requests
                 WHERE user_id = ? AND requested_at >= (NOW() - INTERVAL 1 HOUR)'
            );
            $userRequestCount->execute([$userId]);
            $rateLimited = $rateLimited || (int) $userRequestCount->fetchColumn() >= 3;
        }

        if (!$rateLimited) {
            $requestStatement = $pdo->prepare(
                'INSERT INTO password_reset_requests (user_id, ip_address, requested_at)
                 VALUES (?, ?, NOW())'
            );
            $requestStatement->execute([$userId, $clientIp]);
        }

        if (!$rateLimited && $user) {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$userId]);
            $tokenStatement = $pdo->prepare(
                'INSERT INTO password_reset_tokens (token_hash, user_id, created_at, expires_at)
                 VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 1 HOUR))'
            );
            $tokenStatement->execute([$tokenHash, $userId]);
            $pdo->commit();

            $delivery = sendPasswordResetEmail((string) $user['email'], (string) $user['username'], $token);
            if (!$delivery['sent']) {
                $pdo->prepare('DELETE FROM password_reset_tokens WHERE token_hash = ?')->execute([$tokenHash]);
                error_log('McHouse password reset email could not be sent for user ' . $userId . ': ' . $delivery['error']);
            }
        }

        apiResponse(202, [
            'message' => 'If an account exists for that username, password reset instructions will be sent to the email on file.',
        ]);
    }

    if ($action === 'reset_password') {
        $token = $data['token'] ?? null;
        $password = $data['password'] ?? null;
        $confirmPassword = $data['confirm_password'] ?? null;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            apiResponse(422, ['error' => 'This password reset link is invalid or has expired. Request a new one and try again.']);
        }
        if (!is_string($password)) {
            apiResponse(422, ['error' => 'Use at least 12 characters, including an uppercase letter, a lowercase letter, a number, and a symbol.']);
        }
        $passwordPolicyError = customerPasswordPolicyError($password);
        if ($passwordPolicyError !== null) {
            apiResponse(422, ['error' => $passwordPolicyError]);
        }
        if (!is_string($confirmPassword) || $password !== $confirmPassword) {
            apiResponse(422, ['error' => 'Passwords do not match. Please check both fields.']);
        }

        $pdo->beginTransaction();
        $tokenStatement = $pdo->prepare(
            'SELECT user_id FROM password_reset_tokens
             WHERE token_hash = ? AND expires_at > NOW()
             LIMIT 1 FOR UPDATE'
        );
        $tokenStatement->execute([hash('sha256', $token)]);
        $userId = $tokenStatement->fetchColumn();
        if ($userId === false) {
            $pdo->rollBack();
            apiResponse(422, ['error' => 'This password reset link is invalid or has expired. Request a new one and try again.']);
        }

        $userStatement = $pdo->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
        $userStatement->execute([(int) $userId]);
        $username = $userStatement->fetchColumn();
        if (!is_string($username)) {
            $pdo->rollBack();
            apiResponse(422, ['error' => 'This password reset link is invalid or has expired. Request a new one and try again.']);
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $updatePassword = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
        $updatePassword->execute([$passwordHash, (int) $userId]);
        $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([(int) $userId]);
        clearLoginFailures('customer', $username);
        $pdo->commit();

        apiResponse(200, ['message' => 'Your password has been changed. You can now log in.']);
    }

    if ($action === 'register') {
        // Validate account details, store a password hash, and queue the account for admin review.
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $username = trim((string) ($data['username'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        if ($fullName === '' || mb_strlen($fullName) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || mb_strlen($username) < 2 || mb_strlen($username) > 100 || $phone === '' || mb_strlen($phone) > 20) {
            apiResponse(422, ['error' => 'Check the account details and try again.']);
        }
        $passwordPolicyError = customerPasswordPolicyError($password);
        if ($passwordPolicyError !== null) {
            apiResponse(422, ['error' => $passwordPolicyError]);
        }

        $statement = $pdo->prepare(
            'INSERT INTO users (full_name, email, username, phone, password, status) VALUES (?, ?, ?, ?, ?, "pending")'
        );
        try {
            $statement->execute([$fullName, $email, $username, $phone, password_hash($password, PASSWORD_DEFAULT)]);
        } catch (PDOException $error) {
            if ($error->getCode() === '23000') {
                apiResponse(409, ['error' => 'That email or username is already registered.']);
            }
            throw $error;
        }
        $_SESSION['account_status_access'] = true;
        apiResponse(201, ['message' => 'Account request submitted for administrator review.']);
    }

    if ($action === 'login') {
        // Verify credentials and allow access only after an administrator approves the account.
        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        if (loginAttemptIsBlocked('customer', $username)) {
            apiResponse(429, ['error' => 'Too many unsuccessful attempts. Please try again later.']);
        }
        $statement = $pdo->prepare('SELECT id, email, username, full_name, phone, password, status FROM users WHERE username = ? LIMIT 1');
        $statement->execute([$username]);
        $user = $statement->fetch();
        if (!$user || !password_verify($password, (string) $user['password'])) {
            recordLoginFailure('customer', $username);
            apiResponse(401, ['error' => 'Invalid username or password.']);
        }
        if ($user['status'] === 'pending') {
            apiResponse(403, ['error' => 'Your account is awaiting administrator approval.']);
        }
        if ($user['status'] !== 'approved') {
            apiResponse(403, ['error' => 'This account is not approved for access.']);
        }
        session_regenerate_id(true);
        unset($_SESSION['admin_authenticated'], $_SESSION['admin_username']);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_username'] = $user['username'];
        clearLoginFailures('customer', $username);
        apiResponse(200, [
            'user' => [
                'username' => $user['username'],
                'full_name' => $user['full_name'],
                'email' => $user['email'],
                'phone' => $user['phone'],
            ],
        ]);
    }

    if ($action === 'booking') {
        // Reservation requests are available to signed-in users and administrators only.
        if (isset($_SESSION['user_id']) && ($_SESSION['admin_authenticated'] ?? false) !== true
            && !isApprovedCustomerSession()) {
            apiResponse(403, ['error' => 'This account is not approved for access.']);
        }
        if (!isset($_SESSION['user_id']) && ($_SESSION['admin_authenticated'] ?? false) !== true) {
            apiResponse(401, ['error' => 'Please log in before submitting a reservation request.']);
        }
        $submittedName = trim((string) ($data['name'] ?? ''));
        $name = $submittedName;
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $phone = trim((string) ($data['phone'] ?? ''));
        $bookingUserId = null;
        if (($_SESSION['admin_authenticated'] ?? false) !== true) {
            $customer = $pdo->prepare('SELECT id, full_name, username, email, phone, status FROM users WHERE id = ? LIMIT 1');
            $customer->execute([(int) $_SESSION['user_id']]);
            $customerData = $customer->fetch();
            if (!$customerData || $customerData['status'] !== 'approved') {
                apiResponse(403, ['error' => 'This account is not approved for access.']);
            }
            $bookingUserId = (int) $customerData['id'];
            $accountName = trim((string) ($customerData['full_name'] ?? ''));
            $name = $accountName !== '' ? $accountName : ($submittedName !== '' ? $submittedName : trim((string) $customerData['username']));
            $email = strtolower(trim((string) $customerData['email']));
            $phone = trim((string) ($customerData['phone'] ?? ''));
        }
        $guests = filter_var($data['guests'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);
        $dates = validateSelectedDates($data['selected_dates'] ?? null);
        $expectedRateKey = $data['expected_rate_key'] ?? null;
        $expectedRateAmount = filter_var($data['expected_rate_amount'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!is_string($expectedRateKey) || $expectedRateKey === ''
            || $expectedRateAmount === false || !is_finite((float) $expectedRateAmount) || (float) $expectedRateAmount <= 0) {
            apiResponse(422, ['error' => 'The current nightly rate is missing. Return to checkout to review the rate and try again.']);
        }
        if ($name === '' || mb_strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100
            || $phone === '' || mb_strlen($phone) > 20 || $guests === false) {
            apiResponse(422, ['error' => 'Check the guest details and try again.']);
        }

        // Save the pending request and hold every selected date atomically.
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }
        $rate = getDefaultBookingRate($pdo);
        $expectedRateCents = (int) round((float) $expectedRateAmount * 100);
        $currentRateCents = (int) round($rate['rate_amount'] * 100);
        if ($expectedRateKey !== $rate['rate_key'] || $expectedRateCents !== $currentRateCents) {
            $pdo->rollBack();
            apiResponse(409, ['error' => 'The nightly rate changed. Return to checkout to review the current rate before submitting again.']);
        }
        $dateParameters = implode(',', array_fill(0, count($dates), '?'));
        $blockedDates = $pdo->prepare("SELECT blocked_date FROM blocked_dates WHERE blocked_date IN ({$dateParameters})");
        $blockedDates->execute($dates);
        if ($blockedDates->fetch()) {
            $pdo->rollBack();
            apiResponse(409, ['error' => 'One or more selected dates are no longer available. Please choose again.']);
        }
        $statement = $pdo->prepare('INSERT INTO bookings (user_id, name, email, phone, guests, selected_dates, rate_key, rate_name, rate_amount, booking_date, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), "pending")');
        $statement->execute([
            $bookingUserId,
            $name,
            $email,
            $phone,
            $guests,
            implode(',', $dates),
            $rate['rate_key'],
            $rate['rate_name'],
            $rate['rate_amount'],
        ]);
        $bookingId = (int) $pdo->lastInsertId();
        $dateStatement = $pdo->prepare('INSERT INTO booking_dates (booking_id, booked_date) VALUES (?, ?)');
        try {
            foreach ($dates as $date) {
                $dateStatement->execute([$bookingId, $date]);
            }
        } catch (PDOException $error) {
            $pdo->rollBack();
            if ($error->getCode() === '23000') {
                apiResponse(409, ['error' => 'One or more selected dates have just been booked. Please choose again.']);
            }
            throw $error;
        }
        $pdo->commit();
        apiResponse(201, ['message' => 'Reservation request submitted and awaiting administrator approval.']);
    }

    if ($action === 'request_booking_cancellation' || $action === 'cancel_booking') {
        // Keep dates held until an administrator reviews the customer's cancellation request.
        if (!isset($_SESSION['user_id'])) {
            apiResponse(401, ['error' => 'Please log in to request a booking cancellation.']);
        }
        if (!isApprovedCustomerSession()) {
            apiResponse(403, ['error' => 'This account is not approved for access.']);
        }
        expireOverduePaymentBookings($pdo);
        $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($bookingId === false) {
            apiResponse(422, ['error' => 'Invalid booking.']);
        }
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }
        $lookup = $pdo->prepare(
            'SELECT id FROM bookings WHERE id = ? AND user_id = ? AND status IN ("pending", "approved", "awaiting_payment", "confirmed") FOR UPDATE'
        );
        $lookup->execute([$bookingId, (int) $_SESSION['user_id']]);
        if (!$lookup->fetchColumn()) {
            $pdo->rollBack();
            apiResponse(404, ['error' => 'Booking not found.']);
        }
        $existingRequest = $pdo->prepare(
            'SELECT id FROM booking_cancellation_requests WHERE booking_id = ? AND status = "pending" LIMIT 1'
        );
        $existingRequest->execute([$bookingId]);
        if ($existingRequest->fetchColumn()) {
            $pdo->commit();
            apiResponse(200, ['message' => 'Your cancellation request is already awaiting administrator review.']);
        }
        $insertRequest = $pdo->prepare(
            'INSERT INTO booking_cancellation_requests (booking_id, user_id) VALUES (?, ?)'
        );
        $insertRequest->execute([$bookingId, (int) $_SESSION['user_id']]);
        $pdo->commit();
        apiResponse(201, ['message' => 'Cancellation request sent. Your booking and its dates remain active until an administrator reviews it.']);
    }

    if ($action === 'update_booking_dates') {
        if (!isset($_SESSION['user_id'])) {
            apiResponse(401, ['error' => 'Please log in to change booking dates.']);
        }
        if (!isApprovedCustomerSession()) {
            apiResponse(403, ['error' => 'This account is not approved for access.']);
        }
        expireOverduePaymentBookings($pdo);
        $bookingId = filter_var($data['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($bookingId === false) {
            apiResponse(422, ['error' => 'Choose a valid reservation.']);
        }
        $dates = validateSelectedDates($data['selected_dates'] ?? null);
        $pdo->beginTransaction();
        $calendarLock = $pdo->query('SELECT lock_id FROM calendar_availability_lock WHERE lock_id = 1 FOR UPDATE')->fetchColumn();
        if ((int) $calendarLock !== 1) {
            throw new RuntimeException('Calendar availability lock is not configured.');
        }
        $lookup = $pdo->prepare(
            'SELECT id, status, rate_amount FROM bookings WHERE id = ? AND user_id = ? FOR UPDATE'
        );
        $lookup->execute([$bookingId, (int) $_SESSION['user_id']]);
        $booking = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)) {
            $pdo->rollBack();
            apiResponse(404, ['error' => 'That reservation could not be found.']);
        }
        if (!in_array($booking['status'], ['pending', 'awaiting_payment'], true)) {
            $pdo->rollBack();
            apiResponse(409, ['error' => 'Dates can only be changed while a reservation is pending or awaiting payment.']);
        }
        if (getBookingPaymentSummary($pdo, $bookingId)['amount_paid'] > 0) {
            $pdo->rollBack();
            apiResponse(409, ['error' => 'Dates cannot be changed after any payment has been recorded. Contact the administrator for help.']);
        }
        $pendingCancellation = $pdo->prepare(
            'SELECT id FROM booking_cancellation_requests WHERE booking_id = ? AND status = "pending" LIMIT 1'
        );
        $pendingCancellation->execute([$bookingId]);
        if ($pendingCancellation->fetchColumn()) {
            $pdo->rollBack();
            apiResponse(409, ['error' => 'Dates cannot be changed while a cancellation request is waiting for review.']);
        }

        $dateParameters = implode(',', array_fill(0, count($dates), '?'));
        $blockedDates = $pdo->prepare("SELECT blocked_date FROM blocked_dates WHERE blocked_date IN ({$dateParameters}) LIMIT 1");
        $blockedDates->execute($dates);
        if ($blockedDates->fetch()) {
            $pdo->rollBack();
            apiResponse(409, ['error' => 'One or more selected dates are blocked. No dates were changed.']);
        }
        $bookedDates = $pdo->prepare(
            "SELECT booked_date FROM booking_dates WHERE booked_date IN ({$dateParameters}) AND booking_id <> ? LIMIT 1"
        );
        $bookedDates->execute(array_merge($dates, [$bookingId]));
        if ($bookedDates->fetch()) {
            $pdo->rollBack();
            apiResponse(409, ['error' => 'One or more selected dates are no longer available. No dates were changed.']);
        }

        $deleteDates = $pdo->prepare('DELETE FROM booking_dates WHERE booking_id = ?');
        $deleteDates->execute([$bookingId]);
        $insertDate = $pdo->prepare('INSERT INTO booking_dates (booking_id, booked_date) VALUES (?, ?)');
        try {
            foreach ($dates as $date) {
                $insertDate->execute([$bookingId, $date]);
            }
        } catch (PDOException $error) {
            $pdo->rollBack();
            if ($error->getCode() === '23000') {
                apiResponse(409, ['error' => 'A selected date was just reserved elsewhere. No dates were changed.']);
            }
            throw $error;
        }

        $selectedDateString = implode(',', $dates);
        $paymentAmount = round((float) $booking['rate_amount'] * count($dates), 2);
        if ($booking['status'] === 'awaiting_payment') {
            $update = $pdo->prepare(
                'UPDATE bookings SET selected_dates = ?, payment_amount = ?, payment_notice_sent_at = NULL, payment_notice_error = NULL WHERE id = ? AND user_id = ? AND status = "awaiting_payment"'
            );
            $update->execute([$selectedDateString, $paymentAmount, $bookingId, (int) $_SESSION['user_id']]);
        } else {
            $update = $pdo->prepare(
                'UPDATE bookings SET selected_dates = ? WHERE id = ? AND user_id = ? AND status = "pending"'
            );
            $update->execute([$selectedDateString, $bookingId, (int) $_SESSION['user_id']]);
        }
        $pdo->commit();
        apiResponse(200, [
            'message' => $booking['status'] === 'awaiting_payment'
                ? 'Booking dates updated. The payment total changed; ask the administrator to resend the payment instructions. The deadline was not changed.'
                : 'Booking dates updated.',
            'booking' => [
                'id' => (int) $bookingId,
                'selected_dates' => $dates,
                'status' => (string) $booking['status'],
                'payment_amount' => $booking['status'] === 'awaiting_payment' ? $paymentAmount : null,
            ],
        ]);
    }

    if ($action === 'logout') {
        // Clear server-side session data and expire its browser cookie.
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => 'Strict',
            ]);
        }
        session_destroy();
        apiResponse(200, ['message' => 'Logged out.']);
    }

    // Return an explicit error for unsupported POST actions.
    apiResponse(404, ['error' => 'Unknown action.']);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('McHouse API failed: ' . $error->getMessage());
    apiResponse(503, ['error' => 'The request could not be completed right now.']);
}
