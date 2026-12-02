/** A day, or a week of days, on the Stats page's charts, in the user's own time zone. */
export interface PeriodBucket {
    /** Its first moment. */
    start: Date;
    /** The first moment after it. */
    end: Date;
    /** "Tue 18 Nov", or "3 Nov – 9 Nov" for a week. */
    label: string;
    /** "18 Nov", for under its column. */
    tick: string;
}

const DAY_IN_MS = 24 * 60 * 60 * 1000;

/** Periods longer than this are drawn a week per column: more columns would be too thin to read. */
const MOST_DAILY_COLUMNS = 31;

function startOfDay(date: Date): Date {
    const day = new Date(date);
    day.setHours(0, 0, 0, 0);

    return day;
}

/** Moves by calendar days, so a day that is 23 or 25 hours long (clocks changing) still counts as one. */
function addDays(date: Date, days: number): Date {
    const moved = new Date(date);
    moved.setDate(moved.getDate() + days);

    return moved;
}

function dayAndMonth(date: Date): string {
    return date.toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
}

/**
 * The columns for a period that started at `since` and ran for `days` days: one per day, or one per seven days for
 * a long period. They cover every day the period touches, so everything the totals count lands in a column; the
 * period starts partway through its first day, so that first column holds a little less than a day.
 */
export function periodBuckets(since: string, days: number): PeriodBucket[] {
    const first = startOfDay(new Date(since));
    const afterLast = addDays(startOfDay(new Date(new Date(since).getTime() + days * DAY_IN_MS)), 1);
    const size = days > MOST_DAILY_COLUMNS ? 7 : 1;
    const buckets: PeriodBucket[] = [];

    // Counted back from today, so the newest column is always a full one.
    for (let end = afterLast; end > first; end = addDays(end, -size)) {
        const earliest = addDays(end, -size);
        const start = earliest < first ? first : earliest;
        const lastDay = addDays(end, -1);

        buckets.unshift({
            start,
            end,
            label:
                size === 1
                    ? start.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
                    : `${dayAndMonth(start)} – ${dayAndMonth(lastDay)}`,
            tick: dayAndMonth(start),
        });
    }

    return buckets;
}

/**
 * Adds up what happened in each column: values[column][series]. Anything outside the columns is left out.
 */
export function tallyPerBucket(buckets: PeriodBucket[], seriesCount: number, items: { at: string; series: number; value: number }[]): number[][] {
    const values = buckets.map(() => Array<number>(seriesCount).fill(0));

    for (const item of items) {
        const at = new Date(item.at);
        const column = buckets.findIndex((bucket) => at >= bucket.start && at < bucket.end);

        if (column !== -1 && item.series >= 0 && item.series < seriesCount) {
            values[column][item.series] += item.value;
        }
    }

    return values;
}

/** The next round number at or above a value (1, 2, 5, 10, 20, 50…), for the top of a chart's scale. */
export function niceCeiling(value: number): number {
    if (value <= 0) {
        return 1;
    }

    const magnitude = 10 ** Math.floor(Math.log10(value));
    const fraction = value / magnitude;

    return (fraction <= 1 ? 1 : fraction <= 2 ? 2 : fraction <= 5 ? 5 : 10) * magnitude;
}
