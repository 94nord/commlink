import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, MessageSquare, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';
import BookingDialog, { type BookingDraft } from './booking-dialog';
import { formatDay } from './format';
import { type CalendarBooking, type CalendarColumn, type InvitationCalendarDay, type InvitationDetail } from './types';

/** Pixels per minute in the day grid. */
const SCALE = 1.2;

/** A dragged booking lands on this grid, in minutes. */
const SNAP = 5;

/** The booking being dragged, and where in it it was picked up. */
interface Drag {
    booking: CalendarBooking;
    /** Minutes between the booking's start and the grab point. */
    grab: number;
}

/** Where a dragged booking would land if dropped now. */
interface DropTarget {
    staffId: number;
    start: number;
}

function minutesOf(clock: string): number {
    const [hours, minutes] = clock.split(':').map(Number);
    return hours * 60 + minutes;
}

function clockOf(minutes: number): string {
    return `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
}

/** Whole hours spanning everything shown on the day, 08–16 when it is empty. */
function rangeOf(columns: CalendarColumn[]): [number, number] {
    const starts: number[] = [];
    const ends: number[] = [];

    for (const column of columns) {
        for (const span of [...column.windows, ...column.breaks]) {
            starts.push(minutesOf(span.starts_at));
            ends.push(minutesOf(span.ends_at));
        }
        for (const span of [...column.bookings, ...column.busy]) {
            starts.push(minutesOf(span.start));
            ends.push(minutesOf(span.end));
        }
    }

    if (starts.length === 0) return [8 * 60, 16 * 60];

    return [Math.floor(Math.min(...starts) / 60) * 60, Math.ceil(Math.max(...ends) / 60) * 60];
}

/**
 * Kalender — docs/invitations-plan.md, "After sending". One day at a time,
 * one column per inspector: their bookings on this invitation as blocks,
 * free times as dashed rows, breaks and other invitations' bookings shaded.
 * Clicking a free time books someone there; clicking a booking opens it;
 * dragging one to another time or inspector moves it, through the same
 * dialog as "Flyt", so whether the customer is told is still a choice.
 * On a phone the columns become one list per inspector.
 */
export default function CalendarTab({ invitation }: { invitation: InvitationDetail }) {
    const { t, i18n } = useTranslation('invitations');
    const queryClient = useQueryClient();
    const [date, setDate] = useState<string | null>(null);
    const [draft, setDraft] = useState<BookingDraft | null>(null);
    const [opened, setOpened] = useState<{ booking: CalendarBooking; staff: string } | null>(null);
    const [drag, setDrag] = useState<Drag | null>(null);
    const [target, setTarget] = useState<DropTarget | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: ['invitation-calendar', invitation.id, date],
        queryFn: () => api.get<{ calendar: InvitationCalendarDay }>(`/api/invitations/${invitation.id}/calendar${date ? `?date=${date}` : ''}`),
        placeholderData: keepPreviousData,
    });
    const calendar = data?.calendar;

    const settle = (result: { invitation: InvitationDetail }) => {
        queryClient.setQueryData(['invitation', invitation.id], { invitation: result.invitation });
        queryClient.invalidateQueries({ queryKey: ['invitation-calendar', invitation.id] });
        queryClient.invalidateQueries({ queryKey: ['invitations'] });
    };

    if (isLoading || !calendar) {
        return <Skeleton className="h-96 w-full rounded-xl" />;
    }

    const index = calendar.dates.indexOf(calendar.date);
    const previous = index > 0 ? calendar.dates[index - 1] : null;
    const next = index >= 0 && index < calendar.dates.length - 1 ? calendar.dates[index + 1] : null;
    const staff = calendar.staff.filter((column) => column.on_schedule).map(({ id, name }) => ({ id, name }));
    const [from, to] = rangeOf(calendar.staff);

    const book = (staffId: number | null, time: string) =>
        setDraft({ booking: null, recipientId: null, staffId, date: calendar.date, time, minutes: calendar.visit_minutes });

    const endDrag = () => {
        setDrag(null);
        setTarget(null);
    };
    const drop = (staffId: number, start: number) => {
        if (!drag) return;
        const { booking } = drag;
        const from = calendar.staff.find((member) => member.bookings.some((b) => b.id === booking.id));
        endDrag();
        // Dropped where it already was: nothing to move.
        if (from?.id === staffId && minutesOf(booking.start) === start) return;
        setDraft({
            booking,
            recipientId: booking.recipient_id,
            staffId,
            date: booking.date,
            time: clockOf(start),
            minutes: booking.minutes,
        });
    };

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-1">
                    <Button
                        variant="outline"
                        size="icon"
                        aria-label={t('calendar_previous_day')}
                        disabled={!previous}
                        onClick={() => setDate(previous)}
                    >
                        <ChevronLeft className="h-4 w-4" />
                    </Button>
                    <h2 className="min-w-36 text-center font-medium" aria-live="polite">
                        {formatDay(calendar.date, i18n.language)}
                    </h2>
                    <Button variant="outline" size="icon" aria-label={t('calendar_next_day')} disabled={!next} onClick={() => setDate(next)}>
                        <ChevronRight className="h-4 w-4" />
                    </Button>
                </div>
                <Button variant="outline" onClick={() => book(null, calendar.staff[0]?.windows[0]?.starts_at ?? '10:00')}>
                    <Plus className="h-4 w-4" />
                    {t('calendar_book_custom')}
                </Button>
            </div>

            {calendar.staff.length === 0 ? (
                <p className="text-muted-foreground text-sm">{t('calendar_no_staff')}</p>
            ) : (
                <>
                    {/* Wide screens: the day as a grid. */}
                    <div className="hidden overflow-x-auto rounded-xl border sm:block">
                        <div className="flex min-w-fit">
                            <div className="w-14 shrink-0 border-r">
                                <div className="h-10 border-b" />
                                <div className="relative" style={{ height: (to - from) * SCALE }}>
                                    {Array.from({ length: (to - from) / 60 }, (_, hour) => (
                                        <span
                                            key={hour}
                                            className="text-muted-foreground absolute right-2 text-xs tabular-nums"
                                            style={{ top: hour * 60 * SCALE - 6 }}
                                        >
                                            {hour > 0 ? clockOf(from + hour * 60) : ''}
                                        </span>
                                    ))}
                                </div>
                            </div>
                            {calendar.staff.map((column) => (
                                <DayColumn
                                    key={column.id}
                                    column={column}
                                    from={from}
                                    to={to}
                                    visitMinutes={calendar.visit_minutes}
                                    onFree={(time) => book(column.id, time)}
                                    onBooking={(booking) => setOpened({ booking, staff: column.name })}
                                    drag={drag}
                                    target={target?.staffId === column.id ? target.start : null}
                                    onDragStart={setDrag}
                                    onDragEnd={endDrag}
                                    onHover={(start) => setTarget(start === null ? null : { staffId: column.id, start })}
                                    onDrop={(start) => drop(column.id, start)}
                                />
                            ))}
                        </div>
                    </div>

                    {/* Phones: a list per inspector. */}
                    <div className="space-y-4 sm:hidden">
                        {calendar.staff.map((column) => (
                            <DayList
                                key={column.id}
                                column={column}
                                onFree={(time) => book(column.id, time)}
                                onBooking={(booking) => setOpened({ booking, staff: column.name })}
                            />
                        ))}
                    </div>
                </>
            )}

            <BookingDialog invitation={invitation} staff={staff} initial={draft} onOpenChange={(open) => !open && setDraft(null)} onDone={settle} />

            {opened && (
                <BookingPanel
                    invitation={invitation}
                    booking={opened.booking}
                    staffName={opened.staff}
                    onClose={() => setOpened(null)}
                    onMove={() => {
                        const booking = opened.booking;
                        const column = calendar.staff.find((member) => member.bookings.some((b) => b.id === booking.id));
                        setOpened(null);
                        setDraft({
                            booking,
                            recipientId: booking.recipient_id,
                            staffId: column?.on_schedule ? column.id : (staff[0]?.id ?? null),
                            date: booking.date,
                            time: booking.start,
                            minutes: booking.minutes,
                        });
                    }}
                    onCancelled={settle}
                />
            )}
        </div>
    );
}

function DayColumn({
    column,
    from,
    to,
    visitMinutes,
    onFree,
    onBooking,
    drag,
    target,
    onDragStart,
    onDragEnd,
    onHover,
    onDrop,
}: {
    column: CalendarColumn;
    from: number;
    to: number;
    visitMinutes: number;
    onFree: (time: string) => void;
    onBooking: (booking: CalendarBooking) => void;
    drag: Drag | null;
    /** The start a dragged booking would land on in this column, if over it. */
    target: number | null;
    onDragStart: (drag: Drag) => void;
    onDragEnd: () => void;
    onHover: (start: number | null) => void;
    onDrop: (start: number) => void;
}) {
    const { t } = useTranslation('invitations');
    const place = (start: string, end: string) => ({
        top: (minutesOf(start) - from) * SCALE,
        height: Math.max((minutesOf(end) - minutesOf(start)) * SCALE, 16),
    });
    // An inspector off the schedule cannot be booked, so nothing lands here.
    const accepts = drag !== null && column.on_schedule;

    /** The snapped start under the pointer, kept inside the day shown. */
    const startAt = (event: React.DragEvent<HTMLDivElement>) => {
        if (!drag) return null;
        const offset = (event.clientY - event.currentTarget.getBoundingClientRect().top) / SCALE;
        const raw = from + offset - drag.grab;
        const snapped = Math.round(raw / SNAP) * SNAP;
        return Math.min(Math.max(snapped, from), to - drag.booking.minutes);
    };

    return (
        <section className="w-52 shrink-0 border-r last:border-r-0" aria-label={column.name}>
            <h3 className="flex h-10 items-center border-b px-2 text-sm font-medium">
                {column.name}
                {!column.on_schedule && <span className="text-muted-foreground ml-1 text-xs">({t('calendar_off_schedule')})</span>}
            </h3>
            <div
                className={cn('bg-muted/40 relative', accepts && 'outline-primary/40 outline-1 -outline-offset-1 outline-dashed')}
                style={{ height: (to - from) * SCALE }}
                onDragOver={(event) => {
                    if (!accepts) return;
                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'move';
                    const start = startAt(event);
                    if (start !== target) onHover(start);
                }}
                onDragLeave={(event) => {
                    if (!event.currentTarget.contains(event.relatedTarget as Node | null)) onHover(null);
                }}
                onDrop={(event) => {
                    if (!accepts) return;
                    event.preventDefault();
                    const start = startAt(event);
                    if (start !== null) onDrop(start);
                }}
            >
                {Array.from({ length: (to - from) / 60 }, (_, hour) => (
                    <div key={hour} className="absolute inset-x-0 border-t border-dashed opacity-60" style={{ top: hour * 60 * SCALE }} />
                ))}
                {column.windows.map((window, i) => (
                    <div key={`w${i}`} className="bg-background absolute inset-x-0" style={place(window.starts_at, window.ends_at)} />
                ))}
                {column.breaks.map((span, i) => (
                    <div
                        key={`b${i}`}
                        className="text-muted-foreground absolute inset-x-0 bg-[repeating-linear-gradient(45deg,transparent,transparent_4px,var(--color-muted)_4px,var(--color-muted)_8px)] px-2 text-xs"
                        style={place(span.starts_at, span.ends_at)}
                    >
                        {t('calendar_break')}
                    </div>
                ))}
                {column.busy.map((span, i) => (
                    <div
                        key={`o${i}`}
                        className="bg-muted text-muted-foreground absolute inset-x-1 rounded-md px-2 text-xs"
                        style={place(span.start, span.end)}
                    >
                        {t('calendar_busy')}
                    </div>
                ))}
                {column.free.map((slot) => (
                    <button
                        key={slot.starts_at}
                        type="button"
                        onClick={() => onFree(slot.start)}
                        className="text-muted-foreground hover:border-primary hover:text-foreground focus-visible:ring-ring absolute inset-x-1 rounded-md border border-dashed px-2 text-left text-xs focus-visible:ring-2 focus-visible:outline-none"
                        style={place(slot.start, clockOf(minutesOf(slot.start) + visitMinutes))}
                        aria-label={t('calendar_free_at', { time: slot.start, name: column.name })}
                    >
                        {slot.start} · {t('calendar_free')}
                    </button>
                ))}
                {column.bookings.map((booking) => (
                    <button
                        key={booking.id}
                        type="button"
                        draggable
                        onDragStart={(event) => {
                            event.dataTransfer.effectAllowed = 'move';
                            // Firefox starts no drag without some data set.
                            event.dataTransfer.setData('text/plain', String(booking.id));
                            const grab = (event.clientY - event.currentTarget.getBoundingClientRect().top) / SCALE;
                            onDragStart({ booking, grab });
                        }}
                        onDragEnd={onDragEnd}
                        onClick={() => onBooking(booking)}
                        className={cn(
                            'bg-primary text-primary-foreground focus-visible:ring-ring absolute inset-x-1 cursor-grab overflow-hidden rounded-md px-2 py-0.5 text-left text-xs shadow-sm focus-visible:ring-2 focus-visible:outline-none active:cursor-grabbing',
                            drag?.booking.id === booking.id && 'opacity-40',
                        )}
                        style={place(booking.start, booking.end)}
                    >
                        <span className="font-medium">{booking.start}</span> {booking.name ?? t('erased_customer')}
                        {booking.address && <span className="block truncate opacity-80">{booking.address}</span>}
                    </button>
                ))}
                {drag && target !== null && (
                    // Where it lands: drawn over the rest, never in the way of the drop.
                    <div
                        className="border-primary bg-primary/15 pointer-events-none absolute inset-x-1 rounded-md border-2 border-dashed px-2 py-0.5 text-xs font-medium"
                        style={place(clockOf(target), clockOf(target + drag.booking.minutes))}
                        aria-hidden
                    >
                        {clockOf(target)}
                    </div>
                )}
            </div>
        </section>
    );
}

function DayList({
    column,
    onFree,
    onBooking,
}: {
    column: CalendarColumn;
    onFree: (time: string) => void;
    onBooking: (booking: CalendarBooking) => void;
}) {
    const { t } = useTranslation('invitations');
    const rows = [
        ...column.bookings.map((booking) => ({ start: booking.start, booking })),
        ...column.free.map((slot) => ({ start: slot.start, booking: null })),
    ].sort((a, b) => a.start.localeCompare(b.start));

    return (
        <section aria-label={column.name}>
            <h3 className="mb-1 text-sm font-medium">{column.name}</h3>
            {rows.length === 0 ? (
                <p className="text-muted-foreground text-sm">{t('calendar_nothing')}</p>
            ) : (
                <ul className="divide-y rounded-xl border">
                    {rows.map((row) => (
                        <li key={row.booking ? `b${row.booking.id}` : `f${row.start}`}>
                            <button
                                type="button"
                                onClick={() => (row.booking ? onBooking(row.booking) : onFree(row.start))}
                                className={cn('flex w-full gap-3 px-3 py-2 text-left text-sm', !row.booking && 'text-muted-foreground')}
                            >
                                <span className="w-12 tabular-nums">{row.start}</span>
                                <span>{row.booking ? (row.booking.name ?? t('erased_customer')) : t('calendar_free')}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/** A booking opened from the calendar: who, where, who booked it — and what can be done. */
function BookingPanel({
    invitation,
    booking,
    staffName,
    onClose,
    onMove,
    onCancelled,
}: {
    invitation: InvitationDetail;
    booking: CalendarBooking;
    staffName: string;
    onClose: () => void;
    onMove: () => void;
    onCancelled: (result: { invitation: InvitationDetail }) => void;
}) {
    const { t, i18n } = useTranslation('invitations');
    const [cancelling, setCancelling] = useState(false);
    const [notify, setNotify] = useState(true);
    const [error, setError] = useState<string | undefined>();

    const cancel = useMutation({
        mutationFn: () => api.post<{ invitation: InvitationDetail }>(`/api/invitations/${invitation.id}/bookings/${booking.id}/cancel`, { notify }),
        onSuccess: (result) => {
            onCancelled(result);
            onClose();
        },
        onError: (err) => {
            if (!(err instanceof ApiError)) throw err;
            setError(Object.values(err.errors)[0]?.[0] ?? err.message);
        },
    });

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{booking.name ?? t('erased_customer')}</DialogTitle>
                    <DialogDescription>
                        {formatDay(booking.date, i18n.language)} · {booking.start}–{booking.end} · {staffName}
                    </DialogDescription>
                </DialogHeader>

                <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                    <dt className="text-muted-foreground">{t('calendar_address')}</dt>
                    <dd>{booking.address ?? '—'}</dd>
                    <dt className="text-muted-foreground">{t('calendar_booked_by')}</dt>
                    <dd>{booking.booked_by ?? t('calendar_booked_by_recipient')}</dd>
                </dl>

                {cancelling ? (
                    <div className="space-y-3 rounded-lg border p-3">
                        <p className="text-sm">{t('calendar_cancel_confirm')}</p>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={notify} onCheckedChange={(checked) => setNotify(checked === true)} />
                            {t('calendar_notify')}
                        </label>
                        <InputError message={error} />
                        <div className="flex justify-end gap-2">
                            <Button variant="outline" onClick={() => setCancelling(false)} disabled={cancel.isPending}>
                                {t('cancel')}
                            </Button>
                            <Button variant="destructive" onClick={() => cancel.mutate()} disabled={cancel.isPending}>
                                {t('calendar_cancel_booking')}
                            </Button>
                        </div>
                    </div>
                ) : (
                    <DialogFooter className="flex-wrap gap-2 sm:justify-start">
                        <Button onClick={onMove}>{t('calendar_move_or_change')}</Button>
                        <Button variant="outline" onClick={() => setCancelling(true)}>
                            {t('calendar_cancel_booking')}
                        </Button>
                        {booking.conversation_id !== null && (
                            <Button asChild variant="ghost">
                                <Link to={`/inbox/${booking.conversation_id}`}>
                                    <MessageSquare className="h-4 w-4" />
                                    {t('open_conversation')}
                                </Link>
                            </Button>
                        )}
                    </DialogFooter>
                )}
            </DialogContent>
        </Dialog>
    );
}
