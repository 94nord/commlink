import { api } from '@/api/client';
import TagFilter, { TagFilterChips, useTagFilter } from '@/components/tags/tag-filter';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { Audience, Picks } from '@/pages/broadcasts/types';
import { caseLabel, type CaseFile } from '@/pages/cases/types';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

interface CustomerRow {
    id: number;
    name: string;
    email: string | null;
}

/** One pickable row, whichever list is showing. */
interface Row {
    id: number;
    label: string;
    detail: string | null;
    /** Nobody to write to: picked anyway, it is listed as skipped. */
    noEmail: boolean;
    search: string;
}

export function emptyPicks(): Picks {
    return { customers: new Set(), caseFiles: new Set() };
}

export function pickCount(picks: Picks): number {
    return picks.customers.size + picks.caseFiles.size;
}

export function picksBody(picks: Picks): { customer_ids: number[]; case_file_ids: number[] } {
    return { customer_ids: [...picks.customers], case_file_ids: [...picks.caseFiles] };
}

/**
 * Who an udsendelse goes to, picked from two lists — customers, and open
 * sager — into one set: a sag picked is its customer, about that sag. Each
 * list filters by tag (in the URL, so "Send til gruppe" can arrive
 * filtered) and by text; what is picked stays picked while the filters and
 * the list change, so several searches build one set. Rows already on the
 * draft show ticked and fixed.
 */
export default function RecipientPicker({
    tab,
    onTabChange,
    picks,
    onPicksChange,
    onList = emptyPicks(),
}: {
    tab: Audience;
    onTabChange: (tab: Audience) => void;
    picks: Picks;
    onPicksChange: (picks: Picks) => void;
    onList?: Picks;
}) {
    const { t } = useTranslation('broadcasts');
    const { tagIds, query: tagQuery } = useTagFilter();
    const [search, setSearch] = useState('');

    const { data: rows, isLoading } = useQuery({
        queryKey: ['broadcast-candidates', tab, tagIds],
        queryFn: async (): Promise<Row[]> => {
            if (tab === 'customers') {
                const { customers } = await api.get<{ customers: CustomerRow[] }>(`/api/customers?${tagQuery.slice(1)}`);
                return customers.map((customer) => ({
                    id: customer.id,
                    label: customer.name,
                    detail: customer.email,
                    noEmail: customer.email === null,
                    search: [customer.name, customer.email].filter(Boolean).join(' ').toLowerCase(),
                }));
            }
            const { caseFiles } = await api.get<{ caseFiles: CaseFile[] }>(`/api/cases?status=open${tagQuery}`);
            return caseFiles.map((caseFile) => ({
                id: caseFile.id,
                label: caseLabel(caseFile),
                detail: caseFile.customer.name,
                noEmail: false,
                search: [caseFile.title, caseFile.reference, caseFile.address, caseFile.customer.name].filter(Boolean).join(' ').toLowerCase(),
            }));
        },
    });

    const key = tab === 'customers' ? 'customers' : 'caseFiles';
    const picked = picks[key];
    const fixed = onList[key];

    const needle = search.trim().toLowerCase();
    const shown = (rows ?? []).filter((row) => needle === '' || row.search.includes(needle));
    const free = shown.filter((row) => !fixed.has(row.id));
    const allShownPicked = free.length > 0 && free.every((row) => picked.has(row.id));

    function toggle(ids: number[], on: boolean) {
        const next = new Set(picked);
        ids.forEach((id) => (on ? next.add(id) : next.delete(id)));
        onPicksChange({ ...picks, [key]: next });
    }

    return (
        <div className="flex min-h-0 flex-col gap-3">
            <Tabs value={tab} onValueChange={(next) => onTabChange(next as Audience)}>
                <TabsList aria-label={t('pick_from')}>
                    <TabsTrigger value="customers">
                        {t('audience_customers')}
                        {picks.customers.size > 0 && <span className="ml-1 tabular-nums">({picks.customers.size})</span>}
                    </TabsTrigger>
                    <TabsTrigger value="case_files">
                        {t('audience_case_files')}
                        {picks.caseFiles.size > 0 && <span className="ml-1 tabular-nums">({picks.caseFiles.size})</span>}
                    </TabsTrigger>
                </TabsList>
            </Tabs>
            <p className="text-muted-foreground -mt-1 text-xs">{t(`audience_${tab}_help`)}</p>

            <div className="flex flex-wrap items-center gap-2">
                <Input
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={t('pick_search')}
                    aria-label={t('pick_search')}
                    className="max-w-xs"
                />
                <TagFilter triggerClassName="h-10 px-3 text-sm" />
            </div>
            <TagFilterChips />

            <div className="flex min-h-0 flex-col rounded-md border">
                <div className="flex items-center gap-3 border-b px-3 py-2 text-sm">
                    <Checkbox
                        checked={allShownPicked}
                        disabled={free.length === 0}
                        onCheckedChange={(checked) =>
                            toggle(
                                free.map((row) => row.id),
                                checked === true,
                            )
                        }
                        aria-label={t('pick_all_shown')}
                    />
                    <span className="text-muted-foreground">{t('pick_shown', { count: shown.length })}</span>
                </div>

                {isLoading ? (
                    <div className="space-y-2 p-3">
                        <Skeleton className="h-5 w-1/2" />
                        <Skeleton className="h-5 w-2/3" />
                    </div>
                ) : shown.length === 0 ? (
                    <p className="text-muted-foreground p-3 text-sm">{t(`pick_none_${tab}`)}</p>
                ) : (
                    <ul className="max-h-[28rem] divide-y overflow-y-auto">
                        {shown.map((row) => {
                            const already = fixed.has(row.id);
                            return (
                                <li key={row.id}>
                                    <label className="hover:bg-muted/50 flex cursor-pointer items-center gap-3 px-3 py-2 text-sm">
                                        <Checkbox
                                            checked={already || picked.has(row.id)}
                                            disabled={already}
                                            onCheckedChange={(checked) => toggle([row.id], checked === true)}
                                            aria-label={t('pick_row', { name: row.label })}
                                        />
                                        <span className="min-w-0 flex-1 truncate">{row.label}</span>
                                        <span className="text-muted-foreground truncate text-xs">
                                            {already ? t('pick_on_list') : row.noEmail ? t('status_skipped') : row.detail}
                                        </span>
                                    </label>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </div>
    );
}
