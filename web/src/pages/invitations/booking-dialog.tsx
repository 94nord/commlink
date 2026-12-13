import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useMutation } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { type CalendarBooking, type InvitationDetail } from './types';

const ANY_STAFF = 'any';

/** What the dialog opens with: a free time clicked, "Book custom tid", or a booking to move. */
export interface BookingDraft {
    /** Set when moving: the booking, and so its recipient. */
    booking: CalendarBooking | null;
    recipientId: number | null;
    staffId: number | null;
    date: string;
    time: string;
    minutes: number;
}

/**
 * Book a recipient by hand, or move a booking — to another time, length or
 * inspector (docs/invitations-plan.md, "Kalender"). The time is a local date
 * and time the server reads in the schedule's zone (decision 37), and "Send
 * besked til beboeren" is ticked by default (decision 26).
 */
export default function BookingDialog({
    invitation,
    staff,
    initial,
    onOpenChange,
    onDone,
}: {
    invitation: InvitationDetail;
    staff: { id: number; name: string }[];
    initial: BookingDraft | null;
    onOpenChange: (open: boolean) => void;
    onDone: (result: { invitation: InvitationDetail }) => void;
}) {
    const { t } = useTranslation('invitations');
    const [form, setForm] = useState<BookingDraft | null>(initial);
    const [notify, setNotify] = useState(true);
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    useEffect(() => {
        setForm(initial);
        setNotify(true);
        setErrors({});
    }, [initial]);

    // Who can be booked: on the invitation, not removed, without a time yet.
    const unbooked = invitation.recipients.filter((recipient) => recipient.status !== 'removed' && recipient.booking === null);

    const save = useMutation({
        mutationFn: (draft: BookingDraft) => {
            const payload = {
                date: draft.date,
                time: draft.time,
                minutes: draft.minutes,
                staff_id: draft.staffId,
                notify,
            };
            return draft.booking
                ? api.put<{ invitation: InvitationDetail }>(`/api/invitations/${invitation.id}/bookings/${draft.booking.id}`, payload)
                : api.post<{ invitation: InvitationDetail }>(`/api/invitations/${invitation.id}/bookings`, {
                      ...payload,
                      recipient_id: draft.recipientId,
                  });
        },
        onSuccess: (result) => {
            onDone(result);
            onOpenChange(false);
        },
        onError: (err) => {
            if (!(err instanceof ApiError)) throw err;
            setErrors(err.errors);
        },
    });

    if (!form) return null;

    const moving = form.booking !== null;
    const set = (change: Partial<BookingDraft>) => setForm({ ...form, ...change });
    const general = errors.starts_at?.[0] ?? errors.recipient_id?.[0] ?? errors.invitation?.[0];

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {moving ? t('calendar_move_title', { name: form.booking?.name ?? t('erased_customer') }) : t('calendar_book_title')}
                    </DialogTitle>
                    <DialogDescription>{t('calendar_book_help')}</DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save.mutate(form);
                    }}
                >
                    {!moving && (
                        <div className="space-y-1.5">
                            <Label htmlFor="booking-recipient">{t('calendar_recipient')}</Label>
                            <Select
                                value={form.recipientId ? String(form.recipientId) : ''}
                                onValueChange={(value) => set({ recipientId: Number(value) })}
                            >
                                <SelectTrigger id="booking-recipient">
                                    <SelectValue placeholder={t('calendar_pick_recipient')} />
                                </SelectTrigger>
                                <SelectContent>
                                    {unbooked.map((recipient) => (
                                        <SelectItem key={recipient.id} value={String(recipient.id)}>
                                            {recipient.name ?? t('erased_customer')}
                                            {recipient.address ? ` · ${recipient.address}` : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {unbooked.length === 0 && <p className="text-muted-foreground text-sm">{t('calendar_everyone_booked')}</p>}
                        </div>
                    )}

                    <div className="space-y-1.5">
                        <Label htmlFor="booking-staff">{t('calendar_inspector')}</Label>
                        <Select
                            value={form.staffId ? String(form.staffId) : ANY_STAFF}
                            onValueChange={(value) => set({ staffId: value === ANY_STAFF ? null : Number(value) })}
                        >
                            <SelectTrigger id="booking-staff">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {!moving && <SelectItem value={ANY_STAFF}>{t('calendar_any_inspector')}</SelectItem>}
                                {staff.map((member) => (
                                    <SelectItem key={member.id} value={String(member.id)}>
                                        {member.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.staff_id?.[0]} />
                    </div>

                    <div className="grid grid-cols-3 gap-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="booking-date">{t('calendar_date')}</Label>
                            <Input id="booking-date" type="date" required value={form.date} onChange={(e) => set({ date: e.target.value })} />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="booking-time">{t('calendar_time')}</Label>
                            <Input id="booking-time" type="time" required value={form.time} onChange={(e) => set({ time: e.target.value })} />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="booking-minutes">{t('calendar_minutes')}</Label>
                            <Input
                                id="booking-minutes"
                                type="number"
                                min={5}
                                max={720}
                                step={5}
                                required
                                value={form.minutes}
                                onChange={(e) => set({ minutes: Number(e.target.value) })}
                            />
                        </div>
                    </div>
                    <InputError message={errors.date?.[0] ?? errors.time?.[0] ?? errors.minutes?.[0]} />

                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox checked={notify} onCheckedChange={(checked) => setNotify(checked === true)} />
                        {t('calendar_notify')}
                    </label>

                    <InputError message={general} />

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('cancel')}
                        </Button>
                        <Button type="submit" disabled={save.isPending || (!moving && form.recipientId === null)}>
                            {moving ? t('calendar_move') : t('calendar_book')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
