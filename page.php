<?php

declare(strict_types=1);

require __DIR__ . '/admin_auth.php';
require __DIR__ . '/db.php';
require __DIR__ . '/customer_auth.php';
startAdminSession();

$page = (string) ($_GET['path'] ?? '');
$allowedPages = [
    'activities.html',
    'booking_confirmation.html',
    'book_rental.html',
    'calendar.html',
    'confirm_booking.html',
    'home.html',
    'logout.html',
    'my_bookings.html',
    'process_account.html',
];

if (!in_array($page, $allowedPages, true)) {
    http_response_code(404);
    exit('Page not found.');
}

if (isset($_SESSION['user_id']) && ($_SESSION['admin_authenticated'] ?? false) !== true) {
    try {
        if (!isApprovedCustomerSession()) {
            header('Location: login.html', true, 303);
            exit;
        }
    } catch (Throwable $error) {
        error_log('McHouse customer page authorization failed: ' . $error->getMessage());
        http_response_code(503);
        exit('Account access is temporarily unavailable.');
    }
}

$authenticated = ($_SESSION['user_id'] ?? null) !== null
    || ($_SESSION['admin_authenticated'] ?? false) === true;
$registrationStatusAccess = $page === 'process_account.html'
    && ($_GET['created'] ?? null) === '1'
    && ($_SESSION['account_status_access'] ?? false) === true;

if (!$authenticated && !$registrationStatusAccess) {
    header('Location: login.html', true, 303);
    exit;
}

if ($registrationStatusAccess && !$authenticated) {
    unset($_SESSION['account_status_access']);
}

header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . DIRECTORY_SEPARATOR . $page);
