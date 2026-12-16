/**
 * Dates shown in the invitation's own zone, never the browser's
 * (docs/invitations-plan.md, decision 36): the visit happens at the
 * apartment, wherever the reader is.
 */

function locale(language: string): string {
    return language.startsWith('da') ? 'da-DK' : 'en-GB';
}

/** "20. jan. 23.59" — an ISO instant shown in `timeZone`. */
export function formatDeadline(iso: string, timeZone: string, language: string): string {
    return new Intl.DateTimeFormat(locale(language), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone }).format(
        new Date(iso),
    );
}

/** "tir. 12. jan." — a wall-clock date (YYYY-MM-DD) as written. */
export function formatDay(date: string, language: string): string {
    // Noon UTC keeps the calendar date the same in any zone.
    return new Intl.DateTimeFormat(locale(language), { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }).format(
        new Date(`${date}T12:00:00Z`),
    );
}

/** "torsdag 17. december 2026" — a wall-clock date (YYYY-MM-DD) as written, in full. */
export function formatFullDay(date: string, language: string): string {
    return new Intl.DateTimeFormat(locale(language), { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(
        new Date(`${date}T12:00:00Z`),
    );
}

/** A wall-clock deadline (YYYY-MM-DDTHH:mm) as written. */
export function formatLocalDeadline(local: string, language: string): string {
    return new Intl.DateTimeFormat(locale(language), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'UTC' }).format(
        new Date(`${local}:00Z`),
    );
}

/** "10.00" — the clock time of an ISO instant in `timeZone`. */
export function formatTime(iso: string, timeZone: string, language: string): string {
    return new Intl.DateTimeFormat(locale(language), { hour: '2-digit', minute: '2-digit', timeZone }).format(new Date(iso));
}

/** "tirsdag 12. januar" — the long date of an ISO instant in `timeZone`. */
export function formatLongDay(iso: string, timeZone: string, language: string): string {
    return new Intl.DateTimeFormat(locale(language), { weekday: 'long', day: 'numeric', month: 'long', timeZone }).format(new Date(iso));
}
