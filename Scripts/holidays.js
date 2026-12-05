(function (global) {
    'use strict';

    function dateKey(date) {
        return [
            date.getFullYear(),
            String(date.getMonth() + 1).padStart(2, '0'),
            String(date.getDate()).padStart(2, '0')
        ].join('-');
    }

    function addHoliday(holidays, date, name, displayYear) {
        if (date.getFullYear() === displayYear) {
            holidays[dateKey(date)] = name;
        }
    }

    function addFixedHoliday(holidays, actualYear, displayYear, month, day, name) {
        const actualDate = new Date(actualYear, month - 1, day);
        addHoliday(holidays, actualDate, name, displayYear);

        const observedDate = new Date(actualDate);
        if (observedDate.getDay() === 6) {
            observedDate.setDate(observedDate.getDate() - 1);
        } else if (observedDate.getDay() === 0) {
            observedDate.setDate(observedDate.getDate() + 1);
        }
        if (observedDate.getTime() !== actualDate.getTime()) {
            addHoliday(holidays, observedDate, name + ' (Observed)', displayYear);
        }
    }

    function nthWeekday(year, month, weekday, occurrence) {
        const firstDay = new Date(year, month - 1, 1);
        const day = 1 + ((weekday - firstDay.getDay() + 7) % 7) + (7 * (occurrence - 1));
        return new Date(year, month - 1, day);
    }

    function lastWeekday(year, month, weekday) {
        const lastDay = new Date(year, month, 0);
        const day = lastDay.getDate() - ((lastDay.getDay() - weekday + 7) % 7);
        return new Date(year, month - 1, day);
    }

    function forYear(year) {
        const holidays = Object.create(null);

        // Adjacent years include observed New Year's Day dates that fall on December 31.
        for (let actualYear = year - 1; actualYear <= year + 1; actualYear += 1) {
            [
                [1, 1, "New Year's Day"],
                [6, 19, 'Juneteenth'],
                [7, 4, 'Independence Day'],
                [11, 11, 'Veterans Day'],
                [12, 25, 'Christmas Day']
            ].forEach(function (holiday) {
                addFixedHoliday(holidays, actualYear, year, holiday[0], holiday[1], holiday[2]);
            });
        }

        [
            [nthWeekday(year, 1, 1, 3), 'Martin Luther King Jr. Day'],
            [nthWeekday(year, 2, 1, 3), "Washington's Birthday"],
            [lastWeekday(year, 5, 1), 'Memorial Day'],
            [nthWeekday(year, 9, 1, 1), 'Labor Day'],
            [nthWeekday(year, 10, 1, 2), 'Columbus Day'],
            [nthWeekday(year, 11, 4, 4), 'Thanksgiving Day']
        ].forEach(function (holiday) {
            addHoliday(holidays, holiday[0], holiday[1], year);
        });

        return holidays;
    }

    global.McHouseFederalHolidays = { forYear: forYear };
}(window));
