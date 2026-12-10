import { useTranslation } from 'react-i18next';
import { formatLocalDeadline } from '../format';
import { type Draft, type InvitationOptions, type Preview, type PreviewWarning } from '../types';
import { EmailPreview } from './shared';

/**
 * ④ Gennemse — everything at once, the problems listed, and the email as a
 * recipient will see it. Sending comes in the next slice; a draft is saved.
 */
export default function ReviewStep({ draft, preview, options }: { draft: Draft; preview: Preview | undefined; options: InvitationOptions }) {
    const { t, i18n } = useTranslation('invitations');
    const staff = draft.schedule.staff_ids.map((id) => options.staff.find((member) => member.id === id)?.name).filter(Boolean);

    const warning = (w: PreviewWarning) =>
        t(`warning_${w.code}`, {
            free: w.free,
            recipients: w.recipients,
            count: w.count,
            placeholders: w.placeholders?.map((p) => `{${p}}`).join(', '),
        });

    return (
        <div className="grid gap-6 xl:grid-cols-2">
            <div className="space-y-4">
                <dl className="divide-y rounded-xl border text-sm">
                    <Row label={t('field_title')} value={draft.title || '—'} />
                    <Row label={t('field_subject')} value={preview?.email.subject || '—'} />
                    <Row label={t('summary_staff')} value={staff.join(', ') || '—'} />
                    <Row label={t('summary_times')} value={String(preview?.counts.free ?? 0)} />
                    <Row label={t('summary_recipients')} value={String(preview?.counts.recipients ?? 0)} />
                    <Row label={t('deadline')} value={draft.deadline ? formatLocalDeadline(draft.deadline, i18n.language) : t('no_deadline')} />
                    <Row label={t('field_notice')} value={t('notice_hours_value', { count: draft.schedule.notice_hours })} />
                </dl>

                {preview && preview.warnings.length > 0 && (
                    <div role="status" className="rounded-xl border border-amber-400 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
                        <p className="font-medium">{t('warnings')}</p>
                        <ul className="mt-1 list-disc pl-5">
                            {preview.warnings.map((w) => (
                                <li key={w.code}>{warning(w)}</li>
                            ))}
                        </ul>
                    </div>
                )}

                <p className="text-muted-foreground text-sm">{t('sending_later')}</p>
            </div>

            <div className="space-y-2">
                <p className="text-sm font-medium">{t('email_preview')}</p>
                <EmailPreview preview={preview} label={t('email_preview')} />
            </div>
        </div>
    );
}

function Row({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex justify-between gap-4 px-3 py-2">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right">{value}</dd>
        </div>
    );
}
