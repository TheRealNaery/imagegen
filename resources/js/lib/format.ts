const relative = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['second', 60],
    ['minute', 60],
    ['hour', 24],
    ['day', 7],
    ['week', 4.35],
    ['month', 12],
    ['year', Number.POSITIVE_INFINITY],
];

/** "3 minutes ago", from an ISO 8601 timestamp. */
export function timeAgo(iso: string, now: Date = new Date()): string {
    let amount = (new Date(iso).getTime() - now.getTime()) / 1000;

    for (const [unit, size] of steps) {
        if (Math.abs(amount) < size) {
            return relative.format(Math.round(amount), unit);
        }

        amount /= size;
    }

    return relative.format(Math.round(amount), 'year');
}

/** A full local date and time, for a title attribute. */
export function dateTime(iso: string): string {
    return new Date(iso).toLocaleString();
}

/** Token counts with thousands separators; a range when min and max differ. */
export function tokenRange(min: number, max: number): string {
    return min === max
        ? min.toLocaleString()
        : `${min.toLocaleString()}–${max.toLocaleString()}`;
}

/**
 * The number of characters as Pixelforge and the server (PHP's mb_strlen) count them:
 * Unicode code points. Code points are what we want here, so the 4,000-character limit
 * shown in the form matches the one enforced, emoji included.
 */
export function characterCount(text: string): number {
    // oxlint-disable-next-line typescript/no-misused-spread -- code points on purpose, see above
    return [...text].length;
}
