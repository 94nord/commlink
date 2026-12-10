import { cn } from '@/lib/utils';
import { useTranslation } from 'react-i18next';
import { formatLocalDeadline } from './format';
import { type Draft, type Preview } from './types';

/**
 * The live counts beside the form (decision 18): inspectors, free times,
 * recipients, and whether the times are enough. A warning, never a block.
 * Beside the steps on a wide screen, a bar above them on anything narrower.
 */
export default function Summary({ draft, preview }: { draft: Draft; preview: Preview | undefined }) {
    const { t, i18n } = useTranslation('invitations');
    const counts = preview?.counts;

    return (
        <aside
            aria-label={t('summary')}
            className={cn(
                'order-first rounded-xl border p-4 text-sm xl:sticky xl:top-4 xl:order-none xl:w-64',
                counts && !counts.enough && 'border-amber-400 bg-amber-50 dark:bg-amber-950/30',
            )}
        >
            <dl className="grid grid-cols-2 gap-x-4 gap-y-1 sm:grid-cols-3 md:grid-cols-5 xl:grid-cols-1">
                <div>
                    <dt className="sr-only">{t('summary_staff')}</dt>
                    <dd>{t('count_staff', { count: counts?.staff ?? 0 })}</dd>
                </div>
                <div>
                    <dt className="sr-only">{t('summary_times')}</dt>
                    <dd>{t('count_times', { count: counts?.free ?? 0 })}</dd>
                </div>
                <div>
                    <dt className="sr-only">{t('summary_recipients')}</dt>
                    <dd>{t('recipient_count', { count: counts?.recipients ?? 0 })}</dd>
                </div>
                <div>
                    <dt className="sr-only">{t('summary_enough')}</dt>
                    <dd className={counts && !counts.enough ? 'font-medium text-amber-700 dark:text-amber-400' : 'text-muted-foreground'}>
                        {counts && !counts.enough ? t('too_few_times') : t('enough_times')}
                    </dd>
                </div>
                <div className="col-span-2 sm:col-span-1">
                    <dt className="sr-only">{t('deadline')}</dt>
                    <dd className="text-muted-foreground">
                        {draft.deadline ? t('deadline_short', { date: formatLocalDeadline(draft.deadline, i18n.language) }) : t('no_deadline')}
                    </dd>
                </div>
            </dl>
        </aside>
    );
}
