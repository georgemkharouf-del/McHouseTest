# McHouse Website Function Report

**Test date:** December 4, 2026

## Summary

The public pages, carousel controls, and security-related API validation mostly work. Both customer and administrator calendars display U.S. federal holidays and observed dates as informational labels. Reserved dates in the administrator calendar now open a reservation-details dialog. The administrator can configure the home-page and welcome-page carousels independently. Password-reset email delivery was confirmed, and the user reports that the reset flow was tested successfully. Reset links now require HTTPS for non-local hosts. Disposable account creation succeeded and its test record was removed. The Home carousel save/restore action also passed; other administrator mutations remain untested. The rate and cancellation-retention schema are now present, and a read-only browser check confirmed the administrator dashboard data loads with active and cancelled reservations separated. Two reservation-payment integrity issues found in a subsequent read-only security review have been fixed in code. Account creation now collects a required full name, and the database migration is applied; existing accounts still need their actual names entered. No reservation mutation or payment email was performed while verifying these fixes.

## Working

- **Welcome page:** Loads at `/McHouse/welcome.html`.
- **Login page:** Loads at `/McHouse/login.html`.
- **Create-account page:** Loads at `/McHouse/create_account.html`.
- **Approved administrator login:** The live administrator session loaded the dashboard successfully.
- **Administrator dashboard (previous verification):** Loaded overview counts and reservation/account tables after the payment migration. The current rate-management recheck is blocked by the missing rate migration; see the follow-up below.
- **Administrator navigation:** The dashboard, Calendar View, and webpage preview links are reachable.
- **Administrator calendar:** Displays December 2026 and loads every date in an available state.
- **Administrator reservation details:** Clicking a reserved date opens a dialog headed with the clicked reservation date, plus guest/contact details, guest count, status, all booked dates, and request time.
- **Reservation dialog safety:** The dialog fits a 375px viewport. Opening it makes no mutation request; its separate "Release this date" action still asks for confirmation, and cancelling leaves the reservation unchanged.
- **Administrator holiday labels:** July 2026 displays "Independence Day (Observed)" on July 3 and "Independence Day" on July 4 inside their date cells.
- **Customer holiday labels:** July 2026 displays the same July 3 and July 4 labels; accessible date names include the holiday text.
- **Observed New Year's boundary:** December 2021 displays "New Year's Day (Observed)" on December 31, for New Year's Day 2022.
- **Holiday behavior and responsive layout:** A holiday date remained available, could be selected and deselected, and did not change the selected-date count afterward. At a 375px viewport, the calendar had no horizontal overflow; the label fit inside its date cell at 7.68px.
- **Holiday code validation:** Customer and administrator calendar scripts rendered the labels in-browser, and `admin_calendar.php` passed PHP lint.
- **Administrator month controls:** The Next Month control successfully changed the calendar from December 2026 to January 2027.
- **Admin server diagnostics:** Refresh returned Apache, PHP 8.2.12, MariaDB 10.4.32, logged-only error reporting, and Windows.
- **Admin PHP error log:** The "Show recent PHP errors" control works and displays historical PHP diagnostics.
- **Admin homepage preview:** Loads and displays the photo carousel from the configured photo set.
- **Admin welcome preview:** Loads and displays the welcome-page photo carousel.
- **Home carousel save/restore:** A temporary photo-selection change saved successfully, was restored, and remained at its original state after reloading the dashboard.
- **Welcome carousel image files:** All three updated image URLs return HTTP 200.
- **Independent carousel settings:** The admin selector switches between different saved photo selections for the home page and welcome page without changing either selection.
- **Carousel photo APIs:** Both `home` and `welcome` return HTTP 200 and their own configured photo lists.
- **Public homepage carousel:** Loads all 13 configured carousel images successfully in the browser.
- **Public welcome carousel:** Loads all 3 configured carousel images successfully in the browser; the Next photo control advances the caption and current-photo count.
- **Admin activities preview:** Loads with the activity categories and expandable entries.
- **Admin calendar preview:** Loads December 2026, the availability legend, date controls, and the booking form state.
- **Admin calendar preview month navigation:** Fixed and re-tested. December 2026 can move to January 2027 while preserving `page=calendar.html`; the preview no longer becomes a "Page not found" response.
- **Protected homepage route:** Redirects unauthenticated visitors to the login page with HTTP 303.
- **Protected availability API:** Rejects unauthenticated access with HTTP 401.
- **CSRF token API:** Returns a valid session-bound token with HTTP 200.
- **Create-account mismatch validation:** The browser displays "Passwords do not match. Please check both fields." when the password confirmation differs.
- **Create-account server validation:** Invalid account data returns HTTP 422 with a clear validation message.
- **Account creation:** A disposable test account was accepted and shown the pending-approval confirmation; the test record was deleted afterward.
- **Invalid login:** The browser displays "Invalid username or password." after an invalid API response.
- **Invalid login server validation:** The API returns HTTP 401 for missing credentials.
- **Customer login:** The approved test account logged in and reached the home page.
- **Customer calendar:** Availability loaded for the customer; available dates could be selected and deselected.
- **Test booking submission:** The customer submitted the December 6–10 test reservation; it appeared as pending approval in My Bookings.
- **My Bookings and cancellation:** The reservation appeared with the expected dates and $500 total, cancellation succeeded, and the calendar showed those dates available again.
- **Customer logout and route protection:** Logout returned to the welcome page; a later My Bookings visit redirected to Login.
- **Stylesheets and JavaScript:** Public stylesheet and script URLs return HTTP 200.
- **Homepage photo API:** Returns HTTP 200.
- **Forgot-password page:** Loads from the login link.
- **Reset-password page:** Loads without a token and disables submission; an invalid token is rejected with HTTP 422.
- **Reset form validation:** Mismatched password fields are caught before submission.
- **Post-reset login notice:** The login page displays the password-changed confirmation message.
- **Forgot-password username form:** The page now accepts a username; a synthetic unknown username displayed the same generic response used for valid requests.
- **Reset-link URL security:** Public reset-link base URLs require HTTPS; HTTP remains allowed for loopback development URLs.
- **Existing-account login form:** Password input has no new minimum-length constraint; the login API still verifies existing password hashes without applying the new creation policy.

## Not Working

No carousel issues were observed during this test. No new issues were observed during the username-form smoke test.

## Password Policy (December 4, 2026)

- New account registration and reset-link password changes now require at least 12 characters with an uppercase letter, a lowercase letter, a number, and a non-whitespace symbol. Both browser forms display the rule, and the API enforces it independently.
- PHP validation rejected short passwords, passwords missing a symbol, and passwords using whitespace as their only non-alphanumeric character; a compliant test password passed.
- Browser fixture checks confirmed a weak password is rejected before any API request on both forms. A compliant registration reached only a mocked API response, and the reset flow's successful response was also mocked. No account was created and no password was changed.
- Existing account login behavior is unchanged; accounts with older passwords are not forced to change them. A password set through the reset flow must meet the new rule.
- PHP lint passed for `api.php` and `auth_security.php`.

## Reservation Payment Workflow (December 4, 2026)

**Implementation checks:** PHP lint passed for the changed PHP endpoints and helpers. Browser testing used isolated fixture responses only; it did not create or change reservations, send email, or invoke administrator actions.

- Customer My Bookings displays the awaiting-payment amount and deadline, opens Venmo/Zelle payment options, and shows a clear fallback when the official QR images are not configured.
- The customer view shows confirmed/expired states, does not offer cancellation for confirmed/paid reservations, and does not claim a receipt was sent when no receipt-sent timestamp is present.
- The administrator dashboard displays the awaiting-payment deadline, payment/receipt retry controls, and email delivery errors for fixture data. The payment-confirmation control was displayed but not clicked.
- The browser's live My Bookings request returned 403 because the available session was an administrator session, not a customer session. No customer account was used for this test.
- **Before migration:** Live integration was blocked because the application database account lacks `ALTER` privilege; the customer availability and My Bookings endpoints and admin data API returned 503 while the payment schema was absent.
- A login failure was traced to the customer POST API running payment-expiry SQL before every action. Expiry now runs only for reservation submissions, so login, registration, and password reset do not require the payment migration. The customer's credentials were not resubmitted during this fix.
- **Before migration, customer session recheck:** The authenticated session showed customer navigation, but My Bookings and availability returned HTTP 503 because the payment columns were absent. The calendar correctly marked dates unknown, disabled selection and booking, and retried automatically.
- With a mocked availability response, the calendar displayed unavailable dates correctly and allowed selecting/deselecting an available date. No POST request was made and no reservation was submitted. After removing the mock, the page again showed all dates as unknown and the booking button disabled.
- **Before migration, read-only recheck:** The My Bookings page returned HTTP 200 but displayed the customer-only access message for an administrator session. The admin dashboard page returned HTTP 200, but its data API returned 503.
- **Pre-migration database/API recheck (December 4, 2026):** Read-only schema inspection found no payment columns on `bookings`; the application account lacked `ALTER`. The live customer calendar returned HTTP 503 and showed unknown, unselectable dates; My Bookings showed its temporary-unavailability state. The administrator session had expired, so its API could not be rechecked then.
- **Post-migration verification (December 4, 2026):** The user applied `database/migrations/add_booking_payments.sql` with an authorized account. Read-only inspection through the application connection found all seven expected payment columns and `idx_bookings_payment_deadline`; no overdue unpaid bookings were present. The live availability API returned HTTP 200 with one booked date and no blocked dates. The calendar rendered 31 available/selectable dates; selecting and deselecting one date enabled then disabled the booking button. No POST request was made and no reservation was submitted. The customer My Bookings API returned HTTP 200, and the page rendered one existing booking card without a load error; only the record count and UI status were inspected. After the administrator signed in, the dashboard data API and calendar data API both returned HTTP 200. The dashboard rendered its overview and reservation rows. No administrator action was invoked.
- On the admin API failure, the dashboard now displays unavailable counts and table messages instead of misleading zeros/loading placeholders, and disables reservation actions and photo save/upload controls. A fixture-only recovery check confirmed that successful data loading restores the payment status and retry/confirmation controls. No controls were clicked.
- No payment email or receipt email was sent or verified. The private mail configuration and external delivery were not changed during this test.
- Official payment QR files are not present. Add the provided images at `Images/payments/venmo-qr.png` and `Images/payments/zelle-qr.png` before asking customers to pay through this page.
- `expire_unpaid_bookings.php` is present, but no Windows Scheduled Task has been configured. For reliable expiry near the 48-hour deadline, schedule `C:\xampp\php\php.exe C:\xampp\htdocs\McHouse\expire_unpaid_bookings.php` to run periodically (for example, every five minutes).
- The application database account still lacks `ALTER`; the user applied the payment migration with an authorized account. Do not put database credentials in the application or report.

## Administrator Rate and Reservation Management (December 4, 2026)

- Added four editable per-date rate options, initially Off-season ($75), Standard ($100, default), Peak ($125), and Holiday ($150). New bookings snapshot the selected default rate so later rate edits do not change existing reservations.
- The administrator reservation table now shows each booking's per-date rate and total and provides a details dialog with actions to cancel, change dates, change rate, or compose an email to the reservation's stored email address.
- Date and rate edits are restricted to pending or awaiting-payment reservations. Date updates validate the 1–14 date limit, check blocked/other-reservation dates under the calendar lock, and retain the existing payment deadline. Rate/date changes recalculate an awaiting-payment total.
- Cancellation supports pending as well as approved, awaiting-payment, and confirmed reservations; it asks for confirmation, releases held dates, and does not automatically initiate a refund. Custom email input is validated and the recipient is loaded server-side from the booking.
- Cancelled bookings now appear in their own “Cancelations” section below the active reservations. They are hidden from that list after seven days but retained in the database, as requested. Customer cancellation, administrator cancellation, and calendar release of the final held date all record the cancellation time. The migration backfills timestamps for cancellations already present.
- PHP lint passed for `admin_api.php`, `api.php`, `booking_payments.php`, and `admin_dashboard.php`. The admin page loaded the new rate editor and seven-column reservations table; no JavaScript exception was observed during startup. The admin data API returned HTTP 503 because the new rate schema migration has not yet been applied. Node.js is unavailable in this environment, so `node --check` could not run.
- No rate option, reservation, date, cancellation, or email mutation was submitted. The browser displayed the safe unavailable state while the API was returning 503.
- **Live recheck (December 4, 2026, 4:40 PM CT):** The administrator dashboard page loaded, but repeated data requests returned HTTP 503 and its counts, reservations, account tables, and photo settings displayed their unavailable state. The admin calendar also loaded but its data API returned HTTP 503. The browser showed no JavaScript exception; the resource/API errors were the visible failures. Read-only schema inspection through the application database connection confirmed `payment_deadline_at` is present, while `booking_rate_options`, `rate_key`, `rate_name`, and `rate_amount` are missing. The PHP log confirms `Unknown column 'rate_key' in 'SELECT'` for the dashboard and `Unknown column 'b.rate_name' in 'SELECT'` for the calendar. This identifies the unapplied `add_reservation_rate_management.sql` migration as the blocker. My Bookings returned the expected HTTP 403 in the currently shared administrator sessions, so customer-session behavior was not retested; its current query also requires the missing rate snapshot columns.
- **Cancellation-list UI check (December 4, 2026, 4:53 PM CT):** PHP lint passed for `admin_api.php`, `api.php`, and `admin_dashboard.php`. The browser loaded the new “Cancelations” section and its unavailable-data message without a JavaScript exception. Actual cancellation rows and the seven-day cutoff could not be verified because the live database is missing `cancelled_at`. No cancellation was performed.
- **Database migration recheck (December 4, 2026, 4:57 PM CT):** The application connection reports `booking_rate_options`, `rate_key`, `rate_name`, `rate_amount`, and all dashboard-required payment/account fields present. It reports only `bookings.cancelled_at` missing among the fields checked. The PHP log confirms the dashboard query now fails specifically on `Unknown column 'cancelled_at' in 'WHERE'`. The admin calendar now loads December 2026 with HTTP 200 after the rate schema appeared. Added `database/migrations/add_booking_cancellation_retention.sql` to add the missing column and timestamp existing cancelled rows; no database changes were run.

## Could Not Be Fully Verified

**Verification scope:** The earlier administrator session was read-only. In this follow-up, the user explicitly authorized a Home carousel save/restore check, which was performed and restored. The actions below remain untested, not confirmed failures.

- Approving or denying account requests
- Retrying account emails
- Cancelling an approved reservation
- Blocking or unblocking live calendar dates
- Saving or resetting welcome-page photo selections
- Uploading or permanently deleting photos
- Logging out

**Customer follow-up (December 4, 2026):** The first shared session was administrator-level: its calendar loaded, but My Bookings correctly returned HTTP 403 with an administrator-only message. After the user signed in as the dedicated approved customer account, the following tests passed:

- Customer login reached the home page and showed the customer navigation.
- The customer calendar loaded. December 6–10, 2026 were available; selecting and deselecting a date worked.
- A five-night test reservation for December 6–10 was submitted and appeared in My Bookings as pending approval. The page showed a $500 total.
- The test reservation was cancelled; My Bookings showed "Reservation cancelled," and the dates were available again on the calendar.
- Logging out returned to the welcome page. Visiting My Bookings afterward redirected to Login.

No password-reset email was requested during this follow-up. The user reports that the password-reset flow was tested and worked; the assistant did not repeat or independently observe that flow in this session. The test booking was cancelled and the disposable pending account was deleted.

**Administrator follow-up (December 4, 2026):** The Home carousel initially had one unchecked photo. It was temporarily selected and saved; the save confirmation appeared. The original selection was then restored and saved, and after reloading the dashboard the photo remained unchecked. The Welcome carousel and all other administrator data were left unchanged.

**Calendar holiday follow-up (December 4, 2026):** The customer and administrator calendars were checked for July 2026 holiday labels. The customer calendar was also checked at December 2021 to verify the observed New Year's Day label on December 31. At a 375px customer viewport, there was no horizontal overflow. A holiday date was selected and deselected to confirm the existing availability and selection behavior; no booking was submitted and no live data was changed.

**Administrator reservation-details follow-up (December 4, 2026):** Clicking an existing reserved date opened the detail dialog with that date in the heading, and all displayed reservation fields were populated. At a 375px viewport, the dialog fit without horizontal overflow. Opening the dialog made no POST request. The release action displayed its existing confirmation; cancelling it left the date reserved and produced no mutation request.

## Required Follow-Up

1. The schema-dependent APIs are now responding successfully, but the complete payment cycle remains unverified. The official QR images are still missing and no expiry scheduled task is configured. Set those up, then use dedicated test data and explicit approval to verify reservation approval, payment instructions, manual payment confirmation, and receipt email; no payment or reservation mutation was performed in this follow-up.
2. Administrator mutations other than the Home carousel save/restore remain untested. Specify a test target before attempting any further change.
3. Before testing the payment flow with real data, provide the official QR images and configure a scheduled expiry task. Then test approval, customer payment instructions, admin payment confirmation, and the receipt email using dedicated test data.
4. The cancellation-retention migration is now applied: the app-connected schema includes `cancelled_at`, and the dashboard has since loaded successfully with the cancellation section visible. The seven-day cutoff and payment mutation paths still need dedicated test data for end-to-end verification.
5. The full-name migration is applied and the `users.full_name` column is present. Existing accounts still have no populated full names, so enter their actual names in that column; the migration deliberately does not substitute usernames.

## Password Reset Setup

- Applied `database/migrations/add_password_reset.sql` to `mchouse` using the MariaDB administrator account; both reset tables are present.
- A local request using a randomly generated reserved `.invalid` email returned HTTP 202 with the expected generic response. This confirms the application account can use the new tables without sending mail to a real recipient.
- The private mail config now has `base_url` set to `http://localhost/McHouse` for local testing. Set it to the site's HTTPS origin and app path before production use. The mail sender is configured.
- XAMPP PHP's `sendmail.exe` path and SMTP settings are configured, and the SMTP host/port accepted a TCP connection. This does not verify SMTP authentication or message delivery.
- A request for a registered test account initially returned HTTP 503 because `api.php` did not include `mail.php`; the missing include was added and PHP lint passed. The retry returned HTTP 202, and the user confirmed that the email arrived.
- The sendmail log's last Google SMTP `Authentication Required` rejection is dated 2026-10-23; no newer SMTP error was logged for the successful delivery.
- The forgot-password form now accepts a username and the API looks up the associated email in `users`. A synthetic unknown username returned the generic response, but no email was sent during this smoke test.
- PHP lint passed for `api.php` after the username-based change, and the updated browser form submitted successfully.
- The user reports that the password-reset flow was tested successfully. No reset email was sent in this follow-up, and the individual username lookup, email-link, password-change, and login steps were not independently observed here.

## Security Review

- A read-only review of the new password-reset, carousel administration, account, and booking code found no confirmed exploitable vulnerabilities.
- Hardening recommendation addressed: `mail.php` now rejects HTTP reset-link base URLs for non-loopback hosts while allowing HTTPS and local loopback URLs.
- `mail.php` passed PHP lint. Targeted checks confirmed external HTTP is rejected, HTTPS public URLs and loopback HTTP URLs are accepted, and malformed URLs or URLs containing credentials/query strings are rejected. The configured local base URL remains accepted.
- No email was sent and no database or administrator settings were changed during these security checks.

## Reservation Payment Integrity Follow-Up

- The read-only review found two medium-severity integrity issues: releasing the final date from an awaiting-payment booking did not cancel the booking, and releasing only some dates did not recalculate its payment total.
- Releasing the final held date now marks the booking cancelled and records `cancelled_at`. Payment confirmation also verifies that the submitted date set exactly matches the dates still held before it can confirm payment or send a receipt.
- Partial date releases now recalculate the total. Date and rate edits invalidate the old payment-notice markers so an administrator can retry sending updated instructions; an email is not sent automatically.
- PHP lint passed for `admin_api.php`, `api.php`, and `admin_dashboard.php`. A read-only administrator dashboard check showed the API data loaded, rate options were present, and active reservations and cancellations appeared in their respective sections.
- No live reservation, date/rate edit, payment confirmation, or email action was exercised. These write paths still require integration testing with dedicated test data.

## Booking Confirmation Page

- Updated the confirmation page to use the site's purple gradient, restrained blue accents, and responsive card layout.
- A visible countdown starts at 10 seconds, with a direct calendar link available at any time.
- Browser-tested with synthetic local confirmation data: the countdown displayed, reached zero, and redirected to the calendar. No booking was submitted.

## Customer Full Name

- Added a required full-name field to account creation and validated it on both client and server. All account form fields are required.
- Added `full_name` to the fresh-install schema and created `database/migrations/add_user_full_name.sql` for existing databases.
- New authenticated bookings save the account's full name, and My Bookings prefers the account name returned by the API, falling back to the existing booking name for legacy accounts.
- PHP lint passed for `api.php`. Browser checks confirmed an empty account form is invalid and a synthetic My Bookings response displays the account full name rather than the username.
- The migration is applied, and the booking-to-account full-name query runs successfully. Existing account `full_name` values are still blank, so legacy bookings use their stored booking name until those values are populated.
- The available My Bookings browser session was administrator-authenticated and correctly returned HTTP 403; the real customer-session page was not retested. A synthetic response verified that the UI displays `customer_name`. No account was created.

## Customer Checkout Review

- In an isolated browser fixture, the booking details page displayed selected dates, night count, a fixed `$100 per night` rate and total, plus required Full Name, Guests, Email, and Phone fields. Email and phone prefilled for the simulated signed-in customer; Full Name remained blank.
- The displayed rate and total were initially hardcoded to `$100` per night even though administrators can change the default rate. This was corrected in the checkout rate follow-up below.
- The awaiting-payment My Bookings view shows the hold and deadline, but currently has no payment links or QR images configured. Both Venmo and Zelle cards show the missing-image notice. Existing code supports fixed QR image paths only; the user plans to provide payment links and QR images.
- Both views were tested with synthetic data only. No booking was submitted, and no email or payment action occurred.

## Checkout Rate Follow-up (December 4, 2026)

- Checkout now fetches the current default rate from `api.php?action=booking_rate`, displays that rate and its calculated total, and leaves Confirm Booking disabled if the rate is unavailable. The endpoint returns `Cache-Control: no-store, private`.
- The booking request carries the displayed rate key and amount. The server independently compares both values to the current configured rate inside the booking transaction and rejects stale quotes with HTTP 409 before creating a reservation. Missing or invalid quote data receives HTTP 422.
- Live, read-only browser check: the rate endpoint returned HTTP 200 with the configured Standard rate of $100.00 and the no-store header. Two synthetic selected dates displayed a $200.00 total; the full-name fixture populated the name, email, and phone fields.
- Fixture-only variable-rate check: a mocked $123.45 rate displayed $123.45 per night and $246.90 for two nights, with confirmation enabled.
- Fixture-only failure checks: a mocked HTTP 503 left the rate unavailable and confirmation disabled; a mocked HTTP 409 displayed the stale-rate message and exposed links to review checkout or return to the calendar. The intercepted POST payload included the expected `standard` key and $100 amount; no booking request reached the live API.
- PHP lint passed for `api.php`. Browser-loaded checkout pages had no application JavaScript errors. Synthetic browser storage was restored after testing.
- No live reservation, payment, or email action was performed. Venmo/Zelle links and QR images remain unconfigured pending the user's materials.

## Website Page Access Control (December 4, 2026)

- Protected customer HTML pages are rewritten by `.htaccess` to `page.php`, which checks the current PHP session and verifies customer approval before returning page content. Unauthenticated requests redirect to `login.html`; administrator pages require the authenticated admin session.
- Public access remains available for the welcome, customer/admin login, account creation, and password reset flows, plus the index entry page. The account-submission confirmation remains session-gated.
- No-cookie HTTP checks returned redirects to `login.html` for all protected customer pages and to `admin_login.php` for the administrator dashboard, calendar, and preview. The administrator API returned HTTP 401; availability, My Bookings, and the checkout-rate API returned HTTP 401.
- Direct HTTP access to PHP include/CLI helpers (`db.php`, `mail.php`, auth helpers, content/payment helpers, and the expiry script) returned HTTP 403.
- PHP lint passed for `api.php`. These checks verify unauthenticated denial; a fresh positive login-session test was not performed in this check.
