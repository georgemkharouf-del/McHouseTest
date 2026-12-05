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
    <title>Administrator Dashboard | McHouse</title>
    <link rel="stylesheet" href="Styles/stylesadmin.css?v=reservation-admin-management-3">
</head>
<body>
    <header class="admin-header">
        <a class="admin-brand" href="admin_dashboard.php">McHouse <span>ADMIN</span></a>
        <form method="post" action="admin_logout.php">
            <input type="hidden" name="csrf_token" value="<?= escapeAdminHtml($csrfToken) ?>">
            <button class="admin-logout" type="submit">Log out</button>
        </form>
    </header>
    <main class="admin-main" id="admin-dashboard">
        <section class="dashboard-heading">
            <div>
                <p class="eyebrow">ADMINISTRATION</p>
                <h1>Dashboard</h1>
            </div>
            <p class="local-status">Updates automatically every 10 seconds</p>
        </section>

        <section class="summary-grid" aria-label="Overview">
            <article class="summary-item">
                <span class="summary-label">Reservations</span>
                <strong id="dashboard-booking-count">—</strong>
                <a href="#reservations">Reservation overview</a>
            </article>
            <article class="summary-item">
                <span class="summary-label">Registered accounts</span>
                <strong id="dashboard-user-count">—</strong>
                <a href="#account-management">Account management</a>
            </article>
            <article class="summary-item summary-status">
                <span class="summary-label">Account approvals</span>
                <strong id="dashboard-pending-count">—</strong>
                <span>Waiting for review</span>
            </article>
        </section>

        <section class="dashboard-section" id="reservations">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">BOOKING ACTIVITY</p>
                    <h2>Reservations</h2>
                </div>
                <a class="calendar-view-button" href="admin_calendar.php">
                    <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8">
                        <rect x="3" y="5" width="18" height="16" rx="2"></rect>
                        <path d="M16 3v4M8 3v4M3 10h18M8 14h2M14 14h2M8 17h2"></path>
                    </svg>
                    <span>Calendar View</span>
                </a>
            </div>
            <p id="dashboard-error" class="dashboard-error" role="alert" hidden></p>
            <div class="table-wrap">
                <table>
                    <thead><tr><th scope="col">Guest</th><th scope="col">Email</th><th scope="col">Dates</th><th scope="col">Guests</th><th scope="col">Rate</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                    <tbody id="reservation-rows"><tr><td colspan="7" class="table-empty">Loading reservations...</td></tr></tbody>
                </table>
            </div>
            <section class="cancelled-reservations" aria-labelledby="cancelled-reservations-heading">
                <h3 id="cancelled-reservations-heading">Cancelations</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th scope="col">Guest</th><th scope="col">Email</th><th scope="col">Dates</th><th scope="col">Guests</th><th scope="col">Rate</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                        <tbody id="cancelled-reservation-rows"><tr><td colspan="7" class="table-empty">Loading cancelations...</td></tr></tbody>
                    </table>
                </div>
            </section>
            <section class="cancellation-requests" aria-labelledby="cancellation-requests-heading">
                <h3 id="cancellation-requests-heading">Cancellation requests</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th scope="col">Guest</th><th scope="col">Email</th><th scope="col">Booking dates</th><th scope="col">Booking status</th><th scope="col">Paid</th><th scope="col">Requested</th><th scope="col">Actions</th></tr></thead>
                        <tbody id="cancellation-request-rows"><tr><td colspan="7" class="table-empty">Loading cancellation requests...</td></tr></tbody>
                    </table>
                </div>
            </section>
        </section>

        <dialog class="admin-confirm-dialog reservation-management-dialog" id="reservation-details-dialog" aria-labelledby="reservation-details-title">
            <div class="reservation-details-content">
                <h2 id="reservation-details-title">Reservation details</h2>
                <section id="reservation-details-view">
                    <dl class="reservation-details-list">
                        <dt>Guest</dt><dd id="reservation-details-guest"></dd>
                        <dt>Email</dt><dd id="reservation-details-email"></dd>
                        <dt>Phone</dt><dd id="reservation-details-phone"></dd>
                        <dt>Guests</dt><dd id="reservation-details-guests"></dd>
                        <dt>Status</dt><dd id="reservation-details-status"></dd>
                        <dt>Dates</dt><dd id="reservation-details-dates"></dd>
                        <dt>Rate</dt><dd id="reservation-details-rate"></dd>
                        <dt>Total</dt><dd id="reservation-details-total"></dd>
                        <dt>Paid to date</dt><dd id="reservation-details-paid"></dd>
                        <dt>Balance due</dt><dd id="reservation-details-balance"></dd>
                        <dt>Payment history</dt><dd><ul id="reservation-payment-history"></ul></dd>
                        <dt>Payment deadline</dt><dd id="reservation-details-deadline"></dd>
                        <dt>Requested</dt><dd id="reservation-details-requested"></dd>
                    </dl>
                    <p id="reservation-details-message" class="dashboard-notice" role="status" hidden></p>
                    <div class="admin-confirm-dialog-actions reservation-management-actions">
                        <button class="table-action" id="change-reservation-dates" type="button">Change dates</button>
                        <button class="table-action" id="change-reservation-rate" type="button">Change rate</button>
                        <button class="table-action" id="email-reservation-customer" type="button">Send email</button>
                        <button class="table-action table-action-danger" id="cancel-reservation" type="button">Cancel reservation</button>
                        <button class="table-action" id="close-reservation-details" type="button">Close</button>
                    </div>
                </section>
                <form id="reservation-date-form" class="reservation-edit-form" hidden>
                    <label for="reservation-date-list">Reserved dates</label>
                    <textarea id="reservation-date-list" rows="5" required aria-describedby="reservation-date-help"></textarea>
                    <p class="content-management-help" id="reservation-date-help">Enter 1-14 available dates as YYYY-MM-DD values, separated by commas or new lines.</p>
                    <p id="reservation-date-status" class="dashboard-notice" role="status" hidden></p>
                    <div class="admin-confirm-dialog-actions">
                        <button class="table-action table-action-approve" type="submit">Save dates</button>
                        <button class="table-action" type="button" data-close-editor>Back</button>
                    </div>
                </form>
                <form id="reservation-rate-form" class="reservation-edit-form" hidden>
                    <label for="reservation-rate-select">Rate per date</label>
                    <select id="reservation-rate-select" required></select>
                    <p id="reservation-rate-status" class="dashboard-notice" role="status" hidden></p>
                    <div class="admin-confirm-dialog-actions">
                        <button class="table-action table-action-approve" type="submit">Save rate</button>
                        <button class="table-action" type="button" data-close-editor>Back</button>
                    </div>
                </form>
                <form id="reservation-payment-form" class="reservation-edit-form" hidden>
                    <h3>Record payment received</h3>
                    <p id="reservation-payment-summary"></p>
                    <label for="reservation-payment-amount">Exact amount received</label>
                    <input id="reservation-payment-amount" type="number" min="0.01" step="0.01" required>
                    <p class="content-management-help">Enter the amount received in dollars. Partial payments reset the remaining payment deadline to 48 hours.</p>
                    <p id="reservation-payment-status" class="dashboard-notice" role="status" hidden></p>
                    <div class="admin-confirm-dialog-actions">
                        <button class="table-action table-action-approve" type="submit">Save payment</button>
                        <button class="table-action" type="button" data-close-editor>Back</button>
                    </div>
                </form>
                <form id="reservation-email-form" class="reservation-edit-form" hidden>
                    <p>To: <span id="reservation-email-recipient"></span></p>
                    <label for="reservation-email-subject">Subject</label>
                    <input id="reservation-email-subject" type="text" maxlength="150" required>
                    <label for="reservation-email-message">Message</label>
                    <textarea id="reservation-email-message" rows="8" maxlength="5000" required></textarea>
                    <p id="reservation-email-status" class="dashboard-notice" role="status" hidden></p>
                    <div class="admin-confirm-dialog-actions">
                        <button class="table-action table-action-approve" type="submit">Send email</button>
                        <button class="table-action" type="button" data-close-editor>Back</button>
                    </div>
                </form>
            </div>
        </dialog>

        <p id="account-action-message" class="dashboard-notice" role="status" hidden></p>
        <div class="account-columns" id="account-management">
            <section class="dashboard-section" id="account-requests">
                <div class="section-heading">
                    <div>
                        <p class="eyebrow">USER ACCESS</p>
                        <h2>Account requests</h2>
                    </div>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th scope="col">Username</th><th scope="col">Email</th><th scope="col">Requested</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                        <tbody id="account-request-rows"><tr><td colspan="5" class="table-empty">Loading account requests...</td></tr></tbody>
                    </table>
                </div>
            </section>
            <section class="dashboard-section" id="approved-accounts">
                <div class="section-heading">
                    <div>
                        <p class="eyebrow">ACTIVE ACCESS</p>
                        <h2>Approved accounts</h2>
                    </div>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th scope="col">Username</th><th scope="col">Email</th><th scope="col">Approved</th><th scope="col">Action</th></tr></thead>
                        <tbody id="approved-account-rows"><tr><td colspan="4" class="table-empty">Loading approved accounts...</td></tr></tbody>
                    </table>
                </div>
            </section>
        </div>

        <section class="dashboard-section reservation-rate-settings" id="booking-rate-settings" aria-labelledby="booking-rate-heading">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">BOOKING SETTINGS</p>
                    <h2 id="booking-rate-heading">Nightly rate options</h2>
                </div>
            </div>
            <p>Rates must stay between $75 and $150 per date. Saving these options does not change existing reservations.</p>
            <form id="booking-rate-form">
                <div id="booking-rate-options" class="booking-rate-options">
                    <p>Loading rate options...</p>
                </div>
                <button class="table-action table-action-approve" id="save-booking-rates" type="submit" disabled>Save rate options</button>
                <p id="booking-rate-message" class="dashboard-notice" role="status" hidden></p>
            </form>
        </section>

        <section class="dashboard-section" id="content-management">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">SITE CONTENT</p>
                    <h2>Content Management</h2>
                </div>
            </div>
            <h3>Carousel photos</h3>
            <p class="content-management-help">Choose which page's carousel to edit. Photo selections are saved separately for the home page and welcome page.</p>
            <div class="carousel-target-control">
                <label for="carousel-target">Carousel to edit</label>
                <select id="carousel-target">
                    <option value="home">Home page</option>
                    <option value="welcome">Welcome page</option>
                </select>
            </div>
            <p id="carousel-selection-heading" class="content-management-help">Photos selected for the home page carousel</p>
            <p class="content-management-help">Checked photos appear in the carousel. Select at least one, then save your changes.</p>
            <form id="homepage-photo-upload-form" class="home-photo-upload-form">
                <label for="homepage-photo-upload">Add a photo to the shared library</label>
                <input id="homepage-photo-upload" name="photo" type="file" accept="image/jpeg,image/png,image/gif,image/webp" required>
                <p class="content-management-help">JPG, PNG, GIF, or WebP; up to 10 MB.</p>
                <button class="table-action table-action-approve" id="upload-homepage-photo" type="submit" disabled>Upload photo</button>
            </form>
            <form id="homepage-photo-form">
                <div class="home-photo-limit">
                    <label for="homepage-photo-limit">Maximum photos shown in this carousel: <output id="homepage-photo-limit-value" for="homepage-photo-limit">3</output></label>
                    <input id="homepage-photo-limit" type="range" min="1" max="3" value="3" step="1" disabled>
                    <p class="content-management-help">The carousel shows up to this many of the selected photos.</p>
                </div>
                <div id="homepage-photo-options" class="home-photo-grid">
                    <p>Loading photos...</p>
                </div>
                <button class="table-action table-action-approve" id="save-homepage-photos" type="submit" disabled>Save carousel photos</button>
                <p id="homepage-photo-message" class="dashboard-notice" role="status" hidden></p>
            </form>
            <div class="section-heading content-links-heading">
                <h3>View webpages</h3>
            </div>
            <nav class="page-links" aria-label="Website pages">
                <a href="admin_preview.php?page=home.html">Home page <span aria-hidden="true">&#8594;</span></a>
                <a href="admin_preview.php?page=calendar.html">Availability calendar <span aria-hidden="true">&#8594;</span></a>
                <a href="admin_preview.php?page=activities.html">Activities page <span aria-hidden="true">&#8594;</span></a>
                <a href="admin_preview.php?page=welcome.html">Welcome page <span aria-hidden="true">&#8594;</span></a>
            </nav>
        </section>

        <section class="dashboard-section" id="server-diagnostics">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">SERVER HEALTH</p>
                    <h2>Server diagnostics</h2>
                </div>
                <button id="refresh-diagnostics" class="table-action" type="button">Refresh</button>
            </div>
            <dl class="diagnostics-grid" id="diagnostics-grid">
                <div><dt>Server</dt><dd>Loading...</dd></div>
                <div><dt>PHP</dt><dd>Loading...</dd></div>
                <div><dt>Database</dt><dd>Loading...</dd></div>
                <div><dt>Error display</dt><dd>Loading...</dd></div>
            </dl>
            <label class="diagnostics-toggle" for="show-php-errors">
                <input id="show-php-errors" type="checkbox">
                Show recent PHP errors
            </label>
            <pre id="php-error-log" class="diagnostics-log" role="log" aria-live="polite" hidden>Recent PHP errors are hidden.</pre>
        </section>
    </main>
    <script>
        (async function () {
            const grid = document.getElementById('diagnostics-grid');
            const errorLog = document.getElementById('php-error-log');
            const showErrors = document.getElementById('show-php-errors');
            if (!grid || !errorLog) return;

            async function loadServerDiagnostics() {
                try {
                    const query = showErrors && showErrors.checked ? '&show_errors=1' : '';
                    const response = await fetch('admin_api.php?action=diagnostics' + query, {
                        credentials: 'same-origin',
                        cache: 'no-store'
                    });
                    const result = await response.json();
                    if (!response.ok) throw new Error(result.error || 'Server diagnostics could not be loaded.');
                    const diagnostics = result.diagnostics || {};
                    const entries = [
                        ['Server', diagnostics.server || 'Unavailable'],
                        ['PHP', `${diagnostics.php || 'Unavailable'} (${diagnostics.php_sapi || 'unknown SAPI'})`],
                        ['Database', diagnostics.database || 'Unavailable'],
                        ['Error display', diagnostics.display_errors ? 'On (public)' : 'Off (logged only)'],
                        ['Error logging', diagnostics.log_errors ? 'On' : 'Off'],
                        ['Operating system', diagnostics.os || 'Unavailable']
                    ];
                    grid.replaceChildren();
                    entries.forEach(function (entry) {
                        const item = document.createElement('div');
                        const term = document.createElement('dt');
                        const description = document.createElement('dd');
                        term.textContent = entry[0];
                        description.textContent = entry[1];
                        item.append(term, description);
                        grid.appendChild(item);
                    });
                    if (showErrors && showErrors.checked) {
                        const lines = Array.isArray(result.php_errors) ? result.php_errors : [];
                        errorLog.textContent = lines.length ? lines.join('\n') : 'No recent PHP errors were found.';
                    }
                } catch (error) {
                    grid.replaceChildren();
                    if (showErrors && showErrors.checked) {
                        errorLog.textContent = error.message || 'Server diagnostics could not be loaded.';
                    }
                }
            }

            const refreshButton = document.getElementById('refresh-diagnostics');
            if (refreshButton) refreshButton.addEventListener('click', loadServerDiagnostics);
            if (showErrors) {
                showErrors.addEventListener('change', function () {
                    errorLog.hidden = !showErrors.checked;
                    if (showErrors.checked) {
                        errorLog.textContent = 'Loading PHP error log...';
                    } else {
                        errorLog.textContent = 'Recent PHP errors are hidden.';
                    }
                    loadServerDiagnostics();
                });
            }
            await loadServerDiagnostics();
            window.setInterval(loadServerDiagnostics, 30000);
        })();
    </script>
    <script src="Scripts/app.js?v=customer-booking-edits-2"></script>
</body>
</html>
