<?php

declare(strict_types=1);

require __DIR__ . '/admin_auth.php';
requireAdmin();
$csrfToken = adminCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Availability | McHouse</title>
    <link rel="stylesheet" href="Styles/stylesadmin.css?v=admin-calendar-reservation-details-1">
</head>
<body class="admin-calendar-page">
    <header class="admin-header">
        <a class="admin-brand" href="admin_dashboard.php">McHouse <span>ADMIN</span></a>
        <form method="post" action="admin_logout.php">
            <input type="hidden" name="csrf_token" value="<?= escapeAdminHtml($csrfToken) ?>">
            <button class="admin-logout" type="submit">Log out</button>
        </form>
    </header>
    <main class="admin-main" id="admin-calendar">
        <section class="dashboard-heading">
            <div>
                <p class="eyebrow">BOOKING ACTIVITY</p>
                <h1>Manage availability</h1>
            </div>
            <a class="text-link" href="admin_dashboard.php">Back to dashboard</a>
        </section>

        <section class="dashboard-section">
            <p class="calendar-instructions">Select available dates to block them together or blocked dates to make them available together. Click a reserved date to view its reservation and choose whether to release that date.</p>
            <div class="calendar-legend" aria-label="Calendar status">
                <span class="calendar-key calendar-key-available"><i class="calendar-swatch calendar-swatch-available" aria-hidden="true"></i>Available</span>
                <span class="calendar-key calendar-key-selected"><i class="calendar-swatch calendar-swatch-selected" aria-hidden="true"></i>Selected for availability change</span>
                <span class="calendar-key calendar-key-blocked"><i class="calendar-swatch calendar-swatch-blocked" aria-hidden="true"></i>Blocked</span>
                <span class="calendar-key calendar-key-booked"><i class="calendar-swatch calendar-swatch-booked" aria-hidden="true"></i>Reserved</span>
            </div>
            <p id="calendar-message" class="calendar-message" role="status" aria-live="polite">Loading calendar...</p>
            <div class="calendar-selection-actions" id="calendar-selection-actions" hidden>
                <span id="selected-block-count" aria-live="polite"></span>
                <div>
                    <button class="table-action table-action-approve" id="block-selected-dates" type="button">Block selected dates</button>
                    <button class="table-action table-action-approve" id="unblock-selected-dates" type="button" hidden>Make selected dates available</button>
                    <button class="table-action" id="clear-selected-dates" type="button">Clear selection</button>
                </div>
            </div>
            <div class="availability-calendar-wrap">
                <div class="availability-calendar-header">
                    <button class="table-action" id="previous-month" type="button" aria-label="Previous month">← Prev</button>
                    <h2 id="month-title" aria-live="polite"></h2>
                    <button class="table-action" id="next-month" type="button" aria-label="Next month">Next →</button>
                </div>
                <table class="availability-calendar">
                    <thead><tr>
                        <th scope="col">Sun</th><th scope="col">Mon</th><th scope="col">Tue</th><th scope="col">Wed</th><th scope="col">Thu</th><th scope="col">Fri</th><th scope="col">Sat</th>
                    </tr></thead>
                    <tbody id="calendar-days"></tbody>
                </table>
            </div>
        </section>
    </main>
    <dialog class="admin-confirm-dialog" id="block-confirmation-dialog" aria-labelledby="block-confirmation-title" aria-describedby="block-confirmation-message">
        <form method="dialog">
            <h2 id="block-confirmation-title">Administrator Confirmation</h2>
            <p id="block-confirmation-message"></p>
            <p id="block-confirmation-dates" class="admin-confirm-dialog-dates"></p>
            <div class="admin-confirm-dialog-actions">
                <button class="table-action" type="submit" value="cancel">Cancel</button>
                <button class="table-action table-action-approve" id="confirm-calendar-change" type="submit" value="confirm">Confirm block</button>
            </div>
        </form>
    </dialog>
    <dialog class="admin-confirm-dialog reservation-details-dialog" id="reservation-details-dialog" aria-labelledby="reservation-details-title">
        <div class="reservation-details-content">
            <h2 id="reservation-details-title">Reservation details</h2>
            <dl class="reservation-details-list">
                <dt>Guest</dt><dd id="reservation-details-guest"></dd>
                <dt>Email</dt><dd id="reservation-details-email"></dd>
                <dt>Phone</dt><dd id="reservation-details-phone"></dd>
                <dt>Guests</dt><dd id="reservation-details-guests"></dd>
                <dt>Status</dt><dd id="reservation-details-status"></dd>
                <dt>Dates</dt><dd id="reservation-details-dates"></dd>
                <dt>Requested</dt><dd id="reservation-details-requested"></dd>
            </dl>
            <div class="admin-confirm-dialog-actions">
                <button class="table-action table-action-danger" id="release-reservation-date" type="button">Release this date</button>
                <button class="table-action" id="close-reservation-details" type="button">Close</button>
            </div>
        </div>
    </dialog>
    <script src="Scripts/holidays.js?v=us-federal-holidays-1"></script>
    <script src="Scripts/admin_calendar.js?v=10"></script>
</body>
</html>
