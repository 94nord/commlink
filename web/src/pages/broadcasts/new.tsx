import { api, ApiError } from '@/api/client';
import InputError from '@/components/input-error';
import { tagLabel, usableTags, useTagPool } from '@/components/tags/types';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { usePageTitle } from '@/hooks/use-page-title';
import AppLayout from '@/layouts/app-layout';
import type { Audience, BroadcastDetail } from '@/pages/broadcasts/types';
import { type BreadcrumbItem } from '@/types';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router-dom';

/**
 * Step one of an udsendelse: which tag, and whether it goes to the customers
 * carrying it or the sager (docs/cases-plan.md, decision 17). Making the
 * draft freezes its recipients; the rest happens on the draft's own page.
 */
export default function BroadcastsNew() {
    const { t } = useTranslation('broadcasts');
    usePageTitle(t('new_broadcast'));
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('title'), href: '/inbox/broadcasts' },
        { title: t('new_broadcast'), href: '/inbox/broadcasts/new' },
    ];
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [params] = useSearchParams();

    const { data: pool } = useTagPool();
    const tags = usableTags(pool);

    // "Send til gruppe" from a tag-filtered list arrives with both set.
    const [tagId, setTagId] = useState(params.get('tag') ?? '');
    const [audience, setAudience] = useState<Audience>(params.get('audience') === 'case_files' ? 'case_files' : 'customers');
    const [error, setError] = useState<string>();

    const create = useMutation({
        mutationFn: () => api.post<{ broadcast: BroadcastDetail }>('/api/broadcasts', { tag_id: Number(tagId), audience }),
        onSuccess: ({ broadcast }) => {
            queryClient.invalidateQueries({ queryKey: ['broadcasts'] });
            navigate(`/inbox/broadcasts/${broadcast.id}`);
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.fieldError('tag_id') ?? err.fieldError('audience') ?? err.message);
            else throw err;
        },
    });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <form
                className="flex max-w-xl flex-col gap-6 p-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    setError(undefined);
                    create.mutate();
                }}
            >
                <h1 className="text-xl font-semibold">{t('new_broadcast')}</h1>

                <div className="grid gap-2">
                    <Label htmlFor="broadcast-tag">{t('field_tag')}</Label>
                    <select
                        id="broadcast-tag"
                        value={tagId}
                        onChange={(e) => setTagId(e.target.value)}
                        className="border-input bg-background h-9 rounded-md border px-2 text-sm"
                    >
                        <option value="">{t('pick_tag')}</option>
                        {tags.map((tag) => (
                            <option key={tag.id} value={tag.id}>
                                {tagLabel(tag)}
                            </option>
                        ))}
                    </select>
                </div>

                <fieldset className="grid gap-2">
                    <legend className="mb-2 text-sm font-medium">{t('field_audience')}</legend>
                    {(['customers', 'case_files'] as const).map((value) => (
                        <label key={value} className="flex items-start gap-2 text-sm">
                            <input
                                type="radio"
                                name="audience"
                                value={value}
                                checked={audience === value}
                                onChange={() => setAudience(value)}
                                className="mt-1"
                            />
                            <span>
                                <span className="font-medium">{t(`audience_${value}`)}</span>
                                <span className="text-muted-foreground block text-xs">{t(`audience_${value}_help`)}</span>
                            </span>
                        </label>
                    ))}
                </fieldset>

                <InputError message={error} />

                <div>
                    <Button type="submit" disabled={tagId === '' || create.isPending}>
                        {t('show_recipients')}
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
