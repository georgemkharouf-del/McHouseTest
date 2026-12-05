(function () {
    'use strict';

    const calendar = document.getElementById('calendar-days');
    if (!calendar) return;

    const message = document.getElementById('calendar-message');
    const monthTitle = document.getElementById('month-title');
    const previousButton = document.getElementById('previous-month');
    const nextButton = document.getElementById('next-month');
    const selectionActions = document.getElementById('calendar-selection-actions');
    const selectedBlockCount = document.getElementById('selected-block-count');
    const blockSelectedButton = document.getElementById('block-selected-dates');
    const unblockSelectedButton = document.getElementById('unblock-selected-dates');
    const clearSelectionButton = document.getElementById('clear-selected-dates');
    const blockConfirmationDialog = document.getElementById('block-confirmation-dialog');
    const blockConfirmationMessage = document.getElementById('block-confirmation-message');
    const blockConfirmationDates = document.getElementById('block-confirmation-dates');
    const confirmCalendarChangeButton = document.getElementById('confirm-calendar-change');
    const reservationDetailsDialog = document.getElementById('reservation-details-dialog');
    const reservationDetailsTitle = document.getElementById('reservation-details-title');
    const reservationDetailsGuest = document.getElementById('reservation-details-guest');
    const reservationDetailsEmail = document.getElementById('reservation-details-email');
    const reservationDetailsPhone = document.getElementById('reservation-details-phone');
    const reservationDetailsGuests = document.getElementById('reservation-details-guests');
    const reservationDetailsStatus = document.getElementById('reservation-details-status');
    const reservationDetailsDates = document.getElementById('reservation-details-dates');
    const reservationDetailsRequested = document.getElementById('reservation-details-requested');
    const releaseReservationDateButton = document.getElementById('release-reservation-date');
    const closeReservationDetailsButton = document.getElementById('close-reservation-details');
    const params = new URLSearchParams(window.location.search);
    const today = new Date();
    let month = Math.min(12, Math.max(1, Number(params.get('month')) || today.getMonth() + 1));
    let year = Math.min(9999, Math.max(1, Number(params.get('year')) || today.getFullYear()));
    let csrfToken = '';
    let bookedDates = new Map();
    let blockedDates = new Set();
    const selectedDates = new Set();
    const selectedBlockedDates = new Set();
    let dataLoaded = false;
    let saving = false;
    let activeReservationDate = '';
    let activeReservation = null;

    const reservationStatusLabels = {
        pending: 'Pending approval',
        approved: 'Approved',
        confirmed: 'Approved',
        denied: 'Denied',
        cancelled: 'Cancelled'
    };

    previousButton.disabled = true;
    nextButton.disabled = true;

    function showMessage(text, isError) {
        message.textContent = text;
        message.classList.toggle('calendar-message-error', Boolean(isError));
    }

    function formatDate(date) {
        return new Date(date + 'T00:00:00').toLocaleDateString(undefined, {
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });
    }

    function showReservationDetails(date, booking) {
        activeReservationDate = date;
        activeReservation = booking;
        reservationDetailsTitle.textContent = 'Reservation for ' + formatDate(date);
        reservationDetailsGuest.textContent = booking.guest_name || 'Guest';
        reservationDetailsEmail.textContent = booking.email || 'Not provided';
        reservationDetailsPhone.textContent = booking.phone || 'Not provided';
        reservationDetailsGuests.textContent = String(booking.guests || 'Not provided');
        reservationDetailsStatus.textContent = reservationStatusLabels[booking.status] || booking.status || 'Unknown';
        reservationDetailsDates.textContent = String(booking.selected_dates || '')
            .split(',')
            .filter(Boolean)
            .map(formatDate)
            .join(', ');
        const requestedAt = String(booking.booking_date || '');
        const parsedRequestedAt = requestedAt ? new Date(requestedAt.replace(' ', 'T')) : null;
        reservationDetailsRequested.textContent = parsedRequestedAt && !Number.isNaN(parsedRequestedAt.getTime())
            ? parsedRequestedAt.toLocaleString()
            : 'Not available';
        reservationDetailsDialog.showModal();
    }

    function updateSelectionActions() {
        const blockCount = selectedDates.size;
        const unblockCount = selectedBlockedDates.size;
        selectionActions.hidden = blockCount + unblockCount === 0;
        selectedBlockCount.textContent = [
            blockCount ? blockCount + (blockCount === 1 ? ' date to block' : ' dates to block') : '',
            unblockCount ? unblockCount + (unblockCount === 1 ? ' date to make available' : ' dates to make available') : ''
        ].filter(Boolean).join(' · ');
        blockSelectedButton.disabled = saving;
        blockSelectedButton.hidden = blockCount === 0;
        unblockSelectedButton.disabled = saving;
        unblockSelectedButton.hidden = unblockCount === 0;
        clearSelectionButton.disabled = saving;
    }

    function confirmDateChange(dates, makeAvailable) {
        const dateDescription = dates.length === 1 ? 'this date' : 'these ' + dates.length + ' dates';
        blockConfirmationMessage.textContent = makeAvailable
            ? 'Make ' + dateDescription + ' available for customers?'
            : 'Block ' + dateDescription + ' for customers?';
        blockConfirmationDates.textContent = dates.map(formatDate).join('\n');
        confirmCalendarChangeButton.textContent = makeAvailable ? 'Confirm availability' : 'Confirm block';

        return new Promise(function (resolve) {
            blockConfirmationDialog.addEventListener('close', function () {
                resolve(blockConfirmationDialog.returnValue === 'confirm');
            }, { once: true });
            blockConfirmationDialog.showModal();
        });
    }

    async function loadCalendar() {
        previousButton.disabled = true;
        nextButton.disabled = true;
        calendar.replaceChildren();
        const response = await fetch('admin_api.php?action=calendar', {
            credentials: 'same-origin',
            cache: 'no-store'
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Calendar data could not be loaded.');

        csrfToken = result.csrf_token;
        bookedDates = new Map(result.booked_dates.map(function (booking) {
            return [booking.date, booking];
        }));
        blockedDates = new Set(result.blocked_dates);
        selectedDates.forEach(function (date) {
            if (bookedDates.has(date) || blockedDates.has(date)) selectedDates.delete(date);
        });
        selectedBlockedDates.forEach(function (date) {
            if (bookedDates.has(date) || !blockedDates.has(date)) selectedBlockedDates.delete(date);
        });
        dataLoaded = true;
        previousButton.disabled = false;
        nextButton.disabled = false;
        updateSelectionActions();
        renderCalendar();
    }

    function renderCalendar() {
        if (!dataLoaded) return;
        const monthLabel = new Date(year, month - 1, 1).toLocaleDateString(undefined, {
            month: 'long',
            year: 'numeric'
        });
        monthTitle.textContent = monthLabel;
        calendar.replaceChildren();

        const firstWeekday = new Date(year, month - 1, 1).getDay();
        const daysInMonth = new Date(year, month, 0).getDate();
        const cellCount = Math.ceil((firstWeekday + daysInMonth) / 7) * 7;
        const holidays = window.McHouseFederalHolidays.forYear(year);

        for (let cell = 0; cell < cellCount; cell += 1) {
            const day = cell - firstWeekday + 1;
            const tableCell = document.createElement('td');
            if (day > 0 && day <= daysInMonth) {
                const date = [year, String(month).padStart(2, '0'), String(day).padStart(2, '0')].join('-');
                const booking = bookedDates.get(date);
                const state = booking ? 'booked' : blockedDates.has(date) ? 'blocked' : 'available';
                const isSelected = selectedDates.has(date) || selectedBlockedDates.has(date);
                const holidayName = holidays[date];
                const button = document.createElement('button');
                const dayNumber = document.createElement('span');
                button.type = 'button';
                button.className = 'admin-calendar-day admin-calendar-day-' + state +
                    (isSelected ? ' admin-calendar-day-selected' : '');
                button.dataset.date = date;
                if (state === 'booked') {
                    button.setAttribute('aria-haspopup', 'dialog');
                } else {
                    button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                }
                dayNumber.className = 'admin-calendar-day-number';
                dayNumber.textContent = String(day);
                button.appendChild(dayNumber);
                if (holidayName) {
                    const holidayLabel = document.createElement('small');
                    holidayLabel.className = 'admin-calendar-holiday';
                    holidayLabel.textContent = holidayName;
                    button.appendChild(holidayLabel);
                }
                const stateLabel = state === 'booked' ? 'Reserved' : state === 'blocked' ? 'Blocked' : 'Available';
                button.setAttribute('aria-label', formatDate(date) + ', ' + stateLabel +
                    (holidayName ? ', ' + holidayName : '') +
                    (booking ? ' for ' + booking.guest_name : '') +
                    (state === 'booked'
                        ? '. Click to view reservation details.'
                        : isSelected
                        ? state === 'blocked'
                            ? '. Selected to make available; select again to remove.'
                            : '. Selected to block; select again to remove.'
                        : '. Select to change availability.'));
                button.title = booking
                    ? 'View reservation for ' + booking.guest_name + ' — ' +
                        (reservationStatusLabels[booking.status] || booking.status)
                    : state === 'blocked'
                        ? isSelected
                            ? 'Selected to make available; select again to remove.'
                            : 'Blocked; select to make available.'
                        : isSelected
                            ? 'Selected to block; select again to remove.'
                            : 'Available; select to add to the block selection.';
                button.addEventListener('click', function () {
                    if (state === 'available') {
                        toggleSelectedDate(date);
                    } else if (state === 'blocked') {
                        toggleSelectedBlockedDate(date);
                    } else {
                        showReservationDetails(date, booking);
                    }
                });
                tableCell.appendChild(button);
            }
            if (cell % 7 === 0) calendar.appendChild(document.createElement('tr'));
            calendar.lastElementChild.appendChild(tableCell);
        }
    }

    function toggleSelectedDate(date) {
        if (saving || !csrfToken) return;
        if (selectedDates.has(date)) {
            selectedDates.delete(date);
        } else {
            selectedDates.add(date);
        }
        updateSelectionActions();
        renderCalendar();
        const selectedButton = calendar.querySelector('[data-date="' + date + '"]');
        if (selectedButton) selectedButton.focus();
        showMessage(selectedDates.size
            ? 'Selected dates will remain highlighted until blocked or cleared.'
            : 'Select available dates to block them together.',
        false);
    }

    function toggleSelectedBlockedDate(date) {
        if (saving || !csrfToken) return;
        if (selectedBlockedDates.has(date)) {
            selectedBlockedDates.delete(date);
        } else {
            selectedBlockedDates.add(date);
        }
        updateSelectionActions();
        renderCalendar();
        const selectedButton = calendar.querySelector('[data-date="' + date + '"]');
        if (selectedButton) selectedButton.focus();
        showMessage(selectedBlockedDates.size
            ? 'Blocked dates will remain highlighted until made available or cleared.'
            : 'Select blocked dates to make them available together.',
        false);
    }

    async function changeSelectedDates(makeAvailable) {
        const selection = makeAvailable ? selectedBlockedDates : selectedDates;
        if (saving || !csrfToken || !selection.size) return;
        const dates = Array.from(selection).sort();
        if (!await confirmDateChange(dates, makeAvailable)) return;

        saving = true;
        updateSelectionActions();
        showMessage(makeAvailable ? 'Making selected dates available...' : 'Blocking selected dates...', false);
        try {
            const response = await fetch('admin_api.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: makeAvailable ? 'unblock_dates' : 'block_dates',
                    dates: dates,
                    csrf_token: csrfToken
                })
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'The selected dates could not be changed.');

            selection.clear();
            try {
                await loadCalendar();
                showMessage(result.message, false);
            } catch (refreshError) {
                showMessage(result.message + ' Calendar refresh failed: ' +
                    (refreshError.message || 'reload the page to view the saved change.'), true);
            }
        } catch (error) {
            showMessage(error.message || 'The selected dates could not be changed.', true);
        } finally {
            saving = false;
            updateSelectionActions();
        }
    }

    async function updateDate(date, state, booking) {
        if (saving || !csrfToken) return;
        let action = state === 'available' ? 'block_date' : state === 'blocked' ? 'unblock_date' : 'release_booking_date';
        if (state === 'booked') {
            const guest = booking ? ' for ' + booking.guest_name : '';
            if (!window.confirm('Release ' + formatDate(date) + guest + ' from its reservation? This removes the date from that reservation. If it is the reservation\'s only date, the reservation will be marked cancelled.')) {
                return;
            }
        }

        saving = true;
        updateSelectionActions();
        showMessage('Saving calendar change...', false);
        try {
            const response = await fetch('admin_api.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: action, date: date, csrf_token: csrfToken })
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'The calendar change could not be saved.');
            try {
                await loadCalendar();
                showMessage(result.message, false);
            } catch (refreshError) {
                showMessage(result.message + ' Calendar refresh failed: ' + (refreshError.message || 'reload the page to view the saved change.'), true);
            }
        } catch (error) {
            showMessage(error.message || 'The calendar change could not be saved.', true);
        } finally {
            saving = false;
            updateSelectionActions();
        }
    }

    blockSelectedButton.addEventListener('click', function () {
        changeSelectedDates(false);
    });
    unblockSelectedButton.addEventListener('click', function () {
        changeSelectedDates(true);
    });
    clearSelectionButton.addEventListener('click', function () {
        if (saving) return;
        selectedDates.clear();
        selectedBlockedDates.clear();
        updateSelectionActions();
        renderCalendar();
        showMessage('Date selections cleared.', false);
    });

    closeReservationDetailsButton.addEventListener('click', function () {
        reservationDetailsDialog.close();
    });
    releaseReservationDateButton.addEventListener('click', function () {
        const date = activeReservationDate;
        const booking = activeReservation;
        reservationDetailsDialog.close();
        if (date && booking) updateDate(date, 'booked', booking);
    });
    reservationDetailsDialog.addEventListener('close', function () {
        activeReservationDate = '';
        activeReservation = null;
    });

    previousButton.addEventListener('click', function () {
        if (!dataLoaded) return;
        const previous = new Date(year, month - 2, 1);
        year = previous.getFullYear();
        month = previous.getMonth() + 1;
        renderCalendar();
    });

    nextButton.addEventListener('click', function () {
        if (!dataLoaded) return;
        const next = new Date(year, month, 1);
        year = next.getFullYear();
        month = next.getMonth() + 1;
        renderCalendar();
    });

    loadCalendar().then(function () {
        showMessage('Select available dates to block or blocked dates to make available.', false);
    }).catch(function (error) {
        showMessage(error.message || 'Calendar data could not be loaded.', true);
    });
}());
