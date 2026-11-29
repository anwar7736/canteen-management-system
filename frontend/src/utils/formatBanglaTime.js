export default function formatBanglaTime(time) {
    if (typeof time !== 'string') return time;

    const toBanglaDigits = (value) => String(value).replace(/\d/g, digit => '০১২৩৪৫৬৭৮৯'[Number(digit)]);
    const match = time.match(/^(\d{1,2}):(\d{2})(?::\d{2})?$/);
    if (!match) return toBanglaDigits(time);

    const hour = Number(match[1]);
    const minute = match[2];
    const period = hour < 4 || hour >= 20
        ? 'রাত'
        : hour < 12
            ? 'সকাল'
            : hour < 16
                ? 'দুপুর'
                : 'বিকাল';
    const displayHour = toBanglaDigits(hour % 12 || 12);
    const displayMinute = minute === '00' ? '' : ` ${toBanglaDigits(Number(minute))} মিনিট`;

    return `${period} ${displayHour}টা${displayMinute}`;
}
