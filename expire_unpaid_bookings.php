<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/db.php';
require __DIR__ . '/booking_payments.php';

try {
    $expiredCount = expireOverduePaymentBookings(database());
    echo $expiredCount . " unpaid reservation(s) expired.\n";
} catch (Throwable $error) {
    error_log('McHouse unpaid reservation expiry failed: ' . $error->getMessage());
    fwrite(STDERR, "Unpaid reservation expiry failed. Check the PHP error log.\n");
    exit(1);
}
