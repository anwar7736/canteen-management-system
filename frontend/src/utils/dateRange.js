function getDhakaDateParts() {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Dhaka',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(new Date());
    const dateParts = {};
    parts.forEach(({type, value}) => {
        dateParts[type] = value;
    });
    return dateParts;
}

export function getCurrentMonthDateRange() {
    const {year, month, day} = getDhakaDateParts();
    return {
        from_date: `${year}-${month}-01`,
        to_date: `${year}-${month}-${day}`,
    };
}

export function getCurrentMonthPeriod() {
    const {year, month} = getDhakaDateParts();
    return `${year}-${month}`;
}
