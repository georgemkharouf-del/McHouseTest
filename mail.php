<?php

declare(strict_types=1);

function sendAccountDecisionEmail(string $recipient, string $username, string $status): array
{
    if (!in_array($status, ['approved', 'denied'], true)) {
        return ['sent' => false, 'error' => 'Account decision is invalid.'];
    }

    $configPath = 'C:/xampp/private/mchouse_mail.php';
    $config = is_file($configPath) ? require $configPath : [];
    $from = $config['from'] ?? getenv('MCHOUSE_MAIL_FROM');

    if (!is_string($from) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return ['sent' => false, 'error' => 'Email sender is not configured.'];
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return ['sent' => false, 'error' => 'Account email address is invalid.'];
    }
    if (!function_exists('mail')) {
        return ['sent' => false, 'error' => 'PHP mail transport is unavailable.'];
    }

    $safeUsername = str_replace(["\r", "\n"], '', $username);
    if ($status === 'approved') {
        $subject = 'Your McHouse account has been approved';
        $message = "Hello {$safeUsername},\r\n\r\n"
            . "Your McHouse account has been approved. You can now sign in using your username and password.\r\n\r\n"
            . "Visit the McHouse website to log in.\r\n\r\n"
            . "Thank you,\r\nMcHouse";
    } else {
        $subject = 'Update on your McHouse account request';
        $message = "Hello {$safeUsername},\r\n\r\n"
            . "Unfortunately, your McHouse account request was not approved. You will not be able to sign in with this account.\r\n\r\n"
            . "If you believe this decision was made in error, please contact the McHouse administrator.\r\n\r\n"
            . "Thank you,\r\nMcHouse";
    }
    $headers = [
        'From' => $from,
        'Content-Type' => 'text/plain; charset=UTF-8',
        'X-Mailer' => 'PHP/' . PHP_VERSION,
    ];

    try {
        $sent = mail($recipient, $subject, $message, $headers);
    } catch (Throwable $error) {
        error_log('McHouse account decision email failed: ' . $error->getMessage());
        return ['sent' => false, 'error' => 'Email transport failed. Check the XAMPP mail configuration.'];
    }

    if (!$sent) {
        return ['sent' => false, 'error' => 'Email transport rejected the message. Check the XAMPP mail configuration.'];
    }

    return ['sent' => true, 'error' => null];
}

function passwordResetBaseUrlError(string $baseUrl): ?string
{
    if (!filter_var($baseUrl, FILTER_VALIDATE_URL)) {
        return 'Application base URL is not configured.';
    }

    $urlParts = parse_url($baseUrl);
    $scheme = is_array($urlParts) ? strtolower((string) ($urlParts['scheme'] ?? '')) : '';
    if (!is_array($urlParts) || !in_array($scheme, ['http', 'https'], true)
        || !isset($urlParts['host']) || isset($urlParts['user']) || isset($urlParts['pass'])
        || isset($urlParts['query']) || isset($urlParts['fragment'])) {
        return 'Application base URL is invalid.';
    }

    $host = strtolower(trim((string) $urlParts['host'], '[]'));
    $isLoopbackHost = $host === 'localhost' || $host === '::1';
    if (!$isLoopbackHost && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $isLoopbackHost = strncmp($host, '127.', 4) === 0;
    }

    if ($scheme !== 'https' && !$isLoopbackHost) {
        return 'Application base URL must use HTTPS except for local loopback addresses.';
    }

    return null;
}

function sendPasswordResetEmail(string $recipient, string $username, string $token): array
{
    $configPath = 'C:/xampp/private/mchouse_mail.php';
    $config = is_file($configPath) ? require $configPath : [];
    $from = $config['from'] ?? getenv('MCHOUSE_MAIL_FROM');
    $baseUrl = $config['base_url'] ?? getenv('MCHOUSE_BASE_URL');

    if (!is_string($from) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return ['sent' => false, 'error' => 'Email sender is not configured.'];
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return ['sent' => false, 'error' => 'Account email address is invalid.'];
    }
    if (!is_string($baseUrl)) {
        return ['sent' => false, 'error' => 'Application base URL is not configured.'];
    }
    $baseUrlError = passwordResetBaseUrlError($baseUrl);
    if ($baseUrlError !== null) {
        return ['sent' => false, 'error' => $baseUrlError];
    }
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return ['sent' => false, 'error' => 'Password reset token is invalid.'];
    }
    if (!function_exists('mail')) {
        return ['sent' => false, 'error' => 'PHP mail transport is unavailable.'];
    }

    $safeUsername = str_replace(["\r", "\n"], '', $username);
    $resetUrl = rtrim($baseUrl, '/') . '/reset_password.html?token=' . rawurlencode($token);
    $subject = 'Reset your McHouse password';
    $message = "Hello {$safeUsername},\r\n\r\n"
        . "We received a request to reset the password for your McHouse account. Use the link below within one hour to choose a new password:\r\n\r\n"
        . "{$resetUrl}\r\n\r\n"
        . "If you did not request this change, you can ignore this email. Your password will remain unchanged.\r\n\r\n"
        . "Thank you,\r\nMcHouse";
    $headers = [
        'From' => $from,
        'Content-Type' => 'text/plain; charset=UTF-8',
        'X-Mailer' => 'PHP/' . PHP_VERSION,
    ];

    try {
        $sent = mail($recipient, $subject, $message, $headers);
    } catch (Throwable $error) {
        error_log('McHouse password reset email failed: ' . $error->getMessage());
        return ['sent' => false, 'error' => 'Email transport failed. Check the XAMPP mail configuration.'];
    }

    if (!$sent) {
        return ['sent' => false, 'error' => 'Email transport rejected the message. Check the XAMPP mail configuration.'];
    }

    return ['sent' => true, 'error' => null];
}

function bookingWorkflowMailSettings(): array
{
    $configPath = 'C:/xampp/private/mchouse_mail.php';
    $config = is_file($configPath) ? require $configPath : [];
    $from = $config['from'] ?? getenv('MCHOUSE_MAIL_FROM');
    $baseUrl = $config['base_url'] ?? getenv('MCHOUSE_BASE_URL');

    if (!is_string($from) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'Email sender is not configured.'];
    }
    if (!is_string($baseUrl)) {
        return ['error' => 'Application base URL is not configured.'];
    }
    $baseUrlError = passwordResetBaseUrlError($baseUrl);
    if ($baseUrlError !== null) {
        return ['error' => $baseUrlError];
    }

    return ['from' => $from, 'bookings_url' => rtrim($baseUrl, '/') . '/my_bookings.html'];
}

function sendBookingWorkflowEmail(string $recipient, string $subject, string $message, string $context, string $from): array
{
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return ['sent' => false, 'error' => 'Reservation email address is invalid.'];
    }
    if (!function_exists('mail')) {
        return ['sent' => false, 'error' => 'PHP mail transport is unavailable.'];
    }

    $headers = [
        'From' => $from,
        'Content-Type' => 'text/plain; charset=UTF-8',
        'X-Mailer' => 'PHP/' . PHP_VERSION,
    ];

    try {
        $sent = mail($recipient, $subject, $message, $headers);
    } catch (Throwable $error) {
        error_log('McHouse ' . $context . ' email failed: ' . $error->getMessage());
        return ['sent' => false, 'error' => 'Email transport failed. Check the XAMPP mail configuration.'];
    }

    if (!$sent) {
        return ['sent' => false, 'error' => 'Email transport rejected the message. Check the XAMPP mail configuration.'];
    }

    return ['sent' => true, 'error' => null];
}

function formatBookingEmailDates(string $dates): string
{
    $formattedDates = [];
    foreach (array_filter(explode(',', $dates)) as $date) {
        $timestamp = strtotime($date);
        $formattedDates[] = $timestamp === false ? $date : date('F j, Y', $timestamp);
    }
    return implode(', ', $formattedDates);
}

function formatBookingEmailDateTime(string $dateTime): string
{
    $timestamp = strtotime($dateTime);
    return $timestamp === false ? $dateTime : date('F j, Y \a\t g:i A', $timestamp);
}

function sendBookingPaymentNoticeEmail(array $booking): array
{
    $settings = bookingWorkflowMailSettings();
    if (isset($settings['error'])) {
        return ['sent' => false, 'error' => $settings['error']];
    }
    if (empty($booking['payment_deadline_at']) || !isset($booking['payment_amount'])) {
        return ['sent' => false, 'error' => 'Reservation payment details are incomplete.'];
    }

    $name = str_replace(["\r", "\n"], '', (string) ($booking['name'] ?? 'Guest'));
    $dates = formatBookingEmailDates((string) ($booking['selected_dates'] ?? ''));
    $deadline = formatBookingEmailDateTime((string) $booking['payment_deadline_at']);
    $totalAmount = (float) $booking['payment_amount'];
    $amountPaid = (float) ($booking['amount_paid'] ?? 0);
    $balanceDue = max(0, $totalAmount - $amountPaid);
    $subject = 'Your McHouse reservation is held — payment due in 48 hours';
    $message = "Hello {$name},\r\n\r\n"
        . "Your reservation request has been approved. These dates are being held for you while payment is pending:\r\n"
        . "{$dates}\r\n\r\n"
        . 'Total amount: $' . number_format($totalAmount, 2) . "\r\n"
        . 'Already received: $' . number_format($amountPaid, 2) . "\r\n"
        . 'Remaining balance: $' . number_format($balanceDue, 2) . "\r\n"
        . "Payment deadline: {$deadline}\r\n\r\n"
        . "To view the Venmo and Zelle payment options, sign in and open My Bookings:\r\n"
        . $settings['bookings_url'] . "\r\n\r\n"
        . "If payment is not confirmed by the deadline, the reservation will expire and the dates will be released.\r\n\r\n"
        . "Thank you,\r\nMcHouse";

    return sendBookingWorkflowEmail(
        (string) ($booking['email'] ?? ''),
        $subject,
        $message,
        'reservation payment notice',
        $settings['from']
    );
}

function sendBookingPartialPaymentReceiptEmail(array $payment): array
{
    $settings = bookingWorkflowMailSettings();
    if (isset($settings['error'])) {
        return ['sent' => false, 'error' => $settings['error']];
    }
    if (!isset($payment['amount_received'], $payment['cumulative_paid'], $payment['balance_due'], $payment['payment_amount'])
        || empty($payment['deadline_after'])) {
        return ['sent' => false, 'error' => 'Partial payment receipt details are incomplete.'];
    }

    $name = str_replace(["\r", "\n"], '', (string) ($payment['name'] ?? 'Guest'));
    $dates = formatBookingEmailDates((string) ($payment['selected_dates'] ?? ''));
    $recordedAt = formatBookingEmailDateTime((string) ($payment['recorded_at'] ?? ''));
    $deadline = formatBookingEmailDateTime((string) $payment['deadline_after']);
    $subject = 'Partial payment received — McHouse reservation balance due';
    $reservationStatus = (string) ($payment['booking_status'] ?? 'awaiting_payment');
    $nextStep = $reservationStatus === 'awaiting_payment'
        ? "The reservation remains unconfirmed until the full balance is received. If the balance is not paid by the deadline, the reservation will expire and its dates will be released. Contact the administrator with questions about payments or refunds."
        : "The reservation is currently {$reservationStatus}. Contact the administrator about the remaining balance and any payment or refund questions.";
    $message = "Hello {$name},\r\n\r\n"
        . "We recorded a payment toward your McHouse reservation.\r\n\r\n"
        . "Dates: {$dates}\r\n"
        . 'Payment received: $' . number_format((float) $payment['amount_received'], 2) . "\r\n"
        . 'Total received: $' . number_format((float) $payment['cumulative_paid'], 2) . "\r\n"
        . 'Total reservation amount: $' . number_format((float) $payment['payment_amount'], 2) . "\r\n"
        . 'Remaining balance: $' . number_format((float) $payment['balance_due'], 2) . "\r\n"
        . "Payment recorded: {$recordedAt}\r\n"
        . "New payment deadline: {$deadline}\r\n\r\n"
        . $nextStep . "\r\n\r\n"
        . "Thank you,\r\nMcHouse";

    return sendBookingWorkflowEmail(
        (string) ($payment['email'] ?? ''),
        $subject,
        $message,
        'partial reservation payment receipt',
        $settings['from']
    );
}

function sendBookingReceiptEmail(array $booking): array
{
    $settings = bookingWorkflowMailSettings();
    if (isset($settings['error'])) {
        return ['sent' => false, 'error' => $settings['error']];
    }
    if (empty($booking['payment_confirmed_at']) || !isset($booking['payment_amount'])) {
        return ['sent' => false, 'error' => 'Reservation receipt details are incomplete.'];
    }

    $name = str_replace(["\r", "\n"], '', (string) ($booking['name'] ?? 'Guest'));
    $dates = formatBookingEmailDates((string) ($booking['selected_dates'] ?? ''));
    $confirmedAt = formatBookingEmailDateTime((string) $booking['payment_confirmed_at']);
    $amount = number_format((float) $booking['payment_amount'], 2);
    $subject = 'Payment received — your McHouse reservation is confirmed';
    $message = "Hello {$name},\r\n\r\n"
        . "Your payment has been confirmed and your McHouse reservation is approved.\r\n\r\n"
        . "Dates: {$dates}\r\n"
        . "Amount received: \${$amount}\r\n"
        . "Payment confirmed: {$confirmedAt}\r\n\r\n"
        . "View your reservation in My Bookings:\r\n"
        . $settings['bookings_url'] . "\r\n\r\n"
        . "Thank you,\r\nMcHouse";

    return sendBookingWorkflowEmail(
        (string) ($booking['email'] ?? ''),
        $subject,
        $message,
        'reservation payment receipt',
        $settings['from']
    );
}
