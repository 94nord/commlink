import { api } from '@/api/client';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { useQuery } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { parsePastedRecipients } from '../paste';
import { type DraftRecipient, type Preview } from '../types';
import { type StepProps } from './shared';

interface CustomerListItem {
    id: number;
    name: string;
    email: string | null;
    address: string | null;
}

const emptyRow = { email: '', address: '', name: '' };

/**
 * ③ Modtagere — customers from the list, or new people typed or pasted
 * (email, address and name, all required). Every row's address can be
 * edited here; it belongs to this invitation, not to the customer. Each row
 * is marked from the preview: already a customer, a duplicate, invalid.
 */
export default function RecipientsStep({ draft, update, preview, errors }: Omit<StepProps, 'options'>) {
    const { t } = useTranslation('invitations');
    const recipients = draft.recipients;
    const setRecipients = (next: DraftRecipient[]) => update({ recipients: next });

    const { data } = useQuery({
        queryKey: ['customers'],
        queryFn: () => api.get<{ customers: CustomerListItem[] }>('/api/customers'),
    });
    const customers = useMemo(() => data?.customers ?? [], [data]);
    const byId = useMemo(() => new Map(customers.map((customer) => [customer.id, customer])), [customers]);

    const [search, setSearch] = useState('');
    const query = search.trim().toLowerCase();
    const shown =
        query === ''
            ? customers
            : customers.filter(
                  (c) => c.name.toLowerCase().includes(query) || c.email?.toLowerCase().includes(query) || c.address?.toLowerCase().includes(query),
              );

    const [row, setRow] = useState(emptyRow);
    const [pasted, setPasted] = useState('');

    function toggleCustomer(customer: CustomerListItem, on: boolean) {
        setRecipients(
            on
                ? [...recipients, { customer_id: customer.id, email: null, name: null, address: customer.address }]
                : recipients.filter((r) => r.customer_id !== customer.id),
        );
    }

    function addRow() {
        setRecipients([
            ...recipients,
            { customer_id: null, email: row.email.trim() || null, address: row.address.trim() || null, name: row.name.trim() || null },
        ]);
        setRow(emptyRow);
    }

    function addPasted() {
        setRecipients([...recipients, ...parsePastedRecipients(pasted)]);
        setPasted('');
    }

    const set = (index: number, change: Partial<DraftRecipient>) => setRecipients(recipients.map((r, i) => (i === index ? { ...r, ...change } : r)));

    return (
        <div className="space-y-6">
            <Tabs defaultValue="customers">
                <TabsList>
                    <TabsTrigger value="customers">{t('from_customers')}</TabsTrigger>
                    <TabsTrigger value="new">{t('new_recipients')}</TabsTrigger>
                </TabsList>

                <TabsContent value="customers" className="space-y-2 pt-3">
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('search_customers')}
                        aria-label={t('search_customers')}
                    />
                    <ul className="max-h-72 divide-y overflow-y-auto rounded-xl border">
                        {shown.map((customer) => (
                            <li key={customer.id} className="flex items-center gap-2 px-3 py-2">
                                <Checkbox
                                    id={`customer-${customer.id}`}
                                    checked={recipients.some((r) => r.customer_id === customer.id)}
                                    onCheckedChange={(checked) => toggleCustomer(customer, checked === true)}
                                />
                                <Label htmlFor={`customer-${customer.id}`} className="flex-1 font-normal">
                                    <span className="font-medium">{customer.name}</span>
                                    <span className="text-muted-foreground"> · {customer.address ?? t('no_address')}</span>
                                </Label>
                            </li>
                        ))}
                        {shown.length === 0 && <li className="text-muted-foreground px-3 py-2 text-sm">{t('no_customers_match')}</li>}
                    </ul>
                </TabsContent>

                <TabsContent value="new" className="space-y-4 pt-3">
                    <form
                        className="grid gap-2 sm:grid-cols-[1fr_1fr_1fr_auto] sm:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            addRow();
                        }}
                    >
                        <div className="grid gap-1">
                            <Label htmlFor="new-email">{t('column_email')}</Label>
                            <Input id="new-email" type="email" value={row.email} onChange={(e) => setRow({ ...row, email: e.target.value })} />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="new-address">{t('column_address')}</Label>
                            <Input id="new-address" value={row.address} onChange={(e) => setRow({ ...row, address: e.target.value })} />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="new-name">{t('column_name')}</Label>
                            <Input id="new-name" value={row.name} onChange={(e) => setRow({ ...row, name: e.target.value })} />
                        </div>
                        <Button type="submit" variant="outline">
                            {t('add_recipient')}
                        </Button>
                    </form>

                    <div className="grid gap-2">
                        <Label htmlFor="paste">{t('paste_label')}</Label>
                        <Textarea
                            id="paste"
                            rows={4}
                            value={pasted}
                            onChange={(e) => setPasted(e.target.value)}
                            placeholder={t('paste_placeholder')}
                            className="font-mono text-xs"
                        />
                        <p className="text-muted-foreground text-xs">{t('paste_help')}</p>
                        <div>
                            <Button type="button" variant="outline" onClick={addPasted} disabled={pasted.trim() === ''}>
                                {t('paste_add')}
                            </Button>
                        </div>
                    </div>
                </TabsContent>
            </Tabs>

            <section aria-labelledby="recipient-list" className="space-y-2">
                <h2 id="recipient-list" className="font-medium">
                    {t('recipients_heading', { count: recipients.length })}
                </h2>
                {recipients.length === 0 ? (
                    <p className="text-muted-foreground text-sm">{t('no_recipients')}</p>
                ) : (
                    <ul className="divide-y rounded-xl border">
                        {recipients.map((recipient, index) => {
                            const customer = recipient.customer_id !== null ? byId.get(recipient.customer_id) : undefined;

                            return (
                                <li key={index} className="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                                    <div className="min-w-40 flex-1">
                                        <p className="font-medium">{customer?.name ?? recipient.name ?? '—'}</p>
                                        <p className="text-muted-foreground">{customer?.email ?? recipient.email ?? ''}</p>
                                        <RowStatus status={preview?.recipients[index]} />
                                    </div>
                                    <Input
                                        aria-label={t('column_address')}
                                        value={recipient.address ?? ''}
                                        onChange={(e) => set(index, { address: e.target.value || null })}
                                        placeholder={t('address_needed')}
                                        className="w-full sm:w-64"
                                    />
                                    {recipient.customer_id === null ? (
                                        <span className="w-9" aria-hidden />
                                    ) : (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('add_another_address')}
                                            title={t('add_another_address')}
                                            onClick={() =>
                                                setRecipients([
                                                    ...recipients.slice(0, index + 1),
                                                    { ...recipient, address: null },
                                                    ...recipients.slice(index + 1),
                                                ])
                                            }
                                        >
                                            <Plus className="h-4 w-4" />
                                        </Button>
                                    )}
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('remove')}
                                        onClick={() => setRecipients(recipients.filter((_, i) => i !== index))}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                    <InputError
                                        className="w-full"
                                        message={
                                            errors[`recipients.${index}.email`]?.[0] ??
                                            errors[`recipients.${index}.name`]?.[0] ??
                                            errors[`recipients.${index}.address`]?.[0] ??
                                            errors[`recipients.${index}.customer_id`]?.[0]
                                        }
                                    />
                                </li>
                            );
                        })}
                    </ul>
                )}
            </section>
        </div>
    );
}

function RowStatus({ status }: { status: Preview['recipients'][number] | undefined }) {
    const { t } = useTranslation('invitations');
    if (!status) return null;

    switch (status.status) {
        case 'existing':
            return (
                <Badge variant="secondary" className="mt-1">
                    {t('row_existing', { name: status.customer?.name })}
                </Badge>
            );
        case 'duplicate':
            return (
                <Badge variant="outline" className="mt-1">
                    {t('row_duplicate')}
                </Badge>
            );
        case 'invalid':
            return (
                <Badge variant="destructive" className="mt-1">
                    {t('row_invalid', { fields: status.errors.map((field) => t(`column_${field}`)).join(', ') })}
                </Badge>
            );
        default:
            return null;
    }
}
