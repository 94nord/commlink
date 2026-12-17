import { api } from '@/api/client';
import ConfirmDialog from '@/components/confirm-dialog';
import TagsField from '@/components/tags/tags-field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import CaseFormDialog from '@/pages/cases/case-form-dialog';
import CaseMessagesCard, { useCaseMessages } from '@/pages/cases/case-messages';
import { caseLabel, type CaseFile } from '@/pages/cases/types';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Pencil } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';

/**
 * One sag: what it is, whose it is, whether it is still open, its tags, and
 * every message about it.
 */
export default function CasesShow() {
    const { t } = useTranslation('cases');
    const { id } = useParams();
    const [searchParams, setSearchParams] = useSearchParams();
    const tab = searchParams.get('tab') === 'threads' ? 'threads' : 'details';
    const selectTab = (next: string) =>
        setSearchParams(
            (current) => {
                const query = new URLSearchParams(current);
                if (next === 'details') query.delete('tab');
                else query.set('tab', next);
                return query;
            },
            { replace: true },
        );
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    const { data } = useQuery({
        queryKey: ['cases', id],
        queryFn: () => api.get<{ caseFile: CaseFile }>(`/api/cases/${id}`),
    });
    const caseFile = data?.caseFile;
    const { data: messages } = useCaseMessages(id);
    // The server refuses too; this just doesn't offer what it would refuse.
    const deletable = messages !== undefined && messages.summary.messages === 0;

    usePageTitle(caseFile ? caseLabel(caseFile) : t('case_fallback_title'));
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('title'), href: '/cases' },
        { title: caseFile ? caseLabel(caseFile) : '…', href: `/cases/${id}` },
    ];

    const [editing, setEditing] = useState(false);
    const [confirmingDelete, setConfirmingDelete] = useState(false);

    const setStatus = useMutation({
        mutationFn: (action: 'close' | 'reopen') => api.post(`/api/cases/${id}/${action}`),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['cases'] }),
    });

    const deleteCase = useMutation({
        mutationFn: () => api.delete(`/api/cases/${id}`),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['cases'] });
            navigate('/cases');
        },
    });

    if (!caseFile) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="p-4" />
            </AppLayout>
        );
    }

    const open = caseFile.status === 'open';

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-xl font-semibold">{caseFile.title}</h1>
                            <Badge variant={open ? 'default' : 'secondary'}>{open ? t('status_open') : t('status_closed')}</Badge>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="text-neutral-400 hover:text-neutral-700 dark:hover:text-neutral-200"
                                onClick={() => setEditing(true)}
                            >
                                <Pencil className="h-4 w-4" />
                                <span className="sr-only">{t('edit_case')}</span>
                            </Button>
                        </div>
                    </div>

                    <div className="flex shrink-0 gap-2">
                        <Button variant="outline" disabled={setStatus.isPending} onClick={() => setStatus.mutate(open ? 'close' : 'reopen')}>
                            {open ? t('close_case') : t('reopen_case')}
                        </Button>
                        {deletable && (
                            <Button variant="ghost" className="text-neutral-400 hover:text-red-600" onClick={() => setConfirmingDelete(true)}>
                                {t('delete_case')}
                            </Button>
                        )}
                    </div>
                </div>

                {/* The sag's parts, one tab each; the tab lives in the URL
                    (`?tab=threads`) so a refresh or a link keeps it. Details
                    come first. */}
                <Tabs value={tab} onValueChange={selectTab}>
                    <TabsList>
                        <TabsTrigger value="details">{t('tab_details')}</TabsTrigger>
                        <TabsTrigger value="threads">
                            {t('tab_threads')}
                            {messages && messages.summary.threads > 0 && (
                                <span className="text-muted-foreground tabular-nums">{messages.summary.threads}</span>
                            )}
                        </TabsTrigger>
                    </TabsList>

                    <TabsContent value="details" className="pt-3">
                        <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                            <dt className="text-neutral-500">{t('customer')}</dt>
                            <dd>
                                <Link to={`/customers/${caseFile.customer.id}`} className="underline-offset-4 hover:underline">
                                    {caseFile.customer.name}
                                </Link>
                            </dd>
                            {caseFile.reference && (
                                <>
                                    <dt className="text-neutral-500">{t('reference')}</dt>
                                    <dd>{caseFile.reference}</dd>
                                </>
                            )}
                            {caseFile.project && (
                                <>
                                    <dt className="text-neutral-500">{t('project')}</dt>
                                    <dd>
                                        <Link to={`/cases?project=${caseFile.project.id}&status=all`} className="hover:underline">
                                            {caseFile.project.name}
                                        </Link>
                                    </dd>
                                </>
                            )}
                            {caseFile.address && (
                                <>
                                    <dt className="text-neutral-500">{t('address')}</dt>
                                    <dd>{caseFile.address}</dd>
                                </>
                            )}
                        </dl>
                        <div className="mt-3">
                            <TagsField type="case_file" id={caseFile.id} tags={caseFile.tags} />
                        </div>
                    </TabsContent>

                    <TabsContent value="threads" className="pt-3">
                        <CaseMessagesCard caseFile={caseFile} data={messages} canSend={open} />
                    </TabsContent>
                </Tabs>

                <CaseFormDialog open={editing} onOpenChange={setEditing} caseFile={caseFile} />

                <ConfirmDialog
                    open={confirmingDelete}
                    onOpenChange={setConfirmingDelete}
                    title={t('delete_case_title')}
                    description={t('delete_case_description')}
                    confirmLabel={t('delete_case')}
                    onConfirm={() => deleteCase.mutate()}
                    processing={deleteCase.isPending}
                />
            </div>
        </AppLayout>
    );
}
