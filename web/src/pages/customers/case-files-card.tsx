import { api } from '@/api/client';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import CaseFormDialog from '@/pages/cases/case-form-dialog';
import { caseLabel, type CaseFile } from '@/pages/cases/types';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router-dom';

/** The customer's sager, open first, with "Ny sag" for this customer. */
export default function CaseFilesCard({ customer }: { customer: { id: number; name: string; address: string | null } }) {
    const { t } = useTranslation('cases');
    const navigate = useNavigate();
    const [creating, setCreating] = useState(false);

    const { data } = useQuery({
        queryKey: ['cases', { customer: customer.id }],
        queryFn: () => api.get<{ caseFiles: CaseFile[] }>(`/api/cases?status=all&customer_id=${customer.id}`),
    });
    const caseFiles = [...(data?.caseFiles ?? [])].sort((a, b) => (a.status === b.status ? 0 : a.status === 'open' ? -1 : 1));

    return (
        <section className="rounded-xl border p-4">
            <div className="flex items-center justify-between">
                <h2 className="font-medium">{t('title')}</h2>
                <Button variant="outline" size="sm" onClick={() => setCreating(true)}>
                    {t('new_case')}
                </Button>
            </div>

            {caseFiles.length === 0 ? (
                <p className="mt-2 text-sm text-neutral-600 dark:text-neutral-400">{t('customer_has_none')}</p>
            ) : (
                <ul className="mt-2 divide-y">
                    {caseFiles.map((caseFile) => (
                        <li key={caseFile.id} className="flex items-center gap-2 py-2 text-sm">
                            <Link to={`/cases/${caseFile.id}`} className="underline-offset-4 hover:underline">
                                {caseLabel(caseFile)}
                            </Link>
                            {caseFile.status === 'closed' && <Badge variant="secondary">{t('status_closed')}</Badge>}
                            {caseFile.address && <span className="text-neutral-500">{caseFile.address}</span>}
                        </li>
                    ))}
                </ul>
            )}

            <CaseFormDialog open={creating} onOpenChange={setCreating} customer={customer} onSaved={(saved) => navigate(`/cases/${saved.id}`)} />
        </section>
    );
}
