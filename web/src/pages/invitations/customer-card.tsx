import { api } from '@/api/client';
import { Badge } from '@/components/ui/badge';
import { Skeleton } from '@/components/ui/skeleton';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';
import { formatLongDay, formatTime } from './format';
import { type BookingState, type InvitationStatus, type RecipientSendStatus } from './types';

export interface PersonInvitation {
    id: number;
    title: string;
    status: InvitationStatus;
    timezone: string;
    recipient_id: number;
    address: string | null;
    recipient_status: RecipientSendStatus;
    booking_state: BookingState;
    /** ISO 8601 with the invitation zone's offset. */
    booking: { starts_at: string; ends_at: string; staff: string | null } | null;
}

/**
 * "Invitationer" on a customer's page (docs/invitations-plan.md, slice 7):
 * every invitation this person has been sent and their booking on each, one
 * line apiece, linking to the invitation. Rendered only with the module on.
 */
export default function InvitationsCard({ customerId }: { customerId: number | string }) {
    const { t, i18n } = useTranslation('invitations');

    const { data, isLoading } = useQuery({
        queryKey: ['customer-invitations', String(customerId)],
        queryFn: () => api.get<{ invitations: PersonInvitation[] }>(`/api/customers/${customerId}/invitations`),
    });

    return (
        <section className="rounded-xl border p-4" aria-labelledby="customer-invitations">
            <h2 id="customer-invitations" className="font-medium">
                {t('title')}
            </h2>

            {isLoading || !data ? (
                <Skeleton className="mt-3 h-8 w-full" />
            ) : data.invitations.length === 0 ? (
                <p className="mt-2 text-sm text-neutral-600 dark:text-neutral-400">{t('card_none')}</p>
            ) : (
                <ul className="mt-2 divide-y text-sm">
                    {data.invitations.map((item) => {
                        const state = item.recipient_status === 'removed' ? 'removed' : item.booking_state;

                        return (
                            <li key={item.recipient_id} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                                <Link to={`/invitations/${item.id}`} className="font-medium underline-offset-4 hover:underline">
                                    {item.title}
                                </Link>
                                {item.address && <span className="text-neutral-600 dark:text-neutral-400">{item.address}</span>}
                                <span className="ml-auto flex items-center gap-2">
                                    {item.booking && (
                                        <span className="tabular-nums">
                                            {formatLongDay(item.booking.starts_at, item.timezone, i18n.language)}{' '}
                                            {formatTime(item.booking.starts_at, item.timezone, i18n.language)}
                                            {item.booking.staff && ` · ${item.booking.staff}`}
                                        </span>
                                    )}
                                    <Badge variant={state === 'booked' ? 'default' : state === 'removed' ? 'outline' : 'secondary'}>
                                        {t(`recipient_state_${state}`)}
                                    </Badge>
                                    {item.status === 'closed' && <Badge variant="outline">{t('status_closed')}</Badge>}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
