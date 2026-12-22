import { api, ApiError } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import ContentStep from './steps/content-step';
import RecipientsStep from './steps/recipients-step';
import ReviewStep from './steps/review-step';
import ScheduleStep from './steps/schedule-step';
import Summary from './summary';
import { emptyDraft, type Draft, type InvitationOptions, type Preview, type SavedInvitation } from './types';

const STEPS = ['content', 'schedule', 'recipients', 'review'] as const;
type Step = (typeof STEPS)[number];

/** Which step a server validation error belongs on, so it can be found. */
function stepOf(field: string): Step {
    if (field === 'invitation') return 'review';
    if (field.startsWith('recipients')) return 'recipients';
    if (field.startsWith('schedule') || field === 'deadline') return 'schedule';
    return 'content';
}

function useDebounced<T>(value: T, delay: number): T {
    const [debounced, setDebounced] = useState(value);

    useEffect(() => {
        const timer = setTimeout(() => setDebounced(value), delay);
        return () => clearTimeout(timer);
    }, [value, delay]);

    return debounced;
}

/**
 * Creating or editing a draft invitation — docs/invitations-plan.md, UI
 * section. Four steps with a summary beside them; the summary, the per-day
 * free times and the email preview all come from one server preview of the
 * form as it stands, saved or not.
 *
 * "New" and "edit" are two routes to this one component, so React keeps its
 * state when going from one to the other: without a key, one invitation's
 * title and content would show — and be saved — as another's. The first save
 * of a new one is the exception: its URL changes under a form still in use,
 * which it says by sending its own `form` token along.
 */
export default function InvitationForm() {
    const { id } = useParams<{ id: string }>();
    const { state } = useLocation();
    const [current, setCurrent] = useState(() => ({ id, form: newFormToken() }));

    if (current.id !== id) {
        const savedByThisForm = (state as { form?: string } | null)?.form === current.form;
        setCurrent({ id, form: savedByThisForm ? current.form : newFormToken() });
    }

    return <Form key={current.form} id={id} token={current.form} />;
}

function newFormToken(): string {
    return Math.random().toString(36).slice(2);
}

function Form({ id, token }: { id: string | undefined; token: string }) {
    const { t } = useTranslation('invitations');
    const editingId = id ? Number(id) : null;
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    const [draft, setDraft] = useState<Draft | null>(editingId === null ? emptyDraft() : null);
    const [step, setStep] = useState<Step>('content');
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [savedAt, setSavedAt] = useState<Date | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [confirmingSend, setConfirmingSend] = useState(false);

    // Until a saved draft is loaded there is no name to show, not a new one.
    const name = draft?.title || (editingId === null ? t('new_invitation') : draft ? t('edit_draft') : '…');
    usePageTitle(name);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('title'), href: '/invitations' },
        { title: name, href: editingId ? `/invitations/${editingId}/edit` : '/invitations/new' },
    ];

    const { data: options } = useQuery({
        queryKey: ['invitation-options'],
        queryFn: () => api.get<InvitationOptions>('/api/invitations/options'),
    });

    const { data: saved, isFetchedAfterMount } = useQuery({
        queryKey: ['invitation', editingId],
        queryFn: () => api.get<{ invitation: SavedInvitation }>(`/api/invitations/${editingId}`),
        enabled: editingId !== null,
    });

    // Load a saved draft into the form once — from the server, not from what
    // was cached last time, since nothing newer would replace it.
    useEffect(() => {
        if (!saved || !isFetchedAfterMount || draft !== null) return;
        const invitation = saved.invitation;

        if (invitation.status !== 'draft') {
            navigate('/invitations', { replace: true });
            return;
        }

        setDraft({
            title: invitation.title,
            subject: invitation.subject ?? '',
            body_html: invitation.body_html ?? '',
            deadline: invitation.deadline,
            schedule: invitation.schedule ?? emptyDraft().schedule,
            recipients: invitation.recipients.map(({ customer_id, email, name, address }) => ({ customer_id, email, name, address })),
        });
    }, [saved, isFetchedAfterMount, draft, navigate]);

    const debounced = useDebounced(draft, 400);
    const { data: preview } = useQuery({
        queryKey: ['invitation-preview', editingId, debounced],
        queryFn: () => api.post<Preview>('/api/invitations/preview', { ...debounced, invitation_id: editingId }),
        enabled: debounced !== null,
        placeholderData: keepPreviousData,
        retry: false,
    });

    const save = useMutation({
        mutationFn: (payload: Draft) =>
            editingId === null
                ? api.post<{ invitation: SavedInvitation }>('/api/invitations', payload)
                : api.put<{ invitation: SavedInvitation }>(`/api/invitations/${editingId}`, payload),
        onSuccess: ({ invitation }) => {
            setErrors({});
            setSavedAt(new Date());
            queryClient.invalidateQueries({ queryKey: ['invitations'] });
            queryClient.setQueryData(['invitation', invitation.id], { invitation });
            if (editingId === null) navigate(`/invitations/${invitation.id}/edit`, { replace: true, state: { form: token } });
        },
        onError: (err) => {
            if (!(err instanceof ApiError)) throw err;
            setErrors(err.errors);
            const first = Object.keys(err.errors)[0];
            if (first) setStep(stepOf(first));
        },
    });

    // Saves what is on screen first, so what goes out is what was reviewed.
    // A new invitation becomes a saved draft on the way; if sending is then
    // refused, the form stays on that draft with the reasons.
    const send = useMutation({
        mutationFn: async (payload: Draft) => {
            const { invitation: saved } =
                editingId === null
                    ? await api.post<{ invitation: SavedInvitation }>('/api/invitations', payload)
                    : await api.put<{ invitation: SavedInvitation }>(`/api/invitations/${editingId}`, payload);

            if (editingId === null) {
                queryClient.setQueryData(['invitation', saved.id], { invitation: saved });
                navigate(`/invitations/${saved.id}/edit`, { replace: true, state: { form: token } });
            }

            return api.post<{ invitation: SavedInvitation }>(`/api/invitations/${saved.id}/send`);
        },
        onSuccess: ({ invitation }) => {
            queryClient.invalidateQueries({ queryKey: ['invitations'] });
            // Cached as a draft; its own page would send it back to this form.
            queryClient.removeQueries({ queryKey: ['invitation', invitation.id] });
            navigate('/invitations', { replace: true });
        },
        onError: (err) => {
            setConfirmingSend(false);
            if (!(err instanceof ApiError)) throw err;
            setErrors(err.errors);
            const first = Object.keys(err.errors)[0];
            if (first) setStep(stepOf(first));
        },
    });

    const remove = useMutation({
        mutationFn: () => api.delete(`/api/invitations/${editingId}`),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['invitations'] });
            navigate('/invitations', { replace: true });
        },
    });

    if (draft === null || !options) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="p-4">
                    <Skeleton className="h-64 w-full rounded-xl" />
                </div>
            </AppLayout>
        );
    }

    const update = (change: Partial<Draft>) => setDraft((current) => (current ? { ...current, ...change } : current));
    const index = STEPS.indexOf(step);
    const errorCount = Object.keys(errors).length;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-xl font-semibold">{editingId === null ? t('new_invitation') : t('edit_draft')}</h1>
                    <div className="flex items-center gap-2">
                        {savedAt && !save.isPending && <span className="text-muted-foreground text-sm">{t('saved')}</span>}
                        {editingId !== null && (
                            <Button variant="ghost" onClick={() => setDeleting(true)}>
                                {t('delete_draft')}
                            </Button>
                        )}
                        <Button onClick={() => save.mutate(draft)} disabled={save.isPending}>
                            {t('save_draft')}
                        </Button>
                    </div>
                </div>

                {errorCount > 0 && (
                    <div role="alert" className="border-destructive/50 text-destructive rounded-md border p-3 text-sm">
                        {t('save_failed', { count: errorCount })}
                        <ul className="mt-1 list-disc pl-5">
                            {Object.entries(errors)
                                .slice(0, 5)
                                .map(([field, messages]) => (
                                    <li key={field}>{messages[0]}</li>
                                ))}
                        </ul>
                    </div>
                )}

                <nav aria-label={t('steps')} className="flex flex-wrap gap-2">
                    {STEPS.map((name, i) => (
                        <button
                            key={name}
                            type="button"
                            onClick={() => setStep(name)}
                            aria-current={step === name ? 'step' : undefined}
                            className={cn(
                                'rounded-full border px-3 py-1 text-sm',
                                step === name ? 'bg-primary text-primary-foreground border-transparent' : 'hover:bg-muted',
                            )}
                        >
                            {i + 1}. {t(`step_${name}`)}
                        </button>
                    ))}
                </nav>

                <div className="flex flex-col gap-6 xl:flex-row xl:items-start">
                    <div className="min-w-0 flex-1">
                        {step === 'content' && <ContentStep draft={draft} update={update} preview={preview} options={options} errors={errors} />}
                        {step === 'schedule' && <ScheduleStep draft={draft} update={update} preview={preview} options={options} errors={errors} />}
                        {step === 'recipients' && <RecipientsStep draft={draft} update={update} preview={preview} errors={errors} />}
                        {step === 'review' && <ReviewStep draft={draft} preview={preview} options={options} />}

                        <div className="mt-6 flex justify-between">
                            <Button variant="outline" disabled={index === 0} onClick={() => setStep(STEPS[index - 1])}>
                                {t('back')}
                            </Button>
                            {index < STEPS.length - 1 ? (
                                <Button variant="outline" onClick={() => setStep(STEPS[index + 1])}>
                                    {t('next')}
                                </Button>
                            ) : (
                                <div className="flex gap-2">
                                    <Button variant="outline" onClick={() => save.mutate(draft)} disabled={save.isPending || send.isPending}>
                                        {t('save_draft')}
                                    </Button>
                                    <Button onClick={() => setConfirmingSend(true)} disabled={save.isPending || send.isPending}>
                                        {t('send')}
                                    </Button>
                                </div>
                            )}
                        </div>
                    </div>

                    <Summary draft={draft} preview={preview} />
                </div>
            </div>

            <ConfirmDialog
                open={confirmingSend}
                onOpenChange={setConfirmingSend}
                title={t('send_title', { count: preview?.counts.recipients ?? draft.recipients.length })}
                description={t('send_description')}
                confirmLabel={t('send')}
                onConfirm={() => send.mutate(draft)}
                processing={send.isPending}
            />

            <ConfirmDialog
                open={deleting}
                onOpenChange={setDeleting}
                title={t('delete_draft_title')}
                description={t('delete_draft_description')}
                confirmLabel={t('delete_draft')}
                onConfirm={() => remove.mutate()}
                processing={remove.isPending}
            />
        </AppLayout>
    );
}
