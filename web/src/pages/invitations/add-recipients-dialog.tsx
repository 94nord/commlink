import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import RecipientsStep from './steps/recipients-step';
import { type Draft, type DraftRecipient, emptyDraft, type InvitationDetail, type Preview } from './types';

/**
 * Tilføj modtagere — the form's recipient step, for an invitation that has
 * already gone out (decision 33). Each new recipient is sent the invitation
 * at once; someone already on it at the same address is left out.
 */
export default function AddRecipientsDialog({
    invitation,
    open,
    onOpenChange,
    onAdded,
}: {
    invitation: InvitationDetail;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onAdded: (added: number, skipped: number) => void;
}) {
    const { t } = useTranslation('invitations');
    const queryClient = useQueryClient();
    const [recipients, setRecipients] = useState<DraftRecipient[]>([]);
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    // The preview marks each row (already a customer, a duplicate, invalid)
    // the way it does in the form; it needs the rest of the invitation too.
    const draft: Draft = {
        ...emptyDraft(),
        title: invitation.title,
        subject: invitation.subject,
        body_html: invitation.body_html,
        deadline: invitation.deadline,
        schedule: invitation.schedule ?? emptyDraft().schedule,
        recipients,
    };
    const debounced = useDebouncedValue(recipients, 400);
    const { data: preview } = useQuery({
        queryKey: ['invitation-add-preview', invitation.id, debounced],
        queryFn: () => api.post<Preview>('/api/invitations/preview', { ...draft, recipients: debounced, invitation_id: invitation.id }),
        enabled: open && debounced.length > 0,
        placeholderData: keepPreviousData,
    });

    const add = useMutation({
        mutationFn: () =>
            api.post<{ added: number; skipped: number; invitation: InvitationDetail }>(`/api/invitations/${invitation.id}/recipients`, {
                recipients,
            }),
        onSuccess: (result) => {
            queryClient.setQueryData(['invitation', invitation.id], { invitation: result.invitation });
            queryClient.invalidateQueries({ queryKey: ['invitations'] });
            setRecipients([]);
            setErrors({});
            onAdded(result.added, result.skipped);
            onOpenChange(false);
        },
        onError: (err) => {
            if (!(err instanceof ApiError)) throw err;
            setErrors(err.errors);
        },
    });

    const general = errors.invitation?.[0] ?? errors.recipients?.[0];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{t('add_recipients')}</DialogTitle>
                    <DialogDescription>{t('add_recipients_help')}</DialogDescription>
                </DialogHeader>

                <RecipientsStep draft={draft} update={(change) => setRecipients(change.recipients ?? recipients)} preview={preview} errors={errors} />

                <InputError message={general} />

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                        {t('cancel')}
                    </Button>
                    <Button type="button" onClick={() => add.mutate()} disabled={recipients.length === 0 || add.isPending}>
                        {t('add_and_send', { count: recipients.length })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
