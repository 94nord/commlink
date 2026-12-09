import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { ConversationSummary, CustomerOption } from '@/pages/inbox/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { FormEventHandler, useState } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * Puts a name to a number nobody has identified yet — either by picking
 * somebody already on the books, or by creating them here rather than
 * abandoning the conversation to go and do it on the customers page.
 *
 * Linking can merge this conversation into one the customer was already
 * having, in which case the surviving conversation has a different id — the
 * caller is told which so it can follow.
 */
export default function LinkCustomerDialog({
    conversationId,
    address,
    onLinked,
}: {
    conversationId: number;
    /** What this person is currently known by: the address they wrote from. */
    address: string | null;
    onLinked: (survivingId: number) => void;
}) {
    const { t } = useTranslation('inbox');
    const queryClient = useQueryClient();
    const [open, setOpen] = useState(false);
    const [tab, setTab] = useState('link');
    const [filter, setFilter] = useState('');
    // Which existing customer this conversation is about to become. One id,
    // not a set: the boxes look like checkboxes but only one can be ticked,
    // because a conversation belongs to exactly one person.
    const [selected, setSelected] = useState<number | null>(null);
    const [error, setError] = useState<string | undefined>();
    const [name, setName] = useState('');
    const [customerAddress, setCustomerAddress] = useState('');
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    const { data } = useQuery({
        queryKey: ['customers'],
        queryFn: () => api.get<{ customers: CustomerOption[] }>('/api/customers'),
        enabled: open,
    });

    const customers = (data?.customers ?? []).filter((customer) => customer.name.toLowerCase().includes(filter.trim().toLowerCase()));

    function reset() {
        setTab('link');
        setFilter('');
        setSelected(null);
        setError(undefined);
        setName('');
        setCustomerAddress('');
        setErrors({});
    }

    const link = useMutation({
        mutationFn: (customerId: number) =>
            api.post<{ conversation: ConversationSummary }>(`/api/conversations/${conversationId}/link`, { customerId }),
        onSuccess: (result) => {
            setOpen(false);
            reset();
            onLinked(result.conversation.id);
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.fieldError('customerId') ?? err.message);
            else throw err;
        },
    });

    /**
     * Two calls, deliberately: the customer has to exist before it can be
     * linked. A brand-new customer has no conversation of their own, so the
     * merge has nothing to fold together and this conversation keeps its id.
     *
     * No email or phone field here on purpose — claiming an address is what
     * *links* somebody, so typing this conversation's own address into a
     * field would merge them before the link call ever runs.
     */
    const create = useMutation({
        mutationFn: async () => {
            const created = await api.post<{ customer: { id: number } }>('/api/customers', { name, address: customerAddress });

            return api.post<{ conversation: ConversationSummary }>(`/api/conversations/${conversationId}/link`, { customerId: created.customer.id });
        },
        onSuccess: (result) => {
            queryClient.invalidateQueries({ queryKey: ['customers'] });
            setOpen(false);
            reset();
            onLinked(result.conversation.id);
        },
        onError: (err) => {
            if (err instanceof ApiError) setErrors(err.errors);
            else throw err;
        },
    });

    const submitLink: FormEventHandler = (e) => {
        e.preventDefault();
        if (selected !== null) link.mutate(selected);
    };

    const submitCreate: FormEventHandler = (e) => {
        e.preventDefault();
        create.mutate();
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                if (!next) reset();
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    {t('link_to_customer')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('who_is_this')}</DialogTitle>
                </DialogHeader>

                <Tabs value={tab} onValueChange={setTab}>
                    <TabsList>
                        <TabsTrigger value="link">{t('tab_existing_customer')}</TabsTrigger>
                        <TabsTrigger value="create">{t('tab_new_customer')}</TabsTrigger>
                    </TabsList>

                    <TabsContent value="link">
                        <form onSubmit={submitLink} className="space-y-4 pt-4">
                            <Input
                                value={filter}
                                onChange={(e) => setFilter(e.target.value)}
                                placeholder={t('search_customers')}
                                aria-label={t('search_customers')}
                                autoFocus
                            />

                            <InputError message={error} />

                            {customers.length === 0 ? (
                                <p className="text-sm text-neutral-600 dark:text-neutral-400">{t('no_customers_match')}</p>
                            ) : (
                                <ul className="max-h-64 divide-y overflow-y-auto rounded-md border">
                                    {customers.map((customer) => (
                                        <li key={customer.id}>
                                            {/* The whole row is a hit target, but it only
                                                ticks a box — nothing here submits. */}
                                            <label className="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-neutral-100 dark:hover:bg-neutral-800">
                                                <Checkbox
                                                    checked={selected === customer.id}
                                                    onCheckedChange={(checked) => setSelected(checked ? customer.id : null)}
                                                    aria-label={customer.name}
                                                />
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate font-medium">{customer.name}</span>
                                                    {/* Always rendered, and at a fixed height even when
                                                        it is empty: a person with neither an email nor a
                                                        number would otherwise sit shorter than the cards
                                                        either side of them. */}
                                                    <span className="block h-5 truncate text-neutral-600 dark:text-neutral-400">
                                                        {customer.email ?? customer.phones[0]?.value}
                                                    </span>
                                                </span>
                                            </label>
                                        </li>
                                    ))}
                                </ul>
                            )}

                            <div className="flex justify-end gap-3 pt-2">
                                <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                    {t('cancel', { ns: 'common' })}
                                </Button>
                                <Button disabled={selected === null || link.isPending}>{t('link_customer_action')}</Button>
                            </div>
                        </form>
                    </TabsContent>

                    <TabsContent value="create">
                        <form onSubmit={submitCreate} className="space-y-4 pt-4">
                            <div className="grid gap-2">
                                <Label htmlFor="new-customer-name">{t('name', { ns: 'customers' })}</Label>
                                <Input
                                    id="new-customer-name"
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    placeholder={t('name_placeholder', { ns: 'customers' })}
                                />
                                <InputError message={errors.name?.[0]} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new-customer-address">
                                    {t('address', { ns: 'customers' })} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                                </Label>
                                <Input
                                    id="new-customer-address"
                                    value={customerAddress}
                                    onChange={(e) => setCustomerAddress(e.target.value)}
                                    placeholder={t('address_placeholder', { ns: 'customers' })}
                                />
                                <InputError message={errors.address?.[0]} />
                            </div>

                            {/* What they inherit by being created here, rather
                                than on the customers page. */}
                            {address && <p className="text-sm text-neutral-600 dark:text-neutral-400">{t('address_attached_hint', { address })}</p>}

                            <InputError message={errors.customerId?.[0]} />

                            <div className="flex justify-end gap-3 pt-2">
                                <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                    {t('cancel', { ns: 'common' })}
                                </Button>
                                <Button disabled={create.isPending}>{t('create_and_link')}</Button>
                            </div>
                        </form>
                    </TabsContent>
                </Tabs>
            </DialogContent>
        </Dialog>
    );
}
