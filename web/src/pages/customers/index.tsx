import { api, ApiError } from '@/api/client';
import DataTable from '@/components/data-table/data-table';
import type { DataTableColumn } from '@/components/data-table/types';
import InputError from '@/components/input-error';
import BulkTagBar from '@/components/tags/bulk-tag-bar';
import SendToGroupButton from '@/components/tags/send-to-group-button';
import TagChip from '@/components/tags/tag-chip';
import TagFilter, { TagFilterChips, useTagFilter } from '@/components/tags/tag-filter';
import { type TagRef } from '@/components/tags/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { FormEventHandler, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router-dom';

interface CustomerListItem {
    id: number;
    name: string;
    email: string | null;
    phones: { id: number; value: string }[];
    address: string | null;
    tags: TagRef[];
}

export default function CustomersIndex() {
    const { t } = useTranslation('customers');
    usePageTitle(t('title'));
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('title'), href: '/customers' }];
    const queryClient = useQueryClient();
    const { tagIds, query: tagQuery } = useTagFilter();
    const [selected, setSelected] = useState<number[]>([]);
    const columns = customerColumns(t);

    const [open, setOpen] = useState(false);
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [phone, setPhone] = useState('');
    const [address, setAddress] = useState('');
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    const createCustomer = useMutation({
        mutationFn: () => api.post('/api/customers', { name, email, phone, address }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['customers'] });
            reset();
            setOpen(false);
        },
        onError: (err) => {
            if (err instanceof ApiError) setErrors(err.errors);
            else throw err;
        },
    });

    function reset() {
        setName('');
        setEmail('');
        setPhone('');
        setAddress('');
        setErrors({});
    }

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        createCustomer.mutate();
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-4 rounded-xl p-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-xl font-semibold">{t('heading')}</h1>

                    <Dialog
                        open={open}
                        onOpenChange={(next) => {
                            setOpen(next);
                            if (!next) reset();
                        }}
                    >
                        <DialogTrigger asChild>
                            <Button>{t('new_customer')}</Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogHeader>
                                <DialogTitle>{t('new_customer')}</DialogTitle>
                            </DialogHeader>

                            <form onSubmit={submit} className="space-y-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">{t('name')}</Label>
                                    <Input
                                        id="name"
                                        value={name}
                                        onChange={(e) => setName(e.target.value)}
                                        autoFocus
                                        placeholder={t('name_placeholder')}
                                    />
                                    <InputError message={errors.name?.[0]} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="email">
                                        {t('email')} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                                    </Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        value={email}
                                        onChange={(e) => setEmail(e.target.value)}
                                        placeholder={t('email_placeholder')}
                                    />
                                    <InputError message={errors.email?.[0]} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="phone">
                                        {t('phone')} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                                    </Label>
                                    <Input id="phone" value={phone} onChange={(e) => setPhone(e.target.value)} placeholder={t('phone_placeholder')} />
                                    <InputError message={errors.phone?.[0]} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="address">
                                        {t('address')} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                                    </Label>
                                    <Input
                                        id="address"
                                        value={address}
                                        onChange={(e) => setAddress(e.target.value)}
                                        placeholder={t('address_placeholder')}
                                    />
                                    <InputError message={errors.address?.[0]} />
                                </div>

                                <div className="flex justify-end gap-3 pt-2">
                                    <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                        {t('cancel', { ns: 'common' })}
                                    </Button>
                                    <Button disabled={createCustomer.isPending}>{t('create_customer')}</Button>
                                </div>
                            </form>
                        </DialogContent>
                    </Dialog>
                </div>

                <DataTable
                    queryKey="customers"
                    endpoint="/api/customers"
                    params={tagQuery}
                    columns={columns}
                    defaultSort={{ sort: 'name', dir: 'asc' }}
                    searchPlaceholder={t('search_placeholder')}
                    emptyText={tagIds.length > 0 ? t('no_tag_matches') : t('empty_list')}
                    rowHref={(customer) => `/customers/${customer.id}`}
                    toolbarBelow={<TagFilterChips />}
                    bulkActions={<BulkTagBar type="customer" ids={selected} onDone={() => setSelected([])} />}
                    toolbar={
                        <>
                            <TagFilter triggerClassName="h-10" />
                            <SendToGroupButton tagIds={tagIds} audience="customers" />
                        </>
                    }
                    selection={{ selected, onChange: setSelected, label: (customer) => t('select_customer', { name: customer.name }) }}
                />
            </div>
        </AppLayout>
    );
}

function customerColumns(t: TFunction): DataTableColumn<CustomerListItem>[] {
    return [
        {
            id: 'name',
            header: t('name'),
            // A real link, for the keyboard, screen readers and a new tab;
            // a click anywhere else on the row goes to the same place.
            cell: ({ row }) => (
                <Link to={`/customers/${row.original.id}`} className="font-medium hover:underline" onClick={(e) => e.stopPropagation()}>
                    {row.original.name}
                </Link>
            ),
            meta: { sortable: true, cardTitle: true },
        },
        {
            id: 'phone',
            header: t('phone'),
            cell: ({ row }) => <span className="tabular-nums">{row.original.phones.map((phone) => phone.value).join(', ')}</span>,
        },
        { id: 'email', header: t('email'), cell: ({ row }) => row.original.email, meta: { sortable: true } },
        { id: 'address', header: t('address'), cell: ({ row }) => row.original.address, meta: { sortable: true } },
        {
            id: 'tags',
            header: t('tags'),
            cell: ({ row }) => (
                <div className="flex flex-wrap gap-1">
                    {row.original.tags.map((tag) => (
                        <TagChip key={tag.id} tag={tag} />
                    ))}
                </div>
            ),
        },
    ];
}
