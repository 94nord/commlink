import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatDay, formatTime } from './format';
import ScheduleStep from './steps/schedule-step';
import { type Draft, emptyDraft, type InvitationDetail, type InvitationOptions, type OutsideBooking, type Preview } from './types';

interface ScheduleEffect {
    free_before: number;
    free_after: number;
    outside: OutsideBooking[];
}

/**
 * Tidsplan — the form's schedule step for an invitation that has gone out
 * (docs/invitations-plan.md, decision 15). Free times adapt at once when it
 * is saved; bookings never move. Saving first shows what the change does:
 * "Giver 6 færre tider · 2 bookinger ligger uden for tidsrummet".
 */
export default function ScheduleTab({ invitation }: { invitation: InvitationDetail }) {
    const { t, i18n } = useTranslation('invitations');
    const queryClient = useQueryClient();

    const saved = useCallback(
        (): Draft => ({
            ...emptyDraft(),
            title: invitation.title,
            subject: invitation.subject ?? '',
            body_html: invitation.body_html ?? '',
            deadline: invitation.deadline,
            schedule: invitation.schedule ?? emptyDraft().schedule,
        }),
        [invitation],
    );
    const [draft, setDraft] = useState<Draft>(saved);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [effect, setEffect] = useState<ScheduleEffect | null>(null);
    const [savedNotice, setSavedNotice] = useState(false);
    const update = useCallback((change: Partial<Draft>) => {
        setSavedNotice(false);
        setDraft((current) => ({ ...current, ...change }));
    }, []);
    const dirty = JSON.stringify({ s: draft.schedule, d: draft.deadline }) !== JSON.stringify({ s: invitation.schedule, d: invitation.deadline });

    const { data: options } = useQuery({
        queryKey: ['invitation-options'],
        queryFn: () => api.get<InvitationOptions>('/api/invitations/options'),
    });

    const debounced = useDebouncedValue(draft, 400);
    const { data: preview } = useQuery({
        queryKey: ['invitation-schedule-preview', invitation.id, debounced],
        queryFn: () => api.post<Preview>('/api/invitations/preview', { ...debounced, invitation_id: invitation.id }),
        placeholderData: keepPreviousData,
        retry: false,
    });

    const payload = () => ({ schedule: draft.schedule, deadline: draft.deadline });
    const onError = (err: unknown) => {
        setEffect(null);
        if (!(err instanceof ApiError)) throw err;
        setErrors(err.errors);
    };

    const check = useMutation({
        mutationFn: () => api.post<ScheduleEffect>(`/api/invitations/${invitation.id}/schedule/preview`, payload()),
        onSuccess: (result) => {
            setErrors({});
            setEffect(result);
        },
        onError,
    });

    const save = useMutation({
        mutationFn: () => api.put<{ invitation: InvitationDetail }>(`/api/invitations/${invitation.id}/schedule`, payload()),
        onSuccess: (result) => {
            queryClient.setQueryData(['invitation', invitation.id], { invitation: result.invitation });
            // What the server stored, in its order, so the form is clean again.
            setDraft((current) => ({ ...current, schedule: result.invitation.schedule ?? current.schedule, deadline: result.invitation.deadline }));
            queryClient.invalidateQueries({ queryKey: ['invitation-calendar', invitation.id] });
            queryClient.invalidateQueries({ queryKey: ['invitations'] });
            setEffect(null);
            setErrors({});
            setSavedNotice(true);
        },
        onError,
    });

    if (!options) {
        return <Skeleton className="h-96 w-full rounded-xl" />;
    }

    const change = effect ? effect.free_after - effect.free_before : 0;

    return (
        <div className="space-y-4">
            {savedNotice && !dirty && (
                <Alert role="status">
                    <AlertDescription>{t('schedule_saved')}</AlertDescription>
                </Alert>
            )}

            <ScheduleStep draft={draft} update={update} preview={preview} options={options} errors={errors} />

            <InputError message={errors.invitation?.[0]} />

            <div className="flex justify-end gap-2">
                <Button variant="outline" disabled={!dirty || save.isPending} onClick={() => setDraft(saved())}>
                    {t('schedule_reset')}
                </Button>
                <Button disabled={!dirty || check.isPending} onClick={() => check.mutate()}>
                    {t('schedule_save')}
                </Button>
            </div>

            <Dialog open={effect !== null} onOpenChange={(open) => !open && setEffect(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('schedule_effect_title')}</DialogTitle>
                        <DialogDescription>{t('schedule_effect_help')}</DialogDescription>
                    </DialogHeader>
                    {effect && (
                        <div className="space-y-2 text-sm">
                            <p>
                                {change < 0
                                    ? t('schedule_effect_fewer', { count: -change })
                                    : change > 0
                                      ? t('schedule_effect_more', { count: change })
                                      : t('schedule_effect_same')}
                                {' · '}
                                {t('schedule_effect_free', { count: effect.free_after })}
                            </p>
                            {effect.outside.length > 0 && (
                                <div>
                                    <p className="font-medium">{t('outside_count', { count: effect.outside.length })}</p>
                                    <ul className="text-muted-foreground list-disc pl-5">
                                        {effect.outside.map((booking) => (
                                            <OutsideItem key={booking.id} booking={booking} timezone={invitation.timezone} language={i18n.language} />
                                        ))}
                                    </ul>
                                    <p className="text-muted-foreground mt-1">{t('outside_stay')}</p>
                                </div>
                            )}
                        </div>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setEffect(null)} disabled={save.isPending}>
                            {t('cancel')}
                        </Button>
                        <Button onClick={() => save.mutate()} disabled={save.isPending}>
                            {t('schedule_confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

/** "Ole Madsen · tir. 12. jan. 10.00 · Mads" */
export function OutsideItem({ booking, timezone, language }: { booking: OutsideBooking; timezone: string; language: string }) {
    return (
        <li>
            {[booking.name, `${formatDay(booking.date, language)} ${formatTime(booking.starts_at, timezone, language)}`, booking.staff]
                .filter(Boolean)
                .join(' · ')}
        </li>
    );
}
