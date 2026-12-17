import { api, ApiError } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import ConfirmDialog from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import TagsField from '@/components/tags/tags-field';
import { type TagRef } from '@/components/tags/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import AddressesCard, { type CustomerAddress } from '@/pages/customers/addresses-card';
import CaseFilesCard from '@/pages/customers/case-files-card';
import InvitationsCard from '@/pages/invitations/customer-card';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Pencil } from 'lucide-react';
import { FormEventHandler, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams } from 'react-router-dom';

interface CustomerDetail {
    id: number;
    name: string;
    email: string | null;
    phones: CustomerAddress[];
    emails: CustomerAddress[];
    address: string | null;
    tags: TagRef[];
}

export default function CustomersShow() {
    const { t } = useTranslation('customers');
    const { id } = useParams();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const { user } = useAuth();

    const { data } = useQuery({
        queryKey: ['customers', id],
        queryFn: () => api.get<{ customer: CustomerDetail }>(`/api/customers/${id}`),
    });
    const customer = data?.customer;

    usePageTitle(customer?.name ?? t('customer_fallback_title'));

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('title'), href: '/customers' },
        { title: customer?.name ?? '…', href: `/customers/${id}` },
    ];

    const [editOpen, setEditOpen] = useState(false);
    const [confirmingErase, setConfirmingErase] = useState(false);
    const [name, setName] = useState('');
    const [address, setAddress] = useState('');
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    function openEdit() {
        if (!customer) return;
        setName(customer.name);
        setAddress(customer.address ?? '');
        setErrors({});
        setEditOpen(true);
    }

    const updateCustomer = useMutation({
        mutationFn: () => api.patch(`/api/customers/${id}`, { name, address }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['customers', id] });
            queryClient.invalidateQueries({ queryKey: ['customers'] });
            setEditOpen(false);
        },
        onError: (err) => {
            if (err instanceof ApiError) setErrors(err.errors);
            else throw err;
        },
    });

    const eraseCustomer = useMutation({
        mutationFn: () => api.delete(`/api/customers/${id}`),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['customers'] });
            navigate('/customers');
        },
    });

    const submitEdit: FormEventHandler = (e) => {
        e.preventDefault();
        updateCustomer.mutate();
    };

    if (!customer) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="p-4" />
            </AppLayout>
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-xl font-semibold">{customer.name}</h1>

                            <Dialog
                                open={editOpen}
                                onOpenChange={(next) => {
                                    if (next) {
                                        openEdit();
                                    } else {
                                        setEditOpen(false);
                                        setErrors({});
                                    }
                                }}
                            >
                                <DialogTrigger asChild>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="text-neutral-400 hover:text-neutral-700 dark:hover:text-neutral-200"
                                    >
                                        <Pencil className="h-4 w-4" />
                                        <span className="sr-only">{t('edit_customer_sr')}</span>
                                    </Button>
                                </DialogTrigger>
                                <DialogContent>
                                    <DialogHeader>
                                        <DialogTitle>{t('edit_customer')}</DialogTitle>
                                    </DialogHeader>
                                    <form onSubmit={submitEdit} className="space-y-4">
                                        <div className="grid gap-2">
                                            <Label htmlFor="edit-name">{t('name')}</Label>
                                            <Input id="edit-name" value={name} onChange={(e) => setName(e.target.value)} autoFocus />
                                            <InputError message={errors.name?.[0]} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label htmlFor="edit-address">
                                                {t('address')} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                                            </Label>
                                            <Input id="edit-address" value={address} onChange={(e) => setAddress(e.target.value)} />
                                            <InputError message={errors.address?.[0]} />
                                        </div>
                                        <div className="flex justify-end gap-3 pt-2">
                                            <Button type="button" variant="outline" onClick={() => setEditOpen(false)}>
                                                {t('cancel', { ns: 'common' })}
                                            </Button>
                                            <Button disabled={updateCustomer.isPending}>{t('save', { ns: 'common' })}</Button>
                                        </div>
                                    </form>
                                </DialogContent>
                            </Dialog>
                        </div>
                        <p className="mt-1 text-sm text-neutral-600 dark:text-neutral-400">{customer.address || t('no_other_details')}</p>
                        <div className="mt-3">
                            <TagsField type="customer" id={customer.id} tags={customer.tags} />
                        </div>
                    </div>

                    <Button variant="ghost" className="shrink-0 text-neutral-400 hover:text-red-600" onClick={() => setConfirmingErase(true)}>
                        {t('erase_customer')}
                    </Button>
                </div>

                <AddressesCard customerId={id!} phones={customer.phones} emails={customer.emails} />

                <CaseFilesCard customer={customer} />

                {user?.modules.includes('invitations') && <InvitationsCard customerId={id!} />}

                <ConfirmDialog
                    open={confirmingErase}
                    onOpenChange={setConfirmingErase}
                    title={t('erase_customer_title')}
                    description={t('erase_customer_description')}
                    confirmLabel={t('erase_customer')}
                    onConfirm={() => eraseCustomer.mutate()}
                    processing={eraseCustomer.isPending}
                />
            </div>
        </AppLayout>
    );
}
