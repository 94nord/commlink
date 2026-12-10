import { api, ApiError } from '@/api/client';
import AppLogoIcon from '@/components/app-logo-icon';
import ConfirmDialog from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { usePageTitle } from '@/hooks/use-page-title';
import { cn } from '@/lib/utils';
import { formatDeadline, formatLongDay, formatTime } from '@/pages/invitations/format';
import { useMutation, useQuery } from '@tanstack/react-query';
import { CalendarCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useParams } from 'react-router-dom';

interface BookingPageState {
    corporation: { name: string; has_logo: boolean };
    address: string | null;
    timezone: string;
    visit_minutes: number;
    notice_hours: number;
    deadline_at: string | null;
    state: 'open' | 'after_deadline' | 'closed';
    booking: { starts_at: string; ends_at: string; can_change: boolean } | null;
    days: { date: string; times: string[] }[];
}

/**
 * The recipient's booking page, behind the link in their invitation
 * (docs/invitations-plan.md, slice 5). Like the upload page it asks for no
 * account: the token is the whole authority.
 *
 * Phone first — tapped from an email. One choice per screen: see the time
 * you have, or pick one. Every time is shown in the visit's zone, never the
 * phone's (decision 36).
 */
export default function BookingPage() {
    const { t, i18n } = useTranslation('booking');
    const { token } = useParams();
    const [choosing, setChoosing] = useState(false);
    const [picked, setPicked] = useState<string | null>(null);
    const [cancelling, setCancelling] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    usePageTitle(t('title'));

    const { data, isLoading, isError, refetch } = useQuery({
        queryKey: ['booking-page', token],
        queryFn: () => api.get<BookingPageState>(`/api/b/${token}`),
        retry: false,
    });

    const failed = (err: unknown) => {
        if (!(err instanceof ApiError)) throw err;
        // A time taken since the list was loaded: show the fresh list.
        setError(err.errors.starts_at?.[0] ? t('times_changed') : (Object.values(err.errors)[0]?.[0] ?? t('failed')));
        setPicked(null);
        refetch();
    };

    const book = useMutation({
        mutationFn: (startsAt: string) => api.post<BookingPageState>(`/api/b/${token}/booking`, { starts_at: startsAt }),
        onSuccess: () => {
            setNotice(data?.booking ? t('changed') : t('booked'));
            setError(null);
            setChoosing(false);
            setPicked(null);
            refetch();
        },
        onError: failed,
    });

    const cancel = useMutation({
        mutationFn: () => api.delete<BookingPageState>(`/api/b/${token}/booking`),
        onSuccess: () => {
            setNotice(t('cancelled'));
            setError(null);
            setCancelling(false);
            refetch();
        },
        onError: (err) => {
            setCancelling(false);
            failed(err);
        },
    });

    if (isLoading) {
        return (
            <Shell>
                <p className="text-muted-foreground text-sm">{t('loading')}</p>
            </Shell>
        );
    }

    // Unknown and expired links look the same: the server does not say which.
    if (isError || !data) {
        return (
            <Shell>
                <h1 className="text-xl font-semibold">{t('dead_link_title')}</h1>
                <p className="text-muted-foreground mt-2 text-sm">{t('dead_link_body')}</p>
            </Shell>
        );
    }

    const tz = data.timezone;
    const lang = i18n.language;
    const open = data.state === 'open';
    const showTimes = open && (data.booking === null || choosing);

    return (
        <Shell corporation={data.corporation} token={token}>
            <h1 className="text-xl font-semibold">{t('heading')}</h1>
            {data.address && <p className="text-muted-foreground mt-1">{data.address}</p>}

            {notice && (
                <p role="status" className="mt-4 rounded-md border border-emerald-600/40 bg-emerald-50 p-3 text-sm dark:bg-emerald-950">
                    {notice}
                </p>
            )}
            {error && (
                <p role="alert" className="mt-4 rounded-md border border-red-600/40 p-3 text-sm text-red-600 dark:text-red-400">
                    {error}
                </p>
            )}

            {data.booking && (
                <section aria-labelledby="your-time" className="mt-6 rounded-xl border p-4">
                    <h2 id="your-time" className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                        <CalendarCheck className="h-4 w-4" aria-hidden />
                        {t('your_time')}
                    </h2>
                    <p className="mt-2 text-lg font-semibold first-letter:uppercase">{formatLongDay(data.booking.starts_at, tz, lang)}</p>
                    <p className="text-lg">
                        {t('time_range', { from: formatTime(data.booking.starts_at, tz, lang), to: formatTime(data.booking.ends_at, tz, lang) })}
                    </p>

                    {data.booking.can_change
                        ? !choosing && (
                              <div className="mt-4 flex flex-col gap-2">
                                  <Button
                                      variant="outline"
                                      onClick={() => {
                                          setChoosing(true);
                                          setNotice(null);
                                          setError(null);
                                      }}
                                  >
                                      {t('change')}
                                  </Button>
                                  <Button variant="ghost" onClick={() => setCancelling(true)}>
                                      {t('cancel')}
                                  </Button>
                              </div>
                          )
                        : open && <p className="text-muted-foreground mt-3 text-sm">{t('within_notice', { count: data.notice_hours })}</p>}
                </section>
            )}

            {data.state === 'closed' && <p className="text-muted-foreground mt-6 text-sm">{t('closed')}</p>}
            {data.state === 'after_deadline' && <p className="text-muted-foreground mt-6 text-sm">{t('after_deadline')}</p>}

            {showTimes && (
                <section aria-labelledby="free-times" className="mt-6">
                    <h2 id="free-times" className="font-medium">
                        {data.booking ? t('pick_new_time') : t('pick_time')}
                    </h2>
                    <p className="text-muted-foreground text-sm">{t('visit_length', { count: data.visit_minutes })}</p>

                    {data.days.length === 0 ? (
                        <p className="text-muted-foreground mt-4 text-sm">{t('no_times')}</p>
                    ) : (
                        <div className="mt-4 space-y-5">
                            {data.days.map((day) => (
                                <div key={day.date}>
                                    <h3 className="mb-2 text-sm font-medium first-letter:uppercase">{formatLongDay(day.times[0], tz, lang)}</h3>
                                    <div className="grid grid-cols-3 gap-2 sm:grid-cols-4">
                                        {day.times.map((time) => {
                                            const current = data.booking?.starts_at === time;
                                            return (
                                                <button
                                                    key={time}
                                                    type="button"
                                                    disabled={current}
                                                    aria-pressed={picked === time}
                                                    onClick={() => setPicked(time)}
                                                    className={cn(
                                                        'rounded-md border py-2 text-sm tabular-nums',
                                                        picked === time ? 'bg-primary text-primary-foreground border-transparent' : 'hover:bg-muted',
                                                        current && 'text-muted-foreground line-through',
                                                    )}
                                                >
                                                    {formatTime(time, tz, lang)}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="bg-background sticky bottom-0 mt-6 flex flex-col gap-2 py-3">
                        <Button disabled={picked === null || book.isPending} onClick={() => picked && book.mutate(picked)}>
                            {picked
                                ? t('book_at', { day: formatLongDay(picked, tz, lang), time: formatTime(picked, tz, lang) })
                                : t('pick_a_time_first')}
                        </Button>
                        {choosing && (
                            <Button
                                variant="ghost"
                                onClick={() => {
                                    setChoosing(false);
                                    setPicked(null);
                                }}
                            >
                                {t('keep_time')}
                            </Button>
                        )}
                    </div>
                </section>
            )}

            {data.deadline_at && open && (
                <p className="text-muted-foreground mt-6 text-xs">{t('deadline', { date: formatDeadline(data.deadline_at, tz, lang) })}</p>
            )}

            <ConfirmDialog
                open={cancelling}
                onOpenChange={setCancelling}
                title={t('cancel_title')}
                description={t('cancel_description')}
                confirmLabel={t('cancel')}
                onConfirm={() => cancel.mutate()}
                processing={cancel.isPending}
            />
        </Shell>
    );
}

/**
 * Its own shell, like the upload page: the firm's name and logo, and no way
 * into the app.
 */
function Shell({ children, corporation, token }: { children: React.ReactNode; corporation?: BookingPageState['corporation']; token?: string }) {
    return (
        <div className="flex min-h-svh flex-col items-center p-6 sm:justify-center">
            <div className="w-full max-w-md">
                {corporation ? (
                    <div className="mb-6 flex items-center gap-3">
                        {corporation.has_logo && (
                            <img src={`${import.meta.env.VITE_API_URL}/api/b/${token}/logo`} alt="" className="h-10 w-auto max-w-32 object-contain" />
                        )}
                        <span className="font-semibold">{corporation.name}</span>
                    </div>
                ) : (
                    <AppLogoIcon className="mb-6 h-8 w-8" />
                )}
                {children}
            </div>
        </div>
    );
}
