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

export function getDhakaCurrentDate() {
    const {year, month, day} = getDhakaDateParts();
    return `${year}-${month}-${day}`;
}

export function getCurrentMonthDateRange() {
    const {year, month} = getDhakaDateParts();
    const lastDay = new Date(Date.UTC(Number(year), Number(month), 0)).getUTCDate();
    return {
        from_date: `${year}-${month}-01`,
        to_date: `${year}-${month}-${String(lastDay).padStart(2, '0')}`,
    };
}

export function getCurrentMonthPeriod() {
    const {year, month} = getDhakaDateParts();
    return `${year}-${month}`;
}
