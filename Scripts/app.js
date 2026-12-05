(function () {
    'use strict';

    const USERS_KEY = 'mchouse.users';
    const BOOKINGS_KEY = 'mchouse.bookings';
    const CURRENT_USER_KEY = 'mchouse.currentUser';
    const SELECTED_DATES_KEY = 'mchouse.selectedDates';
    const PENDING_BOOKING_KEY = 'mchouse.pendingBooking';
    const BOOKING_CONFIRMATION_KEY = 'mchouse.bookingConfirmation';
    const PASSWORD_REQUIREMENTS_MESSAGE = 'Use at least 12 characters, including an uppercase letter, a lowercase letter, a number, and a symbol.';

    function readStore(key, fallback) {
        try {
            const value = JSON.parse(localStorage.getItem(key));
            return value === null ? fallback : value;
        } catch (error) {
            return fallback;
        }
    }

    function writeStore(key, value) {
        localStorage.setItem(key, JSON.stringify(value));
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (character) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            }[character];
        });
    }

    function formatSelectedDate(dateString) {
        const parts = dateString.split('-').map(Number);
        const year = parts[0];
        const month = parts[1];
        const day = parts[2];
        const suffix = day % 100 >= 11 && day % 100 <= 13 ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[day % 10] || 'th');
        const monthName = new Date(year, month - 1, day).toLocaleDateString('en-US', { month: 'long' });
        return monthName + ', ' + day + suffix + ', ' + year;
    }

    function currentUser() {
        return readStore(CURRENT_USER_KEY, null);
    }

    function bytesToHex(bytes) {
        return Array.from(bytes, function (byte) {
            return byte.toString(16).padStart(2, '0');
        }).join('');
    }

    async function hashPassword(password, salt) {
        const encoder = new TextEncoder();
        const key = await crypto.subtle.importKey('raw', encoder.encode(password), 'PBKDF2', false, ['deriveBits']);
        const bits = await crypto.subtle.deriveBits({
            name: 'PBKDF2',
            salt: encoder.encode(salt),
            iterations: 120000,
            hash: 'SHA-256'
        }, key, 256);
        return bytesToHex(new Uint8Array(bits));
    }

    function showMessage(element, message, isError) {
        if (!element) return;
        element.textContent = message;
        element.hidden = !message;
        element.classList.toggle('error-message', Boolean(isError));
    }

    function passwordMeetsRequirements(password) {
        const passwordLength = Array.from(password).length;
        const passwordByteLength = new TextEncoder().encode(password).length;
        return passwordLength >= 12
            && passwordByteLength <= 1024
            && /[A-Z]/.test(password)
            && /[a-z]/.test(password)
            && /[0-9]/.test(password)
            && /[^A-Za-z0-9\s]/.test(password);
    }

    async function requestCsrfToken() {
        const response = await fetch('api.php?action=csrf', { credentials: 'same-origin' });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Could not start a secure session.');
        return result.csrf_token;
    }

    async function postApi(action, payload) {
        const csrfToken = await requestCsrfToken();
        const response = await fetch('api.php?action=' + encodeURIComponent(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify(payload)
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'The request could not be completed.');
        return result;
    }

    function initAccountCreation() {
        const form = document.getElementById('account-form');
        if (!form) return;
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            const formData = new FormData(form);
            const email = String(formData.get('email')).trim().toLowerCase();
            const fullName = String(formData.get('full_name') || '').trim();
            const username = String(formData.get('username')).trim();
            const phone = String(formData.get('phone')).trim();
            const password = String(formData.get('password'));
            const confirmPassword = String(formData.get('confirm_password'));
            const message = document.getElementById('form-message');

            if (!fullName || !email || !username || !phone || !password || !confirmPassword) {
                showMessage(message, 'Please fill out every field to create your account.', true);
                return;
            }
            if (password !== confirmPassword) {
                showMessage(message, 'Passwords do not match. Please check both fields.', true);
                form.elements.confirm_password.focus();
                return;
            }
            if (!passwordMeetsRequirements(password)) {
                showMessage(message, PASSWORD_REQUIREMENTS_MESSAGE, true);
                form.elements.password.focus();
                return;
            }

            try {
                await postApi('register', {
                    full_name: fullName,
                    email: email,
                    username: username,
                    phone: phone,
                    password: password
                });
                window.location.href = 'process_account.html?created=1';
            } catch (error) {
                showMessage(message, error.message || 'Account request could not be submitted.', true);
            }
        });
    }

    function initProcessAccount() {
        const message = document.getElementById('process-message');
        if (!message) return;
        const created = new URLSearchParams(window.location.search).get('created') === '1';
        message.textContent = created
            ? 'Your account request was submitted. You can log in after an administrator approves it.'
            : 'Account creation is handled by the form.';
    }

    function initLogin() {
        const form = document.getElementById('login-form');
        if (!form) return;
        const message = document.getElementById('form-message');
        if (new URLSearchParams(window.location.search).get('reset') === '1') {
            showMessage(message, 'Your password has been changed. You can now log in.', false);
        }
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            const formData = new FormData(form);
            const username = String(formData.get('username')).trim();
            const password = String(formData.get('password'));
            try {
                const result = await postApi('login', { username: username, password: password });
                writeStore(CURRENT_USER_KEY, {
                    username: result.user.username,
                    full_name: result.user.full_name || '',
                    email: result.user.email,
                    phone: result.user.phone || ''
                });
                window.location.href = 'home.html';
            } catch (error) {
                showMessage(message, error.message || 'Invalid username or password.', true);
            }
        });
    }

    function initForgotPassword() {
        const form = document.getElementById('forgot-password-form');
        if (!form) return;

        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            const formData = new FormData(form);
            const username = String(formData.get('username')).trim();
            const message = document.getElementById('forgot-password-message');
            try {
                const result = await postApi('request_password_reset', { username: username });
                showMessage(message, result.message, false);
            } catch (error) {
                showMessage(message, error.message || 'The reset request could not be completed.', true);
            }
        });
    }

    function initResetPassword() {
        const form = document.getElementById('reset-password-form');
        if (!form) return;

        const token = new URLSearchParams(window.location.search).get('token') || '';
        const message = document.getElementById('reset-password-message');
        if (!token) {
            showMessage(message, 'This password reset link is invalid or missing. Request a new one and try again.', true);
            form.querySelector('button[type="submit"]').disabled = true;
            return;
        }

        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            const formData = new FormData(form);
            const password = String(formData.get('password'));
            const confirmPassword = String(formData.get('confirm_password'));
            if (password !== confirmPassword) {
                showMessage(message, 'Passwords do not match. Please check both fields.', true);
                form.elements.confirm_password.focus();
                return;
            }
            if (!passwordMeetsRequirements(password)) {
                showMessage(message, PASSWORD_REQUIREMENTS_MESSAGE, true);
                form.elements.password.focus();
                return;
            }

            try {
                await postApi('reset_password', {
                    token: token,
                    password: password,
                    confirm_password: confirmPassword
                });
                window.location.href = 'login.html?reset=1';
            } catch (error) {
                showMessage(message, error.message || 'Your password could not be changed.', true);
            }
        });
    }

    function initHome() {
        const accountAction = document.getElementById('account-action');
        if (!accountAction) return;
        accountAction.textContent = 'Log out';
        accountAction.href = 'logout.html';
    }

    function initLogoutConfirmation() {
        const countdown = document.getElementById('logout-countdown');
        const returnButton = document.getElementById('return-home');
        const errorMessage = document.getElementById('logout-error');
        if (!countdown || !returnButton) return;

        let secondsRemaining = 8;
        let loggingOut = false;
        function endSession() {
            if (loggingOut) return;
            loggingOut = true;
            window.clearInterval(timer);
            returnButton.disabled = true;
            postApi('logout', {}).then(function () {
                localStorage.removeItem(CURRENT_USER_KEY);
                window.location.href = 'welcome.html';
            }).catch(function (error) {
                loggingOut = false;
                returnButton.disabled = false;
                showMessage(errorMessage, error.message || 'Could not log out. Please try again.', true);
            });
        }

        const timer = window.setInterval(function () {
            secondsRemaining -= 1;
            countdown.textContent = secondsRemaining;
            if (secondsRemaining === 0) {
                endSession();
            }
        }, 1000);

        returnButton.addEventListener('click', function () {
            endSession();
        });
    }

    const carouselPhotoRequests = {};

    function loadCarouselPhotos(carousel) {
        if (!carouselPhotoRequests[carousel]) {
            carouselPhotoRequests[carousel] = fetch('api.php?action=homepage_photos&carousel=' + encodeURIComponent(carousel), {
                credentials: 'same-origin',
                cache: 'no-store'
            }).then(function (response) {
                if (!response.ok) throw new Error('Carousel photos could not be loaded.');
                return response.json();
            }).then(function (result) {
                return Array.isArray(result.photos) && result.photos.length ? result.photos : null;
            }).catch(function (error) {
                console.error('McHouse ' + carousel + ' carousel photo selection could not be loaded:', error);
                return null;
            });
        }
        return carouselPhotoRequests[carousel];
    }

    function renderHomepagePhotos(container, slideClass, photos) {
        if (!photos) return;
        container.replaceChildren();
        photos.forEach(function (photo, index) {
            const slide = document.createElement('figure');
            slide.className = slideClass + (index === 0 ? ' is-active' : '');
            slide.setAttribute('aria-hidden', String(index !== 0));
            slide.inert = index !== 0;
            const image = document.createElement('img');
            image.src = photo.src;
            image.alt = photo.alt;
            image.loading = index === 0 ? 'eager' : 'lazy';
            if (index === 0) image.setAttribute('fetchpriority', 'high');
            slide.appendChild(image);
            container.appendChild(slide);
        });
    }

    async function initHomeCarousel() {
        const carousel = document.getElementById('home-carousel');
        if (!carousel) return;

        const slideContainer = carousel.querySelector('.carousel-slides');
        renderHomepagePhotos(slideContainer, 'carousel-slide', await loadCarouselPhotos('home'));
        const slides = Array.from(carousel.querySelectorAll('.carousel-slide'));
        const indicators = document.querySelector('.carousel-indicators');
        const caption = document.getElementById('carousel-caption');
        const count = document.getElementById('carousel-count');
        const toggle = document.getElementById('carousel-toggle');
        const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
        let activeIndex = 0;
        let timer = null;
        let playing = !reduceMotion.matches;

        slides.forEach(function (slide) {
            const image = slide.querySelector('img');
            const backdrop = image.cloneNode();
            function setImageOrientation() {
                image.classList.toggle('carousel-portrait', image.naturalHeight > image.naturalWidth);
                backdrop.classList.toggle('carousel-portrait', image.naturalHeight > image.naturalWidth);
            }
            backdrop.className = 'carousel-backdrop';
            backdrop.alt = '';
            backdrop.setAttribute('aria-hidden', 'true');
            backdrop.removeAttribute('fetchpriority');
            slide.insertBefore(backdrop, image);
            if (image.complete) setImageOrientation();
            else image.addEventListener('load', setImageOrientation, { once: true });
        });

        function showSlide(index) {
            activeIndex = (index + slides.length) % slides.length;
            slides.forEach(function (slide, slideIndex) {
                const isActive = slideIndex === activeIndex;
                slide.classList.toggle('is-active', isActive);
                slide.setAttribute('aria-hidden', String(!isActive));
                slide.inert = !isActive;
            });
            Array.from(indicators.children).forEach(function (indicator, indicatorIndex) {
                const isActive = indicatorIndex === activeIndex;
                indicator.classList.toggle('is-active', isActive);
                indicator.setAttribute('aria-current', isActive ? 'true' : 'false');
            });
            caption.textContent = slides[activeIndex].querySelector('img:not(.carousel-backdrop)').alt;
            count.textContent = (activeIndex + 1) + ' / ' + slides.length;
        }

        function stopTimer() {
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        function startTimer() {
            stopTimer();
            if (playing && !reduceMotion.matches && slides.length > 1) {
                timer = window.setInterval(function () { showSlide(activeIndex + 1); }, 4000);
            }
        }

        slides.forEach(function (slide, index) {
            const indicator = document.createElement('button');
            indicator.type = 'button';
            indicator.className = 'carousel-indicator';
            indicator.setAttribute('aria-label', 'Show photo ' + (index + 1));
            indicator.addEventListener('click', function () {
                showSlide(index);
                startTimer();
            });
            indicators.appendChild(indicator);
        });

        carousel.querySelector('.carousel-previous').addEventListener('click', function () {
            showSlide(activeIndex - 1);
            startTimer();
        });
        carousel.querySelector('.carousel-next').addEventListener('click', function () {
            showSlide(activeIndex + 1);
            startTimer();
        });
        toggle.addEventListener('click', function () {
            playing = !playing;
            toggle.setAttribute('aria-label', playing ? 'Pause slideshow' : 'Play slideshow');
            toggle.setAttribute('title', playing ? 'Pause slideshow' : 'Play slideshow');
            toggle.innerHTML = playing ? '<span aria-hidden="true">&#10074;&#10074;</span>' : '<span aria-hidden="true">&#9654;</span>';
            startTimer();
        });

        carousel.addEventListener('mouseenter', stopTimer);
        carousel.addEventListener('mouseleave', startTimer);
        carousel.addEventListener('focusin', stopTimer);
        carousel.addEventListener('focusout', function (event) {
            if (!carousel.contains(event.relatedTarget)) startTimer();
        });
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) stopTimer();
            else startTimer();
        });
        reduceMotion.addEventListener('change', startTimer);

        showSlide(0);
        if (!playing) {
            toggle.setAttribute('aria-label', 'Play slideshow');
            toggle.setAttribute('title', 'Play slideshow');
            toggle.innerHTML = '<span aria-hidden="true">&#9654;</span>';
        }
        startTimer();
    }

    async function initWelcomeCarousel() {
        const carousel = document.getElementById('welcome-carousel');
        if (!carousel) return;

        const slideContainer = carousel.querySelector('.welcome-carousel-slides');
        renderHomepagePhotos(slideContainer, 'welcome-carousel-slide', await loadCarouselPhotos('welcome'));
        const slides = Array.from(carousel.querySelectorAll('.welcome-carousel-slide'));
        const indicators = carousel.querySelector('.welcome-carousel-indicators');
        const caption = document.getElementById('welcome-carousel-caption');
        const count = document.getElementById('welcome-carousel-count');
        const toggle = document.getElementById('welcome-carousel-toggle');
        const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
        let activeIndex = 0;
        let timer = null;
        let playing = !reduceMotion.matches;

        function showSlide(index) {
            activeIndex = (index + slides.length) % slides.length;
            slides.forEach(function (slide, slideIndex) {
                const isActive = slideIndex === activeIndex;
                slide.classList.toggle('is-active', isActive);
                slide.setAttribute('aria-hidden', String(!isActive));
                slide.inert = !isActive;
            });
            Array.from(indicators.children).forEach(function (indicator, indicatorIndex) {
                indicator.setAttribute('aria-current', String(indicatorIndex === activeIndex));
            });
            caption.textContent = slides[activeIndex].querySelector('img').alt;
            count.textContent = (activeIndex + 1) + ' / ' + slides.length;
        }

        function stopTimer() {
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        function startTimer() {
            stopTimer();
            if (playing && !reduceMotion.matches && slides.length > 1) {
                timer = window.setInterval(function () { showSlide(activeIndex + 1); }, 5000);
            }
        }

        slides.forEach(function (_, index) {
            const indicator = document.createElement('button');
            indicator.type = 'button';
            indicator.setAttribute('aria-label', 'Show photo ' + (index + 1));
            indicator.addEventListener('click', function () {
                showSlide(index);
                startTimer();
            });
            indicators.appendChild(indicator);
        });

        carousel.querySelector('.welcome-carousel-previous').addEventListener('click', function () {
            showSlide(activeIndex - 1);
            startTimer();
        });
        carousel.querySelector('.welcome-carousel-next').addEventListener('click', function () {
            showSlide(activeIndex + 1);
            startTimer();
        });
        toggle.addEventListener('click', function () {
            playing = !playing;
            toggle.setAttribute('aria-label', playing ? 'Pause slideshow' : 'Play slideshow');
            toggle.setAttribute('title', playing ? 'Pause slideshow' : 'Play slideshow');
            toggle.innerHTML = playing ? '<span aria-hidden="true">&#10074;&#10074;</span>' : '<span aria-hidden="true">&#9654;</span>';
            startTimer();
        });

        carousel.addEventListener('mouseenter', stopTimer);
        carousel.addEventListener('mouseleave', startTimer);
        carousel.addEventListener('focusin', stopTimer);
        carousel.addEventListener('focusout', function (event) {
            if (!carousel.contains(event.relatedTarget)) startTimer();
        });
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) stopTimer();
            else startTimer();
        });
        reduceMotion.addEventListener('change', startTimer);

        showSlide(0);
        if (!playing) {
            toggle.setAttribute('aria-label', 'Play slideshow');
            toggle.setAttribute('title', 'Play slideshow');
            toggle.innerHTML = '<span aria-hidden="true">&#9654;</span>';
        }
        startTimer();
    }

    async function initCalendar() {
        const calendar = document.getElementById('calendar-days');
        if (!calendar) return;
        const params = new URLSearchParams(window.location.search);
        const editMode = params.has('booking_id');
        const rawEditBookingId = params.get('booking_id');
        const editBookingId = editMode && /^[1-9]\d*$/.test(rawEditBookingId || '')
            ? Number(rawEditBookingId)
            : null;
        const hasDraftDates = params.has('dates');
        const draftDates = (params.get('dates') || '').split(',').filter(function (date, index, dates) {
            return date && dates.indexOf(date) === index && /^\d{4}-\d{2}-\d{2}$/.test(date);
        }).slice(0, 14);
        const today = new Date();
        const month = Math.min(12, Math.max(1, Number(params.get('month')) || today.getMonth() + 1));
        const year = Math.min(9999, Math.max(1, Number(params.get('year')) || today.getFullYear()));
        const firstWeekday = new Date(year, month - 1, 1).getDay();
        const daysInMonth = new Date(year, month, 0).getDate();
        const holidays = window.McHouseFederalHolidays.forYear(year);
        let unavailableDates = new Set(readStore(BOOKINGS_KEY, []).flatMap(function (booking) {
            return booking.selectedDates;
        }));
        let availabilityState = 'loading';
        let isSaving = false;
        const selectedDates = new Set(editMode ? draftDates : []);
        let editSelectionInitialized = !editMode;
        let invalidEditLink = editMode && editBookingId === null;
        const monthTitle = document.getElementById('month-title');
        const availabilityMessage = document.getElementById('availability-update-message');
        const editNotice = document.getElementById('calendar-edit-notice');
        const bookDatesButton = document.querySelector('#booking-form button[type="submit"]');
        const cancelEditButton = document.getElementById('cancel-booking-edit');
        const monthLabel = new Date(year, month - 1, 1).toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
        monthTitle.textContent = monthLabel;
        if (editMode) {
            document.querySelector('h1').textContent = 'Change Reservation Dates';
            bookDatesButton.textContent = 'Save Date Changes';
            cancelEditButton.hidden = false;
            editNotice.hidden = false;
            editNotice.textContent = 'Your current booking dates will be selected. Add or remove dates, up to 14 total, then save.';
        }

        const previous = new Date(year, month - 2, 1);
        const next = new Date(year, month, 1);
        const previewPage = params.get('page');
        function monthUrl(date) {
            const query = new URLSearchParams({
                month: String(date.getMonth() + 1),
                year: String(date.getFullYear())
            });
            if (editMode) {
                query.set('booking_id', String(editBookingId || rawEditBookingId));
                query.set('dates', Array.from(selectedDates).sort().join(','));
            }
            if (previewPage) query.set('page', previewPage);
            return '?' + query.toString();
        }
        document.getElementById('previous-month').href = monthUrl(previous);
        document.getElementById('next-month').href = monthUrl(next);

        function updateSelectedDates() {
            const dates = Array.from(selectedDates).sort();
            document.getElementById('selected-list').textContent = dates.length ? dates.map(formatSelectedDate).join('\n') : 'None';
            document.getElementById('selected-day-count').value = dates.length;
            document.getElementById('selected-dates-input').value = dates.join(',');
            bookDatesButton.disabled = availabilityState !== 'ready' || isSaving || dates.length === 0;
            document.getElementById('previous-month').href = monthUrl(previous);
            document.getElementById('next-month').href = monthUrl(next);
        }

        function renderCalendar() {
            calendar.replaceChildren();
            const cellCount = Math.ceil((firstWeekday + daysInMonth) / 7) * 7;
            for (let cell = 0; cell < cellCount; cell += 1) {
                const day = cell - firstWeekday + 1;
                const tableCell = document.createElement('td');
                if (day > 0 && day <= daysInMonth) {
                    const date = [year, String(month).padStart(2, '0'), String(day).padStart(2, '0')].join('-');
                    const isAvailabilityUnknown = availabilityState !== 'ready' || invalidEditLink || isSaving;
                    const isUnavailable = unavailableDates.has(date);
                    const holidayName = holidays[date];
                    const dateContent = document.createElement('span');
                    const dayNumber = document.createElement('span');
                    dateContent.className = 'calendar-day-content';
                    dayNumber.className = 'calendar-day-number';
                    dayNumber.textContent = String(day);
                    dateContent.appendChild(dayNumber);
                    if (holidayName) {
                        const holidayLabel = document.createElement('small');
                        holidayLabel.className = 'calendar-holiday-label';
                        holidayLabel.textContent = holidayName;
                        dateContent.appendChild(holidayLabel);
                    }
                    tableCell.appendChild(dateContent);
                    tableCell.dataset.date = date;
                    tableCell.className = isAvailabilityUnknown ? 'availability-unknown' : isUnavailable ? 'booked' : 'available';
                    const dateAvailabilityLabel = isAvailabilityUnknown
                        ? 'availability unknown'
                        : isUnavailable ? 'unavailable' : 'available';
                    tableCell.setAttribute('aria-label', date + ', ' + dateAvailabilityLabel +
                        (holidayName ? ', ' + holidayName : ''));
                    if (!isAvailabilityUnknown && !isUnavailable) {
                        if (selectedDates.has(date)) tableCell.classList.add('selected');
                        tableCell.tabIndex = 0;
                        tableCell.setAttribute('role', 'button');
                        const isSelected = selectedDates.has(date);
                        tableCell.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                        tableCell.setAttribute('aria-label', date + ', available' +
                            (holidayName ? ', ' + holidayName : '') +
                            (isSelected ? ', selected' : ''));
                        tableCell.addEventListener('click', function () {
                            if (selectedDates.has(date)) {
                                selectedDates.delete(date);
                            } else {
                                if (selectedDates.size >= 14) {
                                    window.alert('A reservation can include no more than 14 dates.');
                                    return;
                                }
                                selectedDates.add(date);
                            }
                            availabilityMessage.hidden = true;
                            updateSelectedDates();
                            renderCalendar();
                            const selectedCell = calendar.querySelector('[data-date="' + date + '"]');
                            if (selectedCell) selectedCell.focus();
                        });
                        tableCell.addEventListener('keydown', function (event) {
                            if (event.key === 'Enter' || event.key === ' ') {
                                event.preventDefault();
                                tableCell.click();
                            }
                        });
                    }
                }
                if (cell % 7 === 0) calendar.appendChild(document.createElement('tr'));
                calendar.lastElementChild.appendChild(tableCell);
            }
        }

        async function refreshAvailability() {
            if (isSaving) return;
            const wasReady = availabilityState === 'ready';
            try {
                if (invalidEditLink) {
                    throw new Error('This reservation link is invalid. Return to My Bookings and try again.');
                }
                const availabilityUrl = new URLSearchParams({ action: 'availability' });
                if (editMode) availabilityUrl.set('booking_id', String(editBookingId));
                const availabilityResponse = await fetch('api.php?' + availabilityUrl.toString(), {
                    credentials: 'same-origin',
                    cache: 'no-store'
                });
                if (!availabilityResponse.ok) {
                    let errorMessage = 'Availability request failed.';
                    try {
                        const errorResult = await availabilityResponse.json();
                        errorMessage = errorResult.error || errorMessage;
                    } catch (error) {
                        errorMessage = 'Availability request failed.';
                    }
                    throw new Error(errorMessage);
                }
                const availability = await availabilityResponse.json();
                if (!availability || !Array.isArray(availability.booked_dates) || !Array.isArray(availability.blocked_dates)
                    || (editMode && !Array.isArray(availability.own_dates))) {
                    throw new Error('Availability response is invalid.');
                }
                const allUnavailableDates = availability.booked_dates.concat(availability.blocked_dates);
                const ownDates = editMode ? availability.own_dates : [];
                if (allUnavailableDates.concat(ownDates).some(function (date) {
                    return typeof date !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(date);
                })) {
                    throw new Error('Availability response is invalid.');
                }
                const nextUnavailableDates = new Set(allUnavailableDates);
                const blockedDateSet = new Set(availability.blocked_dates);
                ownDates.forEach(function (date) {
                    if (!blockedDateSet.has(date)) nextUnavailableDates.delete(date);
                });
                if (editMode && !editSelectionInitialized) {
                    (hasDraftDates ? draftDates : ownDates).forEach(function (date) {
                        selectedDates.add(date);
                    });
                    editSelectionInitialized = true;
                }
                const availabilityChanged = nextUnavailableDates.size !== unavailableDates.size
                    || Array.from(nextUnavailableDates).some(function (date) {
                        return !unavailableDates.has(date);
                    });

                unavailableDates = nextUnavailableDates;
                availabilityState = 'ready';
                let removedSelection = false;
                selectedDates.forEach(function (date) {
                    if (unavailableDates.has(date)) {
                        selectedDates.delete(date);
                        removedSelection = true;
                    }
                });
                if (removedSelection) {
                    availabilityMessage.textContent = 'Selected dates that are no longer available were removed from your selection.';
                    availabilityMessage.hidden = false;
                } else {
                    availabilityMessage.hidden = true;
                }
                updateSelectedDates();
                if (!wasReady || availabilityChanged || removedSelection) renderCalendar();
            } catch (error) {
                const stateChanged = availabilityState !== 'error';
                availabilityState = 'error';
                availabilityMessage.textContent = editMode && error.message && error.message !== 'Failed to fetch'
                    ? error.message
                    : 'Availability could not be loaded. Dates are disabled while the calendar retries automatically.';
                availabilityMessage.hidden = false;
                updateSelectedDates();
                if (stateChanged) renderCalendar();
            }
        }

        availabilityMessage.textContent = 'Checking date availability...';
        availabilityMessage.hidden = false;
        updateSelectedDates();
        await refreshAvailability();
        window.setInterval(function () {
            if (!document.hidden) refreshAvailability();
        }, 10000);
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) refreshAvailability();
        });

        document.getElementById('booking-form').addEventListener('submit', function (event) {
            event.preventDefault();
            if (availabilityState !== 'ready') {
                availabilityMessage.textContent = 'Availability is not available yet. Please wait for the calendar to finish checking.';
                availabilityMessage.hidden = false;
                return;
            }
            const dates = Array.from(selectedDates).sort();
            if (!dates.length) {
                availabilityMessage.textContent = 'Choose at least one date for this booking.';
                availabilityMessage.hidden = false;
                return;
            }
            if (editMode) {
                isSaving = true;
                updateSelectedDates();
                renderCalendar();
                postApi('update_booking_dates', {
                    booking_id: editBookingId,
                    selected_dates: dates
                }).then(function (result) {
                    editNotice.textContent = result.message || 'Booking dates updated.';
                    editNotice.hidden = false;
                    availabilityMessage.hidden = true;
                }).catch(function (error) {
                    availabilityMessage.textContent = error.message || 'Booking dates could not be updated.';
                    availabilityMessage.hidden = false;
                }).then(function () {
                    isSaving = false;
                    updateSelectedDates();
                    renderCalendar();
                    refreshAvailability();
                });
                return;
            }
            writeStore(SELECTED_DATES_KEY, dates);
            window.location.href = 'book_rental.html';
        });
    }

    function initRentalForm() {
        const form = document.getElementById('rental-form');
        if (!form) return;
        const dates = readStore(SELECTED_DATES_KEY, []);
        if (!dates.length) {
            window.location.replace('calendar.html');
            return;
        }
        const user = currentUser();
        document.getElementById('date-count').textContent = dates.length;
        document.getElementById('date-summary').textContent = dates.join(', ');
        const nightlyRateElement = document.getElementById('nightly-rate');
        const totalCostElement = document.getElementById('total-cost');
        const rateStatus = document.getElementById('booking-rate-status');
        const confirmButton = document.getElementById('confirm-booking-button');
        let currentRate = null;

        const pending = readStore(PENDING_BOOKING_KEY, null);
        if (pending) {
            form.elements.name.value = pending.name || '';
            form.elements.guests.value = pending.guests || '';
            form.elements.email.value = pending.email || '';
            form.elements.phone.value = pending.phone || '';
        }
        if (user) {
            form.elements.name.value = user.full_name || form.elements.name.value || '';
            form.elements.email.value = user.email || form.elements.email.value || '';
            form.elements.phone.value = user.phone || form.elements.phone.value || '';
            const profile = readStore(USERS_KEY, []).find(function (candidate) { return candidate.email === user.email; });
            if (profile) {
                form.elements.name.value = form.elements.name.value || profile.full_name || '';
                form.elements.email.value = form.elements.email.value || profile.email || '';
                form.elements.phone.value = form.elements.phone.value || profile.phone || '';
            }
        }

        fetch('api.php?action=booking_rate', { credentials: 'same-origin', cache: 'no-store' })
            .then(async function (response) {
                let result;
                try {
                    result = await response.json();
                } catch (error) {
                    throw new Error('The current nightly rate could not be loaded. Refresh this page to try again.');
                }
                if (!response.ok) throw new Error(result && result.error ? result.error : 'The current nightly rate could not be loaded.');
                const amount = Number(result.rate && result.rate.rate_amount);
                const rateKey = result.rate && result.rate.rate_key;
                if (typeof rateKey !== 'string' || rateKey === '' || !Number.isFinite(amount) || amount <= 0) {
                    throw new Error('The current nightly rate could not be loaded.');
                }
                return { key: rateKey, amount: amount };
            })
            .then(function (rate) {
                currentRate = rate;
                nightlyRateElement.textContent = rate.amount.toFixed(2);
                totalCostElement.textContent = (dates.length * rate.amount).toFixed(2);
                rateStatus.hidden = true;
                confirmButton.disabled = false;
            })
            .catch(function (error) {
                rateStatus.textContent = error.message && error.message !== 'Failed to fetch'
                    ? error.message
                    : 'The current nightly rate could not be loaded. Refresh this page to try again.';
                rateStatus.hidden = false;
            });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!currentRate) {
                rateStatus.textContent = 'Wait for the current nightly rate to load before submitting.';
                rateStatus.hidden = false;
                return;
            }
            const formData = new FormData(form);
            writeStore(PENDING_BOOKING_KEY, {
                name: String(formData.get('name')).trim(),
                guests: Number(formData.get('guests')),
                email: String(formData.get('email')).trim().toLowerCase(),
                phone: String(formData.get('phone')).trim(),
                selectedDates: dates,
                expectedRateKey: currentRate.key,
                expectedRateAmount: currentRate.amount
            });
            window.location.href = 'confirm_booking.html';
        });
    }

    function initBookingSubmission() {
        const status = document.getElementById('submission-status');
        if (!status) return;
        const pending = readStore(PENDING_BOOKING_KEY, null);
        if (!pending || !pending.selectedDates.length) {
            window.location.replace('calendar.html');
            return;
        }
        postApi('booking', {
            name: pending.name,
            guests: pending.guests,
            email: pending.email,
            phone: pending.phone,
            selected_dates: pending.selectedDates,
            expected_rate_key: pending.expectedRateKey,
            expected_rate_amount: pending.expectedRateAmount
        }).then(function () {
            writeStore(BOOKING_CONFIRMATION_KEY, { name: pending.name });
            localStorage.removeItem(PENDING_BOOKING_KEY);
            localStorage.removeItem(SELECTED_DATES_KEY);
            window.location.replace('booking_confirmation.html');
        }).catch(function (error) {
            status.textContent = error.message || 'The reservation could not be saved. Please try again.';
            const actions = document.getElementById('submission-actions');
            if (actions) actions.hidden = false;
        });
    }

    function initConfirmation() {
        const nameElement = document.getElementById('confirmation-name');
        if (!nameElement) return;
        const confirmation = readStore(BOOKING_CONFIRMATION_KEY, null);
        if (!confirmation) {
            window.location.replace('home.html');
            return;
        }
        nameElement.textContent = confirmation.name;
        localStorage.removeItem(BOOKING_CONFIRMATION_KEY);

        const countdownElement = document.getElementById('countdown-seconds');
        const countdownUnitElement = document.getElementById('countdown-unit');
        let secondsRemaining = 10;
        const countdown = window.setInterval(function () {
            secondsRemaining -= 1;
            countdownElement.textContent = String(secondsRemaining);
            countdownUnitElement.textContent = secondsRemaining === 1 ? 'second' : 'seconds';
            if (secondsRemaining <= 0) {
                window.clearInterval(countdown);
                window.location.replace('calendar.html');
            }
        }, 1000);
    }

    function initMyBookings() {
        const list = document.getElementById('booking-list');
        if (!list) return;
        const imageDialog = document.getElementById('payment-image-dialog');
        const dialogImage = document.getElementById('payment-image-dialog-image');
        const dialogTitle = document.getElementById('payment-image-dialog-title');
        const dialogClose = document.getElementById('payment-image-dialog-close');

        list.addEventListener('click', function (event) {
            if (!(event.target instanceof Element) || !imageDialog || !dialogImage || !dialogTitle) return;
            const trigger = event.target.closest('.payment-image-button');
            if (!trigger || !list.contains(trigger)) return;
            dialogImage.src = trigger.dataset.imageSrc;
            dialogImage.alt = trigger.dataset.imageAlt;
            dialogTitle.textContent = trigger.dataset.imageTitle;
            imageDialog.showModal();
        });

        if (imageDialog && dialogImage && dialogTitle && dialogClose) {
            dialogClose.addEventListener('click', function () {
                imageDialog.close();
            });
            imageDialog.addEventListener('click', function (event) {
                if (event.target === imageDialog) imageDialog.close();
            });
            imageDialog.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    imageDialog.close();
                }
            });
            imageDialog.addEventListener('close', function () {
                dialogImage.removeAttribute('src');
                dialogImage.alt = '';
                dialogTitle.textContent = '';
            });
        }

        fetch('api.php?action=my_bookings', { credentials: 'same-origin' })
            .then(async function (response) {
                const result = await response.json();
                if (response.status === 401) {
                    window.location.replace('login.html');
                    return null;
                }
                if (response.status === 403) {
                    list.textContent = result.error || 'This page is only available to customer accounts.';
                    return null;
                }
                if (!result.bookings) throw new Error(result.error || 'Could not load bookings.');
                return {
                    bookings: result.bookings,
                    paymentOptions: result.payment_options || {}
                };
            })
            .then(function (result) {
                if (result) renderMyBookings(result.bookings, list, result.paymentOptions);
            })
            .catch(function () {
                list.textContent = 'Your bookings could not be loaded. Please try again later.';
            });
    }

    function renderMyBookings(bookings, list, paymentOptions) {
        if (!bookings.length) {
            list.innerHTML = '<div class="no-bookings">You have no bookings yet. <a href="calendar.html">Book a date now.</a></div>';
            return;
        }
        list.replaceChildren();
        bookings.sort(function (a, b) { return new Date(b.booking_date) - new Date(a.booking_date); });
        function formatBookingDateTime(value) {
            if (!value) return 'Not available';
            const parsedDate = new Date(String(value).replace(' ', 'T'));
            return Number.isNaN(parsedDate.getTime()) ? String(value) : parsedDate.toLocaleString();
        }
        function renderPaymentMethod(name, imagePath, imageAlt, paymentUrl, isTemporarilyUnavailable) {
            const paymentAction = paymentUrl
                ? '<p><a class="payment-link" href="' + escapeHtml(paymentUrl) + '" target="_blank" rel="noopener noreferrer">Pay with ' + escapeHtml(name) + '</a></p>'
                : '';
            const unavailableMessage = imagePath
                ? 'Online Zelle payments are temporarily unavailable. You can scan the QR code instead.'
                : 'Online Zelle payments are temporarily unavailable.';
            const unavailableAction = isTemporarilyUnavailable
                ? '<p><button class="payment-link" type="button" disabled aria-label="Pay with Zelle; temporarily unavailable">Pay with Zelle</button>' +
                    '<span class="payment-qr-missing payment-unavailable-message">' + unavailableMessage + '</span></p>'
                : '';
            if (!imagePath) {
                return '<article class="payment-method-card"><h3>' + name + '</h3>' +
                    paymentAction + unavailableAction +
                    '<p class="payment-qr-missing">The official QR image is not configured yet. Contact the administrator to arrange payment.</p></article>';
            }
            const safeImagePath = escapeHtml(imagePath);
            return '<article class="payment-method-card"><h3>' + name + '</h3>' +
                paymentAction + unavailableAction +
                '<button class="payment-image-button" type="button" data-image-src="' + safeImagePath +
                '" data-image-alt="' + escapeHtml(imageAlt) + '" data-image-title="' + escapeHtml(name) +
                ' QR code" aria-label="Enlarge ' + escapeHtml(name) + ' QR code">' +
                '<img src="' + safeImagePath + '" alt="" loading="lazy"></button>' +
                '<p class="payment-qr-missing">Tap the image to enlarge it.</p></article>';
        }
        bookings.forEach(function (booking) {
            const selectedDates = Array.isArray(booking.selected_dates) ? booking.selected_dates : [];
            const nights = selectedDates.length;
            const customerName = String(booking.customer_name || booking.name || 'Guest').trim() || 'Guest';
            const storedRate = Number(booking.rate_amount);
            const rateAmount = Number.isFinite(storedRate) && storedRate > 0 ? storedRate : 100;
            const storedAmount = Number(booking.payment_amount);
            const amount = booking.payment_amount !== null && Number.isFinite(storedAmount)
                ? storedAmount
                : nights * rateAmount;
            const storedPaidAmount = Number(booking.amount_paid);
            const amountPaid = Number.isFinite(storedPaidAmount) ? Math.max(0, storedPaidAmount) : 0;
            const balanceDue = Math.max(0, amount - amountPaid);
            const card = document.createElement('article');
            card.className = 'booking-card';
            card.id = 'booking-' + escapeHtml(booking.id);
            const cancelPrompt = amountPaid > 0
                ? 'Send a cancellation request to the administrator? Your booking and dates remain active until reviewed. Recorded payments are not refunded automatically.'
                : 'Send a cancellation request to the administrator? Your booking and dates remain active until reviewed.';
            let statusContent = '';
            if (booking.status === 'pending') {
                statusContent = '<p>Reservation request submitted and awaiting administrator approval.</p>';
            } else if (booking.status === 'awaiting_payment') {
                statusContent = '<section class="payment-panel" aria-label="Payment instructions">' +
                    '<p>Your dates are held for you while payment is pending.</p>' +
                    '<p>Paid to date: $' + amountPaid.toFixed(2) + '. Remaining balance: $' + balanceDue.toFixed(2) + '.</p>' +
                    '<p class="payment-deadline">Pay by ' + escapeHtml(formatBookingDateTime(booking.payment_deadline_at)) +
                    ' to keep these dates. The deadline resets to 48 hours after each partial payment. Unpaid reservations expire and release the dates at the deadline.</p>' +
                    '<details class="payment-options" open><summary>View Venmo and Zelle payment options</summary>' +
                    '<div class="payment-method-grid">' +
                    renderPaymentMethod('Venmo', paymentOptions.venmo_qr, 'Venmo payment QR code', paymentOptions.venmo_url) +
                    renderPaymentMethod('Zelle', paymentOptions.zelle_qr, 'Zelle payment QR code', null, true) +
                    '</div></details></section>';
            } else if (booking.status === 'confirmed') {
                const receiptMessage = booking.payment_receipt_sent_at
                    ? 'Receipt email sent on ' + formatBookingDateTime(booking.payment_receipt_sent_at) + '.'
                    : 'If you do not receive a receipt email, contact the administrator.';
                statusContent = '<p class="paid-status">Payment received — your reservation is confirmed.</p>' +
                    '<p>Payment confirmed: ' + escapeHtml(formatBookingDateTime(booking.payment_confirmed_at)) + '</p>' +
                    '<p class="payment-contact-note">' + escapeHtml(receiptMessage) +
                    ' Contact the administrator for changes or refund requests.</p>';
            } else if (booking.status === 'expired') {
                statusContent = '<p>Payment deadline passed. This reservation expired and its dates were released. You may submit a new request for available dates.</p>' +
                    (amountPaid > 0
                        ? '<p>Payments recorded: $' + amountPaid.toFixed(2) + '. Contact the administrator about the partial payment and any refund; refunds are not automatic.</p>'
                        : '');
            } else if (booking.status === 'approved') {
                statusContent = '<p>Reservation approved.</p>';
            } else if (booking.status === 'denied') {
                statusContent = '<p>Reservation request was not approved.</p>';
            } else if (booking.status === 'cancelled') {
                statusContent = '<p>Reservation cancelled.</p>' +
                    (amountPaid > 0
                        ? '<p>Payments recorded: $' + amountPaid.toFixed(2) + '. Contact the administrator about any refund; refunds are not automatic.</p>'
                        : '');
            } else {
                statusContent = '<p>Reservation status: ' + escapeHtml(booking.status || 'unknown') + '.</p>';
            }
            const activeReservation = ['pending', 'approved', 'awaiting_payment', 'confirmed'].includes(booking.status);
            const hasPendingCancellation = booking.cancellation_request_status === 'pending';
            const canChangeDates = ['pending', 'awaiting_payment'].includes(booking.status)
                && amountPaid === 0 && !hasPendingCancellation;
            if (booking.cancellation_request_status === 'pending') {
                statusContent += '<p class="cancellation-request-note">Cancellation request sent' +
                    (booking.cancellation_requested_at
                        ? ' on ' + escapeHtml(formatBookingDateTime(booking.cancellation_requested_at))
                        : '') + '. Your booking remains active until the administrator reviews it.</p>';
            } else if (booking.cancellation_request_status === 'denied') {
                statusContent += '<p class="cancellation-request-note">Your cancellation request was declined. You may send another request if needed.</p>';
            } else if (booking.cancellation_request_status === 'approved') {
                statusContent += '<p class="cancellation-request-note">Your cancellation request was approved.</p>';
            }
            let bookingActions = '';
            if (activeReservation && booking.cancellation_request_status !== 'pending'
                && booking.cancellation_request_status !== 'approved') {
                bookingActions += '<button type="button" class="cancel-btn" data-cancel-id="' +
                    escapeHtml(booking.id) + '" data-cancel-prompt="' + escapeHtml(cancelPrompt) +
                    '">Cancel booking</button>';
            }
            if (canChangeDates) {
                bookingActions += '<button type="button" class="change-dates-btn" data-change-dates-id="' +
                    escapeHtml(booking.id) + '">Change dates</button>';
            }
            card.innerHTML = '<div class="booking-header"><strong class="booking-name">' + escapeHtml(customerName) + '</strong>' +
                '<span>Booked: ' + new Date(booking.booking_date).toLocaleDateString() + '</span></div>' +
                '<div class="booking-dates"><strong>Selected dates:</strong><br>' + escapeHtml(selectedDates.map(formatSelectedDate).join(', ')) + '</div>' +
                '<div class="booking-info"><div><strong>Guests</strong><br>' + booking.guests + '</div>' +
                '<div><strong>Total nights</strong><br>' + nights + '</div>' +
                '<div><strong>Rate per date</strong><br>$' + rateAmount.toFixed(2) + '</div>' +
                '<div><strong>Total cost</strong><br>$' + amount.toFixed(2) + '</div></div>' +
                statusContent + (bookingActions ? '<div class="booking-actions">' + bookingActions + '</div>' : '');
            list.appendChild(card);
        });
        list.addEventListener('click', function (event) {
            const target = event.target;
            if (!target || typeof target.closest !== 'function') return;
            const changeButton = target.closest('[data-change-dates-id]');
            if (changeButton) {
                window.location.href = 'calendar.html?booking_id=' + encodeURIComponent(changeButton.dataset.changeDatesId);
                return;
            }
            const cancelButton = target.closest('[data-cancel-id]');
            if (!cancelButton || !window.confirm(cancelButton.dataset.cancelPrompt || 'Send a cancellation request?')) return;
            postApi('request_booking_cancellation', { booking_id: cancelButton.dataset.cancelId }).then(function () {
                window.location.reload();
            }).catch(function (error) {
                window.alert(error.message || 'The cancellation request could not be sent. Please try again.');
            });
        });
    }

    function initAdminDashboard() {
        const dashboard = document.getElementById('admin-dashboard');
        if (!dashboard) return;
        const bookingRows = document.getElementById('reservation-rows');
        const cancelledBookingRows = document.getElementById('cancelled-reservation-rows');
        const cancellationRequestRows = document.getElementById('cancellation-request-rows');
        const accountRows = document.getElementById('account-request-rows');
        const approvedAccountRows = document.getElementById('approved-account-rows');
        const errorMessage = document.getElementById('dashboard-error');
        const actionMessage = document.getElementById('account-action-message');
        const homepagePhotoForm = document.getElementById('homepage-photo-form');
        const homepagePhotoUploadForm = document.getElementById('homepage-photo-upload-form');
        const homepagePhotoUploadInput = document.getElementById('homepage-photo-upload');
        const uploadHomepagePhotoButton = document.getElementById('upload-homepage-photo');
        const homepagePhotoOptions = document.getElementById('homepage-photo-options');
        const homepagePhotoLimit = document.getElementById('homepage-photo-limit');
        const homepagePhotoLimitValue = document.getElementById('homepage-photo-limit-value');
        const homepagePhotoMessage = document.getElementById('homepage-photo-message');
        const saveHomepagePhotosButton = document.getElementById('save-homepage-photos');
        const carouselTarget = document.getElementById('carousel-target');
        const carouselSelectionHeading = document.getElementById('carousel-selection-heading');
        const bookingRateForm = document.getElementById('booking-rate-form');
        const bookingRateOptions = document.getElementById('booking-rate-options');
        const bookingRateMessage = document.getElementById('booking-rate-message');
        const saveBookingRatesButton = document.getElementById('save-booking-rates');
        const reservationDialog = document.getElementById('reservation-details-dialog');
        const reservationDetailsView = document.getElementById('reservation-details-view');
        const reservationDateForm = document.getElementById('reservation-date-form');
        const reservationRateForm = document.getElementById('reservation-rate-form');
        const reservationPaymentForm = document.getElementById('reservation-payment-form');
        const reservationEmailForm = document.getElementById('reservation-email-form');
        const reservationDateList = document.getElementById('reservation-date-list');
        const reservationDateStatus = document.getElementById('reservation-date-status');
        const reservationRateSelect = document.getElementById('reservation-rate-select');
        const reservationRateStatus = document.getElementById('reservation-rate-status');
        const reservationPaymentAmount = document.getElementById('reservation-payment-amount');
        const reservationPaymentSummary = document.getElementById('reservation-payment-summary');
        const reservationPaymentStatus = document.getElementById('reservation-payment-status');
        const reservationEmailSubject = document.getElementById('reservation-email-subject');
        const reservationEmailMessage = document.getElementById('reservation-email-message');
        const reservationEmailStatus = document.getElementById('reservation-email-status');
        const reservationDetailsMessage = document.getElementById('reservation-details-message');
        let csrfToken = '';
        let loading = false;
        let homepagePhotoOptionsRendered = false;
        let homepagePhotoSelectionDirty = false;
        let homepagePhotoCatalog = [];
        let bookingRates = [];
        let bookingRatesDirty = false;
        const bookingsById = new Map();
        let activeBooking = null;
        let activeCarousel = carouselTarget ? carouselTarget.value : 'home';
        let carouselSettings = { home: null, welcome: null };

        function paymentRequestStorageKey(bookingId) {
            return 'mchouse.paymentRequest.' + bookingId;
        }

        function ensurePaymentRequestKey(bookingId) {
            const storageKey = paymentRequestStorageKey(bookingId);
            let requestKey = localStorage.getItem(storageKey);
            if (!/^[a-f0-9]{32}$/.test(requestKey || '')) {
                const bytes = new Uint8Array(16);
                window.crypto.getRandomValues(bytes);
                requestKey = Array.from(bytes, function (byte) {
                    return byte.toString(16).padStart(2, '0');
                }).join('');
                localStorage.setItem(storageKey, requestKey);
            }
            return requestKey;
        }

        function addCell(row, text) {
            const cell = document.createElement('td');
            cell.textContent = text;
            row.appendChild(cell);
            return cell;
        }

        function renderUnavailableRow(rows, columns, message) {
            const row = document.createElement('tr');
            const cell = addCell(row, message);
            cell.colSpan = columns;
            cell.className = 'table-empty';
            rows.replaceChildren(row);
        }

        function renderBookingRateOptions(rates) {
            bookingRates = Array.isArray(rates) ? rates : [];
            bookingRateOptions.replaceChildren();
            if (!bookingRates.length) {
                bookingRateOptions.textContent = 'Reservation rate options are unavailable.';
                saveBookingRatesButton.disabled = true;
                return;
            }

            bookingRates.forEach(function (rate) {
                const option = document.createElement('div');
                option.className = 'booking-rate-option';
                option.dataset.rateKey = rate.rate_key;

                const nameLabel = document.createElement('label');
                nameLabel.append('Rate name');
                const nameInput = document.createElement('input');
                nameInput.type = 'text';
                nameInput.maxLength = 50;
                nameInput.required = true;
                nameInput.value = rate.label;
                nameInput.dataset.rateName = '';
                nameLabel.appendChild(nameInput);

                const amountLabel = document.createElement('label');
                amountLabel.append('Amount per date ($75-$150)');
                const amountInput = document.createElement('input');
                amountInput.type = 'number';
                amountInput.min = '75';
                amountInput.max = '150';
                amountInput.step = '0.01';
                amountInput.required = true;
                amountInput.value = Number(rate.amount).toFixed(2);
                amountInput.dataset.rateAmount = '';
                amountLabel.appendChild(amountInput);

                const defaultLabel = document.createElement('label');
                defaultLabel.className = 'booking-rate-default';
                const defaultInput = document.createElement('input');
                defaultInput.type = 'radio';
                defaultInput.name = 'default_booking_rate';
                defaultInput.value = rate.rate_key;
                defaultInput.checked = Boolean(rate.is_default);
                defaultInput.dataset.rateDefault = '';
                defaultLabel.append(defaultInput, 'Default for new reservations');
                option.append(nameLabel, amountLabel, defaultLabel);
                bookingRateOptions.appendChild(option);

                option.addEventListener('input', function () {
                    bookingRatesDirty = true;
                    saveBookingRatesButton.disabled = !csrfToken;
                    showMessage(bookingRateMessage, 'Rate options have unsaved changes.', false);
                });
                option.addEventListener('change', function () {
                    bookingRatesDirty = true;
                    saveBookingRatesButton.disabled = !csrfToken;
                    showMessage(bookingRateMessage, 'Rate options have unsaved changes.', false);
                });
            });
            bookingRatesDirty = false;
            saveBookingRatesButton.disabled = !csrfToken || !bookingRatesDirty;
            showMessage(bookingRateMessage, '', false);
        }

        function collectBookingRateOptions() {
            return Array.from(bookingRateOptions.querySelectorAll('.booking-rate-option')).map(function (option) {
                return {
                    rate_key: option.dataset.rateKey,
                    label: option.querySelector('[data-rate-name]').value.trim(),
                    amount: option.querySelector('[data-rate-amount]').value,
                    is_default: option.querySelector('[data-rate-default]').checked
                };
            });
        }

        function setReservationPane(pane) {
            reservationDetailsView.hidden = pane !== 'details';
            reservationDateForm.hidden = pane !== 'dates';
            reservationRateForm.hidden = pane !== 'rate';
            reservationPaymentForm.hidden = pane !== 'payment';
            reservationEmailForm.hidden = pane !== 'email';
        }

        function openReservationDetails(booking) {
            activeBooking = booking;
            const dates = Array.isArray(booking.selected_dates) ? booking.selected_dates : [];
            const rateAmount = Number(booking.rate_amount);
            const safeRate = Number.isFinite(rateAmount) ? rateAmount : 100;
            const storedAmount = Number(booking.payment_amount);
            const totalAmount = booking.payment_amount !== null && Number.isFinite(storedAmount)
                ? storedAmount
                : dates.length * safeRate;
            const rawPaidAmount = Number(booking.amount_paid);
            const paidAmount = Number.isFinite(rawPaidAmount) ? Math.max(0, rawPaidAmount) : 0;
            const balanceDue = Math.max(0, totalAmount - paidAmount);
            const statusLabels = {
                pending: 'Pending approval',
                awaiting_payment: 'Awaiting payment',
                approved: 'Approved',
                confirmed: 'Payment received - confirmed',
                denied: 'Denied',
                cancelled: 'Cancelled',
                expired: 'Payment deadline expired'
            };
            document.getElementById('reservation-details-title').textContent = 'Reservation details';
            document.getElementById('reservation-details-guest').textContent = booking.name || 'Guest';
            document.getElementById('reservation-details-email').textContent = booking.email || 'Not provided';
            document.getElementById('reservation-details-phone').textContent = booking.phone || 'Not provided';
            document.getElementById('reservation-details-guests').textContent = String(booking.guests || 'Not provided');
            document.getElementById('reservation-details-status').textContent =
                statusLabels[booking.status] || booking.status || 'Unknown';
            document.getElementById('reservation-details-dates').textContent =
                dates.map(formatSelectedDate).join(', ') || 'No dates currently held';
            document.getElementById('reservation-details-rate').textContent =
                (booking.rate_name || 'Standard') + ' - $' + safeRate.toFixed(2) + ' per date';
            document.getElementById('reservation-details-total').textContent = '$' + totalAmount.toFixed(2);
            document.getElementById('reservation-details-paid').textContent = '$' + paidAmount.toFixed(2);
            document.getElementById('reservation-details-balance').textContent = '$' + balanceDue.toFixed(2);
            const paymentHistory = document.getElementById('reservation-payment-history');
            paymentHistory.replaceChildren();
            const paymentRecords = Array.isArray(booking.payments) ? booking.payments : [];
            if (!paymentRecords.length) {
                const emptyPayment = document.createElement('li');
                emptyPayment.textContent = 'No payments recorded.';
                paymentHistory.appendChild(emptyPayment);
            } else {
                paymentRecords.forEach(function (payment) {
                    const item = document.createElement('li');
                    item.appendChild(document.createTextNode(
                        '$' + Number(payment.amount).toFixed(2) + ' received ' +
                        formatDashboardDateTime(payment.recorded_at) + ' by ' + (payment.recorded_by || 'Administrator') +
                        ' — balance $' + Number(payment.balance_due).toFixed(2)
                    ));
                    if (payment.is_partial && !payment.partial_receipt_sent_at) {
                        const retryButton = makeActionButton(
                            'Retry partial receipt email',
                            'retry-partial-payment-receipt',
                            payment.id,
                            'table-action'
                        );
                        item.appendChild(document.createTextNode(' '));
                        item.appendChild(retryButton);
                    }
                    paymentHistory.appendChild(item);
                });
            }
            document.getElementById('reservation-details-deadline').textContent =
                booking.payment_deadline_at ? formatDashboardDateTime(booking.payment_deadline_at) : 'Not applicable';
            document.getElementById('reservation-details-requested').textContent =
                formatDashboardDateTime(booking.booking_date) || 'Not available';
            reservationDateList.value = dates.join('\n');

            const canEdit = ['pending', 'awaiting_payment'].includes(booking.status) && paidAmount === 0;
            document.getElementById('change-reservation-dates').hidden = !canEdit;
            document.getElementById('change-reservation-rate').hidden = !canEdit;
            document.getElementById('cancel-reservation').hidden =
                !['pending', 'approved', 'awaiting_payment', 'confirmed'].includes(booking.status);
            document.getElementById('email-reservation-customer').disabled = !booking.email;

            reservationRateSelect.replaceChildren();
            bookingRates.forEach(function (rate) {
                const option = document.createElement('option');
                option.value = rate.rate_key;
                option.textContent = rate.label + ' - $' + Number(rate.amount).toFixed(2) + ' per date';
                reservationRateSelect.appendChild(option);
            });
            reservationRateSelect.value = booking.rate_key || 'standard';

            reservationEmailSubject.value = 'Regarding your McHouse reservation';
            reservationEmailMessage.value = '';
            document.getElementById('reservation-email-recipient').textContent = booking.email || 'No email address on file';
            reservationDetailsMessage.hidden = true;
            reservationDateStatus.hidden = true;
            reservationRateStatus.hidden = true;
            reservationEmailStatus.hidden = true;
            setReservationPane('details');
            if (!reservationDialog.open) reservationDialog.showModal();
        }

        function addAccountEmailCell(row, account) {
            const emailCell = addCell(row, account.email);
            if (!account.email_valid) {
                const warning = document.createElement('span');
                warning.className = 'invalid-email-warning';
                warning.textContent = 'Invalid email';
                emailCell.appendChild(warning);
            }
            return emailCell;
        }

        function makeActionButton(label, action, id, className) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.dataset.adminAction = action;
            button.dataset.recordId = id;
            button.className = className;
            return button;
        }

        function formatDashboardDateTime(value) {
            if (!value) return '';
            const parsedDate = new Date(String(value).replace(' ', 'T'));
            return Number.isNaN(parsedDate.getTime()) ? String(value) : parsedDate.toLocaleString();
        }

        function renderBookings(bookings) {
            bookingRows.replaceChildren();
            cancelledBookingRows.replaceChildren();
            bookingsById.clear();
            const activeBookings = bookings.filter(function (booking) { return booking.status !== 'cancelled'; });
            const cancelledBookings = bookings.filter(function (booking) { return booking.status === 'cancelled'; });
            if (!activeBookings.length) {
                renderUnavailableRow(bookingRows, 7, 'No active reservations have been recorded.');
            }
            if (!cancelledBookings.length) {
                renderUnavailableRow(cancelledBookingRows, 7, 'No cancelations in the past 7 days.');
            }

            bookings.forEach(function (booking) {
                bookingsById.set(String(booking.id), booking);
                const destinationRows = booking.status === 'cancelled' ? cancelledBookingRows : bookingRows;
                const row = document.createElement('tr');
                const dates = Array.isArray(booking.selected_dates) ? booking.selected_dates : [];
                addCell(row, booking.name || 'Guest');
                addCell(row, booking.email || '');
                addCell(row, dates.map(formatSelectedDate).join(', '));
                addCell(row, String(booking.guests || 0));
                const rawRate = Number(booking.rate_amount);
                const rateAmount = Number.isFinite(rawRate) ? rawRate : 100;
                const rawTotal = Number(booking.payment_amount);
                const totalAmount = booking.payment_amount !== null && Number.isFinite(rawTotal)
                    ? rawTotal
                    : dates.length * rateAmount;
                const rawPaidAmount = Number(booking.amount_paid);
                const paidAmount = Number.isFinite(rawPaidAmount) ? Math.max(0, rawPaidAmount) : 0;
                const balanceDue = Math.max(0, totalAmount - paidAmount);
                const amountSummary = '$' + rateAmount.toFixed(2) + '/date ($' + totalAmount.toFixed(2) + ' total)' +
                    (booking.status === 'awaiting_payment'
                        ? ' · $' + paidAmount.toFixed(2) + ' paid · $' + balanceDue.toFixed(2) + ' due'
                        : '');
                addCell(row, amountSummary);
                const statusLabels = {
                    pending: 'Pending approval',
                    awaiting_payment: 'Awaiting payment',
                    approved: 'Approved',
                    confirmed: 'Payment received — confirmed',
                    denied: 'Denied',
                    cancelled: 'Cancelled',
                    expired: 'Payment deadline expired; dates released'
                };
                let statusText = statusLabels[booking.status] || booking.status || 'Pending approval';
                if (booking.status === 'awaiting_payment' && booking.payment_deadline_at) {
                    statusText += ' · Due ' + formatDashboardDateTime(booking.payment_deadline_at);
                } else if (booking.status === 'confirmed' && booking.payment_confirmed_at) {
                    statusText += ' · ' + formatDashboardDateTime(booking.payment_confirmed_at);
                }
                addCell(row, statusText);
                const actionCell = document.createElement('td');
                actionCell.className = 'table-actions';
                actionCell.appendChild(makeActionButton('View details', 'view-booking', booking.id, 'table-action'));
                if (booking.status === 'pending') {
                    actionCell.appendChild(makeActionButton('Approve & request payment', 'approve-booking', booking.id, 'table-action table-action-approve'));
                    actionCell.appendChild(makeActionButton('Deny', 'deny-booking', booking.id, 'table-action table-action-danger'));
                } else if (booking.status === 'awaiting_payment') {
                    actionCell.appendChild(makeActionButton('Record payment', 'confirm-booking-payment', booking.id, 'table-action table-action-approve'));
                    if (!booking.payment_notice_sent_at) {
                        actionCell.appendChild(makeActionButton('Retry payment email', 'retry-payment-notice', booking.id, 'table-action'));
                        if (booking.payment_notice_error) {
                            const emailError = document.createElement('span');
                            emailError.className = 'invalid-email-warning';
                            emailError.textContent = 'Payment email: ' + booking.payment_notice_error;
                            actionCell.appendChild(emailError);
                        }
                    }
                    actionCell.appendChild(makeActionButton('Cancel reservation', 'cancel-booking', booking.id, 'table-action table-action-danger'));
                } else if (booking.status === 'confirmed') {
                    if (!booking.payment_receipt_sent_at) {
                        actionCell.appendChild(makeActionButton('Retry receipt email', 'retry-payment-receipt', booking.id, 'table-action'));
                        if (booking.payment_receipt_error) {
                            const emailError = document.createElement('span');
                            emailError.className = 'invalid-email-warning';
                            emailError.textContent = 'Receipt email: ' + booking.payment_receipt_error;
                            actionCell.appendChild(emailError);
                        }
                    }
                    actionCell.appendChild(makeActionButton('Cancel reservation', 'cancel-booking', booking.id, 'table-action table-action-danger'));
                } else if (booking.status === 'approved') {
                    actionCell.appendChild(makeActionButton('Cancel', 'cancel-booking', booking.id, 'table-action table-action-danger'));
                } else {
                    actionCell.textContent = '—';
                }
                row.appendChild(actionCell);
                destinationRows.appendChild(row);
            });
        }

        function renderCancellationRequests(requests) {
            cancellationRequestRows.replaceChildren();
            if (!requests.length) {
                renderUnavailableRow(cancellationRequestRows, 7, 'No cancellation requests are waiting for review.');
                return;
            }

            requests.forEach(function (request) {
                const row = document.createElement('tr');
                const dates = Array.isArray(request.selected_dates) ? request.selected_dates : [];
                addCell(row, request.name || 'Guest');
                addCell(row, request.email || '');
                addCell(row, dates.map(formatSelectedDate).join(', '));
                const statusLabels = {
                    pending: 'Pending approval',
                    awaiting_payment: 'Awaiting payment',
                    approved: 'Approved',
                    confirmed: 'Paid and confirmed',
                    cancelled: 'Already cancelled',
                    expired: 'Expired',
                    denied: 'Denied'
                };
                const bookingStatus = String(request.booking_status || 'unknown');
                addCell(row, statusLabels[bookingStatus] || bookingStatus);
                addCell(row, '$' + Number(request.amount_paid || 0).toFixed(2));
                addCell(row, formatDashboardDateTime(request.requested_at) || 'Not available');

                const actions = document.createElement('td');
                actions.className = 'table-actions';
                const approveButton = makeActionButton(
                    'Approve cancellation',
                    'approve-cancellation-request',
                    request.id,
                    'table-action table-action-danger'
                );
                approveButton.disabled = !['pending', 'approved', 'awaiting_payment', 'confirmed'].includes(bookingStatus);
                actions.appendChild(approveButton);
                actions.appendChild(makeActionButton(
                    'Deny request',
                    'deny-cancellation-request',
                    request.id,
                    'table-action'
                ));
                row.appendChild(actions);
                cancellationRequestRows.appendChild(row);
            });
        }

        function renderAccounts(accounts) {
            accountRows.replaceChildren();
            if (!accounts.length) {
                const row = document.createElement('tr');
                const cell = addCell(row, 'No pending requests or account emails need attention.');
                cell.colSpan = 5;
                cell.className = 'table-empty';
                accountRows.appendChild(row);
                return;
            }

            accounts.forEach(function (account) {
                const row = document.createElement('tr');
                addCell(row, account.username);
                addAccountEmailCell(row, account);
                addCell(row, new Date(account.created_at.replace(' ', 'T')).toLocaleString());
                const approvedAccount = account.status === 'approved';
                const sentAt = approvedAccount ? account.approval_email_sent_at : account.denial_email_sent_at;
                const decisionEmailError = approvedAccount ? account.approval_email_error : account.denial_email_error;
                const decision = approvedAccount ? 'Approved' : account.status === 'denied' ? 'Denied' : 'Pending review';
                addCell(row, account.status === 'pending' ? decision : decision + (sentAt ? '; email sent' : '; email not sent'));
                const actionCell = document.createElement('td');
                actionCell.className = 'table-actions';
                if (account.status === 'pending') {
                    actionCell.appendChild(makeActionButton('Approve', 'approve-account', account.id, 'table-action table-action-approve'));
                    actionCell.appendChild(makeActionButton('Deny', 'deny-account', account.id, 'table-action table-action-danger'));
                } else {
                    if (!sentAt) {
                        actionCell.appendChild(makeActionButton('Retry email', 'send-decision-email', account.id, 'table-action table-action-approve'));
                        if (decisionEmailError) {
                            actionCell.title = decisionEmailError;
                        }
                    }
                }
                row.appendChild(actionCell);
                accountRows.appendChild(row);
            });
        }

        function renderApprovedAccounts(accounts) {
            approvedAccountRows.replaceChildren();
            if (!accounts.length) {
                const row = document.createElement('tr');
                const cell = addCell(row, 'No approved accounts.');
                cell.colSpan = 4;
                cell.className = 'table-empty';
                approvedAccountRows.appendChild(row);
                return;
            }

            accounts.forEach(function (account) {
                const row = document.createElement('tr');
                addCell(row, account.username);
                addAccountEmailCell(row, account);
                addCell(row, new Date((account.reviewed_at || account.created_at).replace(' ', 'T')).toLocaleString());
                const actionCell = document.createElement('td');
                actionCell.className = 'table-actions';
                actionCell.appendChild(makeActionButton('Deny access', 'revoke-account', account.id, 'table-action table-action-danger'));
                row.appendChild(actionCell);
                approvedAccountRows.appendChild(row);
            });
        }

        function updateHomepagePhotoLimitState() {
            const selectedCount = homepagePhotoOptions.querySelectorAll('input[name="homepage_photos[]"]:checked').length;
            const photoLimit = Number(homepagePhotoLimit.value);
            const overLimit = selectedCount > photoLimit;
            saveHomepagePhotosButton.disabled = selectedCount === 0 || overLimit;
            if (selectedCount === 0) {
                showMessage(homepagePhotoMessage, 'Select at least one photo for this carousel.', true);
                return false;
            }
            if (overLimit) {
                showMessage(
                    homepagePhotoMessage,
                    'You have ' + selectedCount + ' photos selected. Deselect at least ' + (selectedCount - photoLimit) + ' to save this maximum.',
                    true
                );
            }
            return !overLimit && selectedCount > 0;
        }

        function renderHomepagePhotoOptions(availablePhotos, selectedPhotos, error, maxPhotos) {
            homepagePhotoCatalog = availablePhotos;
            homepagePhotoOptions.replaceChildren();
            saveHomepagePhotosButton.disabled = true;
            homepagePhotoLimit.disabled = true;
            if (error) {
                const message = document.createElement('p');
                message.className = 'home-photo-error';
                message.textContent = error;
                homepagePhotoOptions.appendChild(message);
            }
            if (!availablePhotos.length) {
                if (!error) {
                    const message = document.createElement('p');
                    message.className = 'home-photo-error';
                    message.textContent = 'No browser-ready photos were found in the Images folder.';
                    homepagePhotoOptions.appendChild(message);
                }
                return;
            }

            const requestedLimit = Number(maxPhotos);
            const photoLimit = Number.isInteger(requestedLimit)
                ? Math.max(1, Math.min(availablePhotos.length, requestedLimit))
                : availablePhotos.length;
            homepagePhotoLimit.min = '1';
            homepagePhotoLimit.max = String(availablePhotos.length);
            homepagePhotoLimit.value = String(photoLimit);
            homepagePhotoLimitValue.value = String(photoLimit);
            homepagePhotoLimitValue.textContent = String(photoLimit);
            homepagePhotoLimit.disabled = false;

            const selectedFilenames = new Set(selectedPhotos.map(function (photo) { return photo.filename; }));
            availablePhotos.forEach(function (photo, index) {
                const choice = document.createElement('div');
                choice.className = 'home-photo-choice';
                choice.classList.toggle('is-selected', selectedFilenames.has(photo.filename));
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.name = 'homepage_photos[]';
                checkbox.value = photo.filename;
                checkbox.checked = selectedFilenames.has(photo.filename);
                checkbox.id = 'homepage-photo-' + index;

                const selectionHeader = document.createElement('div');
                selectionHeader.className = 'home-photo-selection-header';
                const label = document.createElement('label');
                label.className = 'home-photo-label';
                label.htmlFor = checkbox.id;
                label.textContent = photo.label;

                const deleteButton = document.createElement('button');
                deleteButton.type = 'button';
                deleteButton.className = 'home-photo-delete';
                deleteButton.dataset.deletePhoto = photo.filename;
                deleteButton.setAttribute('aria-label', 'Permanently delete ' + photo.label);
                deleteButton.title = 'Permanently delete photo';
                deleteButton.textContent = 'X';
                selectionHeader.append(checkbox, label, deleteButton);

                const image = document.createElement('img');
                image.src = photo.src;
                image.alt = photo.alt;
                image.loading = 'lazy';
                const imageContainer = document.createElement('div');
                imageContainer.className = 'home-photo-image';
                imageContainer.appendChild(image);

                checkbox.addEventListener('change', function () {
                    if (checkbox.checked && homepagePhotoOptions.querySelectorAll('input[name="homepage_photos[]"]:checked').length > Number(homepagePhotoLimit.value)) {
                        checkbox.checked = false;
                        showMessage(homepagePhotoMessage, 'Increase the carousel maximum before selecting more photos.', true);
                        return;
                    }
                    choice.classList.toggle('is-selected', checkbox.checked);
                    homepagePhotoSelectionDirty = true;
                    if (updateHomepagePhotoLimitState()) {
                        showMessage(homepagePhotoMessage, 'Photo selection has unsaved changes.', false);
                    }
                });

                choice.append(selectionHeader, imageContainer);
                homepagePhotoOptions.appendChild(choice);
            });
            updateHomepagePhotoLimitState();
            if (error) {
                showMessage(homepagePhotoMessage, error, true);
            } else if (!saveHomepagePhotosButton.disabled) {
                showMessage(homepagePhotoMessage, '', false);
            }
        }

        async function loadDashboard() {
            if (loading) return;
            loading = true;
            try {
                const response = await fetch('admin_api.php', { credentials: 'same-origin', cache: 'no-store' });
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'Dashboard data could not be loaded.');
                csrfToken = result.csrf_token;
                if (!bookingRatesDirty) renderBookingRateOptions(result.rate_options || []);
                uploadHomepagePhotoButton.disabled = false;
                document.getElementById('dashboard-booking-count').textContent = result.counts.reservations;
                document.getElementById('dashboard-user-count').textContent = result.counts.accounts;
                document.getElementById('dashboard-pending-count').textContent = result.counts.pending_accounts;
                renderBookings(result.bookings);
                renderCancellationRequests(result.cancellation_requests || []);
                renderAccounts(result.accounts);
                renderApprovedAccounts(result.approved_accounts);
                if (!homepagePhotoOptionsRendered && !homepagePhotoSelectionDirty) {
                    carouselSettings = result.carousel_settings || {
                        home: {
                            photos: result.selected_homepage_photos || result.homepage_photos || [],
                            max_photos: result.homepage_photo_limit,
                            error: result.homepage_photos_error
                        },
                        welcome: {
                            photos: [],
                            max_photos: result.homepage_photo_limit,
                            error: 'Welcome page photo settings are unavailable.'
                        }
                    };
                    const selectedSettings = carouselSettings[activeCarousel] || {};
                    renderHomepagePhotoOptions(
                        result.available_homepage_photos || [],
                        selectedSettings.photos || [],
                        selectedSettings.error,
                        selectedSettings.max_photos
                    );
                    homepagePhotoOptionsRendered = true;
                }
                if (carouselTarget) carouselTarget.disabled = false;
                if (homepagePhotoOptionsRendered) updateHomepagePhotoLimitState();
                showMessage(errorMessage, '', false);
            } catch (error) {
                csrfToken = '';
                dashboard.querySelectorAll('[data-admin-action]').forEach(function (button) {
                    button.disabled = true;
                });
                uploadHomepagePhotoButton.disabled = true;
                saveHomepagePhotosButton.disabled = true;
                document.getElementById('dashboard-booking-count').textContent = '—';
                document.getElementById('dashboard-user-count').textContent = '—';
                document.getElementById('dashboard-pending-count').textContent = '—';
                renderUnavailableRow(bookingRows, 7, 'Reservation data is unavailable.');
                renderUnavailableRow(cancelledBookingRows, 7, 'Cancelation data is unavailable.');
                renderUnavailableRow(accountRows, 5, 'Account data is unavailable.');
                renderUnavailableRow(approvedAccountRows, 4, 'Approved-account data is unavailable.');
                saveBookingRatesButton.disabled = true;
                if (!bookingRates.length) bookingRateOptions.textContent = 'Reservation rate options are unavailable.';
                if (!homepagePhotoOptionsRendered) {
                    homepagePhotoOptions.textContent = 'Photo settings are unavailable.';
                    homepagePhotoLimit.disabled = true;
                    if (carouselTarget) carouselTarget.disabled = true;
                }
                showMessage(errorMessage, error.message || 'Dashboard data could not be loaded.', true);
            } finally {
                loading = false;
            }
        }

        async function postReservationAction(payload) {
            if (!csrfToken) {
                throw new Error('Refresh the dashboard and try again.');
            }
            const response = await fetch('admin_api.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(Object.assign({}, payload, { csrf_token: csrfToken }))
            });
            const result = await response.json();
            if (!response.ok) {
                const error = new Error(result.error || 'The reservation change could not be saved.');
                error.code = result.code || null;
                throw error;
            }
            return result;
        }

        async function refreshActiveBooking(result) {
            const bookingId = String(activeBooking.id);
            activeBooking = Object.assign({}, activeBooking, result.booking || {});
            bookingsById.set(bookingId, activeBooking);
            await loadDashboard();
            openReservationDetails(bookingsById.get(bookingId) || activeBooking);
            showMessage(reservationDetailsMessage, result.message || 'Reservation updated.', false);
        }

        bookingRateForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!csrfToken) {
                showMessage(bookingRateMessage, 'Refresh the dashboard and try again.', true);
                return;
            }
            if (!bookingRateForm.reportValidity()) return;

            const rates = collectBookingRateOptions();
            if (rates.filter(function (rate) { return rate.is_default; }).length !== 1) {
                showMessage(bookingRateMessage, 'Choose exactly one default rate.', true);
                return;
            }
            saveBookingRatesButton.disabled = true;
            try {
                const result = await postReservationAction({ action: 'save_booking_rates', rates: rates });
                renderBookingRateOptions(result.rate_options || rates);
                showMessage(bookingRateMessage, result.message || 'Reservation rates saved.', false);
                await loadDashboard();
            } catch (error) {
                showMessage(bookingRateMessage, error.message || 'Reservation rates could not be saved.', true);
                saveBookingRatesButton.disabled = !csrfToken;
            }
        });

        document.getElementById('change-reservation-dates').addEventListener('click', function () {
            setReservationPane('dates');
            reservationDateList.focus();
        });
        document.getElementById('change-reservation-rate').addEventListener('click', function () {
            setReservationPane('rate');
            reservationRateSelect.focus();
        });
        document.getElementById('email-reservation-customer').addEventListener('click', function () {
            setReservationPane('email');
            reservationEmailSubject.focus();
        });
        document.getElementById('close-reservation-details').addEventListener('click', function () {
            reservationDialog.close();
        });
        reservationDialog.querySelectorAll('[data-close-editor]').forEach(function (button) {
            button.addEventListener('click', function () {
                setReservationPane('details');
            });
        });

        reservationPaymentForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!activeBooking || !reservationPaymentForm.reportValidity()) return;

            const totalAmount = Number(activeBooking.payment_amount);
            const paidAmount = Number(activeBooking.amount_paid) || 0;
            const balanceCents = Math.round((totalAmount - paidAmount) * 100);
            const inputValue = reservationPaymentAmount.value.trim();
            const amount = Number(inputValue);
            const amountCents = Math.round(amount * 100);
            if (!/^\d+(?:\.\d{1,2})?$/.test(inputValue) || !Number.isFinite(amount)
                || amountCents < 1 || amountCents > balanceCents) {
                showMessage(
                    reservationPaymentStatus,
                    'Enter an amount greater than zero and no greater than the remaining balance of $' +
                        (balanceCents / 100).toFixed(2) + '.',
                    true
                );
                return;
            }

            const submitButton = reservationPaymentForm.querySelector('button[type="submit"]');
            const bookingId = String(activeBooking.id);
            submitButton.disabled = true;
            showMessage(reservationPaymentStatus, '', false);
            let paymentRecorded = false;
            try {
                const result = await postReservationAction({
                    action: 'confirm_booking_payment',
                    booking_id: activeBooking.id,
                    amount_received: inputValue,
                    request_key: ensurePaymentRequestKey(bookingId)
                });
                paymentRecorded = true;
                await loadDashboard();
                localStorage.removeItem(paymentRequestStorageKey(bookingId));
                const updatedBooking = bookingsById.get(bookingId);
                if (updatedBooking) openReservationDetails(updatedBooking);
                showMessage(
                    reservationDetailsMessage,
                    result.message || 'Payment recorded.',
                    result.email_sent === false || result.email_status_recorded === false
                );
            } catch (error) {
                if (error.code === 'payment_request_key_conflict') {
                    localStorage.removeItem(paymentRequestStorageKey(bookingId));
                }
                const message = paymentRecorded
                    ? 'Payment was recorded, but the dashboard could not refresh. Reload it before recording another payment.'
                    : error.message || 'The payment could not be recorded.';
                showMessage(reservationPaymentStatus, message, true);
            } finally {
                submitButton.disabled = false;
            }
        });

        reservationDateForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            const dates = reservationDateList.value.split(/[,\s]+/).filter(Boolean);
            if (dates.length < 1 || dates.length > 14) {
                showMessage(reservationDateStatus, 'Choose between 1 and 14 dates.', true);
                return;
            }
            if (!dates.every(function (date) { return /^\d{4}-\d{2}-\d{2}$/.test(date); })) {
                showMessage(reservationDateStatus, 'Use YYYY-MM-DD for each date.', true);
                return;
            }

            const submitButton = reservationDateForm.querySelector('button[type="submit"]');
            submitButton.disabled = true;
            try {
                const result = await postReservationAction({
                    action: 'update_booking_dates',
                    booking_id: activeBooking.id,
                    selected_dates: dates
                });
                await refreshActiveBooking(result);
            } catch (error) {
                showMessage(reservationDateStatus, error.message || 'Reservation dates could not be updated.', true);
            } finally {
                submitButton.disabled = false;
            }
        });

        reservationRateForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!reservationRateForm.reportValidity()) return;
            const submitButton = reservationRateForm.querySelector('button[type="submit"]');
            submitButton.disabled = true;
            try {
                const result = await postReservationAction({
                    action: 'update_booking_rate',
                    booking_id: activeBooking.id,
                    rate_key: reservationRateSelect.value
                });
                await refreshActiveBooking(result);
            } catch (error) {
                showMessage(reservationRateStatus, error.message || 'The reservation rate could not be updated.', true);
            } finally {
                submitButton.disabled = false;
            }
        });

        reservationEmailForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!reservationEmailForm.reportValidity()) return;
            const submitButton = reservationEmailForm.querySelector('button[type="submit"]');
            submitButton.disabled = true;
            reservationEmailStatus.hidden = true;
            try {
                const result = await postReservationAction({
                    action: 'send_booking_email',
                    booking_id: activeBooking.id,
                    subject: reservationEmailSubject.value.trim(),
                    message: reservationEmailMessage.value.trim()
                });
                showMessage(reservationEmailStatus, result.message || 'Email sent to the customer.', false);
            } catch (error) {
                showMessage(reservationEmailStatus, error.message || 'The customer email could not be sent.', true);
            } finally {
                submitButton.disabled = false;
            }
        });

        document.getElementById('cancel-reservation').addEventListener('click', async function () {
            if (!activeBooking || !window.confirm(
                'Cancel this reservation and release its dates? No refund will be initiated automatically.'
            )) return;
            const cancelButton = document.getElementById('cancel-reservation');
            cancelButton.disabled = true;
            try {
                const result = await postReservationAction({
                    action: 'cancel_booking',
                    booking_id: activeBooking.id
                });
                reservationDialog.close();
                showMessage(actionMessage, result.message || 'Reservation cancelled and dates released.', false);
                await loadDashboard();
            } catch (error) {
                showMessage(reservationDetailsMessage, error.message || 'Reservation could not be cancelled.', true);
            } finally {
                cancelButton.disabled = false;
            }
        });

        homepagePhotoForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!csrfToken) {
                showMessage(homepagePhotoMessage, 'Refresh the dashboard and try again.', true);
                return;
            }

            const selectedPhotos = Array.from(homepagePhotoForm.querySelectorAll('input[name="homepage_photos[]"]:checked'))
                .map(function (input) { return input.value; });
            if (!selectedPhotos.length) {
                showMessage(homepagePhotoMessage, 'Select at least one photo for this carousel.', true);
                return;
            }
            if (selectedPhotos.length > Number(homepagePhotoLimit.value)) {
                updateHomepagePhotoLimitState();
                return;
            }

            saveHomepagePhotosButton.disabled = true;
            try {
                const response = await fetch('admin_api.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'save_carousel_photos',
                        carousel: activeCarousel,
                        photos: selectedPhotos,
                        max_photos: Number(homepagePhotoLimit.value),
                        csrf_token: csrfToken
                    })
                });
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'Carousel photos could not be saved.');
                const selectedFilenames = new Set(selectedPhotos);
                carouselSettings[activeCarousel] = {
                    photos: homepagePhotoCatalog.filter(function (photo) { return selectedFilenames.has(photo.filename); }),
                    max_photos: Number(homepagePhotoLimit.value),
                    error: null
                };
                homepagePhotoSelectionDirty = false;
                showMessage(homepagePhotoMessage, result.message || 'Carousel photos have been updated.', false);
            } catch (error) {
                showMessage(homepagePhotoMessage, error.message || 'Carousel photos could not be saved.', true);
            } finally {
                updateHomepagePhotoLimitState();
            }
        });

        if (carouselTarget) {
            carouselTarget.disabled = true;
            carouselTarget.addEventListener('change', function () {
                if (homepagePhotoSelectionDirty && !window.confirm('Discard unsaved photo changes?')) {
                    carouselTarget.value = activeCarousel;
                    return;
                }

                activeCarousel = carouselTarget.value;
                homepagePhotoSelectionDirty = false;
                const isHomeCarousel = activeCarousel === 'home';
                carouselSelectionHeading.textContent = 'Photos selected for the ' +
                    (isHomeCarousel ? 'home page' : 'welcome page') + ' carousel';
                const settings = carouselSettings[activeCarousel] || {};
                renderHomepagePhotoOptions(
                    homepagePhotoCatalog,
                    settings.photos || [],
                    settings.error,
                    settings.max_photos
                );
                showMessage(homepagePhotoMessage, '', false);
            });
        }

        homepagePhotoLimit.addEventListener('input', function () {
            homepagePhotoLimitValue.value = homepagePhotoLimit.value;
            homepagePhotoLimitValue.textContent = homepagePhotoLimit.value;
            homepagePhotoSelectionDirty = true;
            if (updateHomepagePhotoLimitState()) {
                showMessage(homepagePhotoMessage, 'Photo selection has unsaved changes.', false);
            }
        });

        homepagePhotoUploadForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!csrfToken) {
                showMessage(homepagePhotoMessage, 'Refresh the dashboard and try again.', true);
                return;
            }
            const imageFile = homepagePhotoUploadInput.files[0];
            if (!imageFile) {
                showMessage(homepagePhotoMessage, 'Choose an image to upload.', true);
                return;
            }
            if (imageFile.size > 10 * 1024 * 1024) {
                showMessage(homepagePhotoMessage, 'The image is too large. Choose an image smaller than 10 MB.', true);
                return;
            }

            const selectedFilenames = new Set(Array.from(homepagePhotoOptions.querySelectorAll('input[name="homepage_photos[]"]:checked'))
                .map(function (input) { return input.value; }));
            const selectedPhotos = homepagePhotoCatalog.filter(function (photo) {
                return selectedFilenames.has(photo.filename);
            });
            const formData = new FormData();
            formData.append('action', 'upload_homepage_photo');
            formData.append('csrf_token', csrfToken);
            formData.append('photo', imageFile);
            uploadHomepagePhotoButton.disabled = true;
            try {
                const response = await fetch('admin_api.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                });
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'The photo could not be uploaded.');
                const updatedCatalog = homepagePhotoCatalog.filter(function (photo) {
                    return photo.filename !== result.photo.filename;
                });
                updatedCatalog.push(result.photo);
                renderHomepagePhotoOptions(updatedCatalog, selectedPhotos, null, Number(homepagePhotoLimit.value));
                homepagePhotoUploadInput.value = '';
                homepagePhotoOptionsRendered = true;
                showMessage(homepagePhotoMessage, result.message || 'Photo uploaded.', false);
            } catch (error) {
                showMessage(homepagePhotoMessage, error.message || 'The photo could not be uploaded.', true);
            } finally {
                uploadHomepagePhotoButton.disabled = false;
            }
        });

        homepagePhotoOptions.addEventListener('click', async function (event) {
            const button = event.target.closest('[data-delete-photo]');
            if (!button) return;
            event.preventDefault();
            event.stopPropagation();

            const filename = button.dataset.deletePhoto;
            if (!filename || !window.confirm('Permanently delete "' + filename + '" from the image library? This cannot be undone.')) {
                return;
            }
            if (!csrfToken) {
                showMessage(homepagePhotoMessage, 'Refresh the dashboard and try again.', true);
                return;
            }

            button.disabled = true;
            try {
                const response = await fetch('admin_api.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'delete_homepage_photo',
                        filename: filename,
                        csrf_token: csrfToken
                    })
                });
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'The photo could not be deleted.');

                carouselSettings = result.carousel_settings || carouselSettings;
                homepagePhotoSelectionDirty = false;
                const updatedSettings = carouselSettings[activeCarousel] || {};
                renderHomepagePhotoOptions(
                    result.available_homepage_photos || [],
                    updatedSettings.photos || [],
                    null,
                    updatedSettings.max_photos
                );
                homepagePhotoOptionsRendered = true;
                showMessage(homepagePhotoMessage, result.message || 'Photo deleted from the image library.', false);
            } catch (error) {
                showMessage(homepagePhotoMessage, error.message || 'The photo could not be deleted.', true);
                button.disabled = false;
            }
        });

        dashboard.addEventListener('click', async function (event) {
            const button = event.target.closest('[data-admin-action]');
            if (!button || !csrfToken) return;
            const action = button.dataset.adminAction;
            if (action === 'view-booking') {
                const booking = bookingsById.get(String(button.dataset.recordId));
                if (booking) openReservationDetails(booking);
                return;
            }
            if (action === 'confirm-booking-payment') {
                const booking = bookingsById.get(String(button.dataset.recordId));
                if (!booking) return;
                openReservationDetails(booking);
                const totalAmount = Number(booking.payment_amount);
                const paidAmount = Number(booking.amount_paid) || 0;
                const balanceDue = Math.max(0, totalAmount - paidAmount);
                reservationPaymentSummary.textContent =
                    'Total due: $' + totalAmount.toFixed(2) + '. Paid to date: $' + paidAmount.toFixed(2) +
                    '. Remaining balance: $' + balanceDue.toFixed(2) + '. A partial payment keeps the reservation awaiting payment.';
                reservationPaymentAmount.min = '0.01';
                reservationPaymentAmount.max = balanceDue.toFixed(2);
                reservationPaymentAmount.value = '';
                showMessage(reservationPaymentStatus, '', false);
                setReservationPane('payment');
                reservationPaymentAmount.focus();
                return;
            }
            const payload = { csrf_token: csrfToken };
            if (action === 'revoke-account' && !window.confirm('Deny this approved account and revoke its access?')) return;
            if (action === 'approve-booking' && !window.confirm('Approve these dates? They will be held for 48 hours while payment is pending.')) return;
            if (action === 'cancel-booking' && !window.confirm(
                'Cancel this reservation and release its dates? Any recorded payments remain in the payment history; no refund will be initiated automatically.'
            )) return;
            if (action === 'approve-cancellation-request' && !window.confirm(
                'Approve this cancellation request and release the booking dates? Any recorded payments remain in the payment history; no refund will be initiated automatically.'
            )) return;
            if (action === 'approve-account' || action === 'deny-account') {
                payload.user_id = button.dataset.recordId;
                payload.status = action === 'approve-account' ? 'approved' : 'denied';
            } else if (action === 'revoke-account') {
                payload.action = 'revoke_account';
                payload.user_id = button.dataset.recordId;
            } else if (action === 'approve-booking' || action === 'deny-booking') {
                payload.action = 'review_booking';
                payload.booking_id = button.dataset.recordId;
                payload.status = action === 'approve-booking' ? 'approved' : 'denied';
            } else if (action === 'send-decision-email') {
                payload.action = 'send_decision_email';
                payload.user_id = button.dataset.recordId;
            } else if (action === 'cancel-booking') {
                payload.action = 'cancel_booking';
                payload.booking_id = button.dataset.recordId;
            } else if (action === 'approve-cancellation-request' || action === 'deny-cancellation-request') {
                payload.action = 'review_cancellation_request';
                payload.request_id = button.dataset.recordId;
                payload.decision = action === 'approve-cancellation-request' ? 'approved' : 'denied';
            } else if (action === 'retry-payment-notice') {
                payload.action = 'retry_payment_notice';
                payload.booking_id = button.dataset.recordId;
            } else if (action === 'retry-payment-receipt') {
                payload.action = 'retry_payment_receipt';
                payload.booking_id = button.dataset.recordId;
            } else if (action === 'retry-partial-payment-receipt') {
                payload.action = 'retry_partial_payment_receipt';
                payload.payment_record_id = button.dataset.recordId;
            } else {
                return;
            }
            button.disabled = true;
            try {
                const response = await fetch('admin_api.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'The change could not be saved.');
                if (action !== 'cancel-booking') {
                    const emailFailed = ['approve-account', 'deny-account', 'revoke-account', 'send-decision-email',
                        'approve-booking', 'retry-payment-notice', 'retry-payment-receipt',
                        'retry-partial-payment-receipt'].includes(action)
                        && (result.email_sent === false || result.email_status_recorded === false);
                    showMessage(actionMessage, result.message || 'Change saved.', emailFailed);
                }
                await loadDashboard();
            } catch (error) {
                showMessage(errorMessage, error.message || 'The change could not be saved.', true);
                button.disabled = false;
            }
        });

        loadDashboard();
        window.setInterval(loadDashboard, 10000);
    }

    function initActivityDialog() {
        const dialog = document.getElementById('activity-dialog');
        const triggers = document.querySelectorAll('.activity-trigger[aria-controls="activity-dialog"]');
        if (!dialog || !triggers.length) return;
        const closeButton = dialog.querySelector('.activity-dialog-close');
        const title = document.getElementById('activity-dialog-title');
        const what = document.getElementById('activity-dialog-what');
        const where = document.getElementById('activity-dialog-where');
        const travelLabel = document.getElementById('activity-dialog-travel-label');
        const travel = document.getElementById('activity-dialog-travel');
        const goodToKnow = document.getElementById('activity-dialog-good-to-know');
        const linkLabel = document.getElementById('activity-dialog-link-label');
        const linkContainer = document.getElementById('activity-dialog-link');
        const link = linkContainer.querySelector('a');

        let activeTrigger = null;

        function positionDialog() {
            if (!activeTrigger) return;
            const triggerRect = activeTrigger.getBoundingClientRect();
            const dialogRect = dialog.getBoundingClientRect();
            const margin = 16;
            const left = Math.min(
                Math.max(triggerRect.left + triggerRect.width / 2 - dialogRect.width / 2, margin),
                window.innerWidth - dialogRect.width - margin
            );
            const top = Math.min(
                Math.max(triggerRect.top + triggerRect.height / 2 - dialogRect.height / 2, margin),
                window.innerHeight - dialogRect.height - margin
            );
            dialog.style.left = left + 'px';
            dialog.style.top = top + 'px';
        }

        function closeOnScroll() {
            if (dialog.open) dialog.close();
        }

        triggers.forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                activeTrigger = trigger;
                title.textContent = trigger.dataset.title;
                what.textContent = trigger.dataset.what;
                where.textContent = trigger.dataset.where;
                travel.textContent = trigger.dataset.travel || '';
                travelLabel.hidden = !trigger.dataset.travel;
                travel.hidden = !trigger.dataset.travel;
                goodToKnow.textContent = trigger.dataset.goodToKnow;
                let activityUrl = null;
                try {
                    const candidateUrl = new URL(trigger.dataset.link);
                    if (candidateUrl.protocol === 'https:') activityUrl = candidateUrl;
                } catch (error) {
                    activityUrl = null;
                }
                linkLabel.hidden = !activityUrl;
                linkContainer.hidden = !activityUrl;
                if (activityUrl) {
                    link.href = activityUrl.href;
                    link.textContent = trigger.dataset.linkLabel || activityUrl.hostname;
                } else {
                    link.removeAttribute('href');
                    link.textContent = '';
                }
                dialog.showModal();
                positionDialog();
            });
        });
        window.addEventListener('wheel', closeOnScroll, { passive: true });
        window.addEventListener('touchmove', closeOnScroll, { passive: true });
        document.addEventListener('scroll', closeOnScroll, true);
        window.addEventListener('resize', function () {
            if (dialog.open) positionDialog();
        });
        closeButton.addEventListener('click', function () {
            dialog.close();
        });
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });
    }

    initAccountCreation();
    initProcessAccount();
    initLogin();
    initForgotPassword();
    initResetPassword();
    initHome();
    initLogoutConfirmation();
    initHomeCarousel();
    initWelcomeCarousel();
    initCalendar();
    initRentalForm();
    initBookingSubmission();
    initConfirmation();
    initMyBookings();
    initAdminDashboard();
    initActivityDialog();
}());