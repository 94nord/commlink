import { api, ApiError } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { sniffAddress } from '@/pages/inbox/shared';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Mail, MessageSquare, Plus, X } from 'lucide-react';
import { FormEventHandler, useState } from 'react';
import { useTranslation } from 'react-i18next';

export interface CustomerAddress {
    id: number;
    value: string;
    /** Whether anything has been sent to or from it — removal differs. */
    hasMessages: boolean;
}

type Kind = 'phone' | 'email';

interface Entry extends CustomerAddress {
    kind: Kind;
}

/**
 * Every address a customer can be reached at, in one place.
 *
 * Numbers and mailboxes are the same kind of thing — identities, the very
 * rows inbound messages are matched against — so they are listed together
 * rather than in a section each. Writing one down here makes the customer
 * reachable and folds in any history already on it.
 */
export default function AddressesCard({
    customerId,
    phones,
    emails,
}: {
    customerId: string | number;
    phones: CustomerAddress[];
    emails: CustomerAddress[];
}) {
    const { t } = useTranslation('customers');
    const queryClient = useQueryClient();

    const [addOpen, setAddOpen] = useState(false);
    const [value, setValue] = useState('');
    const [error, setError] = useState<string | undefined>();
    // Which address, kept separate from whether the dialog is open: Radix
    // keeps the dialog mounted while it fades out, so clearing this on close
    // would visibly rewrite the title mid-animation.
    const [removing, setRemoving] = useState<Entry | null>(null);
    const [removeOpen, setRemoveOpen] = useState(false);

    const entries: Entry[] = [
        ...phones.map((phone) => ({ ...phone, kind: 'phone' as const })),
        ...emails.map((email) => ({ ...email, kind: 'email' as const })),
    ];

    const add = useMutation({
        mutationFn: (kind: Kind) =>
            kind === 'phone'
                ? api.post(`/api/customers/${customerId}/phones`, { phone: value })
                : api.post(`/api/customers/${customerId}/emails`, { email: value }),
        onSuccess: () => {
            setAddOpen(false);
            setValue('');
            setError(undefined);
            queryClient.invalidateQueries({ queryKey: ['customers'] });
        },
        onError: (err, kind) => {
            // The field the refusal names matches the endpoint it came from.
            if (err instanceof ApiError) setError(err.fieldError(kind) ?? err.message);
            else throw err;
        },
    });

    const remove = useMutation({
        mutationFn: (entry: Entry) => api.delete(`/api/customers/${customerId}/${entry.kind === 'phone' ? 'phones' : 'emails'}/${entry.id}`),
        onSuccess: () => {
            setRemoveOpen(false);
            queryClient.invalidateQueries({ queryKey: ['customers'] });
        },
    });

    const submitAdd: FormEventHandler = (e) => {
        e.preventDefault();

        // The same guess the inbox makes when somebody types a recipient. It
        // only decides which endpoint to ask; the server decides for real.
        const kind = sniffAddress(value);

        if (kind === null) {
            setError(t('not_an_address', { ns: 'inbox' }));

            return;
        }

        add.mutate(kind);
    };

    return (
        <section className="rounded-xl border p-4">
            <h2 className="font-medium">{t('addresses_heading')}</h2>

            {entries.length === 0 ? (
                <p className="mt-2 text-sm text-neutral-600 dark:text-neutral-400">{t('no_addresses_yet')}</p>
            ) : (
                <ul className="mt-3 flex flex-wrap gap-2">
                    {entries.map((entry) => (
                        <li key={`${entry.kind}-${entry.id}`}>
                            <span className="bg-secondary text-secondary-foreground inline-flex max-w-full items-center gap-1.5 rounded-full py-1 pr-1 pl-2.5 text-sm">
                                {entry.kind === 'email' ? (
                                    <Mail className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                ) : (
                                    <MessageSquare className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                )}
                                <span className="truncate">{entry.value}</span>
                                <button
                                    type="button"
                                    aria-label={t('remove_address_aria', { value: entry.value })}
                                    className="shrink-0 rounded-full p-0.5 hover:bg-black/10 dark:hover:bg-white/10"
                                    onClick={() => {
                                        setRemoving(entry);
                                        setRemoveOpen(true);
                                    }}
                                >
                                    <X className="h-3.5 w-3.5" />
                                </button>
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            <Button variant="outline" size="sm" className="mt-3" onClick={() => setAddOpen(true)}>
                <Plus className="h-4 w-4" />
                {t('add_address')}
            </Button>

            <Dialog
                open={addOpen}
                onOpenChange={(next) => {
                    setAddOpen(next);
                    if (!next) {
                        setValue('');
                        setError(undefined);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('add_address')}</DialogTitle>
                    </DialogHeader>

                    {/* One field for both kinds: what somebody types already
                        says which it is, so asking would be asking twice. */}
                    <form onSubmit={submitAdd} className="space-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="new-address">{t('address_label', { ns: 'inbox' })}</Label>
                            <Input
                                id="new-address"
                                value={value}
                                onChange={(e) => setValue(e.target.value)}
                                placeholder={t('address_placeholder', { ns: 'inbox' })}
                                autoFocus
                            />
                            <InputError message={error} />
                        </div>

                        <div className="flex justify-end gap-3 pt-2">
                            <Button type="button" variant="outline" onClick={() => setAddOpen(false)}>
                                {t('cancel', { ns: 'common' })}
                            </Button>
                            <Button disabled={add.isPending || value.trim() === ''}>{t('add', { ns: 'common' })}</Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={removeOpen}
                onOpenChange={setRemoveOpen}
                title={t('remove_address_title', { value: removing?.value ?? t('this_address') })}
                description={removing?.hasMessages ? t('remove_address_has_messages') : t('remove_address_no_messages')}
                confirmLabel={t('remove_address_confirm')}
                onConfirm={() => removing && remove.mutate(removing)}
                processing={remove.isPending}
            />
        </section>
    );
}
