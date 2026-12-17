import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import ProjectSelect from '@/pages/cases/project-select';
import { type CaseFile } from '@/pages/cases/types';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { FormEventHandler, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface CustomerOption {
    id: number;
    name: string;
    address: string | null;
}

interface CaseFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Editing this sag; absent means opening a new one. */
    caseFile?: CaseFile;
    /** A new sag for this customer, with no picker — from the customer's own page. */
    customer?: CustomerOption;
    onSaved?: (caseFile: CaseFile) => void;
}

/**
 * Opening or editing a sag. Opening one needs a customer: given, or picked
 * here. The address is prefilled from the customer, since that is where the
 * work usually happens, and stays editable (a second apartment).
 */
export default function CaseFormDialog({ open, onOpenChange, caseFile, customer, onSaved }: CaseFormDialogProps) {
    const { t } = useTranslation('cases');
    const queryClient = useQueryClient();
    const editing = caseFile !== undefined;

    const [picked, setPicked] = useState<CustomerOption | null>(customer ?? null);
    const [title, setTitle] = useState('');
    const [reference, setReference] = useState('');
    const [address, setAddress] = useState('');
    const [projectId, setProjectId] = useState<number | null>(null);
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    useEffect(() => {
        if (!open) return;
        setPicked(customer ?? null);
        setTitle(caseFile?.title ?? '');
        setReference(caseFile?.reference ?? '');
        setAddress(caseFile?.address ?? customer?.address ?? '');
        setProjectId(caseFile?.project?.id ?? null);
        setErrors({});
    }, [open, caseFile, customer]);

    const save = useMutation({
        mutationFn: () => {
            const details = { title, reference: reference || null, address: address || null, project_id: projectId };
            return editing
                ? api.patch<{ caseFile: CaseFile }>(`/api/cases/${caseFile.id}`, details)
                : api.post<{ caseFile: CaseFile }>('/api/cases', { ...details, customer_id: picked?.id });
        },
        onSuccess: ({ caseFile: saved }) => {
            queryClient.invalidateQueries({ queryKey: ['cases'] });
            // A projekt's sag count lives in the tag pool.
            queryClient.invalidateQueries({ queryKey: ['tags'] });
            onOpenChange(false);
            onSaved?.(saved);
        },
        onError: (err) => {
            if (err instanceof ApiError) setErrors(err.errors);
            else throw err;
        },
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        save.mutate();
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{editing ? t('edit_case') : t('new_case')}</DialogTitle>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-4">
                    {!editing && !customer && (
                        <div className="grid gap-2">
                            <Label htmlFor="case-customer">{t('customer')}</Label>
                            <CustomerPicker
                                value={picked}
                                onChange={(next) => {
                                    setPicked(next);
                                    // Prefill only into an empty field — never over something typed.
                                    if (next?.address && address === '') setAddress(next.address);
                                }}
                            />
                            <InputError message={errors.customer_id?.[0]} />
                        </div>
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="case-title">{t('case_title')}</Label>
                        <Input
                            id="case-title"
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            placeholder={t('case_title_placeholder')}
                            autoFocus={editing || customer !== undefined}
                        />
                        <InputError message={errors.title?.[0]} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="case-reference">
                            {t('reference')} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                        </Label>
                        <Input id="case-reference" value={reference} onChange={(e) => setReference(e.target.value)} />
                        <InputError message={errors.reference?.[0]} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="case-address">
                            {t('address')} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                        </Label>
                        <Input id="case-address" value={address} onChange={(e) => setAddress(e.target.value)} />
                        <InputError message={errors.address?.[0]} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="case-project">
                            {t('project')} <span className="text-neutral-400">{t('optional', { ns: 'common' })}</span>
                        </Label>
                        <ProjectSelect id="case-project" value={projectId} onChange={setProjectId} noneLabel={t('no_project')} label={t('project')} />
                        <InputError message={errors.project_id?.[0]} />
                    </div>

                    <div className="flex justify-end gap-3 pt-2">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('cancel', { ns: 'common' })}
                        </Button>
                        <Button disabled={save.isPending}>{editing ? t('save', { ns: 'common' }) : t('create_case')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Type to find a customer among the named ones; the list is small enough
 * to filter in the browser, as the customer list itself does.
 */
function CustomerPicker({ value, onChange }: { value: CustomerOption | null; onChange: (customer: CustomerOption | null) => void }) {
    const { t } = useTranslation('cases');
    const [query, setQuery] = useState('');
    const { data } = useQuery({
        queryKey: ['customers'],
        queryFn: () => api.get<{ customers: CustomerOption[] }>('/api/customers'),
    });

    if (value) {
        return (
            <div className="flex items-center justify-between rounded-md border px-3 py-2 text-sm">
                <span className="font-medium">{value.name}</span>
                <Button type="button" variant="ghost" size="sm" onClick={() => onChange(null)}>
                    {t('change_customer')}
                </Button>
            </div>
        );
    }

    const trimmed = query.trim().toLowerCase();
    const matches = trimmed === '' ? [] : (data?.customers ?? []).filter((c) => c.name.toLowerCase().includes(trimmed)).slice(0, 6);

    return (
        <div className="space-y-1">
            <Input
                id="case-customer"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder={t('customer_search_placeholder')}
                autoFocus
            />
            {trimmed !== '' && (
                <ul className="divide-y rounded-md border text-sm">
                    {matches.length === 0 ? (
                        <li className="px-3 py-2 text-neutral-500">{t('no_customer_matches')}</li>
                    ) : (
                        matches.map((customer) => (
                            <li key={customer.id}>
                                <button
                                    type="button"
                                    className="w-full px-3 py-2 text-left hover:bg-neutral-50 dark:hover:bg-neutral-900"
                                    onClick={() => onChange(customer)}
                                >
                                    {customer.name}
                                    {customer.address && <span className="ml-2 text-neutral-500">{customer.address}</span>}
                                </button>
                            </li>
                        ))
                    )}
                </ul>
            )}
        </div>
    );
}
