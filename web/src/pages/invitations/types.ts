/**
 * Invitations as the API speaks them (server: InvitationController,
 * InvitationDraftRequest). Times are wall-clock in the invitation's zone:
 * dates `YYYY-MM-DD`, times `HH:mm`, the deadline `YYYY-MM-DDTHH:mm`.
 */

export type InvitationStatus = 'draft' | 'sent' | 'closed';

export interface InvitationListItem {
    id: number;
    title: string;
    status: InvitationStatus;
    /** ISO 8601 with the invitation zone's offset. */
    deadline_at: string | null;
    timezone: string;
    recipients_count: number;
    booked_count: number;
    /** Recipients whose email could not be sent. */
    failed_count: number;
    sent_at: string | null;
    updated_at: string;
}

/** A window or a break. `staff_id` set means one person's own (an exception). */
export interface TimeRow {
    date: string | null;
    starts_at: string;
    ends_at: string;
    staff_id: number | null;
}

export interface DraftSchedule {
    visit_minutes: number;
    gap_minutes: number;
    rounding_minutes: 0 | 15 | 30 | 60;
    notice_hours: number;
    /** In tie-break order. */
    staff_ids: number[];
    days: (TimeRow & { date: string })[];
    breaks: TimeRow[];
}

/** A customer from the list, or a new person (created when sent). */
export interface DraftRecipient {
    customer_id: number | null;
    email: string | null;
    name: string | null;
    address: string | null;
}

export interface Draft {
    title: string;
    subject: string;
    body_html: string;
    deadline: string | null;
    schedule: DraftSchedule;
    recipients: DraftRecipient[];
}

export interface SavedInvitation extends Omit<Draft, 'schedule'> {
    id: number;
    status: InvitationStatus;
    timezone: string;
    schedule: DraftSchedule | null;
}

export type RecipientStatus = 'customer' | 'existing' | 'new' | 'duplicate' | 'invalid';

export interface PreviewWarning {
    code:
        | 'too_few_times'
        | 'deadline_after_first_day'
        | 'deadline_placeholder_without_deadline'
        | 'unknown_placeholders'
        | 'missing_emails'
        | 'missing_addresses'
        | 'no_email_address';
    free?: number;
    recipients?: number;
    count?: number;
    placeholders?: string[];
}

export interface Preview {
    counts: { staff: number; free: number; recipients: number; enough: boolean };
    days: { date: string; times: { time: string; free: number }[] }[];
    default_deadline: string | null;
    warnings: PreviewWarning[];
    /** One per draft recipient row, in the same order. */
    recipients: { status: RecipientStatus; customer: { id: number; name: string } | null; errors: string[] }[];
    email: { subject: string; html: string };
}

export interface InvitationOptions {
    staff: { id: number; name: string }[];
    timezone: string;
    placeholders: string[];
    has_email_address: boolean;
}

export function emptyDraft(): Draft {
    return {
        title: '',
        subject: '',
        body_html: '',
        deadline: null,
        schedule: {
            visit_minutes: 45,
            gap_minutes: 0,
            rounding_minutes: 15,
            notice_hours: 24,
            staff_ids: [],
            days: [],
            breaks: [],
        },
        recipients: [],
    };
}

/** Where one recipient's email stands. `removed`: taken off after sending. */
export type RecipientSendStatus = 'pending' | 'sent' | 'failed' | 'removed';

/** Read from their bookings: a live one, only cancelled ones, or none. */
export type BookingState = 'booked' | 'not_answered' | 'cancelled';

export interface InvitationRecipientDetail {
    id: number;
    customer_id: number | null;
    /** Null once the customer has been erased. */
    name: string | null;
    email: string | null;
    address: string | null;
    status: RecipientSendStatus;
    failure: string | null;
    booking_state: BookingState;
    /** Times are ISO 8601 with the invitation zone's offset. */
    booking: { starts_at: string; ends_at: string; staff: string | null } | null;
    conversation_id: number | null;
}

/** A sent (or closed) invitation, as its own page reads it. */
export interface InvitationDetail extends Omit<SavedInvitation, 'recipients'> {
    sent_at: string | null;
    closed_at: string | null;
    /** Null on a draft. Removed recipients are not counted. */
    counts: { recipients: number; booked: number; not_answered: number; cancelled: number; failed: number; free: number } | null;
    recipients: InvitationRecipientDetail[];
    /** Upcoming bookings the rules no longer cover (decision 15). */
    outside_bookings: OutsideBooking[];
}

/** A booking left outside the window by a rule change. It stays until moved. */
export interface OutsideBooking {
    id: number;
    name: string | null;
    starts_at: string;
    /** Local to the schedule, `YYYY-MM-DD`. */
    date: string;
    staff: string | null;
}

/** A booking on this invitation, as the calendar shows it. */
export interface CalendarBooking {
    id: number;
    recipient_id: number;
    /** Null once the customer has been erased. */
    name: string | null;
    address: string | null;
    conversation_id: number | null;
    /** The user who placed it last, or null when the recipient did. */
    booked_by: string | null;
    starts_at: string;
    ends_at: string;
    /** Local to the schedule: `YYYY-MM-DD`, `HH:mm`. */
    date: string;
    start: string;
    end: string;
    minutes: number;
}

export interface CalendarColumn {
    id: number;
    name: string;
    /** False for an inspector taken off the schedule who still holds bookings. */
    on_schedule: boolean;
    windows: { starts_at: string; ends_at: string }[];
    breaks: { starts_at: string; ends_at: string }[];
    bookings: CalendarBooking[];
    /** Booked on another invitation: why there is no free time, nothing more. */
    busy: { starts_at: string; ends_at: string; start: string; end: string }[];
    free: { starts_at: string; start: string }[];
}

/** One day of an invitation's calendar. Clock times are local to `timezone`. */
export interface InvitationCalendarDay {
    date: string;
    dates: string[];
    timezone: string;
    visit_minutes: number;
    staff: CalendarColumn[];
}
