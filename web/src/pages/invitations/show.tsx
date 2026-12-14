import { api } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MessageSquare, MoreHorizontal, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useParams } from 'react-router-dom';
import AddRecipientsDialog from './add-recipients-dialog';
import CalendarTab from './calendar-tab';
import { formatLocalDeadline, formatLongDay, formatTime } from './format';
import ScheduleTab, { OutsideItem } from './schedule-tab';
import { type InvitationDetail, type InvitationRecipientDetail } from './types';

type Filter = 'all' | 'booked' | 'not_answered' | 'cancelled' | 'failed' | 'removed';

/** What a recipient row says about them, in one word. */
function stateOf(recipient: InvitationRecipientDetail): Exclude<Filter, 'all'> | 'pending' {
    if (recipient.status === 'removed') return 'removed';
    if (recipient.status === 'failed') return 'failed';
    if (recipient.booking_state !== 'not_answered') return recipient.booking_state;
    return recipient.status === 'pending' ? 'pending' : 'not_answered';
}

/**
 * An invitation after it has gone out — docs/invitations-plan.md, "After
 * sending". The header counts, the calendar, the recipients and the
 * content as sent; it can be closed and reopened, recipients added and
 * removed, booked by hand from the calendar, and its rules edited, with a
 * banner for bookings a rule change left outside the window.
 */
export default function InvitationShow() {
    const { t, i18n } = useTranslation('invitations');
    const id = Number(useParams().id);
    const queryClient = useQueryClient();

    const { data, isLoading } = useQuery({
        queryKey: ['invitation', id],
        queryFn: () => api.get<{ invitation: InvitationDetail }>(`/api/invitations/${id}`),
    });
    const invitation = data?.invitation;
    usePageTitle(invitation?.title ?? t('title'));
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('title'), href: '/invitations' },
        { title: invitation?.title ?? '…', href: `/invitations/${id}` },
    ];

    const [filter, setFilter] = useState<Filter>('all');
    const [adding, setAdding] = useState(false);
    const [closing, setClosing] = useState(false);
    const [removing, setRemoving] = useState<InvitationRecipientDetail | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const settle = (result: { invitation: InvitationDetail }) => {
        queryClient.setQueryData(['invitation', id], { invitation: result.invitation });
        queryClient.invalidateQueries({ queryKey: ['invitations'] });
    };

    const close = useMutation({
        mutationFn: () => api.post<{ invitation: InvitationDetail }>(`/api/invitations/${id}/close`),
        onSuccess: (result) => {
            settle(result);
            setClosing(false);
        },
    });
    const reopen = useMutation({
        mutationFn: () => api.post<{ invitation: InvitationDetail }>(`/api/invitations/${id}/reopen`),
        onSuccess: settle,
    });
    const remove = useMutation({
        mutationFn: (recipient: InvitationRecipientDetail) =>
            api.delete<{ invitation: InvitationDetail }>(`/api/invitations/${id}/recipients/${recipient.id}`),
        onSuccess: (result) => {
            settle(result);
            setRemoving(null);
        },
    });

    if (isLoading || !invitation) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="p-4">
                    <Skeleton className="h-64 w-full rounded-xl" />
                </div>
            </AppLayout>
        );
    }

    // A draft is still the form's.
    if (invitation.status === 'draft') {
        return <Navigate to={`/invitations/${id}/edit`} replace />;
    }

    const counts = invitation.counts;
    const shown = invitation.recipients.filter((recipient) => {
        const state = stateOf(recipient);
        if (filter === 'all') return state !== 'removed';
        if (filter === 'not_answered') return state === 'not_answered' || state === 'pending';
        return state === filter;
    });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="text-xl font-semibold">{invitation.title}</h1>
                        <p className="text-muted-foreground flex flex-wrap items-center gap-2 text-sm">
                            <Badge variant={invitation.status === 'sent' ? 'default' : 'secondary'}>{t(`status_${invitation.status}`)}</Badge>
                            <span>
                                {invitation.deadline
                                    ? t('deadline_short', { date: formatLocalDeadline(invitation.deadline, i18n.language) })
                                    : t('no_deadline')}
                            </span>
                        </p>
                    </div>
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="outline" size="icon" aria-label={t('more_actions')}>
                                <MoreHorizontal className="h-4 w-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem disabled={invitation.status !== 'sent'} onSelect={() => setAdding(true)}>
                                {t('add_recipients')}
                            </DropdownMenuItem>
                            {invitation.status === 'sent' ? (
                                <DropdownMenuItem onSelect={() => setClosing(true)}>{t('close_invitation')}</DropdownMenuItem>
                            ) : (
                                <DropdownMenuItem onSelect={() => reopen.mutate()}>{t('reopen_invitation')}</DropdownMenuItem>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>

                {notice && (
                    <Alert role="status">
                        <AlertDescription>{notice}</AlertDescription>
                    </Alert>
                )}
                {invitation.status === 'closed' && (
                    <Alert>
                        <AlertDescription>{t('closed_note')}</AlertDescription>
                    </Alert>
                )}

                {invitation.outside_bookings.length > 0 && (
                    <Alert variant="destructive">
                        <AlertDescription>
                            <p className="font-medium">{t('outside_count', { count: invitation.outside_bookings.length })}</p>
                            <ul className="list-disc pl-5">
                                {invitation.outside_bookings.map((booking) => (
                                    <OutsideItem key={booking.id} booking={booking} timezone={invitation.timezone} language={i18n.language} />
                                ))}
                            </ul>
                            <p>{t('outside_move')}</p>
                        </AlertDescription>
                    </Alert>
                )}

                {counts && (
                    <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <Count label={t('count_booked')} value={`${counts.booked} / ${counts.recipients}`} />
                        <Count label={t('count_not_answered')} value={counts.not_answered} />
                        <Count label={t('count_cancelled')} value={counts.cancelled} />
                        <Count label={t('count_free')} value={counts.free} />
                    </dl>
                )}

                <Tabs defaultValue="calendar">
                    <TabsList>
                        <TabsTrigger value="calendar">{t('tab_calendar')}</TabsTrigger>
                        <TabsTrigger value="recipients">{t('tab_recipients')}</TabsTrigger>
                        <TabsTrigger value="schedule">{t('tab_schedule')}</TabsTrigger>
                        <TabsTrigger value="content">{t('tab_content')}</TabsTrigger>
                    </TabsList>

                    <TabsContent value="calendar" className="pt-3">
                        <CalendarTab invitation={invitation} />
                    </TabsContent>

                    <TabsContent value="recipients" className="space-y-3 pt-3">
                        <div className="flex items-center justify-between gap-2">
                            <Select value={filter} onValueChange={(value) => setFilter(value as Filter)}>
                                <SelectTrigger className="w-48" aria-label={t('filter_label')}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {(['all', 'booked', 'not_answered', 'cancelled', 'failed', 'removed'] as const).map((value) => (
                                        <SelectItem key={value} value={value}>
                                            {t(`filter_${value}`)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {counts && counts.failed > 0 && (
                                <span className="text-destructive text-sm">{t('failed_count', { count: counts.failed })}</span>
                            )}
                        </div>

                        {shown.length === 0 ? (
                            <p className="text-muted-foreground text-sm">{t('no_recipients_match')}</p>
                        ) : (
                            <ul className="divide-y rounded-xl border" aria-label={t('tab_recipients')}>
                                {shown.map((recipient) => (
                                    <RecipientRow
                                        key={recipient.id}
                                        recipient={recipient}
                                        timezone={invitation.timezone}
                                        onRemove={() => setRemoving(recipient)}
                                    />
                                ))}
                            </ul>
                        )}
                    </TabsContent>

                    <TabsContent value="schedule" className="pt-3">
                        <ScheduleTab key={invitation.id} invitation={invitation} />
                    </TabsContent>

                    <TabsContent value="content" className="space-y-2 pt-3">
                        <div className="overflow-hidden rounded-xl border">
                            <div className="bg-muted/50 border-b px-3 py-2 text-sm font-medium">{invitation.subject || '—'}</div>
                            <iframe
                                title={t('tab_content')}
                                sandbox=""
                                srcDoc={`<!doctype html><meta charset="utf-8"><body style="font-family:system-ui,sans-serif;font-size:14px;line-height:1.5;margin:12px">${invitation.body_html ?? ''}</body>`}
                                className="h-72 w-full bg-white"
                            />
                        </div>
                        <p className="text-muted-foreground text-sm">{t('content_note')}</p>
                    </TabsContent>
                </Tabs>
            </div>

            <AddRecipientsDialog
                invitation={invitation}
                open={adding}
                onOpenChange={setAdding}
                onAdded={(added, skipped) =>
                    setNotice(t('recipients_added', { count: added }) + (skipped > 0 ? ' ' + t('recipients_skipped', { count: skipped }) : ''))
                }
            />

            <ConfirmDialog
                open={closing}
                onOpenChange={setClosing}
                title={t('close_title')}
                description={t('close_description')}
                confirmLabel={t('close_invitation')}
                onConfirm={() => close.mutate()}
                processing={close.isPending}
            />

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => !open && setRemoving(null)}
                title={t('remove_title', { name: removing?.name ?? t('erased_customer') })}
                description={t(removing?.booking ? 'remove_description_booked' : 'remove_description')}
                confirmLabel={t('remove_recipient')}
                onConfirm={() => removing && remove.mutate(removing)}
                processing={remove.isPending}
            />
        </AppLayout>
    );
}

function Count({ label, value }: { label: string; value: string | number }) {
    return (
        <div className="rounded-xl border p-3">
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd className="text-lg font-semibold tabular-nums">{value}</dd>
        </div>
    );
}

function RecipientRow({ recipient, timezone, onRemove }: { recipient: InvitationRecipientDetail; timezone: string; onRemove: () => void }) {
    const { t, i18n } = useTranslation('invitations');
    const state = stateOf(recipient);
    const booking = recipient.booking;

    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 text-sm">
            <div className="min-w-40 flex-1">
                <p className={recipient.name ? 'font-medium' : 'text-muted-foreground italic'}>{recipient.name ?? t('erased_customer')}</p>
                <p className="text-muted-foreground">{recipient.address ?? '—'}</p>
            </div>
            <div className="w-28">
                <Badge
                    variant={state === 'booked' ? 'default' : state === 'failed' ? 'destructive' : state === 'removed' ? 'outline' : 'secondary'}
                    title={recipient.failure ?? undefined}
                >
                    {t(`recipient_state_${state}`)}
                </Badge>
            </div>
            <div className="w-44 tabular-nums">
                {booking
                    ? `${formatLongDay(booking.starts_at, timezone, i18n.language)} ${formatTime(booking.starts_at, timezone, i18n.language)}`
                    : '—'}
                {booking?.staff && <p className="text-muted-foreground">{booking.staff}</p>}
            </div>
            <div className="ml-auto flex items-center gap-1">
                {recipient.conversation_id !== null && (
                    <Button asChild variant="ghost" size="sm">
                        <Link to={`/inbox/${recipient.conversation_id}`}>
                            <MessageSquare className="h-4 w-4" />
                            {t('open_conversation')}
                        </Link>
                    </Button>
                )}
                {state !== 'removed' && (
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('remove_recipient_named', { name: recipient.name ?? t('erased_customer') })}
                        onClick={onRemove}
                    >
                        <Trash2 className="h-4 w-4" />
                    </Button>
                )}
            </div>
        </li>
    );
}
